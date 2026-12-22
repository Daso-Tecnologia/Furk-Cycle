<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida a SEGUNDA LEITURA do dia anterior (SegundaLeituraD1) contra o banco de TESTE (.env.test), SEM a API da Furk
 * (leitor simulado) e sem o banco externo (a bi_insight do teste fica no proprio banco de TESTE).
 * Zera tabelas DO TESTE. Uso: php tools/validar_segunda_leitura_d1.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\BiInsight\BiInsightSyncService;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\ImportGuard;
use FurkiCycle\Sync\IncrementalUpdateService;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\SegundaLeituraD1;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$prefixo = (string) ($env->optional('LOCK_PREFIX') ?? '');
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

// ---- preparo
$repo = new ReparoBiRepository($pdo);
$repo->ensureSchema();
$pdo->exec('CREATE TABLE IF NOT EXISTS bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))');
foreach (['furkapi_bilhetes_aereos', 'furkapi_bilhetes_segmentos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis', 'bi_insight', 'furk_agendador_sinal',
    'furk_sync_rotina', 'furk_dynamic_status_job', 'furk_sales_job', 'furk_sync_job', 'furk_sync_continuo_job'] as $t) { $pdo->exec("DELETE FROM `$t`"); }
$hoje = (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
$ontem = (string) $pdo->query('SELECT DATE_SUB(CURDATE(), INTERVAL 1 DAY)')->fetchColumn();
$n = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();

// a bi_insight mostra o bilhete de ontem ainda como ISSUED; a Furk publicou depois o NO_SHOW
$pdo->prepare('INSERT INTO bi_insight (tkt_num, data_tkt, Status_Furkcycle) VALUES (?, ?, ?)')->execute(['1000000003', $ontem, 'ISSUED']);

// leitor simulado: registra cada chamada; $falhar = true faz a Furk falhar
$chamadas = [];
$falhar = false;
$fetcher = function (array $cfg, string $dia, int $page, int $size, string $mode) use (&$chamadas, &$falhar, $ontem, $hoje): array {
    $tabela = str_contains($cfg['url'], 'SALES') ? 'sales' : (str_contains($cfg['url'], 'CREDITS') ? 'credit' : (str_contains($cfg['url'], 'REFUND') ? 'refund' : 'dynamicstatus'));
    $chamadas[] = "$tabela|$dia|$mode";
    if ($falhar) { throw new RuntimeException('Furk indisponivel (simulado).'); }
    $items = [];
    if ($dia === $ontem && $tabela === 'dynamicstatus') {
        $items[] = ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9571000000003', 'locatorCode' => 'TSTD1A', 'transactionType' => 'TKT', 'issueDate' => $ontem], 'ticketStatus' => 'NO_SHOW', 'updatedAt' => "$hoje 10:00:00"];
    }
    if ($dia === $ontem && $tabela === 'sales') {
        $items[] = ['ticketID' => ['airlineCode' => '957', 'ticketNumber' => '9571000000004', 'issueDate' => $ontem], 'ticketStatus' => 'ISSUED', 'updatedAt' => "$hoje 10:00:00"];
    }

    return ['data' => $items, 'totalPages' => 1];
};
$bi = new BiInsightSyncService($env, $pdo, $pdo);   // nunca o banco externo
$leitura = fn (int $hora = 0, int $fim = 24): SegundaLeituraD1 => new SegundaLeituraD1($env, $pdo, $repo, $fetcher, $bi, null, $hora, $fim);
$feitaHoje = fn (): bool => ($s = $repo->sinal(SegundaLeituraD1::SINAL)) !== null && substr($s['visto_em'], 0, 10) === $hoje;
$livre = function (string $nome) use ($env, $prefixo): bool {
    $c = MySqlConnection::create($env);
    $q = $c->prepare('SELECT GET_LOCK(?, 0)');
    $q->execute([$prefixo . $nome]);
    $ok = (int) $q->fetchColumn() === 1;
    $c->prepare('SELECT RELEASE_LOCK(?)')->execute([$prefixo . $nome]);

    return $ok;
};

// ---- horario
check('antes da hora: nao le', str_contains($leitura(25)->runCycle()['message'] ?? '', 'fora do horário') && $chamadas === [] && !$feitaHoje());
check('depois do fim da janela: nao le', str_contains($leitura(0, 0)->runCycle()['message'] ?? '', 'fora do horário') && $chamadas === []);

// ---- outras cargas e travas
$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . ImportGuard::ROTINA_DIARIA_LOCK]);
$r = $leitura()->runCycle();
check('rotina diaria rodando: espera, sem ler e sem marcar o dia', isset($r['aguardando']) && $chamadas === [] && !$feitaHoje());
$outra = null;

