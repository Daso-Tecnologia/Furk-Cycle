<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida os alertas da Consolidada Continua (ConsolidadaAlerta) e a idade do batimento (SyncContinuoRepository) no banco de TESTE.
 * Uso: php tools/validar_consolidada_alerta.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\ConsolidadaAlerta;
use FurkiCycle\Sync\SyncContinuoRepository;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$ontem = '2026-12-15';
$job = static fn (string $estado, string $cursor = '2026-06-10', ?string $erro = null): array => [
    'id' => 1, 'estado' => $estado, 'cursor_date' => $cursor, 'final_date' => '2026-12-15', 'erro' => $erro,
];

// sem job
$r = ConsolidadaAlerta::avaliar(null, null, [], $ontem);
check('sem job: nada', $r['alertas'] === [] && $r['criticos'] === [] && $r['recuperacao'] === []);

// rodando normal (batimento recente)
$r = ConsolidadaAlerta::avaliar($job('RUNNING'), 1, [], $ontem);
check('rodando com batimento recente: sem alerta', $r['alertas'] === [] && $r['recuperacao'] === []);

// erro: diz o dia e o motivo, roteiro com Retomar
$r = ConsolidadaAlerta::avaliar($job('ERROR', '2026-06-10', 'Falha de conexão com a Furk'), 40, [], $ontem);
check('erro: alerta com o dia do ponto de retomada', str_contains($r['alertas'][0], '10/06/2026') && str_contains($r['alertas'][0], 'Falha de conexão'));
check('erro: e CRITICO (faixa nas telas)', count($r['criticos']) === 1);
check('erro: roteiro manda Retomar e informa o dia', str_contains(implode(' ', $r['recuperacao'][0]['passos']), 'Retomar') && str_contains(implode(' ', $r['recuperacao'][0]['passos']), '10/06/2026'));
check('erro: periodo do quadro = cursor a ontem', $r['recuperacao'][0]['inicio'] === '2026-06-10' && $r['recuperacao'][0]['fim'] === '2026-12-15');

// erro mas ja leu tudo (cursor depois do fim): sem alerta de parada
$r = ConsolidadaAlerta::avaliar($job('ERROR', '2026-12-16'), 5, [], $ontem);
check('erro com tudo lido: sem alerta de retomada', $r['alertas'] === []);

// queda: RUNNING sem batimento
$r = ConsolidadaAlerta::avaliar($job('RUNNING', '2026-08-03'), 16, [], $ontem);
check('queda (16 min): alerta com o dia', count($r['criticos']) === 1 && str_contains($r['alertas'][0], '03/08/2026'));
check('queda: roteiro tem espera, Retomar e suporte', count($r['recuperacao'][0]['passos']) === 3);
$r = ConsolidadaAlerta::avaliar($job('RUNNING', '2026-08-03'), 15, [], $ontem);
check('15 min exatos: ainda nao alerta', $r['alertas'] === []);
$r = ConsolidadaAlerta::avaliar($job('QUEUED', '2026-08-03'), 30, [], $ontem);
check('QUEUED parado 30 min: alerta', count($r['criticos']) === 1);

// pausada pelo usuario: aviso, nao critico
$r = ConsolidadaAlerta::avaliar($job('PAUSED', '2026-09-01'), 600, [], $ontem);
check('pausada: alerta informativo, nao critico', count($r['alertas']) === 1 && $r['criticos'] === []);

// concluida sem falhos: nada; concluida com falhos: alerta + Reprocessar
$r = ConsolidadaAlerta::avaliar($job('COMPLETED', '2026-12-16'), 900, [], $ontem);
check('concluida limpa: nada', $r['alertas'] === []);
$falhos = [
    ['tabela' => 'refunds', 'bloco_inicio' => '2026-03-02', 'bloco_fim' => '2026-03-03'],
    ['tabela' => 'sales', 'bloco_inicio' => '2026-03-02', 'bloco_fim' => '2026-03-02'],
];
$r = ConsolidadaAlerta::avaliar($job('COMPLETED', '2026-12-16'), 900, $falhos, $ontem);
check('concluida com falhos: lista tabela e dias', str_contains($r['alertas'][0], '2 bloco(s)') && str_contains($r['alertas'][0], 'refunds (02/03/2026 a 03/03/2026)') && str_contains($r['alertas'][0], 'sales (02/03/2026)'));
check('falhos: critico e roteiro com Reprocessar falhos', count($r['criticos']) === 1 && str_contains(implode(' ', $r['recuperacao'][0]['passos']), 'Reprocessar falhos'));
$muitos = array_fill(0, 9, ['tabela' => 'sales', 'bloco_inicio' => '2026-03-02', 'bloco_fim' => '2026-03-02']);
$r = ConsolidadaAlerta::avaliar($job('COMPLETED', '2026-12-16'), 900, $muitos, $ontem);
check('muitos falhos: texto resumido com reticencias', str_contains($r['alertas'][0], '9 bloco(s)') && str_contains($r['alertas'][0], '...'));

// batimento no banco de teste
$pdo = MySqlConnection::create($env);
$repo = new SyncContinuoRepository($pdo);
$id = $repo->create('2026-01-01', '2026-01-03', 1);
try {
    $repo->update($id, ['heartbeat' => date('Y-m-d H:i:s', time() - 30 * 60)]);
    $idade = $repo->heartbeatAgeMinutes($id);
    check('heartbeatAgeMinutes: ~30 min (relogio do banco)', $idade !== null && $idade >= 28 && $idade <= 34);
    $repo->update($id, ['heartbeat' => date('Y-m-d H:i:s')]);
    $idade = $repo->heartbeatAgeMinutes($id);
    check('heartbeatAgeMinutes: batimento agora ~0', $idade !== null && $idade <= 2);
    check('heartbeatAgeMinutes: job inexistente = null', $repo->heartbeatAgeMinutes(999999999) === null);
} finally {
    $pdo->exec('DELETE FROM furk_sync_continuo_job WHERE id = ' . (int) $id);
}

echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
