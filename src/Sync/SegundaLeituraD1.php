<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use Closure;
use FurkiCycle\BiInsight\BiInsightSyncService;
use FurkiCycle\Config\Env;
use FurkiCycle\Http\ConflictException;
use PDO;

/**
 * Segunda leitura do DIA ANTERIOR, à tarde, uma vez por dia (22/12/2026).
 *
 * A Furk não tem horário fixo para fechar o D-1 e recomendou (resposta de 22/12/2026) uma leitura à tarde pela data
 * de EMISSÃO do dia anterior, em vendas e status dinâmico. A rotina das 03:00 lê o D-1 cedo demais: o que a Furk
 * publica depois só entrava na madrugada seguinte.
 *
 * A partir de HORA (relógio do banco, Brasília) e até HORA_FIM, relê ontem (sales + dynamicstatus, modo emissão) com
 * IncrementalUpdateService::runDay, que grava, é idempotente e atualiza a bi_insight dos bilhetes tocados.
 * Espera as outras cargas e usa as mesmas travas da Atualização por alterações (leitura manual + furk_incremental),
 * então nunca roda junto da rotina diária, da Recursiva ou de uma leitura pela tela.
 *
 * O dia só é marcado (furk_agendador_sinal, nome SINAL) quando a leitura termina sem erro. Com erro, registra a
 * tentativa (SINAL_TENTATIVA) e tenta de novo depois de INTERVALO_MIN minutos, até HORA_FIM; o que faltar a rotina
 * da madrugada seguinte cobre. Não grava número de bilhete nem dado pessoal em log.
 */
final class SegundaLeituraD1
{
    public const HORA = 13;
    public const HORA_FIM = 21;
    public const INTERVALO_MIN = 30;
    public const TABELAS = ['sales', 'dynamicstatus'];
    public const SINAL = 'segunda_leitura_d1';
    public const SINAL_TENTATIVA = 'segunda_leitura_d1_tentativa';
    private const LOCK = 'furk_segunda_leitura_d1';
    private const DELAY_MS = 300;

    /** @param (Closure(array<string, mixed>, string, int, int, string): array<string, mixed>)|null $fetcher leitor alternativo (testes, sem API) */
    public function __construct(
        private readonly Env $env,
        private readonly PDO $pdo,
        private readonly ReparoBiRepository $repo,
        private readonly ?Closure $fetcher = null,
        private readonly ?BiInsightSyncService $biInsight = null,
        private readonly ?ImportGuard $guard = null,
        private readonly int $hora = self::HORA,
        private readonly int $horaFim = self::HORA_FIM,
    ) {
    }

    /** Um ciclo do agendador. @return array<string, mixed> */
    public function runCycle(): array
    {
        $this->repo->ensureSchema();
        if (!$this->devida()) {
            return ['message' => 'Segunda leitura do dia anterior: fora do horário, já feita hoje ou aguardando nova tentativa.'];
        }
        $motivo = $this->bloqueio();
        if ($motivo !== null) {
            return ['aguardando' => $motivo];
        }
        if (!$this->travar(self::LOCK)) {
            return ['message' => 'Segunda leitura do dia anterior já em execução.'];
        }
        $guard = $this->guard ?? new ImportGuard($this->env);
        $incremental = false;
        try {
            if (!$this->devida()) {
                return ['message' => 'Segunda leitura do dia anterior: já feita hoje.'];
            }
            try {
                $guard->beginManualLoad();
            } catch (ConflictException) {
                return ['aguardando' => 'outra leitura em andamento'];
            }
            $incremental = $this->travar('furk_incremental');
            if (!$incremental) {
                return ['aguardando' => 'rotina diária ou incremental em andamento'];
            }

            $ontem = (string) $this->pdo->query('SELECT DATE_SUB(CURDATE(), INTERVAL 1 DAY)')->fetchColumn();
            $servico = new IncrementalUpdateService($this->env, $this->pdo, $this->biInsight, $this->fetcher);
            $resumo = [];
            $erros = 0;
            try {
                foreach ($servico->runDay($ontem, self::TABELAS, true, $this->fetcher !== null ? 0 : self::DELAY_MS, null, IncrementalUpdateService::MODE_ISSUE_DATE) as $tabela => $r) {
                    $erros += (int) $r['errors'];
                    $resumo[$tabela] = ['api' => (int) $r['api'], 'novos' => (int) $r['inserted'], 'atualizados' => (int) $r['updated'],
                        'iguais' => (int) $r['unchanged'], 'bi_linhas' => (int) ($r['bi_updated_rows'] ?? 0), 'erros' => (int) $r['errors']];
                }
            } catch (\Throwable $e) {
                $this->repo->sinalizar(self::SINAL_TENTATIVA);
                throw $e;   // o agendador registra a falha no log; nova tentativa depois do intervalo
            }

            if ($erros > 0) {
                $this->repo->sinalizar(self::SINAL_TENTATIVA);

                return ['dia' => $ontem, 'erros' => $erros, 'resumo' => $resumo, 'nova_tentativa_em_min' => self::INTERVALO_MIN];
            }
            $this->repo->sinalizar(self::SINAL);

            return ['dia' => $ontem, 'erros' => 0, 'resumo' => $resumo];
        } finally {
            if ($incremental) {
                $this->destravar('furk_incremental');
            }
            $guard->releaseManualLock();
            $this->destravar(self::LOCK);
        }
    }

    /** Dentro da janela, ainda não feita hoje e sem tentativa com erro nos últimos INTERVALO_MIN minutos (relógio do banco). */
    private function devida(): bool
    {
        $agora = $this->pdo->query('SELECT HOUR(NOW()) AS h, CURDATE() AS d, NOW() AS n')->fetch(PDO::FETCH_ASSOC);
        if ((int) $agora['h'] < $this->hora || (int) $agora['h'] >= $this->horaFim) {
            return false;
        }
        $feita = $this->repo->sinal(self::SINAL);
        if ($feita !== null && substr($feita['visto_em'], 0, 10) >= (string) $agora['d']) {
            return false;
        }
        $tentativa = $this->repo->sinal(self::SINAL_TENTATIVA);

        return $tentativa === null || strtotime((string) $tentativa['visto_em']) <= strtotime((string) $agora['n']) - self::INTERVALO_MIN * 60;
    }

    private function bloqueio(): ?string
    {
        $guard = $this->guard ?? new ImportGuard($this->env);
        if ($guard->recursivaAtiva()) {
            return 'a Sincronização Recursiva está ligada';
        }
        $outras = $guard->outrasEmAndamento();

        return $outras !== [] ? implode(', ', $outras) . ' em andamento' : null;
    }

    private function travar(string $nome): bool
    {
        $consulta = $this->pdo->prepare('SELECT GET_LOCK(:n, 0)');
        $consulta->execute(['n' => $this->prefixo() . $nome]);

        return (int) $consulta->fetchColumn() === 1;
    }

    private function destravar(string $nome): void
    {
        $this->pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $this->prefixo() . $nome]);
    }

    private function prefixo(): string
    {
        return (string) ($this->env->optional('LOCK_PREFIX') ?? '');
    }
}
