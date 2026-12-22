<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use FurkiCycle\Config\Env;
use FurkiCycle\Http\ConflictException;
use PDO;
use RuntimeException;

/**
 * Atualização por ALTERAÇÕES: dado um período, pergunta à Furk "o que mudou em cada dia" (`updatedAt`) nas tabelas
 * escolhidas e atualiza a base só com isso. Roda em segundo plano (worker do Agendador, a cada minuto), sem login.
 *
 * Reaproveita IncrementalUpdateService::runDay SEM alterá-lo. O job é uma FILA de linhas dia x tabela (ver o repositório):
 * - modo ENSAIO: só mede o que mudaria (nada é gravado); depois "aplicar" cria um job de GRAVAÇÃO só com os pares
 *   (dia, tabela) em que a Furk trouxe algo novo ou alterado;
 * - modo GRAVAR: grava direto.
 *
 * Convivência: se a Recursiva, a Consolidada, a rotina diária ou outra leitura estiverem ativas, o worker ESPERA
 * (não falha, não pula): o batimento continua e a tela mostra "Aguardando: ...". Quando está rodando, segura a trava
 * da leitura manual (as telas de carga avisam "há outra leitura em andamento") e a trava `furk_incremental`, que faz a
 * rotina diária das 06:00 recusar-se a rodar junto (ela é recuperada pela janela do dia seguinte).
 */
final class AtualizaAlteracoesService
{
    public const MAX_DIAS = 400;
    public const MIN_DATA = '2020-01-01';
    /** Linhas seguidas com erro que interrompem o job (falha sistêmica, não pontual). */
    private const MAX_ERROS_SEGUIDOS = 6;
    private const LOCK = 'furk_atualiza_alteracoes';

    private ?ImportGuard $guardAtivo = null;

    public function __construct(
        private readonly Env $env,
        private readonly PDO $pdo,
        private readonly AtualizaAlteracoesRepository $repo,
        /** @var (\Closure(array<string, mixed>, string, int, int, string): array<string, mixed>)|null leitor alternativo (testes, sem API) */
        private readonly ?\Closure $fetcher = null,
        private readonly ?ImportGuard $guard = null,
        /** destino da bi_insight (testes usam o banco de teste; em produção, o padrão: banco externo) */
        private readonly ?\FurkiCycle\BiInsight\BiInsightSyncService $biInsight = null,
    ) {
        $this->repo->ensureSchema();
    }

    /**
     * @param list<string> $tabelas subconjunto de IncrementalUpdateService::TABLES
     * @return array<string, mixed>
     */
    public function start(string $de, string $ate, string $modo, array $tabelas, int $delayMs = 300): array
    {
        if (!in_array($modo, ['ENSAIO', 'GRAVAR'], true)) {
            throw new RuntimeException('Modo inválido (use ENSAIO ou GRAVAR).');
        }
        $tabelas = array_values(array_intersect(AtualizaAlteracoesRepository::ORDEM_TABELAS, $tabelas));
        if ($tabelas === []) {
            throw new RuntimeException('Escolha ao menos uma tabela.');
        }
        $ate = min($ate, $this->limiteHoje());
        $this->validarPeriodo($de, $ate);
        if ($this->repo->findActive() !== null) {
            throw new RuntimeException('Já existe uma atualização por alterações em andamento. Aguarde terminar ou interrompa-a antes.');
        }

        return $this->status($this->repo->createJob($de, $ate, $modo, $tabelas, max(0, min(5000, $delayMs))));
    }

