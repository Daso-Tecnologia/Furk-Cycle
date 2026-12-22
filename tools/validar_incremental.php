<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida IncrementalUpdateService::applyPage (sem API) num MySQL de TESTE (trava: "test" no nome).
 * Pre-requisito: php tools/preparar_banco_teste.php (cria o esquema). Zera as 5 tabelas de movimento DO TESTE.
 * Uso: php tools/validar_incremental.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\IncrementalUpdateService;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n";
$pdo = MySqlConnection::create($env);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach (['furkapi_bilhetes_aereos', 'furkapi_bilhetes_segmentos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis'] as $t) { $pdo->exec("DELETE FROM `$t`"); }

$svc = new IncrementalUpdateService($env, $pdo);
$apply = new ReflectionMethod($svc, 'applyPage'); $apply->setAccessible(true);
$run = function (string $nome, array $items, bool $commit = true) use ($svc, $apply, $pdo): array {
    // $commit=false simula o ENSAIO: applyPage(..., apply=false) + ROLLBACK, como no servico real
    $r = ['api' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0];
    $touched = [];
    (new ReflectionProperty($svc, 'classified'))->setValue($svc, []);
    $pdo->beginTransaction();
    $args = [$nome, $items, &$r, &$touched, $commit];
    $apply->invokeArgs($svc, $args);
    $commit ? $pdo->commit() : $pdo->rollBack();
    return $r;
};
$n = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$ok = 0; $bad = 0;
$confere = function (string $nome, $obtido, $esperado) use (&$ok, &$bad): void {
    $b = $obtido === $esperado; $b ? $ok++ : $bad++; echo ($b ? 'OK   ' : 'FALHA') . " $nome (obtido=" . var_export($obtido, true) . ")\n";
};

$seg = fn (string $o, string $d) => ['origin' => $o, 'destination' => $d, 'flightNumber' => '1234', 'departureDate' => '2026-02-01 10:00:00', 'arrivalDate' => '2026-02-01 12:00:00'];
$ticket = fn (string $emissao, string $status, ?array $segments = null) => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9570000001', 'locatorCode' => 'AAAAAA', 'transactionType' => 'TKT', 'issueDate' => $emissao], 'ticketStatus' => $status, 'updatedAt' => '2026-12-14 10:00:00'] + ($segments !== null ? ['segments' => $segments] : []);

// --- bilhetes (status dinamico)
$run('dynamicstatus', [$ticket('2026-01-10', 'ISSUED', [$seg('GRU', 'GIG')]), $ticket('2026-03-10', 'ISSUED')]);
$confere('bilhetes: 2 emissoes do mesmo numero coexistem', $n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), 2);
$confere('segmentos: 1 gravado', $n('SELECT COUNT(*) FROM furkapi_bilhetes_segmentos'), 1);
$r = $run('dynamicstatus', [$ticket('2026-03-10', 'NO_SHOW')]);   // sem trechos: nao pode apagar os existentes
$confere('bilhetes: atualiza so a emissao recebida (continua 2 linhas)', $n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), 2);
$confere('bilhetes: emissao de marco virou NO_SHOW', $pdo->query("SELECT ticket_status FROM furkapi_bilhetes_aereos WHERE issue_date='2026-03-10'")->fetchColumn(), 'NO_SHOW');
$confere('bilhetes: emissao de janeiro intacta', $pdo->query("SELECT ticket_status FROM furkapi_bilhetes_aereos WHERE issue_date='2026-01-10'")->fetchColumn(), 'ISSUED');
$confere('segmentos: item sem trechos nao apaga os existentes', $n('SELECT COUNT(*) FROM furkapi_bilhetes_segmentos'), 1);
$run('dynamicstatus', [$ticket('2026-01-10', 'ISSUED', [$seg('GRU', 'GIG')]), $ticket('2026-01-10', 'ISSUED', [$seg('GRU', 'GIG')])]);
$confere('segmentos: dois itens do mesmo bilhete nao duplicam trecho', $n('SELECT COUNT(*) FROM furkapi_bilhetes_segmentos'), 1);
$run('dynamicstatus', [$ticket('2026-01-10', 'ISSUED', [$seg('GRU', 'GIG')])]);
$confere('idempotente: repetir nao muda a contagem', $n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), 2);
$antes = $n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos');
$run('dynamicstatus', [$ticket('2026-05-05', 'ISSUED')], false);
$confere('ENSAIO (rollback): nada gravado', $n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), $antes);

// --- sales
$sale = ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9570000001', 'issueDate' => '2026-01-10'], 'ticketStatus' => 'ISSUED', 'updatedAt' => '2026-12-14 10:00:00'];
$r1 = $run('sales', [$sale]); $r2 = $run('sales', [$sale]); $sale['ticketStatus'] = 'REFUNDED'; $r3 = $run('sales', [$sale]);
$confere('sales: 1a vez insere', $r1['inserted'], 1);
$confere('sales: 2a vez igual conta como igual', $r2['unchanged'], 1);
$sale['updatedAt'] = '2026-12-15 08:00:00'; $r3 = $run('sales', [$sale]);
$confere('sales: updatedAt mais novo conta como atualizado', $r3['updated'], 1);
$confere('sales: 1 linha so', $n('SELECT COUNT(*) FROM furkapi_sales'), 1);

