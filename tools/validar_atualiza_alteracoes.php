<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida a "Atualizacao por alteracoes" (fila dia x tabela) contra o banco de TESTE (.env.test), SEM API da Furk
 * (leitor simulado). Zera as tabelas de movimento e as da fila DO TESTE. Uso: php tools/validar_atualiza_alteracoes.php
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\AtualizaAlteracoesService;
use FurkiCycle\Sync\ImportGuard;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$prefixo = (string) ($env->optional('LOCK_PREFIX') ?? '');
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$repo = new AtualizaAlteracoesRepository($pdo);
$repo->ensureSchema();
foreach (['furkapi_bilhetes_aereos', 'furkapi_bilhetes_segmentos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis', 'furk_atualiza_dia', 'furk_atualiza_job'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
$n = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();

// leitor simulado: dia 2026-12-01 e 2026-12-03 trazem 1 venda; 2026-12-03 traz 1 credito; $falhaEm = [dia|tabela => mensagem]
$falhaEm = [];
$fetcher = function (array $cfg, string $dia, int $page, int $size, string $mode) use (&$falhaEm): array {
    $tabela = str_contains($cfg['url'], 'SALES') ? 'sales' : (str_contains($cfg['url'], 'CREDITS') ? 'credit' : (str_contains($cfg['url'], 'REFUND') ? 'refund' : 'dynamicstatus'));
    if (isset($falhaEm["$dia|$tabela"])) { throw new RuntimeException($falhaEm["$dia|$tabela"]); }
    $items = [];
    if ($tabela === 'sales' && in_array($dia, ['2026-12-01', '2026-12-03'], true)) {
        $items[] = ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '95700' . substr($dia, 8, 2) . '001', 'issueDate' => '2026-02-10'], 'ticketStatus' => 'ISSUED', 'updatedAt' => "$dia 10:00:00"];
    }
    if ($tabela === 'credit' && $dia === '2026-12-03') {
        $items[] = ['ticket' => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9570300009', 'issueDate' => '2026-02-10']], 'estimatedCredit' => 12.5, 'updatedAt' => "$dia 10:00:00"];
    }

    return ['data' => $items, 'totalPages' => 1];
};
$pdo->exec("CREATE TABLE IF NOT EXISTS bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))");
// a bi_insight do teste e a do proprio banco de TESTE (nunca o banco externo)
$bi = new \FurkiCycle\BiInsight\BiInsightSyncService($env, $pdo, $pdo);
$svc = new AtualizaAlteracoesService($env, $pdo, $repo, $fetcher, null, $bi);

// --- validacoes de entrada
foreach ([
    'modo invalido' => fn () => $svc->start('2026-12-01', '2026-12-03', 'XX', ['sales'], 0),
    'sem tabelas' => fn () => $svc->start('2026-12-01', '2026-12-03', 'ENSAIO', [], 0),
    'inicio depois do fim' => fn () => $svc->start('2026-12-05', '2026-12-03', 'ENSAIO', ['sales'], 0),
    'data fora do formato' => fn () => $svc->start('01/12/2026', '2026-12-03', 'ENSAIO', ['sales'], 0),
    'anterior a 2020' => fn () => $svc->start('2019-12-01', '2026-12-03', 'ENSAIO', ['sales'], 0),
    'periodo maior que 400 dias' => fn () => $svc->start('2025-01-01', '2026-12-03', 'ENSAIO', ['sales'], 0),
] as $nome => $f) {
    try { $f(); check("entrada recusada: {$nome}", false); } catch (RuntimeException) { check("entrada recusada: {$nome}", true); }
}
$job = $svc->start('2026-12-01', '2026-12-03', 'ENSAIO', ['sales', 'credit'], 0);
check('start ENSAIO cria 6 linhas (3 dias x 2 tabelas) pendentes', $job['total'] === 6 && $job['pendentes'] === 6 && $job['estado'] === 'QUEUED');
try { $svc->start('2026-12-01', '2026-12-03', 'ENSAIO', ['sales'], 0); check('segundo job ativo recusado', false); } catch (RuntimeException) { check('segundo job ativo recusado', true); }

// --- espera quando ha bloqueio: rotina diaria rodando (outra conexao)
$rotina = MySqlConnection::create($env);
$rotina->prepare('SELECT GET_LOCK(:n, 0)')->execute(['n' => $prefixo . ImportGuard::ROTINA_DIARIA_LOCK]);
$r = $svc->runCycle('teste');
check('rotina diaria rodando: ESPERA (nao falha, nao processa)', isset($r['aguardando']) && $repo->counts((int) $job['id'])['PENDENTE'] === 6);
check('espera mantem o batimento e explica o motivo', str_contains((string) $repo->findById((int) $job['id'])['progresso'], 'Aguardando') && $repo->heartbeatAgeMinutes((int) $job['id']) <= 1);
$rotina = null;   // libera

$inc = MySqlConnection::create($env);
$inc->prepare('SELECT GET_LOCK(:n, 0)')->execute(['n' => $prefixo . 'furk_incremental']);
$r = $svc->runCycle('teste');
check('incremental/rotina com a trava: ESPERA', isset($r['aguardando']) && $repo->counts((int) $job['id'])['PENDENTE'] === 6);
$inc = null;

// --- ENSAIO roda e NAO grava
$r = $svc->runCycle('teste');
$s = $svc->status((int) $job['id']);
check('ENSAIO conclui', $s['estado'] === 'COMPLETED' && $s['ok'] === 6 && $s['com_erro'] === 0);
check('ENSAIO nao gravou vendas nem creditos', $n('SELECT COUNT(*) FROM furkapi_sales') === 0 && $n('SELECT COUNT(*) FROM furkapi_creditos_elegiveis') === 0);
$sales = array_values(array_filter($s['totais'], fn ($t) => $t['tabela'] === 'sales'))[0];
check('ENSAIO mediu 2 vendas novas e 1 credito novo', (int) $sales['novos'] === 2 && (int) array_values(array_filter($s['totais'], fn ($t) => $t['tabela'] === 'credit'))[0]['novos'] === 1);

// --- aplicar so o que o ensaio achou
$ap = $svc->applyFound((int) $job['id']);
check('aplicar: fila so com os pares com mudanca (3 linhas)', $ap['total'] === 3 && $ap['modo'] === 'GRAVAR' && $ap['origem_job_id'] === (int) $job['id']);
$svc->runCycle('teste');
$s2 = $svc->status((int) $ap['id']);
check('GRAVAR conclui', $s2['estado'] === 'COMPLETED' && $s2['ok'] === 3);
check('GRAVAR gravou 2 vendas e 1 credito', $n('SELECT COUNT(*) FROM furkapi_sales') === 2 && $n('SELECT COUNT(*) FROM furkapi_creditos_elegiveis') === 1);
try { $svc->applyFound((int) $ap['id']); check('aplicar so de ENSAIO', false); } catch (RuntimeException) { check('aplicar so de ENSAIO', true); }

// --- ENSAIO de novo: agora tudo igual, nada a aplicar
$j3 = $svc->start('2026-12-01', '2026-12-03', 'ENSAIO', ['sales', 'credit'], 0);
$svc->runCycle('teste');
try { $svc->applyFound((int) $j3['id']); check('ensaio sem mudancas: nada a aplicar', false); } catch (RuntimeException $e) { check('ensaio sem mudancas: nada a aplicar', str_contains($e->getMessage(), 'nada')); }

// --- erro pontual: a linha fica ERRO, o job segue; reprocessar falhos refaz so ela
$falhaEm['2026-12-02|sales'] = 'Falha ao consultar a Furk (tentativa 3): timeout';
$j4 = $svc->start('2026-12-01', '2026-12-03', 'GRAVAR', ['sales'], 0);
$svc->runCycle('teste');
$s4 = $svc->status((int) $j4['id']);
check('erro pontual: 1 linha ERRO, 2 OK, job concluido', $s4['com_erro'] === 1 && $s4['ok'] === 2 && $s4['estado'] === 'COMPLETED');
check('erro pontual: a falha informa dia e tabela', $s4['falhas'][0]['dia'] === '2026-12-02' && $s4['falhas'][0]['tabela'] === 'sales');
unset($falhaEm['2026-12-02|sales']);
$svc->requestRetryFailed();
$svc->runCycle('teste');
$s4 = $svc->status((int) $j4['id']);
check('reprocessar falhos: 0 erros e job concluido', $s4['com_erro'] === 0 && $s4['ok'] === 3 && $s4['estado'] === 'COMPLETED');
try { $svc->requestRetryFailed(); check('sem falhos: recusa', false); } catch (RuntimeException) { check('sem falhos: recusa', true); }

// --- falha sistemica (autenticacao): job para em ERROR, retoma do ponto
$falhaEm['2026-12-02|sales'] = 'HTTP 401 token expirado';
$j5 = $svc->start('2026-12-01', '2026-12-03', 'GRAVAR', ['sales'], 0);
$svc->runCycle('teste');
$s5 = $svc->status((int) $j5['id']);
check('falha de autenticacao: job em ERROR', $s5['estado'] === 'ERROR' && str_contains((string) $s5['erro'], '2026-12-02'));
check('falha de autenticacao: dia 1 feito, 2 com erro, 3 ainda pendente', $s5['ok'] === 1 && $s5['com_erro'] === 1 && $s5['pendentes'] === 1);
unset($falhaEm['2026-12-02|sales']);
$svc->requestRetryFailed();
$svc->resume();
$svc->runCycle('teste');
$s5 = $svc->status((int) $j5['id']);
check('retomar + reprocessar: conclui sem erros', $s5['estado'] === 'COMPLETED' && $s5['ok'] === 3 && $s5['com_erro'] === 0);

// --- parada pedida e retomada
$j6 = $svc->start('2026-12-01', '2026-12-03', 'ENSAIO', ['sales'], 0);
$svc->stop();
$svc->runCycle('teste');
check('parada pedida: PAUSED sem processar nada', $svc->status((int) $j6['id'])['estado'] === 'PAUSED' && $svc->status((int) $j6['id'])['pendentes'] === 3);
$svc->resume();
$svc->runCycle('teste');
check('retomada: conclui', $svc->status((int) $j6['id'])['estado'] === 'COMPLETED');

// --- trava da leitura manual liberada ao fim do ciclo
$g = new ImportGuard($env);
try { $g->beginManualLoad(); check('apos o ciclo a leitura manual esta livre', true); } catch (Throwable) { check('apos o ciclo a leitura manual esta livre', false); }

foreach (['furkapi_sales', 'furkapi_creditos_elegiveis', 'furk_atualiza_dia', 'furk_atualiza_job'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