    /** Cria um job de GRAVAÇÃO só com os dias e tabelas em que o ENSAIO achou algo. @return array<string, mixed> */
    public function applyFound(int $ensaioJobId): array
    {
        $job = $this->repo->findById($ensaioJobId);
        if ($job === null || (string) $job['modo'] !== 'ENSAIO') {
            throw new RuntimeException('Informe um ensaio concluído.');
        }
        if (in_array((string) $job['estado'], ['QUEUED', 'RUNNING', 'STOP_REQUESTED'], true)) {
            throw new RuntimeException('O ensaio ainda está em andamento.');
        }
        if ($this->repo->findActive() !== null) {
            throw new RuntimeException('Já existe uma atualização por alterações em andamento.');
        }
        $pares = $this->repo->pairsWithChanges($ensaioJobId);
        if ($pares === []) {
            throw new RuntimeException('O ensaio não encontrou nada a atualizar.');
        }

        return $this->status($this->repo->createJobFromPairs($pares, (int) $job['delay_ms'], $ensaioJobId));
    }

    /** @return array<string, mixed> */
    public function stop(): array
    {
        $job = $this->repo->findActive();
        if ($job === null) {
            throw new RuntimeException('Não há atualização em andamento para interromper.');
        }
        $this->repo->update((int) $job['id'], ['estado' => 'STOP_REQUESTED']);

        return $this->status((int) $job['id']);
    }

    /** @return array<string, mixed> */
    public function resume(): array
    {
        $job = $this->repo->latest();
        if ($job === null || !in_array((string) $job['estado'], ['PAUSED', 'ERROR', 'STOP_REQUESTED'], true)) {
            throw new RuntimeException('Não há atualização pausada ou com erro para retomar.');
        }
        $this->repo->update((int) $job['id'], ['estado' => 'RUNNING', 'erro' => null]);

        return $this->status((int) $job['id']);
    }

    /** Devolve as linhas com erro para a fila (o worker as refaz). @return array<string, mixed> */
    public function requestRetryFailed(): array
    {
        $job = $this->repo->latest();
        if ($job === null) {
            throw new RuntimeException('Nenhuma atualização encontrada.');
        }
        if ($this->repo->counts((int) $job['id'])['ERRO'] === 0) {
            throw new RuntimeException('Não há linhas com erro para reprocessar.');
        }
        $this->repo->update((int) $job['id'], ['retentar' => 1]);

        return $this->status((int) $job['id']);
    }

    /** @return array<string, mixed> */
    public function status(?int $id = null): array
    {
        $job = $id !== null ? $this->repo->findById($id) : $this->repo->latest();
        if ($job === null) {
            return ['id' => null, 'estado' => 'NONE'];
        }
        $jid = (int) $job['id'];
        $c = $this->repo->counts($jid);
        $total = array_sum($c);
        $proxima = $this->repo->nextPending($jid);

        return [
            'id' => $jid, 'de' => $job['de'], 'ate' => $job['ate'], 'modo' => $job['modo'], 'tabelas' => explode(',', (string) $job['tabelas']),
            'estado' => $job['estado'], 'origem_job_id' => $job['origem_job_id'] !== null ? (int) $job['origem_job_id'] : null,
            'pendentes' => $c['PENDENTE'], 'ok' => $c['OK'], 'com_erro' => $c['ERRO'], 'total' => $total,
            'percent' => $total > 0 ? (int) floor((($c['OK'] + $c['ERRO']) / $total) * 100) : 0,
            'proxima' => $proxima !== null ? ['dia' => $proxima['dia'], 'tabela' => $proxima['tabela']] : null,
            'progresso' => $job['progresso'], 'erro' => $job['erro'], 'heartbeat' => $job['heartbeat'],
            'minutos_sem_sinal' => $this->repo->heartbeatAgeMinutes($jid),
            'totais' => $this->repo->totalsByTable($jid),
            'linhas' => $this->repo->recentRows($jid, 40),
            'falhas' => $this->repo->failedRows($jid),
        ];
    }

