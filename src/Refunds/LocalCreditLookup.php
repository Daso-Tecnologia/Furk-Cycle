<?php

declare(strict_types=1);

namespace FurkiCycle\Refunds;

use PDO;

/**
 * Crédito estimado de um bilhete lido da tabela LOCAL de créditos, só quando a linha foi gravada há pouco (janela em horas).
 *
 * Por que: a importação de reembolsos fazia 1 chamada à Furk POR reembolso para buscar o crédito estimado (30 s por dia de
 * leitura, 60% do tempo da Consolidada). Na mesma carga os créditos do período acabaram de ser lidos da própria Furk; usar essa
 * linha recente evita a chamada. Linha ausente ou antiga => o chamador consulta a Furk (mesmo comportamento de antes).
 */
final class LocalCreditLookup
{
    private ?\PDOStatement $statement = null;

    public function __construct(private readonly PDO $connection, private readonly int $freshHours)
    {
    }

    public function enabled(): bool
    {
        return $this->freshHours > 0;
    }

    /**
     * @return array{found: bool, value: ?string} found=false => consultar a Furk; found=true => usar value (pode ser null)
     */
    public function find(string $ticketNumber): array
    {
        if (!$this->enabled() || $ticketNumber === '') {
            return ['found' => false, 'value' => null];
        }

        $this->statement ??= $this->connection->prepare(
            'SELECT estimated_credit FROM furkapi_creditos_elegiveis
             WHERE ticket_number = :t AND last_import >= DATE_SUB(NOW(), INTERVAL ' . $this->freshHours . ' HOUR) LIMIT 1'
        );
        $this->statement->execute(['t' => $ticketNumber]);
        $row = $this->statement->fetch(PDO::FETCH_NUM);
        if ($row === false) {
            return ['found' => false, 'value' => null];
        }

        return ['found' => true, 'value' => $row[0] === null || $row[0] === '' ? null : (string) $row[0]];
    }
}
