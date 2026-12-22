<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida, contra o banco de TESTE (.env.test), a conversao MyISAM -> InnoDB (EngineConverter) com tabelas temporarias
 * test_conv_*. Nao toca nas tabelas reais. Uso: php tools/validar_converter_innodb.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\EngineConverter;
use FurkiCycle\Database\MySqlConnection;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$limpar = static function () use ($pdo): void {
    foreach (['test_conv_a', 'test_conv_a_bkp_myisam_20261216', 'test_conv_b', 'test_conv_b_bkp_myisam_20261216', 'test_conv_c'] as $t) { $pdo->exec("DROP TABLE IF EXISTS `{$t}`"); }
};
$limpar();

$ddl = 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, ticket_number VARCHAR(20) NOT NULL, issue_date DATE NULL, valor DECIMAL(12,2) NULL, nome VARCHAR(80) NULL, updated_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY uq_t (ticket_number), KEY idx_d (issue_date)';
$pdo->exec("CREATE TABLE test_conv_a ({$ddl}) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
$pdo->exec("INSERT INTO test_conv_a (ticket_number, issue_date, valor, nome, updated_at) VALUES ('111','2026-01-02',10.50,'José ação',NOW()),('222',NULL,NULL,NULL,NULL),('333','2026-12-15',0,'',NOW())");
$conv = new EngineConverter($pdo, '20261216');

$i = $conv->inspecionar('test_conv_a');
check('inspecionar: MyISAM com 3 linhas', $i !== null && $i['engine'] === 'MyISAM' && $i['linhas'] === 3);
check('inspecionar: tabela inexistente devolve null', $conv->inspecionar('test_conv_nao_existe') === null);

$r = $conv->converter('test_conv_a');
$i = $conv->inspecionar('test_conv_a');
check('converter: virou InnoDB com 3 linhas', $r['acao'] === 'convertida' && $i['engine'] === 'InnoDB' && $i['linhas'] === 3);
check('converter: copia criada e MyISAM', ($conv->inspecionar('test_conv_a_bkp_myisam_20261216')['engine'] ?? '') === 'MyISAM');
check('converter: rollback informado', is_string($r['rollback']) && str_contains($r['rollback'], 'RENAME TABLE'));
check('converter: unique continua valendo', (function () use ($pdo): bool { try { $pdo->exec("INSERT INTO test_conv_a (ticket_number) VALUES ('111')"); return false; } catch (Throwable) { return true; } })());

// InnoDB agora tem rollback de verdade
$pdo->beginTransaction();
$pdo->exec("INSERT INTO test_conv_a (ticket_number) VALUES ('999')");
$pdo->rollBack();
check('InnoDB: rollback desfaz a gravacao', (int) $pdo->query("SELECT COUNT(*) FROM test_conv_a WHERE ticket_number='999'")->fetchColumn() === 0);

// repetir: ja e InnoDB
$r2 = $conv->converter('test_conv_a');
check('repetir: ja_innodb, sem mexer', $r2['acao'] === 'ja_innodb');

// backup ja existente: recusa sem converter
$pdo->exec("CREATE TABLE test_conv_b ({$ddl}) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE test_conv_b_bkp_myisam_20261216 (x INT) ENGINE=MyISAM");
try { $conv->converter('test_conv_b'); check('backup existente: recusa', false); } catch (RuntimeException $e) { check('backup existente: recusa', true); }
check('backup existente: tabela continua MyISAM', ($conv->inspecionar('test_conv_b')['engine'] ?? '') === 'MyISAM');

// engine que nao e MyISAM nem InnoDB: recusa
$pdo->exec('CREATE TABLE test_conv_c (x INT) ENGINE=MEMORY');
try { $conv->converter('test_conv_c'); check('outro engine: recusa', false); } catch (RuntimeException $e) { check('outro engine: recusa', true); }

// nome invalido
try { $conv->inspecionar('x`; DROP TABLE y; --'); check('nome invalido: recusa', false); } catch (RuntimeException $e) { check('nome invalido: recusa', true); }

$limpar();
echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
