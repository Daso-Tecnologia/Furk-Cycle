<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * CheckBase: verificação de SAÚDE da base da Furk. Somente SELECTs; devolve só contagens e datas
 * (nenhum número de bilhete, nome, valor ou segredo). Roda na linha de comando (rotina_diaria.php / checkbase.php);
 * o app apenas exibe o resultado gravado em furk_rotina_execucao.
 *
 * Verifica: jobs presos, cobertura diária por data de emissão, defasagem por tabela e bi_insight x Furk.
 */
final class CheckBaseService
{
    /** @var array<string, string> tabela => nome exibido */
    public const TABLES = [
        'furkapi_bilhetes_aereos' => 'bilhetes',
        'furkapi_sales' => 'sales',
        'furkapi_creditos_elegiveis' => 'creditos',
        'furkapi_refunds_elegiveis' => 'reembolsos',
    ];

    /** Feriados nacionais fixos (mês-dia) e móveis de 2026/2027: volume baixo nesses dias é normal. */
    private const FERIADOS_FIXOS = ['01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25'];
    private const FERIADOS_MOVEIS = ['2026-02-16', '2026-02-17', '2026-04-03', '2026-06-04', '2027-02-08', '2027-02-09', '2027-03-26', '2027-05-27'];

    private const BI_MAP = [
        'Status_Furkcycle' => ['furkapi_bilhetes_aereos', 'ticket_status', false, false, false],
        'Valor_estimado_reembolso' => ['furkapi_refunds_elegiveis', 'estimated_refund_value', true, false, false],
        'Valor_estimado_credito' => ['furkapi_creditos_elegiveis', 'estimated_credit', false, false, false],
        'originalTicketNumber' => ['furkapi_sales', 'original_ticket_number', false, true, true],
    ];

    public function __construct(private readonly PDO $db, private readonly ?PDO $bi = null)
    {
    }

