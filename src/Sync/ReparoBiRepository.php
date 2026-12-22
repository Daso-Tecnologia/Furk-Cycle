<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use PDO;
use PDOException;

/**
 * Pedidos de correção da bi_insight (furk_reparo_bi) e sinal de vida do agendador do projeto (furk_agendador_sinal).
 * Só contagens e datas: nenhum número de bilhete nem dado pessoal. As leituras toleram a tabela ainda não criada.
 */
final class ReparoBiRepository
{
    public const TABELA = 'furk_reparo_bi';
    public const SINAL = 'furk_agendador_sinal';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABELA . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            origem ENUM('AUTO','MANUAL') NOT NULL,
            usuario_id BIGINT UNSIGNED NULL,
            conferencia_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            estado ENUM('QUEUED','RUNNING','CONFIRMAR','COMPLETED','ERROR') NOT NULL DEFAULT 'QUEUED',
            tentativas INT UNSIGNED NOT NULL DEFAULT 0,
            encontradas INT UNSIGNED NULL,
            restantes INT UNSIGNED NULL,
            progresso VARCHAR(255) NULL,
            erro VARCHAR(300) NULL,
            heartbeat DATETIME NULL,
            criado_em DATETIME NOT NULL,
            finalizado_em DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_reparo_bi_estado (estado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::SINAL . ' (
            nome VARCHAR(40) NOT NULL,
            visto_em DATETIME NOT NULL,
            PRIMARY KEY (nome)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function create(string $origem, int $conferenciaId, ?int $usuarioId = null): int
    {
        $this->pdo->prepare('INSERT INTO ' . self::TABELA . ' (origem, conferencia_id, usuario_id, criado_em) VALUES (:o, :c, :u, NOW())')
            ->execute(['o' => $origem, 'c' => $conferenciaId, 'u' => $usuarioId]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function latest(): ?array
    {
        return $this->linha('SELECT * FROM ' . self::TABELA . ' ORDER BY id DESC LIMIT 1');
    }

    /** @return array<string, mixed>|null */
    public function findActive(): ?array
    {
        return $this->linha('SELECT * FROM ' . self::TABELA . " WHERE estado IN ('QUEUED','RUNNING') ORDER BY id ASC LIMIT 1");
    }

    /** @param array<string, scalar|null> $campos nomes fixos do código, nunca vindos do usuário */
    public function update(int $id, array $campos): void
    {
        $set = implode(', ', array_map(static fn (string $c): string => "`{$c}` = :{$c}", array_keys($campos)));
        $this->pdo->prepare('UPDATE ' . self::TABELA . " SET {$set}, heartbeat = NOW() WHERE id = :__id")->execute($campos + ['__id' => $id]);
    }

    /** Minutos desde a criação do pedido, pelo relógio do banco. */
    public function idadeMinutos(int $id): int
    {
        return (int) ($this->linha('SELECT TIMESTAMPDIFF(MINUTE, criado_em, NOW()) AS m FROM ' . self::TABELA . ' WHERE id = ?', [$id])['m'] ?? 0);
    }

    /** @param array<string, scalar|null> $campos */
    public function finish(int $id, string $estado, array $campos = []): void
    {
        $this->update($id, ['estado' => $estado] + $campos);
        $this->pdo->prepare('UPDATE ' . self::TABELA . ' SET finalizado_em = NOW() WHERE id = :id')->execute(['id' => $id]);
    }

    public function sinalizar(string $nome): void
    {
        $this->pdo->prepare('INSERT INTO ' . self::SINAL . ' (nome, visto_em) VALUES (:n, NOW()) ON DUPLICATE KEY UPDATE visto_em = NOW()')
            ->execute(['n' => $nome]);
    }

    /** @return array{visto_em: string, idade_min: int}|null null = nunca deu sinal */
    public function sinal(string $nome): ?array
    {
        $linha = $this->linha('SELECT visto_em, TIMESTAMPDIFF(MINUTE, visto_em, NOW()) AS idade_min FROM ' . self::SINAL . ' WHERE nome = ?', [$nome]);

        return $linha === null ? null : ['visto_em' => (string) $linha['visto_em'], 'idade_min' => (int) $linha['idade_min']];
    }

    /**
     * @param list<scalar> $parametros
     * @return array<string, mixed>|null
     */
    private function linha(string $sql, array $parametros = []): ?array
    {
        try {
            $consulta = $this->pdo->prepare($sql);
            $consulta->execute($parametros);
            $linha = $consulta->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $erro) {
            if ((string) $erro->getCode() === '42S02') {
                return null;
            }
            throw $erro;
        }

        return is_array($linha) ? $linha : null;
    }
}
