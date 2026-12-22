<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use Closure;
use FurkiCycle\BiInsight\BiInsightDivergenceFinder;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use PDO;

/**
 * Conferência COMPLETA da bi_insight, uma vez por dia (18/12/2026).
 *
 * A correção automática (ReparoBiService) já corrige divergências de QUALQUER data, mas só é disparada quando a
 * conferência do CheckBase acusa diferença, e ela só olha os últimos 90 dias. Uma divergência antiga sozinha
 * (ex.: a gravação na bi_insight falhou para um bilhete de março alterado pela Furk) nunca disparava a correção.
 *
 * Esta conferência compara a bi_insight inteira com as tabelas locais (somente SELECTs, sem a API da Furk) a partir
 * de HORA (relógio do banco, Brasília), uma vez por dia. Se houver diferença, cria um pedido AUTO na mesma fila da
 * correção automática, que grava linha a linha, respeita o limite que pede confirmação e espera o ERP.
 *
 * Não grava na bi_insight, não segura as travas das cargas e não cria pedido com outro já na fila ou aguardando
 * confirmação. O dia fica marcado em furk_agendador_sinal (nome SINAL) só depois de conferir de fato.
 */
final class ConferenciaBiCompleta
{
    /** Hora (relógio do banco) a partir da qual a conferência do dia pode rodar: depois da rotina das 03:00. */
    public const HORA = 5;
    public const SINAL = 'conferencia_bi_completa';
    private const LOCK = 'furk_conferencia_bi';

    /** @param (Closure(): PDO)|null $conectarBi conexão da bi_insight (testes usam o banco de teste) */
    public function __construct(
        private readonly Env $env,
        private readonly PDO $pdo,
        private readonly ReparoBiRepository $repo,
        private readonly ?Closure $conectarBi = null,
        private readonly int $hora = self::HORA,
    ) {
    }

    /** Um ciclo do agendador. @return array<string, mixed> */
    public function runCycle(): array
    {
        $this->repo->ensureSchema();
        if (!$this->devida()) {
            return ['message' => 'Conferência completa: fora do horário ou já feita hoje.'];
        }
        if (!$this->travar()) {
            return ['message' => 'Conferência completa já em execução.'];
        }
        try {
            if (!$this->devida()) {
                return ['message' => 'Conferência completa: já feita hoje.'];
            }
            if ($this->repo->findActive() !== null) {
                return ['aguardando' => 'há uma correção da bi_insight na fila'];
            }
            $motivo = $this->bloqueio();
            if ($motivo !== null) {
                return ['aguardando' => $motivo];
            }
            $ultimo = $this->repo->latest();
            if ($ultimo !== null && (string) $ultimo['estado'] === 'CONFIRMAR') {
                // Volume anormal já espera uma pessoa na tela Saúde da base: não empilha outro pedido.
                $this->repo->sinalizar(self::SINAL);

                return ['message' => 'Conferência completa: há uma correção aguardando confirmação.'];
            }

            $bi = $this->conectarBi !== null ? ($this->conectarBi)() : MySqlConnection::createForeign($this->env);
            $buscador = new BiInsightDivergenceFinder($this->pdo, $bi);
            $encontradas = 0;
            foreach (BiInsightDivergenceFinder::tabelas() as $tabela) {
                $encontradas += $buscador->divergentes($tabela)['linhas'];
            }
            $pedido = null;
            if ($encontradas > 0) {
                $pedido = $this->repo->create('AUTO', $this->ultimaConferenciaId());
            }
            $this->repo->sinalizar(self::SINAL);

            return ['encontradas' => $encontradas, 'pedido' => $pedido];
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $this->nomeTrava()]);
        }
    }

    /** Já passou da HORA de hoje e a conferência de hoje ainda não foi feita (relógio do banco). */
    private function devida(): bool
    {
        $agora = $this->pdo->query('SELECT HOUR(NOW()) AS h, CURDATE() AS d')->fetch(PDO::FETCH_ASSOC);
        if ((int) $agora['h'] < $this->hora) {
            return false;
        }
        $sinal = $this->repo->sinal(self::SINAL);

        return $sinal === null || substr($sinal['visto_em'], 0, 10) < (string) $agora['d'];
    }

    private function ultimaConferenciaId(): int
    {
        $historico = new RotinaExecucaoRepository($this->pdo);

        return (int) (($historico->tableExists() ? $historico->latest() : null)['id'] ?? 0);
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
