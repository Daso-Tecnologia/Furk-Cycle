<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida CheckBaseService (regra de cobertura, jobs, defasagem) e RotinaExecucaoRepository num MySQL de TESTE
 * (trava: "test" no nome). Pre-requisito: php tools/preparar_banco_teste.php. Zera furk_rotina_execucao e as tabelas
 * de movimento DO TESTE. Uso: php tools/validar_checkbase.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\CheckBaseService;
use FurkiCycle\Sync\RotinaExecucaoRepository;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n";
$pdo = MySqlConnection::create($env);
$ok = 0; $bad = 0;
$confere = function (string $nome, $obtido, $esperado) use (&$ok, &$bad): void {
    $b = $obtido === $esperado; $b ? $ok++ : $bad++; echo ($b ? 'OK   ' : 'FALHA') . " $nome (obtido=" . var_export($obtido, true) . ")\n";
};

// ---- regra de cobertura (funcao pura)
$hoje = new DateTimeImmutable('2026-12-15');
$cont = [];
for ($d = $hoje->modify('-120 day'); $d < $hoje; $d = $d->modify('+1 day')) {
    $cont[$d->format('Y-m-d')] = (int) $d->format('N') >= 6 ? 40 : 100;   // fim de semana menor que dia util
}
$confere('cobertura: normal (fim de semana menor) nao alerta', CheckBaseService::diasAnormais($cont, $hoje, 45), []);
$cont['2026-12-10'] = 5;    // quinta, dia util
$r = CheckBaseService::diasAnormais($cont, $hoje, 45);
$confere('cobertura: dia util com 5 vs 100 alerta', array_column($r, 'dia'), ['2026-12-10']);
$confere('cobertura: ignorando os ultimos 14 dias (credito) nao alerta', CheckBaseService::diasAnormais($cont, $hoje, 45, 14), []);
$cont['2026-11-20'] = 5;    // feriado nacional (Consciencia Negra)
$confere('cobertura: feriado nao alerta', array_column(CheckBaseService::diasAnormais($cont, $hoje, 45), 'dia'), ['2026-12-10']);
$cont['2026-12-06'] = 0;    // domingo com zero (mediana 40)
$confere('cobertura: domingo zerado alerta', in_array('2026-12-06', array_column(CheckBaseService::diasAnormais($cont, $hoje, 45), 'dia'), true), true);
$baixo = [];
for ($d = $hoje->modify('-120 day'); $d < $hoje; $d = $d->modify('+1 day')) { $baixo[$d->format('Y-m-d')] = 4; }
$baixo['2026-12-10'] = 0;
$confere('cobertura: mediana pequena (<8) nao alerta', CheckBaseService::diasAnormais($baixo, $hoje, 45), []);

// ---- quantidades (volume)
$v = CheckBaseService::volume(['2026-12-14' => 30, '2026-12-13' => 10, '2026-12-12' => 20, '2026-12-01' => 40], $hoje, 14);
$confere('volume: ontem', $v['ontem'], 30);
$confere('volume: media 7 dias (30+10+20)/7', $v['media_7d'], 8.6);
$confere('volume: total no periodo (14 dias)', $v['total'], 100);
$confere('volume: dia fora do periodo nao conta', CheckBaseService::volume(['2026-10-01' => 99], $hoje, 14)['total'], 0);

// ---- servico sobre o banco de teste (sem bi_insight)
foreach (['furkapi_bilhetes_aereos', 'furkapi_bilhetes_segmentos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
$res = (new CheckBaseService($pdo, null))->run(45, 30);
$confere('servico: bi nulo quando sem conexao', $res['bi'], null);
$confere('servico: tabelas vazias geram 4 alertas', count($res['alertas']), 4);
$confere('servico: status ATENCAO', $res['status'], 'ATENCAO');
$confere('servico: jobs sem presos', $res['jobs']['presos'], 0);
$confere('servico: 4 tabelas na cobertura', array_keys($res['cobertura']), ['bilhetes', 'sales', 'creditos', 'reembolsos']);
$confere('servico: volume por tabela (vazio = zeros)', $res['volume']['sales'], ['ontem' => 0, 'media_7d' => 0.0, 'total' => 0]);
$confere('servico: resultado serializa em JSON', json_decode(json_encode($res), true)['status'], 'ATENCAO');

// ---- repositorio do historico
$repo = new RotinaExecucaoRepository($pdo);
$repo->ensureTable();
$repo->ensureTable();   // idempotente
$pdo->exec('DELETE FROM furk_rotina_execucao');
$confere('repo: tabela existe', $repo->tableExists(), true);
$confere('repo: vazio -> latest nulo', $repo->latest(), null);
$repo->record('completa', date('Y-m-d H:i:s', time() - 600), 0, 600, ['upd' => ['sales' => ['novos' => 1]]], $res);
$repo->record('bi', date('Y-m-d H:i:s', time() - 20), 2, 20, [], null);
$u = $repo->latest('completa');
$confere('repo: completa status OK', $u['status'], 'OK');
$confere('repo: checkbase volta como array', $u['checkbase']['status'], 'ATENCAO');
$confere('repo: resumo volta como array', $u['resumo']['upd']['sales']['novos'], 1);
$confere('repo: idade em minutos >= 0', $u['idade_min'] >= 0, true);
$confere('repo: bi com erros -> status ERRO', $repo->latest('bi')['status'], 'ERRO');
$confere('repo: latest sem tipo = a mais recente (bi)', $repo->latest()['tipo'], 'bi');
$confere('repo: historico com 2 linhas', count($repo->history(24)), 2);
$pdo->exec("UPDATE furk_rotina_execucao SET finalizado_em = DATE_SUB(NOW(), INTERVAL 61 DAY) WHERE tipo = 'bi'");
$repo->record('bi', date('Y-m-d H:i:s'), 0, 5, [], null);
$confere('repo: retencao apaga execucao com mais de 60 dias', count($repo->history(24)), 2);
$confere('repo: lastOkDate da completa = data de hoje (ha execucao OK gravada)', $repo->lastOkDate(RotinaExecucaoRepository::TIPO_COMPLETA), date('Y-m-d'));
$confere('repo: lastOkDate de tipo sem execucao = null', $repo->lastOkDate('inexistente'), null);

echo "\nResultado: $ok OK, $bad falha(s)\n";
exit($bad > 0 ? 1 : 0);
