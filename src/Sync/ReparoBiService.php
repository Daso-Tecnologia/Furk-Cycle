<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use Closure;
use FurkiCycle\BiInsight\BiInsightCorretorPontual;
use FurkiCycle\BiInsight\BiInsightDivergenceFinder;
use FurkiCycle\BiInsight\BiInsightSyncService;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use PDO;
use Throwable;

/**
 * Corrige a bi_insight sem acesso ao servidor e sem consultar a Furk: localiza exatamente os bilhetes divergentes e
 * regrava só eles.
 *
 * Até LIMITE_AUTOMATICO linhas, grava uma a uma (BiInsightCorretorPontual), porque o ERP usa a tabela o tempo todo.
 * Acima disso (só com confirmação de uma pessoa), usa o BiInsightSyncService, em massa. Tabela em uso NÃO é erro:
 * o pedido volta para a fila e o worker tenta de novo a cada minuto, por até ESPERA_MAXIMA_MIN.
 *
 * - AUTO: criado pelo worker quando a última conferência (CheckBase) acusa divergência; no máximo um por conferência.
 * - MANUAL: botão «Corrigir agora» da tela Saúde da base.
 *
 * Só ESPERA as outras cargas; nunca segura as travas delas (a rotina das 06:00 se recusaria a rodar).
 */
final class ReparoBiService
{
    /** Acima disto a correção automática não grava: volume anormal pede a confirmação de uma pessoa. */
    public const LIMITE_AUTOMATICO = 5000;
    private const MAX_TENTATIVAS = 3;
    /** A tabela recebe linhas novas durante a correção: repete a busca para não acusar sobra que acabou de chegar. */
    private const MAX_PASSADAS = 3;
    private const ESPERA_MAXIMA_MIN = 60;
    private const LOCK = 'furk_reparo_bi';

    /** @param (Closure(): PDO)|null $conectarBi conexão da bi_insight (testes usam o banco de teste) */
    public function __construct(
        private readonly Env $env,
        private readonly PDO $pdo,
        private readonly ReparoBiRepository $repo,
        private readonly ?Closure $conectarBi = null,
        private readonly int $limiteAutomatico = self::LIMITE_AUTOMATICO,
    ) {
    }

    /** Pedido do usuário. Se já houver um ativo, devolve o existente. @return array<string, mixed> */
    public function solicitar(?int $usuarioId): array
    {
        $this->repo->ensureSchema();
        if ($this->repo->findActive() === null) {
            $this->repo->create('MANUAL', $this->ultimaConferencia()['id'], $usuarioId);
        }

        return $this->repo->latest() ?? [];
    }

