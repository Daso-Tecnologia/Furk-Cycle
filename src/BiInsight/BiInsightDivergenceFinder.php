<?php

declare(strict_types=1);

namespace FurkiCycle\BiInsight;

use PDO;
use RuntimeException;

/**
 * Localiza os bilhetes em que a bi_insight difere das tabelas locais da Furk, em QUALQUER data (a conferência do
 * CheckBase só conta, e só nos últimos 90 dias). Somente SELECTs.
 *
 * A regra de comparação é a mesma de CheckBaseService::conferirBi(); o valor esperado é o da linha VIGENTE
 * (`updated_at` mais recente; empate => maior `issue_date`), como em BiInsightSyncService.
 */
final class BiInsightDivergenceFinder
{
    /** @var array<string, array{coluna: string, fonte: string, br: bool, iata: bool, nulo: bool, decimal: bool}> tabela de origem => regra */
    private const MAPA = [
        'furkapi_bilhetes_aereos' => ['coluna' => 'Status_Furkcycle', 'fonte' => 'ticket_status', 'br' => false, 'iata' => false, 'nulo' => false, 'decimal' => false],
        'furkapi_refunds_elegiveis' => ['coluna' => 'Valor_estimado_reembolso', 'fonte' => 'estimated_refund_value', 'br' => true, 'iata' => false, 'nulo' => false, 'decimal' => true],
        'furkapi_creditos_elegiveis' => ['coluna' => 'Valor_estimado_credito', 'fonte' => 'estimated_credit', 'br' => false, 'iata' => false, 'nulo' => false, 'decimal' => true],
        'furkapi_sales' => ['coluna' => 'originalTicketNumber', 'fonte' => 'original_ticket_number', 'br' => false, 'iata' => true, 'nulo' => true, 'decimal' => false],
    ];

    public function __construct(private readonly PDO $origem, private readonly PDO $bi)
    {
    }

    /** @return list<string> */
    public static function tabelas(): array
    {
        return array_keys(self::MAPA);
    }

    /**
     * @return array{linhas: int, bilhetes: list<string>, coluna: string, correcoes: list<array{tkt_num: string, valor: ?string}>}
     *         linhas divergentes; os `ticket_number` COMO GRAVADOS na origem (BiInsightSyncService::syncKeys() remove o
     *         prefixo IATA por conta própria); e, para o BiInsightCorretorPontual, o valor esperado por `tkt_num`
     */
    public function divergentes(string $tabela): array
    {
        $regra = self::MAPA[$tabela] ?? throw new RuntimeException("Tabela-fonte não mapeada para bi_insight: {$tabela}.");
        $esperado = $this->esperados($tabela, $regra);
        if ($esperado === []) {
            return ['linhas' => 0, 'bilhetes' => [], 'coluna' => $regra['coluna'], 'correcoes' => []];
        }

        $linhas = 0;
        $bilhetes = [];
        $correcoes = [];
        $this->bi->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $consulta = $this->bi->query("SELECT tkt_num, `{$regra['coluna']}` AS v FROM bi_insight WHERE tkt_num IS NOT NULL AND tkt_num <> ''");
            while ($linha = $consulta->fetch(PDO::FETCH_ASSOC)) {
                $chave = trim((string) $linha['tkt_num']);
                if (!isset($esperado[$chave])) {
                    continue;
                }
                [$valor, $bilhete] = $esperado[$chave];
                if (!self::iguais($linha['v'] === null ? null : (string) $linha['v'], $valor, $regra['decimal'])) {
                    $linhas++;
                    $bilhetes[$chave] = $bilhete;
                    $correcoes[$chave] = ['tkt_num' => (string) $linha['tkt_num'], 'valor' => $valor];
                }
            }
            $consulta->closeCursor();
        } finally {
            $this->bi->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }

        return ['linhas' => $linhas, 'bilhetes' => array_values($bilhetes), 'coluna' => $regra['coluna'], 'correcoes' => array_values($correcoes)];
    }

    /**
     * @param array{coluna: string, fonte: string, br: bool, iata: bool, nulo: bool, decimal: bool} $regra
     * @return array<string, array{0: ?string, 1: string}> chave sem prefixo => [valor esperado, ticket_number da origem]
     */
    private function esperados(string $tabela, array $regra): array
    {
        $sql = "SELECT ticket_number, `{$regra['fonte']}` AS v FROM `{$tabela}` WHERE ticket_number IS NOT NULL AND ticket_number <> ''"
            . ($regra['nulo'] ? '' : " AND `{$regra['fonte']}` IS NOT NULL") . ' ORDER BY updated_at ASC, issue_date ASC';
        $mapa = [];
        $consulta = $this->origem->query($sql);
        while ($linha = $consulta->fetch(PDO::FETCH_ASSOC)) {
            $bilhete = trim((string) $linha['ticket_number']);
            $chave = self::semIata($bilhete);
            if ($chave === '') {
                continue;
            }
            $valor = $linha['v'] === null || $linha['v'] === '' ? null : (string) $linha['v'];
            if ($valor !== null && $regra['iata']) {
                $valor = self::semIata($valor);
            }
            if ($valor !== null && $regra['br']) {
                $valor = self::decimalIso($valor);
            }
            if ($valor === null && !$regra['nulo']) {
                continue;
            }
            $mapa[$chave] = [$valor, $bilhete];
        }

        return $mapa;
    }

    private static function semIata(string $valor): string
    {
        return strlen($valor) > 6 ? substr($valor, 3) : $valor;
    }

    private static function decimalIso(string $valor): string
    {
        $valor = trim($valor);

        return str_contains($valor, ',') ? str_replace(['.', ','], ['', '.'], $valor) : $valor;
    }

    private static function iguais(?string $atual, ?string $esperado, bool $decimal): bool
    {
        $atual = $atual === '' ? null : $atual;
        if ($atual === null || $esperado === null) {
            return $atual === $esperado;
        }

        return $decimal ? abs((float) $atual - (float) $esperado) < 0.005 : $atual === $esperado;
    }
}