    /**
     * Um ciclo do worker: espera se houver bloqueio, senão processa a fila até concluir, parar ou erro sistêmico.
     *
     * @return array<string, mixed>
     */
    public function runCycle(string $instance): array
    {
        $job = $this->repo->findWorkable();
        if ($job === null) {
            return ['success' => true, 'message' => 'Nenhum job pendente.'];
        }
        $id = (int) $job['id'];

        $motivo = $this->bloqueio();
        if ($motivo !== null) {
            $this->repo->touch($id, "Aguardando: {$motivo}.");

            return ['success' => true, 'aguardando' => $motivo, 'id' => $id];
        }
        if ($this->lock(self::LOCK) !== 1) {
            return ['success' => true, 'message' => 'Já existe uma atualização por alterações em execução.'];
        }
        $inc = $this->prefixo() . 'furk_incremental';
        try {
            // trava da leitura manual (telas de carga avisam) + rotina diária recusa-se a rodar junto
            $this->guardAtivo = $this->guard ?? new ImportGuard($this->env);
            try {
                $this->guardAtivo->beginManualLoad();
            } catch (ConflictException $e) {
                $this->repo->touch($id, 'Aguardando: outra leitura em andamento.');

                return ['success' => true, 'aguardando' => 'outra leitura em andamento', 'id' => $id];
            }
            if ($this->lock($inc) !== 1) {
                $this->repo->touch($id, 'Aguardando: rotina diária ou incremental em andamento.');

                return ['success' => true, 'aguardando' => 'rotina/incremental em andamento', 'id' => $id];
            }

            $job = $this->repo->findById($id) ?? $job;
            if ((int) ($job['retentar'] ?? 0) === 1) {
                $this->repo->update($id, ['retentar' => 0]);
                $this->repo->resetFailed($id);
                if (in_array((string) $job['estado'], ['COMPLETED', 'PAUSED', 'ERROR'], true)) {
                    $this->repo->update($id, ['estado' => 'RUNNING', 'erro' => null]);
                    $job['estado'] = 'RUNNING';
                }
            }
            if (in_array((string) $job['estado'], ['QUEUED', 'RUNNING', 'STOP_REQUESTED'], true)) {
                $this->processarFila($id, $job, $instance);
            }
        } catch (\Throwable $error) {
            $this->repo->update($id, ['estado' => 'ERROR', 'erro' => mb_substr($error->getMessage(), 0, 500)]);
            throw $error;
        } finally {
            $this->unlock($inc);
            $this->unlock(self::LOCK);
            $this->guardAtivo = null;   // fecha a conexão que segura a trava da leitura manual
        }

        return ['success' => true, 'job' => $this->status($id)];
    }

    /** @param array<string, mixed> $job */
    private function processarFila(int $id, array $job, string $instance): void
    {
        $inc = new IncrementalUpdateService($this->env, $this->pdo, $this->biInsight, $this->fetcher);
        $apply = (string) $job['modo'] === 'GRAVAR';
        $delay = (int) $job['delay_ms'];
        // Parada pedida antes de o ciclo começar: honra-a (não sobrescreve STOP_REQUESTED com RUNNING).
        $inicial = $this->repo->findById($id);
        if ($inicial !== null && (string) $inicial['estado'] === 'STOP_REQUESTED') {
            $this->repo->update($id, ['estado' => 'PAUSED']);
            $this->repo->touch($id, 'Pausada.');

            return;
        }
        $this->repo->update($id, ['estado' => 'RUNNING', 'instancia' => mb_substr($instance, 0, 80), 'erro' => null]);
        $this->repo->touch($id);
        $seguidos = 0;

        while (true) {
            $atual = $this->repo->findById($id);
            if ($atual === null) {
                return;
            }
            if ((string) $atual['estado'] === 'STOP_REQUESTED') {
                $this->repo->update($id, ['estado' => 'PAUSED']);
                $this->repo->touch($id, 'Pausada.');

                return;
            }
            $linha = $this->repo->nextPending($id);
            if ($linha === null) {
                $this->repo->update($id, ['estado' => 'COMPLETED']);
                $this->repo->touch($id, 'Concluída.');

                return;
            }

            $dia = (string) $linha['dia'];
            $tabela = (string) $linha['tabela'];
            $this->repo->touch($id, "Lendo {$dia} — {$tabela}");
            $t0 = microtime(true);
            $res = ['api' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 1, 'error' => ''];
            try {
                $res = $inc->runDay($dia, [$tabela], $apply, $delay)[$tabela];
            } catch (\Throwable $e) {
                $res['error'] = $e->getMessage();
            }
            $falhou = (int) $res['errors'] > 0;
            $this->repo->finishRow((int) $linha['id'], $falhou ? 'ERRO' : 'OK', [
                'api' => (int) $res['api'], 'novos' => (int) $res['inserted'], 'alterados' => (int) $res['updated'], 'iguais' => (int) $res['unchanged'],
                'erros' => (int) $res['errors'], 'erro' => $falhou ? (string) $res['error'] : null, 'duracao_s' => round(microtime(true) - $t0, 2),
            ]);
            $this->repo->touch($id);

            $seguidos = $falhou ? $seguidos + 1 : 0;
            if ($falhou && $this->ehFatal((string) $res['error'])) {
                $this->repo->update($id, ['estado' => 'ERROR', 'erro' => "Falha sistêmica em {$dia} ({$tabela}): " . mb_substr((string) $res['error'], 0, 300)]);

                return;
            }
            if ($seguidos >= self::MAX_ERROS_SEGUIDOS) {
                $this->repo->update($id, ['estado' => 'ERROR', 'erro' => 'Muitas leituras seguidas com erro: interrompido por segurança. Último: ' . mb_substr((string) $res['error'], 0, 200)]);

                return;
            }
        }
    }