    /** @return array<string, mixed> */
    public function run(int $dias = 45, int $diasBi = 90): array
    {
        $hoje = new DateTimeImmutable('today');
        $alertas = [];

        // 1. jobs
        $rot = (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_rotina WHERE estado <> 'IDLE'")->fetchColumn();
        $job = (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_continuo_job WHERE estado IN ('RUNNING','STOP_REQUESTED','QUEUED')")->fetchColumn();
        $presos = (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_rotina WHERE estado IN ('RUNNING','STOP_REQUESTED') AND heartbeat < DATE_SUB(NOW(), INTERVAL 30 MINUTE)")->fetchColumn()
            + (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_continuo_job WHERE estado IN ('RUNNING','STOP_REQUESTED') AND heartbeat < DATE_SUB(NOW(), INTERVAL 30 MINUTE)")->fetchColumn();
        $emErro = (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_rotina WHERE estado = 'ERROR'")->fetchColumn()
            + (int) $this->db->query("SELECT COUNT(*) FROM furk_sync_continuo_job WHERE estado = 'ERROR'")->fetchColumn();
        if ($presos > 0) {
            $alertas[] = "$presos job(s) sem sinal de vida há mais de 30 min (possível job preso).";
        }
        if ($emErro > 0) {
            $alertas[] = "$emErro job(s) em estado ERROR.";
        }

        // 2. cobertura diária
        $cobertura = [];
        $volume = [];
        $inicio = $hoje->modify('-' . ($dias + 56) . ' day')->format('Y-m-d');
        foreach (self::TABLES as $tabela => $nome) {
            $q = $this->db->prepare("SELECT issue_date d, COUNT(*) n FROM `$tabela` WHERE issue_date >= ? AND issue_date < ? GROUP BY issue_date");
            $q->execute([$inicio, $hoje->format('Y-m-d')]);   // hoje fica de fora (dia incompleto)
            $contagens = [];
            foreach ($q->fetchAll() as $r) {
                $contagens[(string) $r['d']] = (int) $r['n'];
            }
            // crédito/reembolso só aparecem depois de um evento posterior à emissão: os últimos 14 dias ainda não "amadureceram"
            $volume[$nome] = self::volume($contagens, $hoje, $dias);
            $anormais = self::diasAnormais($contagens, $hoje, $dias, in_array($nome, ['creditos', 'reembolsos'], true) ? 14 : 1);
            $cobertura[$nome] = $anormais;
            if ($anormais !== []) {
                $alertas[] = "$nome: " . count($anormais) . ' dia(s) com volume muito abaixo do normal.';
            }
        }

        // 3. defasagem
        $defasagem = [];
        foreach (self::TABLES as $tabela => $nome) {
            $mx = $this->db->query("SELECT MAX(updated_at) FROM `$tabela`")->fetchColumn();
            $dias_atras = ($mx === false || $mx === null) ? null : (int) $hoje->diff(new DateTimeImmutable(substr((string) $mx, 0, 10)))->days;
            $defasagem[$nome] = ['ultima' => $mx === false ? null : $mx, 'dias_atras' => $dias_atras];
            if ($dias_atras === null) {
                $alertas[] = "$nome: tabela sem registros.";
            } elseif ($nome !== 'reembolsos' && $dias_atras > 3) {
                $alertas[] = "$nome: nada atualizado há $dias_atras dias.";
            }
        }

        // 4. bi_insight
        $bi = $this->conferirBi($diasBi, $hoje, $alertas);

        return [
            'gerado_em' => date('Y-m-d H:i:s'),
            'dias' => $dias,
            'dias_bi' => $diasBi,
            'jobs' => ['recursiva_ativa' => $rot > 0, 'consolidada_ativa' => $job > 0, 'presos' => $presos, 'em_erro' => $emErro],
            'cobertura' => $cobertura,
            'volume' => $volume,
            'defasagem' => $defasagem,
            'bi' => $bi,
            'alertas' => $alertas,
            'status' => $alertas === [] ? 'OK' : 'ATENCAO',
        ];
    }

    /**
     * Quantidades por tabela (registros por data de emissão): ontem, média por dia nos últimos 7 dias e total no período.
     *
     * @param array<string, int> $contagens 'AAAA-MM-DD' => quantidade
     * @return array{ontem: int, media_7d: float, total: int}
     */
    public static function volume(array $contagens, DateTimeImmutable $hoje, int $dias): array
    {
        $ontem = $contagens[$hoje->modify('-1 day')->format('Y-m-d')] ?? 0;
        $ultimos7 = 0;
        for ($i = 1; $i <= 7; $i++) {
            $ultimos7 += $contagens[$hoje->modify("-$i day")->format('Y-m-d')] ?? 0;
        }
        $total = 0;
        for ($i = 1; $i <= $dias; $i++) {
            $total += $contagens[$hoje->modify("-$i day")->format('Y-m-d')] ?? 0;
        }

        return ['ontem' => $ontem, 'media_7d' => round($ultimos7 / 7, 1), 'total' => $total];
    }

    /**
     * Dias com volume < 25% da mediana dos 8 MESMOS dias da semana anteriores (sábado/domingo têm menos que dia útil).
     * Ignora feriados nacionais e medianas pequenas (< 8). $contagens: 'AAAA-MM-DD' => quantidade.
     *
     * @param array<string, int> $contagens
     * @return list<array{dia: string, n: int, mediana: int}>
     */
    public static function diasAnormais(array $contagens, DateTimeImmutable $hoje, int $dias, int $diasIgnorados = 1): array
    {
        $anormais = [];
        for ($i = $dias; $i >= $diasIgnorados; $i--) {
            $d = $hoje->modify("-$i day");
            if (in_array($d->format('m-d'), self::FERIADOS_FIXOS, true) || in_array($d->format('Y-m-d'), self::FERIADOS_MOVEIS, true)) {
                continue;
            }
            $anteriores = [];
            for ($j = 1; $j <= 8; $j++) {
                $anteriores[] = $contagens[$d->modify('-' . (7 * $j) . ' day')->format('Y-m-d')] ?? 0;
            }
            sort($anteriores);
            $mediana = ($anteriores[3] + $anteriores[4]) / 2;
            $n = $contagens[$d->format('Y-m-d')] ?? 0;
            if ($mediana >= 8 && $n < $mediana * 0.25) {
                $anormais[] = ['dia' => $d->format('Y-m-d'), 'n' => $n, 'mediana' => (int) $mediana];
            }
        }

        return $anormais;
    }

    /** @param list<string> $alertas @return array<string, mixed>|null */
    private function conferirBi(int $diasBi, DateTimeImmutable $hoje, array &$alertas): ?array
    {
        if ($this->bi === null) {
            return null;
        }
        try {
            $esperado = [];
            foreach (self::BI_MAP as $alvo => [$tab, $col, $br, $strip, $nullClears]) {
                $sql = "SELECT ticket_number, `$col` AS v FROM `$tab` WHERE ticket_number IS NOT NULL AND ticket_number <> ''"
                    . ($nullClears ? '' : " AND `$col` IS NOT NULL") . ' ORDER BY updated_at ASC, issue_date ASC';   // vigente: `updated_at` mais recente (Furk, 22/12/2026)
                $mapa = [];
                foreach ($this->db->query($sql) as $r) {
                    $k = self::stripIata(trim((string) $r['ticket_number']));
                    if ($k === '') {
                        continue;
                    }
                    $v = $r['v'] === null ? null : (string) $r['v'];
                    if ($v !== null && $v !== '' && $strip) {
                        $v = self::stripIata($v);
                    }
                    if ($v !== null && $v !== '' && $br) {
                        $v = self::brDec($v);
                    }
                    if ($v === '') {
                        $v = null;
                    }
                    if ($v === null && !$nullClears) {
                        continue;
                    }
                    $mapa[$k] = $v;
                }
                $esperado[$alvo] = $mapa;
            }

            $colunas = array_fill_keys(array_keys(self::BI_MAP), ['cobertas' => 0, 'divergentes' => 0]);
            $total = 0;
            $q = $this->bi->prepare('SELECT tkt_num, ' . implode(', ', array_map(static fn ($c) => "`$c`", array_keys(self::BI_MAP))) . ' FROM bi_insight WHERE data_tkt >= ?');
            $this->bi->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $q->execute([$hoje->modify("-$diasBi day")->format('Y-m-d')]);
            while ($r = $q->fetch()) {
                $total++;
                $k = trim((string) $r['tkt_num']);
                foreach (self::BI_MAP as $alvo => $_) {
                    if (!array_key_exists($k, $esperado[$alvo])) {
                        continue;
                    }
                    $colunas[$alvo]['cobertas']++;
                    if (!self::iguais($alvo, $r[$alvo] === null ? null : (string) $r[$alvo], $esperado[$alvo][$k])) {
                        $colunas[$alvo]['divergentes']++;
                    }
                }
            }
            $q->closeCursor();
            $this->bi->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            foreach ($colunas as $alvo => $c) {
                if ($c['divergentes'] > 0) {
                    $alertas[] = "bi_insight.$alvo: {$c['divergentes']} linha(s) diferem da Furk (a correção horária deve resolver na próxima hora).";
                }
            }

            return ['linhas' => $total, 'colunas' => $colunas];
        } catch (Throwable $e) {
            $alertas[] = 'não foi possível conferir a bi_insight: ' . mb_substr($e->getMessage(), 0, 100);

            return ['erro' => true];
        }
    }

    private static function stripIata(string $v): string
    {
        return strlen($v) > 6 ? substr($v, 3) : $v;
    }

    private static function brDec(string $v): string
    {
        $v = trim($v);

        return str_contains($v, ',') ? str_replace(['.', ','], ['', '.'], $v) : $v;
    }

    private static function iguais(string $alvo, ?string $atual, ?string $esperado): bool
    {
        if ($atual === '') {
            $atual = null;
        }
        if ($atual === null || $esperado === null) {
            return $atual === $esperado;
        }
        if (in_array($alvo, ['Valor_estimado_reembolso', 'Valor_estimado_credito'], true)) {
            return abs((float) $atual - (float) $esperado) < 0.005;
        }

        return $atual === $esperado;
    }
}