// --- creditos
$cred = ['ticket' => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9570000001', 'issueDate' => '2026-01-10']], 'estimatedCredit' => 50.5, 'updatedAt' => '2026-12-14 10:00:00'];
$run('credit', [$cred]); $run('credit', [$cred]);
$confere('creditos: idempotente (1 linha)', $n('SELECT COUNT(*) FROM furkapi_creditos_elegiveis'), 1);

// --- ENSAIO nao grava creditos/reembolsos (tabelas MyISAM: rollback nao desfaz)
$run('credit', [['ticket' => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9579999999', 'issueDate' => '2026-01-10']], 'estimatedCredit' => 1, 'updatedAt' => '2026-12-14 10:00:00']], false);
$confere('ENSAIO: credito novo NAO foi gravado (MyISAM)', $n("SELECT COUNT(*) FROM furkapi_creditos_elegiveis WHERE ticket_number='9579999999'"), 0);
$rn = $run('credit', [['ticket' => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9579999999', 'issueDate' => '2026-01-10']], 'estimatedCredit' => 1, 'updatedAt' => '2026-12-14 10:00:00']], false);
$confere('ENSAIO: credito novo e contado como novo', $rn['inserted'], 1);
$run('refund', [['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9578888888', 'issueDate' => '2026-01-10'], 'updatedAt' => '2026-12-14 10:00:00']], false);
$confere('ENSAIO: reembolso novo NAO foi gravado (MyISAM)', $n("SELECT COUNT(*) FROM furkapi_refunds_elegiveis WHERE ticket_number='9578888888'"), 0);

// --- reembolsos preservam estimated_credit
$ref = ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9570000001', 'issueDate' => '2026-01-10'], 'estimatedRefundValue' => '10,00', 'refundRequestStatus' => 'REQUESTED', 'updatedAt' => '2026-12-14 10:00:00'];
(new FurkiCycle\Refunds\RefundEligibleRepository($pdo))->upsert($ref, '12.34');
$ref['refundRequestStatus'] = 'PAID';
$run('refund', [$ref]);
$confere('reembolsos: status atualizado', $pdo->query('SELECT refund_request_status FROM furkapi_refunds_elegiveis')->fetchColumn(), 'PAID');
$confere('reembolsos: estimated_credit preservado', (string) $pdo->query('SELECT estimated_credit FROM furkapi_refunds_elegiveis')->fetchColumn(), '12.34');

// --- leitura em varias passagens quando a Furk repete itens entre paginas (leitor simulado, sem API)
foreach (['furkapi_sales'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
$pdo->exec('DROP TABLE IF EXISTS bi_insight');
$pdo->exec('CREATE TABLE bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))');
$venda = fn (int $i) => ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => sprintf('9570000%03d', $i), 'issueDate' => '2026-01-20'], 'ticketStatus' => 'ISSUED', 'updatedAt' => '2026-01-21 10:00:00'];
$respostas = [   // chamada => itens (a Furk "repete" 4,5 na pagina 2 e deixa 9,10 de fora na 1a leitura)
    1 => [[1, 2, 3, 4, 5], 2], 2 => [[4, 5, 6, 7, 8], 2],
    3 => [[7, 8, 9, 10, 1], 1],      // 2a leitura traz os que faltavam
    4 => [[1, 2, 3], 1],             // 3a leitura nao traz nada novo -> para
];
$chamadas = 0;
$leitor = function (array $cfg, string $dia, int $pagina, int $tam, string $modo) use (&$chamadas, $respostas, $venda): array {
    $chamadas++;
    [$ids, $tp] = $respostas[$chamadas] ?? [[], 1];
    return ['totalPages' => $tp, 'data' => array_map($venda, $ids)];
};
$bi = new FurkiCycle\BiInsight\BiInsightSyncService($env, $pdo, $pdo, [0]);
$svc2 = new IncrementalUpdateService($env, $pdo, $bi, $leitor);
$res = $svc2->runDay('2026-01-20', ['sales'], true, 0, null, IncrementalUpdateService::MODE_ISSUE_DATE);
$confere('passagens: as 10 vendas distintas foram gravadas (uniao das leituras)', $n('SELECT COUNT(*) FROM furkapi_sales'), 10);
$confere('passagens: 2 releituras (3 leituras no total)', $res['sales']['extra_passes'], 2);
$confere('passagens: parou quando nada novo veio (4 chamadas)', $chamadas, 4);
$confere('passagens: chaves unicas contadas', $res['sales']['unique_keys'], 10);
$confere('passagens: contou 10 novos (sem contar de novo as releituras)', $res['sales']['inserted'], 10);
$pdo->exec('DROP TABLE IF EXISTS bi_insight');
foreach (['furkapi_bilhetes_aereos', 'furkapi_bilhetes_segmentos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
echo "\nResultado: $ok OK, $bad FALHA(S)\n";
exit($bad === 0 ? 0 : 1);
