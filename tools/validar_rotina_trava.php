<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida, contra o banco de TESTE (.env.test), a trava da rotina diaria no ImportGuard e o alerta de duracao.
 * Uso: php tools/validar_rotina_trava.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Http\ConflictException;
use FurkiCycle\Sync\ImportGuard;
use FurkiCycle\Sync\RotinaExecucaoRepository;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$prefixo = $env->optional('LOCK_PREFIX') ?? '';
$guard = new ImportGuard($env);
check('sem a rotina: nao ha andamento', !$guard->rotinaDiariaEmAndamento() && !in_array('Rotina diária de atualização', $guard->outrasEmAndamento(), true));
try { $guard->requireCargaPermitida(); check('sem a rotina: carga permitida', true); } catch (ConflictException) { check('sem a rotina: carga permitida', false); }

$rotina = MySqlConnection::create($env);   // simula a conexao do rotina_diaria.php
$rotina->prepare('SELECT GET_LOCK(:n, 0)')->execute(['n' => $prefixo . ImportGuard::ROTINA_DIARIA_LOCK]);
$guard2 = new ImportGuard($env);
check('com a rotina: andamento detectado', $guard2->rotinaDiariaEmAndamento());
try { $guard2->requireCargaPermitida(); check('com a rotina: carga BLOQUEADA (409)', false); } catch (ConflictException $e) { check('com a rotina: carga BLOQUEADA (409)', str_contains($e->getMessage(), 'Rotina diária')); }
$st = $guard2->status(['role' => 'ADMIN']);
check('status: cargas_bloqueadas', $st['cargas_bloqueadas'] === true);
check('status: aviso claro, sem "interrompa na tela"', is_string($st['aviso']) && str_contains($st['aviso'], 'rotina diária') && !str_contains($st['aviso'], 'interromper a rotina'));
try { $guard2->requireRecursivaPodeIniciar(); check('com a rotina: Recursiva nao inicia', false); } catch (ConflictException) { check('com a rotina: Recursiva nao inicia', true); }

$rotina = null;   // fecha a conexao: o lock cai sozinho
$guard3 = new ImportGuard($env);
check('rotina terminou: trava liberada', !$guard3->rotinaDiariaEmAndamento());

// alerta de duracao
check('duracao normal: sem alerta', RotinaExecucaoRepository::alertaDuracao([580, 600, 550, 570, 590, 560, 610]) === null);
check('duracao > teto (31 min): alerta com o limite', str_contains((string) RotinaExecucaoRepository::alertaDuracao([1860, 1220, 600]), 'limite de 30 min'));
check('20 min (rotina que rele 45 dias): sem alerta', RotinaExecucaoRepository::alertaDuracao([1220, 578, 601]) === null);
check('duracao > 2x mediana (15 min vs 6): alerta', RotinaExecucaoRepository::alertaDuracao([900, 400, 380, 390, 410, 395]) !== null);
check('poucos dados: so teto absoluto', RotinaExecucaoRepository::alertaDuracao([1000, 300]) === null);
check('sem historico: sem alerta', RotinaExecucaoRepository::alertaDuracao([]) === null);

echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "$fail FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