    /** Um ciclo do worker. @return array<string, mixed> */
    public function runCycle(): array
    {
        $this->repo->ensureSchema();
        if (!$this->travar()) {
            return ['message' => 'Já existe uma correção da bi_insight em execução.'];
        }
        try {
            $pedido = $this->repo->findActive() ?? $this->criarAutomatico();
            if ($pedido === null) {
                return ['message' => 'Nada a corrigir.'];
            }
            $id = (int) $pedido['id'];
            $motivo = $this->bloqueio();
            if ($motivo !== null) {
                $this->repo->update($id, ['estado' => 'QUEUED', 'progresso' => mb_substr("Aguardando: {$motivo}.", 0, 255)]);

                return ['id' => $id, 'aguardando' => $motivo];
            }
            // Com a trava na mão, um RUNNING só pode ser de um worker que caiu: conta a tentativa e refaz (idempotente).
            $tentativas = (int) $pedido['tentativas'] + 1;
            if ($tentativas > self::MAX_TENTATIVAS) {
                $this->repo->finish($id, 'ERROR', ['erro' => 'A correção foi interrompida ' . self::MAX_TENTATIVAS . ' vezes antes de terminar.']);

                return ['id' => $id, 'estado' => 'ERROR'];
            }
            $this->repo->update($id, ['estado' => 'RUNNING', 'tentativas' => $tentativas, 'erro' => null]);
            try {
                return ['id' => $id] + $this->corrigir($id, (string) $pedido['origem']);
            } catch (Throwable $erro) {
                if (BiInsightCorretorPontual::emUso($erro)) {
                    return ['id' => $id] + $this->aguardarTabela($id);
                }
                // A mensagem original vai só para o log do worker: pode citar host ou SQL.
                $this->repo->finish($id, 'ERROR', ['erro' => 'Falha ao acessar ou gravar a bi_insight.']);
                throw $erro;
            }
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $this->nomeTrava()]);
        }
    }

    /** @return array<string, mixed> */
    private function corrigir(int $id, string $origem): array
    {
        $bi = $this->conectarBi !== null ? ($this->conectarBi)() : MySqlConnection::createForeign($this->env);
        $buscador = new BiInsightDivergenceFinder($this->pdo, $bi);

        $this->repo->update($id, ['progresso' => 'Localizando as diferenças']);
        [$encontradas, $porTabela] = $this->localizar($buscador);
        $this->repo->update($id, ['encontradas' => $encontradas]);
        if ($encontradas > $this->limiteAutomatico && $origem === 'AUTO') {
            $this->repo->finish($id, 'CONFIRMAR', ['restantes' => $encontradas, 'progresso' => 'Aguardando confirmação']);

            return ['estado' => 'CONFIRMAR', 'encontradas' => $encontradas];
        }

        $restantes = $encontradas;
        for ($passada = 1; $restantes > 0 && $passada <= self::MAX_PASSADAS; $passada++) {
            $this->repo->update($id, ['progresso' => 'Corrigindo a bi_insight']);
            if (!$this->gravar($bi, $porTabela, $restantes)) {
                return $this->aguardarTabela($id);
            }
            $this->repo->update($id, ['progresso' => 'Conferindo o resultado']);
            [$restantes, $porTabela] = $this->localizar($buscador);
        }
        $this->repo->finish($id, 'COMPLETED', ['restantes' => $restantes, 'progresso' => 'Concluída', 'conferencia_id' => $this->ultimaConferencia()['id']]);

        return ['estado' => 'COMPLETED', 'encontradas' => $encontradas, 'restantes' => $restantes];
    }

    /**
     * @param array<string, array<string, mixed>> $porTabela resultado de localizar()
     * @return bool false = a bi_insight estava em uso e sobrou linha sem gravar
     */
    private function gravar(PDO $bi, array $porTabela, int $linhas): bool
    {
        $completo = true;
        if ($linhas > $this->limiteAutomatico) {
            $sincronizador = new BiInsightSyncService($this->env, $this->pdo, $bi);
            foreach ($porTabela as $tabela => $r) {
                if ($r['bilhetes'] !== []) {
                    $sincronizador->syncKeys($tabela, $r['bilhetes']);
                }
            }

            return true;
        }
        $corretor = new BiInsightCorretorPontual($bi);
        foreach ($porTabela as $r) {
            $completo = $corretor->corrigir($r['coluna'], $r['correcoes']) && $completo;
        }

        return $completo;
    }

    /** Devolve o pedido à fila (sem contar como queda) ou desiste depois de ESPERA_MAXIMA_MIN. @return array<string, mixed> */
    private function aguardarTabela(int $id): array
    {
        if ($this->repo->idadeMinutos($id) >= self::ESPERA_MAXIMA_MIN) {
            $this->repo->finish($id, 'ERROR', ['erro' => 'A bi_insight ficou em uso por outro processo por mais de ' . self::ESPERA_MAXIMA_MIN . ' minutos.']);

            return ['estado' => 'ERROR'];
        }
        $motivo = 'a bi_insight está em uso por outro processo';
        $this->repo->update($id, ['estado' => 'QUEUED', 'tentativas' => 0, 'progresso' => "Aguardando: {$motivo}. Nova tentativa em um minuto."]);

        return ['aguardando' => $motivo];
    }

    /** @return array{0: int, 1: array<string, array<string, mixed>>} total de linhas e o resultado do buscador por tabela */
    private function localizar(BiInsightDivergenceFinder $buscador): array
    {
        $total = 0;
        $porTabela = [];
        foreach (BiInsightDivergenceFinder::tabelas() as $tabela) {
            $r = $buscador->divergentes($tabela);
            $total += $r['linhas'];
            $porTabela[$tabela] = $r;
        }

        return [$total, $porTabela];
    }

    /** @return array<string, mixed>|null */
    private function criarAutomatico(): ?array
    {
        $conferencia = $this->ultimaConferencia();
        if ($conferencia['divergentes'] === 0) {
            return null;
        }
        $ultimo = $this->repo->latest();
        if ($ultimo !== null && ((string) $ultimo['estado'] === 'CONFIRMAR' || (int) $ultimo['conferencia_id'] >= $conferencia['id'])) {
            return null;
        }
        $this->repo->create('AUTO', $conferencia['id']);

        return $this->repo->latest();
    }

    /** @return array{id: int, divergentes: int} */
    private function ultimaConferencia(): array
    {
        $historico = new RotinaExecucaoRepository($this->pdo);
        $ultima = $historico->tableExists() ? $historico->latest() : null;

        return ['id' => (int) ($ultima['id'] ?? 0), 'divergentes' => self::contarDivergentes($ultima['checkbase'] ?? null)];
    }

    /** @param array<string, mixed>|null $checkbase */
    public static function contarDivergentes(?array $checkbase): int
    {
        return (int) array_sum(array_map(static fn (array $c): int => (int) ($c['divergentes'] ?? 0), $checkbase['bi']['colunas'] ?? []));
    }

    private function bloqueio(): ?string
    {
        $guard = new ImportGuard($this->env);
        if ($guard->recursivaAtiva()) {
            return 'a Sincronização Recursiva está ligada';
        }
        $outras = $guard->outrasEmAndamento();

        return $outras !== [] ? implode(', ', $outras) . ' em andamento' : null;
    }

    private function travar(): bool
    {
        $consulta = $this->pdo->prepare('SELECT GET_LOCK(:n, 0)');
        $consulta->execute(['n' => $this->nomeTrava()]);

        return (int) $consulta->fetchColumn() === 1;
    }

    private function nomeTrava(): string
    {
        return ($this->env->optional('LOCK_PREFIX') ?? '') . self::LOCK;
    }
}
