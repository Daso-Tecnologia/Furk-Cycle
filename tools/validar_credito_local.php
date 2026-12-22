<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida, contra o banco de TESTE (.env.test), o LocalCreditLookup (crédito estimado dos reembolsos lido da tabela local
 * de créditos quando recente). Uso: php tools/validar_credito_local.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Refunds\LocalCreditLookup;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$tickets = ['9990000001', '9990000002', '9990000003'];
$limpar = static function () use ($pdo, $tickets): void { $pdo->exec("DELETE FROM furkapi_creditos_elegiveis WHERE ticket_number IN ('" . implode("','", $tickets) . "')"); };
$limpar();
$pdo->exec("INSERT INTO furkapi_creditos_elegiveis (ticket_number, issue_date, estimated_credit, last_import) VALUES
  ('9990000001','2026-12-01',123.45,NOW()),
  ('9990000002','2026-12-01',NULL,NOW()),
  ('9990000003','2026-12-01',77.00,DATE_SUB(NOW(), INTERVAL 30 HOUR))");

$lk = new LocalCreditLookup($pdo, 6);
check('habilitado com 6 h', $lk->enabled());
$a = $lk->find('9990000001');
check('recente com valor: found e valor', $a['found'] === true && (float) $a['value'] === 123.45);
$b = $lk->find('9990000002');
check('recente sem crédito estimado: found e null (nao chama a Furk)', $b['found'] === true && $b['value'] === null);
$c = $lk->find('9990000003');
check('antigo (30 h): found=false (consulta a Furk)', $c['found'] === false);
check('inexistente: found=false', $lk->find('9990000099')['found'] === false);
check('numero vazio: found=false', $lk->find('')['found'] === false);
$off = new LocalCreditLookup($pdo, 0);
check('desligado (0 h): nunca usa o local', !$off->enabled() && $off->find('9990000001')['found'] === false);
check('reuso do statement: segunda busca igual', $lk->find('9990000001')['found'] === true);

$limpar();
echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
