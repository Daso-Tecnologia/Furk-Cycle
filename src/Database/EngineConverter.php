<?php

declare(strict_types=1);

namespace FurkiCycle\Database;

use PDO;
use RuntimeException;

/**
 * Converte uma tabela MyISAM para InnoDB com salvaguardas (usado por tools/servidor/converter_innodb.php).
 *
 * Por que: MyISAM não tem transação, então uma leitura que falha no meio deixa a tabela pela metade e o ensaio
 * (rollback) não desfaz nada. Com InnoDB a troca de um período vira atômica.
 *
 * Salvaguardas, nesta ordem: (1) só mexe em tabela MyISAM; (2) cria uma cópia <tabela>_bkp_myisam_<sufixo> na mesma
 * base e confere a contagem; (3) ALTER TABLE ... ENGINE=InnoDB (se falhar, a tabela original continua intacta);
 * (4) confere engine, contagem, índices e CONTEÚDO (EXCEPT nos dois sentidos) contra a cópia.
 * Nunca imprime dado de linha: só nomes de tabela e contagens. Rollback: ver mensagem devolvida em 'rollback'.
 */
final class EngineConverter
{
    public function __construct(private readonly PDO $pdo, private readonly string $sufixoBackup)
    {
        if (!preg_match('/^[0-9]{8}$/', $sufixoBackup)) {
            throw new RuntimeException('Sufixo de backup inválido (use AAAAMMDD).');
        }
    }

    /** @return array{engine: string, linhas: int, mb: float}|null null se a tabela não existe */
    public function inspecionar(string $tabela): ?array
    {
        $this->validarNome($tabela);
        $q = $this->pdo->prepare('SELECT ENGINE, (DATA_LENGTH + INDEX_LENGTH) / 1048576 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $q->execute(['t' => $tabela]);
        $r = $q->fetch(PDO::FETCH_NUM);
        if ($r === false) {
            return null;
        }

        return ['engine' => (string) $r[0], 'linhas' => $this->contar($tabela), 'mb' => round((float) $r[1], 2)];
    }

    public function nomeBackup(string $tabela): string
    {
        $this->validarNome($tabela);

        return $tabela . '_bkp_myisam_' . $this->sufixoBackup;
    }

    /**
     * @return array{acao: string, linhas: int, backup: ?string, rollback: ?string}
     */
    public function converter(string $tabela): array
    {
        $info = $this->inspecionar($tabela);
        if ($info === null) {
            throw new RuntimeException("A tabela {$tabela} não existe.");
        }
        if (strcasecmp($info['engine'], 'InnoDB') === 0) {
            return ['acao' => 'ja_innodb', 'linhas' => $info['linhas'], 'backup' => null, 'rollback' => null];
        }
        if (strcasecmp($info['engine'], 'MyISAM') !== 0) {
            throw new RuntimeException("A tabela {$tabela} usa o engine {$info['engine']}: só converto MyISAM.");
        }

        $backup = $this->nomeBackup($tabela);
        if ($this->inspecionar($backup) !== null) {
            throw new RuntimeException("Já existe {$backup}: remova ou renomeie antes de repetir (não sobrescrevo backup).");
        }
        $indicesAntes = $this->indices($tabela);

        $this->pdo->exec("CREATE TABLE `{$backup}` LIKE `{$tabela}`");
        $this->pdo->exec("INSERT INTO `{$backup}` SELECT * FROM `{$tabela}`");
        if ($this->contar($backup) !== $info['linhas']) {
            throw new RuntimeException("A cópia {$backup} não bateu com a original ({$info['linhas']} linhas): NADA foi convertido.");
        }

        $this->pdo->exec("ALTER TABLE `{$tabela}` ENGINE = InnoDB");

        $depois = $this->inspecionar($tabela);
        $problemas = [];
        if ($depois === null || strcasecmp($depois['engine'], 'InnoDB') !== 0) {
            $problemas[] = 'o engine não ficou InnoDB';
        }
        if ($depois !== null && $depois['linhas'] !== $info['linhas']) {
            $problemas[] = "contagem mudou ({$info['linhas']} -> {$depois['linhas']})";
        }
        if ($this->indices($tabela) !== $indicesAntes) {
            $problemas[] = 'os índices mudaram';
        }
        if ($this->diferencas($backup, $tabela) !== 0 || $this->diferencas($tabela, $backup) !== 0) {
            $problemas[] = 'o conteúdo difere da cópia';
        }
        if ($problemas !== []) {
            throw new RuntimeException("Conversão de {$tabela} conferida COM PROBLEMA (" . implode('; ', $problemas) . "). A cópia {$backup} foi mantida.");
        }

        return [
            'acao' => 'convertida', 'linhas' => $info['linhas'], 'backup' => $backup,
            'rollback' => "DROP TABLE `{$tabela}`; RENAME TABLE `{$backup}` TO `{$tabela}`;",
        ];
    }

    private function validarNome(string $nome): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $nome)) {
            throw new RuntimeException('Nome de tabela inválido.');
        }
    }

    private function contar(string $tabela): int
    {
        $this->validarNome($tabela);

        return (int) $this->pdo->query("SELECT COUNT(*) FROM `{$tabela}`")->fetchColumn();
    }

    /** @return list<string> "indice:coluna:posicao:unico", ordenado */
    private function indices(string $tabela): array
    {
        $q = $this->pdo->prepare('SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $q->execute(['t' => $tabela]);
        $lista = array_map(static fn (array $r): string => "{$r[0]}:{$r[1]}:{$r[2]}:{$r[3]}", $q->fetchAll(PDO::FETCH_NUM));
        sort($lista);

        return $lista;
    }

    /** Linhas que existem em $a e não existem (idênticas) em $b. */
    private function diferencas(string $a, string $b): int
    {
        $this->validarNome($a);
        $this->validarNome($b);

        return (int) $this->pdo->query("SELECT COUNT(*) FROM (SELECT * FROM `{$a}` EXCEPT SELECT * FROM `{$b}`) d")->fetchColumn();
    }
}
