<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use PDO;

/**
 * Histórico das execuções das rotinas agendadas e do CheckBase de cada uma (tabela furk_rotina_execucao).
 * O app só LÊ; quem grava é o script rotina_diaria.php (linha de comando, Agendador de Tarefas).
 */
final class RotinaExecucaoRepository
{
    public const TIPO_COMPLETA = 'completa';
    public const TIPO_BI = 'bi';
    private const RETENCAO_DIAS = 60;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tableExists(): bool
    {
        return $this->pdo->query("SHOW TABLES LIKE 'furk_rotina_execucao'")->fetchColumn() !== false;
    }

    public function ensureTable(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS furk_rotina_execucao (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            tipo VARCHAR(10) NOT NULL,
            iniciado_em DATETIME NOT NULL,
            finalizado_em DATETIME NOT NULL,
            status VARCHAR(10) NOT NULL,
            erros INT UNSIGNED NOT NULL DEFAULT 0,
            segundos INT UNSIGNED NOT NULL DEFAULT 0,
            resumo TEXT NULL,
            checkbase MEDIUMTEXT NULL,
            PRIMARY KEY (id),
            KEY idx_rotina_execucao_tipo (tipo, finalizado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /**
     * @param array<string, mixed>      $resumo
     * @param array<string, mixed>|null $checkbase
     */
    public function record(string $tipo, string $iniciadoEm, int $erros, int $segundos, array $resumo, ?array $checkbase): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO furk_rotina_execucao (tipo, iniciado_em, finalizado_em, status, erros, segundos, resumo, checkbase)
            VALUES (:tipo, :ini, NOW(), :status, :erros, :seg, :resumo, :cb)');
        $stmt->execute([
            'tipo' => $tipo, 'ini' => $iniciadoEm, 'status' => $erros > 0 ? 'ERRO' : 'OK', 'erros' => $erros, 'seg' => $segundos,
            'resumo' => json_encode($resumo, JSON_UNESCAPED_UNICODE),
            'cb' => $checkbase === null ? null : json_encode($checkbase, JSON_UNESCAPED_UNICODE),
        ]);
        $this->pdo->exec('DELETE FROM furk_rotina_execucao WHERE finalizado_em < DATE_SUB(NOW(), INTERVAL ' . self::RETENCAO_DIAS . ' DAY)');
    }

    /** Última execução (do tipo informado, ou de qualquer tipo), com a idade em minutos segundo o relógio do banco. */
    public function latest(?string $tipo = null): ?array
    {
        $sql = 'SELECT id, tipo, iniciado_em, finalizado_em, status, erros, segundos, resumo, checkbase,
                       TIMESTAMPDIFF(MINUTE, finalizado_em, NOW()) AS idade_min
                FROM furk_rotina_execucao' . ($tipo === null ? '' : ' WHERE tipo = :tipo') . ' ORDER BY id DESC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($tipo === null ? [] : ['tipo' => $tipo]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['resumo'] = is_string($row['resumo'] ?? null) ? json_decode($row['resumo'], true) : null;
        $row['checkbase'] = is_string($row['checkbase'] ?? null) ? json_decode($row['checkbase'], true) : null;
        $row['idade_min'] = (int) $row['idade_min'];

        return $row;
    }

    /** Data (AAAA-MM-DD) do início da última execução SEM erro do tipo, ou null se nunca houve. */
    public function lastOkDate(string $tipo): ?string
    {
        $stmt = $this->pdo->prepare("SELECT DATE(iniciado_em) FROM furk_rotina_execucao WHERE tipo = :tipo AND status = 'OK' ORDER BY id DESC LIMIT 1");
        $stmt->execute(['tipo' => $tipo]);
        $v = $stmt->fetchColumn();

        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Durações (segundos) das últimas execuções do tipo, da mais recente para a mais antiga.
     *
     * @return list<int>
     */
    public function recentSeconds(string $tipo, int $limit = 14): array
    {
        $limit = max(1, min(60, $limit));
        $stmt = $this->pdo->prepare("SELECT segundos FROM furk_rotina_execucao WHERE tipo = :tipo AND status = 'OK' ORDER BY id DESC LIMIT $limit");
        $stmt->execute(['tipo' => $tipo]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * A duração está crescendo? Compara a mais recente com a mediana das anteriores (precisa de 5+) e com um teto absoluto.
     * Devolve a mensagem de alerta ou null.
     *
     * @param list<int> $duracoes da mais recente para a mais antiga
     */
    public static function alertaDuracao(array $duracoes, int $tetoSegundos = 1800): ?string
    {
        if ($duracoes === []) {
            return null;
        }
        $ultima = $duracoes[0];
        $minutos = (int) round($ultima / 60);
        if ($ultima > $tetoSegundos) {
            return "A rotina diária levou $minutos min na última execução (acima do limite de " . intdiv($tetoSegundos, 60) . " min): investigar o desempenho da base.";
        }
        $anteriores = array_slice($duracoes, 1);
        if (count($anteriores) >= 5) {
            sort($anteriores);
            $mediana = $anteriores[intdiv(count($anteriores), 2)];
            if ($mediana > 0 && $ultima > 2 * $mediana) {
                return "A rotina diária levou $minutos min na última execução, mais que o dobro do habitual (" . (int) round($mediana / 60) . ' min).';
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function history(int $limit = 24): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->pdo->query("SELECT tipo, iniciado_em, finalizado_em, status, erros, segundos,
                TIMESTAMPDIFF(MINUTE, finalizado_em, NOW()) AS idade_min
            FROM furk_rotina_execucao ORDER BY id DESC LIMIT $limit")->fetchAll();

        return array_values($rows);
    }
}
