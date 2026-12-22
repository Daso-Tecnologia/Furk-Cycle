<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use PDO;

/**
 * Persistência da "Atualização por alterações" (updatedAt da Furk): um JOB (período + modo) e uma FILA de linhas
 * (dia × tabela) com estado PENDENTE / OK / ERRO. A fila é a "tabela própria de itens a atualizar": o worker só
 * processa linhas PENDENTE, então a retomada após queda é natural e "reprocessar falhos" só devolve ERRO a PENDENTE.
 *
 * Só guarda contagens e datas (nenhum dado de passageiro nem número de bilhete). As tabelas são criadas na
 * primeira utilização (CREATE TABLE IF NOT EXISTS), sem migração manual.
 */
final class AtualizaAlteracoesRepository
{
    public const JOB = 'furk_atualiza_job';
    public const DIA = 'furk_atualiza_dia';
    public const ORDEM_TABELAS = ['sales', 'dynamicstatus', 'credit', 'refund'];

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::JOB . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            de DATE NOT NULL,
            ate DATE NOT NULL,
            modo ENUM('ENSAIO','GRAVAR') NOT NULL,
            tabelas VARCHAR(80) NOT NULL,
            delay_ms INT NOT NULL DEFAULT 300,
            estado ENUM('QUEUED','RUNNING','PAUSED','STOP_REQUESTED','COMPLETED','ERROR') NOT NULL DEFAULT 'QUEUED',
            origem_job_id BIGINT UNSIGNED NULL,
            retentar TINYINT(1) NOT NULL DEFAULT 0,
            heartbeat DATETIME NULL,
            instancia VARCHAR(80) NULL,
            progresso VARCHAR(255) NULL,
            erro TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::DIA . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_id BIGINT UNSIGNED NOT NULL,
            dia DATE NOT NULL,
            tabela VARCHAR(20) NOT NULL,
            status ENUM('PENDENTE','OK','ERRO') NOT NULL DEFAULT 'PENDENTE',
            api INT NOT NULL DEFAULT 0,
            novos INT NOT NULL DEFAULT 0,
            alterados INT NOT NULL DEFAULT 0,
            iguais INT NOT NULL DEFAULT 0,
            erros INT NOT NULL DEFAULT 0,
            erro VARCHAR(200) NULL,
            duracao_s FLOAT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_atualiza_dia (job_id, dia, tabela),
            KEY idx_atualiza_status (job_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /**
     * Cria o job com uma linha PENDENTE para cada dia x tabela do período.
     *
     * @param list<string> $tabelas
     */
    public function createJob(string $de, string $ate, string $modo, array $tabelas, int $delayMs, ?int $origemJobId = null): int
    {
        $this->pdo->beginTransaction();
        try {
            $this->insertJob($de, $ate, $modo, $tabelas, $delayMs, $origemJobId);
            $id = (int) $this->pdo->lastInsertId();
            $insert = $this->pdo->prepare('INSERT INTO ' . self::DIA . ' (job_id, dia, tabela) VALUES (:j, :d, :t)');
            for ($d = new \DateTimeImmutable($de); $d->format('Y-m-d') <= $ate; $d = $d->modify('+1 day')) {
                foreach (self::ORDEM_TABELAS as $t) {
                    if (in_array($t, $tabelas, true)) {
                        $insert->execute(['j' => $id, 'd' => $d->format('Y-m-d'), 't' => $t]);
                    }
                }
            }
            $this->pdo->commit();

            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Cria um job de GRAVAÇÃO só com os pares (dia, tabela) informados (o que o ensaio achou).
     *
     * @param list<array{dia: string, tabela: string}> $pares
     */
    public function createJobFromPairs(array $pares, int $delayMs, int $origemJobId): int
    {
        $dias = array_column($pares, 'dia');
        $tabelas = array_values(array_unique(array_column($pares, 'tabela')));
        $this->pdo->beginTransaction();
        try {
            $this->insertJob(min($dias), max($dias), 'GRAVAR', $tabelas, $delayMs, $origemJobId);
            $id = (int) $this->pdo->lastInsertId();
            $insert = $this->pdo->prepare('INSERT INTO ' . self::DIA . ' (job_id, dia, tabela) VALUES (:j, :d, :t)');
            foreach ($pares as $p) {
                $insert->execute(['j' => $id, 'd' => $p['dia'], 't' => $p['tabela']]);
            }
            $this->pdo->commit();

            return $id;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param list<string> $tabelas */
    private function insertJob(string $de, string $ate, string $modo, array $tabelas, int $delayMs, ?int $origemJobId): void
    {
        $this->pdo->prepare('INSERT INTO ' . self::JOB . ' (de, ate, modo, tabelas, delay_ms, origem_job_id) VALUES (:de, :ate, :m, :t, :d, :o)')
            ->execute(['de' => $de, 'ate' => $ate, 'm' => $modo, 't' => implode(',', $tabelas), 'd' => $delayMs, 'o' => $origemJobId]);
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . self::JOB . ' WHERE id = :id');
        $st->execute(['id' => $id]);
        $row = $st->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function latest(): ?array
    {
        $row = $this->pdo->query('SELECT * FROM ' . self::JOB . ' ORDER BY id DESC LIMIT 1')->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findActive(): ?array
    {
        $row = $this->pdo->query('SELECT * FROM ' . self::JOB . " WHERE estado IN ('QUEUED','RUNNING','STOP_REQUESTED') ORDER BY id ASC LIMIT 1")->fetch();

        return is_array($row) ? $row : null;
    }

    /** Job a processar pelo worker: ativo, ou com "reprocessar falhos" pedido. @return array<string, mixed>|null */
    public function findWorkable(): ?array
    {
        $row = $this->pdo->query('SELECT * FROM ' . self::JOB . " WHERE estado IN ('QUEUED','RUNNING','STOP_REQUESTED') OR retentar = 1 ORDER BY id DESC LIMIT 1")->fetch();

        return is_array($row) ? $row : null;
    }

    /** @param array<string, scalar|null> $fields (nomes fixos do código, nunca vindos do usuário) */
    public function update(int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $set = implode(', ', array_map(static fn (string $c): string => "`{$c}` = :{$c}", array_keys($fields)));
        $this->pdo->prepare('UPDATE ' . self::JOB . " SET {$set} WHERE id = :__id")->execute($fields + ['__id' => $id]);
    }

    /** Batimento com o relógio do banco (o alerta de queda compara com NOW() do mesmo banco). */
    public function touch(int $id, ?string $progresso = null): void
    {
        $this->pdo->prepare('UPDATE ' . self::JOB . ' SET heartbeat = NOW(), progresso = COALESCE(:p, progresso) WHERE id = :id')
            ->execute(['p' => $progresso, 'id' => $id]);
    }

    public function heartbeatAgeMinutes(int $id): ?int
    {
        $st = $this->pdo->prepare('SELECT TIMESTAMPDIFF(MINUTE, COALESCE(heartbeat, updated_at, created_at), NOW()) FROM ' . self::JOB . ' WHERE id = :id');
        $st->execute(['id' => $id]);
        $v = $st->fetchColumn();

        return $v === false || $v === null ? null : (int) $v;
    }

    /** Próxima linha PENDENTE (por dia, na ordem das tabelas). @return array<string, mixed>|null */
    public function nextPending(int $jobId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . self::DIA . " WHERE job_id = :j AND status = 'PENDENTE'
            ORDER BY dia ASC, FIELD(tabela, 'sales','dynamicstatus','credit','refund') ASC LIMIT 1");
        $st->execute(['j' => $jobId]);
        $row = $st->fetch();

        return is_array($row) ? $row : null;
    }

    /** @param array{api: int, novos: int, alterados: int, iguais: int, erros: int, erro: ?string, duracao_s: float} $r */
    public function finishRow(int $rowId, string $status, array $r): void
    {
        $this->pdo->prepare('UPDATE ' . self::DIA . ' SET status = :s, api = :api, novos = :n, alterados = :a, iguais = :i, erros = :e, erro = :er, duracao_s = :d WHERE id = :id')
            ->execute(['s' => $status, 'api' => $r['api'], 'n' => $r['novos'], 'a' => $r['alterados'], 'i' => $r['iguais'], 'e' => $r['erros'],
                'er' => $r['erro'] !== null ? mb_substr($r['erro'], 0, 200) : null, 'd' => $r['duracao_s'], 'id' => $rowId]);
    }

    /** @return array{PENDENTE: int, OK: int, ERRO: int} */
    public function counts(int $jobId): array
    {
        $out = ['PENDENTE' => 0, 'OK' => 0, 'ERRO' => 0];
        $st = $this->pdo->prepare('SELECT status, COUNT(*) n FROM ' . self::DIA . ' WHERE job_id = :j GROUP BY status');
        $st->execute(['j' => $jobId]);
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }

        return $out;
    }

    /** Linhas com ERRO → PENDENTE (devolve quantas). */
    public function resetFailed(int $jobId): int
    {
        $st = $this->pdo->prepare('UPDATE ' . self::DIA . " SET status = 'PENDENTE', erro = NULL WHERE job_id = :j AND status = 'ERRO'");
        $st->execute(['j' => $jobId]);

        return $st->rowCount();
    }

    /** @return list<array<string, mixed>> linhas com ERRO */
    public function failedRows(int $jobId): array
    {
        $st = $this->pdo->prepare('SELECT dia, tabela, erro FROM ' . self::DIA . " WHERE job_id = :j AND status = 'ERRO' ORDER BY dia, tabela");
        $st->execute(['j' => $jobId]);

        return $st->fetchAll();
    }

    /** Pares (dia, tabela) lidos com sucesso em que a Furk trouxe algo novo ou alterado. @return list<array{dia: string, tabela: string}> */
    public function pairsWithChanges(int $jobId): array
    {
        $st = $this->pdo->prepare('SELECT dia, tabela FROM ' . self::DIA . " WHERE job_id = :j AND status = 'OK' AND (novos + alterados) > 0 ORDER BY dia, FIELD(tabela, 'sales','dynamicstatus','credit','refund')");
        $st->execute(['j' => $jobId]);

        return $st->fetchAll();
    }

    /** @return list<array<string, mixed>> últimas linhas processadas */
    public function recentRows(int $jobId, int $limit = 40): array
    {
        $st = $this->pdo->prepare('SELECT dia, tabela, status, api, novos, alterados, iguais, erro, duracao_s FROM ' . self::DIA . ' WHERE job_id = :j AND status <> \'PENDENTE\' ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, $limit));
        $st->execute(['j' => $jobId]);

        return $st->fetchAll();
    }

    /** @return list<array<string, mixed>> totais por tabela */
    public function totalsByTable(int $jobId): array
    {
        $st = $this->pdo->prepare('SELECT tabela, SUM(status <> \'PENDENTE\') feitas, COUNT(*) total, SUM(api) api, SUM(novos) novos, SUM(alterados) alterados, SUM(iguais) iguais, SUM(erros) erros, SUM(duracao_s) seg
            FROM ' . self::DIA . ' WHERE job_id = :j GROUP BY tabela ORDER BY FIELD(tabela, \'sales\',\'dynamicstatus\',\'credit\',\'refund\')');
        $st->execute(['j' => $jobId]);

        return $st->fetchAll();
    }
}