    /** Motivo pelo qual NÃO se deve gravar agora (ou null). */
    private function bloqueio(): ?string
    {
        $g = $this->guard ?? new ImportGuard($this->env);
        if ($g->recursivaAtiva()) {
            return 'a Sincronização Recursiva está ligada';
        }
        $outras = $g->outrasEmAndamento();

        return $outras !== [] ? implode(', ', $outras) . ' em andamento' : null;
    }

    private function ehFatal(string $mensagem): bool
    {
        return (bool) preg_match('/conect|connection|OAuth|token|autentic|HTTP 401|HTTP 403|SQLSTATE/i', $mensagem);
    }

    /** Hoje, no menor entre o dia UTC e o do PHP: o `updatedAt` da Furk não aceita data futura. */
    private function limiteHoje(): string
    {
        return min(gmdate('Y-m-d'), date('Y-m-d'));
    }

    private function validarPeriodo(string $de, string $ate): void
    {
        foreach ([$de, $ate] as $d) {
            $x = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if ($x === false || $x->format('Y-m-d') !== $d) {
                throw new RuntimeException('Informe as datas no formato AAAA-MM-DD.');
            }
        }
        if ($de < self::MIN_DATA) {
            throw new RuntimeException('A data inicial deve ser a partir de ' . self::MIN_DATA . '.');
        }
        if ($de > $ate) {
            throw new RuntimeException('A data inicial não pode ser posterior à final (o limite é hoje).');
        }
        $dias = (int) (new \DateTimeImmutable($de))->diff(new \DateTimeImmutable($ate))->days + 1;
        if ($dias > self::MAX_DIAS) {
            throw new RuntimeException('Período muito longo (' . $dias . ' dias; máximo ' . self::MAX_DIAS . ').');
        }
    }

    private function prefixo(): string
    {
        return (string) ($this->env->optional('LOCK_PREFIX') ?? '');
    }

    private function lock(string $name): int
    {
        $st = $this->pdo->prepare('SELECT GET_LOCK(:n, 0)');
        $st->execute(['n' => $name === self::LOCK ? $this->prefixo() . $name : $name]);

        return (int) $st->fetchColumn();
    }

    private function unlock(string $name): void
    {
        $st = $this->pdo->prepare('SELECT RELEASE_LOCK(:n)');
        $st->execute(['n' => $name === self::LOCK ? $this->prefixo() . $name : $name]);
    }
}
