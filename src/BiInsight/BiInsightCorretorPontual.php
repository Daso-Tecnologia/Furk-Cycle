<?php

declare(strict_types=1);

namespace FurkiCycle\BiInsight;

use PDO;
use PDOException;
use Throwable;

/**
 * Corrige poucas linhas da bi_insight sem disputar a tabela com o ERP, que grava nela o tempo todo.
 *
 * BiInsightSyncService faz um UPDATE em massa que também casa por `localizador`, coluna sem índice: pode bloquear a
 * tabela inteira e cair em deadlock. Aqui cada bilhete é um UPDATE curto e independente, pelo índice de `tkt_num`.
 * O que estiver em uso fica para a próxima passada; o que já foi gravado permanece (repetir é inofensivo).
 */
final class BiInsightCorretorPontual
{
    private const ESPERA_BLOQUEIO_S = 5;
    private const TENTATIVAS_DEADLOCK = 3;
    /** Bloqueios seguidos que indicam a tabela toda ocupada: para em vez de esperar linha por linha. */
    private const BLOQUEIOS_SEGUIDOS = 3;

    public function __construct(private readonly PDO $bi)
    {
    }

    /**
     * @param list<array{tkt_num: string, valor: ?string}> $correcoes
     * @param string $coluna nome fixo do BiInsightDivergenceFinder, nunca vindo do usuário
     * @return bool false = parte das linhas estava em uso por outro processo
     */
    public function corrigir(string $coluna, array $correcoes): bool
    {
        if ($correcoes === []) {
            return true;
        }
        $this->bi->exec('SET SESSION innodb_lock_wait_timeout = ' . self::ESPERA_BLOQUEIO_S);
        $grava = $this->bi->prepare("UPDATE bi_insight SET `{$coluna}` = :valor WHERE tkt_num = :tkt");
        $completo = true;
        $seguidos = 0;
        foreach ($correcoes as $c) {
            if ($this->gravar($grava, $c)) {
                $seguidos = 0;
                continue;
            }
            $completo = false;
            if (++$seguidos >= self::BLOQUEIOS_SEGUIDOS) {
                break;
            }
        }

        return $completo;
    }

    /** Timeout de bloqueio (1205) ou deadlock (1213): outro processo está usando as linhas. */
    public static function emUso(Throwable $erro): bool
    {
        return $erro instanceof PDOException && in_array((int) ($erro->errorInfo[1] ?? 0), [1205, 1213], true);
    }

    /** @param array{tkt_num: string, valor: ?string} $correcao */
    private function gravar(\PDOStatement $grava, array $correcao): bool
    {
        for ($tentativa = 1; ; $tentativa++) {
            try {
                $grava->execute(['valor' => $correcao['valor'], 'tkt' => $correcao['tkt_num']]);

                return true;
            } catch (PDOException $erro) {
                if (!self::emUso($erro)) {
                    throw $erro;
                }
                // No 1205 já se esperou ESPERA_BLOQUEIO_S; o 1213 é imediato e costuma passar na repetição.
                if ((int) $erro->errorInfo[1] === 1205 || $tentativa >= self::TENTATIVAS_DEADLOCK) {
                    return false;
                }
                usleep(300_000 * $tentativa);
            }
        }
    }
}