$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . 'furk_incremental']);
$r = $leitura()->runCycle();
check('incremental/atualizacao por alteracoes rodando: espera, sem ler', ($r['aguardando'] ?? '') === 'rotina diária ou incremental em andamento' && $chamadas === [] && !$feitaHoje());
$outra = null;

$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . 'furk_carga_manual']);
$r = $leitura()->runCycle();
check('leitura pela tela em andamento: espera, sem ler', str_contains((string) ($r['aguardando'] ?? ''), 'Leitura manual') && $chamadas === [] && !$feitaHoje());
$outra = null;

$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . 'furk_segunda_leitura_d1']);
check('duas ao mesmo tempo: a segunda sai', str_contains($leitura()->runCycle()['message'] ?? '', 'em execução') && $chamadas === []);
$outra = null;

// ---- leitura normal
$r = $leitura()->runCycle();
sort($chamadas);
check('le so ontem, so vendas e status, pela EMISSAO', $chamadas === ["dynamicstatus|$ontem|" . IncrementalUpdateService::MODE_ISSUE_DATE, "sales|$ontem|" . IncrementalUpdateService::MODE_ISSUE_DATE]);
check('resultado sem erro e com o dia de ontem', ($r['dia'] ?? '') === $ontem && ($r['erros'] ?? -1) === 0);
check('grava o status publicado depois', $pdo->query("SELECT ticket_status FROM furkapi_bilhetes_aereos WHERE ticket_number = '9571000000003'")->fetchColumn() === 'NO_SHOW');
check('grava a venda nova', $n("SELECT COUNT(*) FROM furkapi_sales WHERE ticket_number = '9571000000004'") === 1);
check('atualiza a bi_insight do bilhete tocado', $pdo->query("SELECT Status_Furkcycle FROM bi_insight WHERE tkt_num = '1000000003'")->fetchColumn() === 'NO_SHOW');
check('marca o dia como feito', $feitaHoje());
check('solta as travas (incremental, leitura manual e a propria)', $livre('furk_incremental') && $livre('furk_carga_manual') && $livre('furk_segunda_leitura_d1'));

$chamadas = [];
check('ja feita hoje: nao le de novo', str_contains($leitura()->runCycle()['message'] ?? '', 'já feita hoje') && $chamadas === []);

// ---- falha da Furk: nao marca o dia, espera o intervalo e tenta de novo
$pdo->exec("DELETE FROM furk_agendador_sinal WHERE nome LIKE 'segunda_leitura_d1%'");
$falhar = true;
$r = $leitura()->runCycle();
check('Furk falhou: conta o erro e nao marca o dia', ($r['erros'] ?? 0) > 0 && !$feitaHoje() && $repo->sinal(SegundaLeituraD1::SINAL_TENTATIVA) !== null);
check('Furk falhou: solta as travas', $livre('furk_incremental') && $livre('furk_carga_manual') && $livre('furk_segunda_leitura_d1'));
$chamadas = [];
$falhar = false;
check('logo depois da falha: espera o intervalo, sem ler', str_contains($leitura()->runCycle()['message'] ?? '', 'nova tentativa') && $chamadas === []);
$pdo->prepare('UPDATE furk_agendador_sinal SET visto_em = NOW() - INTERVAL ? MINUTE WHERE nome = ?')->execute([SegundaLeituraD1::INTERVALO_MIN + 1, SegundaLeituraD1::SINAL_TENTATIVA]);
$r = $leitura()->runCycle();
check('passado o intervalo: tenta de novo e conclui', ($r['erros'] ?? -1) === 0 && $chamadas !== [] && $feitaHoje());

// ---- idempotente
$antes = [$n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), $n('SELECT COUNT(*) FROM furkapi_sales')];
check('repetir a leitura nao duplica nada', [$n('SELECT COUNT(*) FROM furkapi_bilhetes_aereos'), $n('SELECT COUNT(*) FROM furkapi_sales')] === [1, 1] && $antes === [1, 1]);

// ---- o agendador real carrega a etapa (sintaxe e uso)
$fonte = (string) file_get_contents($root . '/worker/agendador_worker.php');
check('agendador: etapa segunda_leitura_d1 ligada', str_contains($fonte, "'segunda_leitura_d1'") && str_contains($fonte, 'use FurkiCycle\Sync\SegundaLeituraD1;'));

echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
