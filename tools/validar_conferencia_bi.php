<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida a conferencia COMPLETA diaria da bi_insight (ConferenciaBiCompleta) junto com a correcao automatica
 * (ReparoBiService), contra o banco de TESTE (.env.test), SEM API da Furk e sem o banco externo.
 * Zera tabelas DO TESTE. Uso: php tools/validar_conferencia_bi.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\ConferenciaBiCompleta;
use FurkiCycle\Sync\ImportGuard;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\ReparoBiService;
use FurkiCycle\Sync\RotinaExecucaoRepository;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$prefixo = (string) $env->optional('LOCK_PREFIX');
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

// ---- preparo (mesmo esquema de validar_reparo_bi.php)
$repo = new ReparoBiRepository($pdo);
$repo->ensureSchema();
$hist = new RotinaExecucaoRepository($pdo);
$hist->ensureTable();
$pdo->exec((string) file_get_contents($root . '/database/002_furkapi_bilhetes_aereos.sql'));
$pdo = MySqlConnection::create($env);
$repo = new ReparoBiRepository($pdo);
$pdo->exec('CREATE TABLE IF NOT EXISTS bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))');
foreach (['furkapi_bilhetes_aereos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis', 'bi_insight', 'furk_rotina_execucao', 'furk_reparo_bi', 'furk_agendador_sinal',
    'furk_sync_rotina', 'furk_dynamic_status_job', 'furk_sales_job', 'furk_sync_job', 'furk_sync_continuo_job'] as $t) { $pdo->exec("DELETE FROM `$t`"); }

$inserir = function (string $tabela, array $v) use ($pdo): void {
    foreach ($pdo->query("SHOW COLUMNS FROM `$tabela`")->fetchAll() as $c) {
        if (isset($v[$c['Field']]) || $c['Null'] === 'YES' || $c['Default'] !== null || str_contains((string) $c['Extra'], 'auto_increment')) { continue; }
        $v[$c['Field']] = preg_match('/int|decimal|float|double/i', $c['Type']) ? 0 : (preg_match('/date|time/i', $c['Type']) ? '2026-01-01' : (string) random_int(1, PHP_INT_MAX >> 8));
    }
    $pdo->prepare("INSERT INTO `$tabela` (`" . implode('`,`', array_keys($v)) . '`) VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
};
$statusDe = fn (string $tkt) => $pdo->query('SELECT Status_Furkcycle FROM bi_insight WHERE tkt_num = ' . $pdo->quote($tkt))->fetchColumn();
$checkbase = fn (int $n): array => ['gerado_em' => date('Y-m-d H:i:s'), 'dias' => 45, 'dias_bi' => 90, 'cobertura' => [], 'defasagem' => [], 'jobs' => [],
    'bi' => ['linhas' => 2, 'colunas' => ['Status_Furkcycle' => ['cobertas' => 2, 'divergentes' => $n]]], 'alertas' => [], 'status' => $n > 0 ? 'ATENCAO' : 'OK'];
$conexaoBi = fn (): PDO => MySqlConnection::create($env);   // nunca o banco externo
$conferencia = fn (int $hora = 0): ConferenciaBiCompleta => new ConferenciaBiCompleta($env, $pdo, $repo, $conexaoBi, $hora);
$reparo = fn (int $limite = 5000): ReparoBiService => new ReparoBiService($env, $pdo, $repo, $conexaoBi, $limite);
$feitaHoje = fn (): bool => ($s = $repo->sinal(ConferenciaBiCompleta::SINAL)) !== null && substr($s['visto_em'], 0, 10) === (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
$zerarDia = fn () => $pdo->exec("DELETE FROM furk_agendador_sinal WHERE nome = '" . ConferenciaBiCompleta::SINAL . "'");

// Um bilhete de MARCO (fora dos 90 dias) que a Furk alterou e cuja gravacao na bi_insight falhou; e um recente certo.
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000001', 'issue_date' => '2026-03-25', 'ticket_status' => 'REFUNDED']);
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000002', 'issue_date' => '2026-12-10', 'ticket_status' => 'ISSUED']);
$pdo->prepare('INSERT INTO bi_insight (tkt_num, data_tkt, Status_Furkcycle) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)')
    ->execute(['1000000001', '2026-03-25', 'ISSUED', '1000000002', '2026-12-10', 'ISSUED', '2000000009', '2026-03-25', 'SO_ERP']);
$hist->record('completa', date('Y-m-d H:i:s'), 0, 5, [], $checkbase(0));   // o CheckBase (90 dias) nao ve a de marco

// ---- a lacuna que motivou o componente
check('antes: a correcao automatica sozinha nao ve a divergencia de marco', ($reparo()->runCycle()['message'] ?? '') === 'Nada a corrigir.' && $statusDe('1000000001') === 'ISSUED');

// ---- horario
check('antes da hora: nao confere', str_contains($conferencia(25)->runCycle()['message'] ?? '', 'fora do horário') && !$feitaHoje());

// ---- outras cargas e fila
$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . ImportGuard::ROTINA_DIARIA_LOCK]);
$r = $conferencia()->runCycle();
check('rotina diaria rodando: espera, sem pedido e sem marcar o dia', isset($r['aguardando']) && $repo->latest() === null && !$feitaHoje());
$outra = null;
$trava = MySqlConnection::create($env);
$trava->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . 'furk_conferencia_bi']);
check('duas ao mesmo tempo: a segunda sai', str_contains($conferencia()->runCycle()['message'] ?? '', 'em execução'));
$trava = null;
$repo->create('MANUAL', 0, 1);
$r = $conferencia()->runCycle();
check('correcao ja na fila: espera, sem duplicar', isset($r['aguardando']) && (int) $pdo->query('SELECT COUNT(*) FROM furk_reparo_bi')->fetchColumn() === 1 && !$feitaHoje());
$pdo->exec('DELETE FROM furk_reparo_bi');

// ---- o caminho principal
$r = $conferencia()->runCycle();
check('acha a divergencia de marco e cria pedido AUTO', $r['encontradas'] === 1 && $r['pedido'] !== null && $repo->latest()['origem'] === 'AUTO' && $repo->latest()['estado'] === 'QUEUED');
check('a conferencia nao grava na bi_insight', $statusDe('1000000001') === 'ISSUED');
check('marca o dia como feito', $feitaHoje());
$r = $reparo()->runCycle();
check('a correcao automatica processa o pedido e corrige marco', ($r['estado'] ?? '') === 'COMPLETED' && $r['restantes'] === 0 && $statusDe('1000000001') === 'REFUNDED');
check('linha sem dado da Furk intacta', $statusDe('2000000009') === 'SO_ERP');
check('mesmo dia: nao confere de novo', str_contains($conferencia()->runCycle()['message'] ?? '', 'já feita hoje'));
check('a correcao automatica nao repete', ($reparo()->runCycle()['message'] ?? '') === 'Nada a corrigir.');

// ---- dia seguinte sem divergencia
$zerarDia();
$r = $conferencia()->runCycle();
check('sem divergencia: marca o dia e nao cria pedido', $r['encontradas'] === 0 && $r['pedido'] === null && $feitaHoje() && $repo->latest()['estado'] === 'COMPLETED');

// ---- volume anormal: respeita o limite que pede confirmacao
$zerarDia();
$pdo->exec("UPDATE bi_insight SET Status_Furkcycle = NULL WHERE tkt_num IN ('1000000001','1000000002')");
$conferencia()->runCycle();
$r = $reparo(1)->runCycle();
check('acima do limite: pede confirmacao, nao grava', ($r['estado'] ?? '') === 'CONFIRMAR' && $statusDe('1000000001') === null);
$zerarDia();
$antes = (int) $pdo->query('SELECT COUNT(*) FROM furk_reparo_bi')->fetchColumn();
$conferencia()->runCycle();
check('aguardando confirmacao: nao empilha pedido, marca o dia', (int) $pdo->query('SELECT COUNT(*) FROM furk_reparo_bi')->fetchColumn() === $antes && $feitaHoje());

// ---- falha de conexao com a bi_insight: nao marca o dia (tenta no minuto seguinte)
$zerarDia();
$pdo->exec('DELETE FROM furk_reparo_bi');
$propagou = false;
try { (new ConferenciaBiCompleta($env, $pdo, $repo, fn () => throw new RuntimeException('sem conexao'), 0))->runCycle(); } catch (RuntimeException) { $propagou = true; }
check('erro de conexao: propaga para o log e nao marca o dia', $propagou && !$feitaHoje() && $repo->latest() === null);
check('trava liberada depois do erro', ($conferencia()->runCycle()['encontradas'] ?? null) === 2);

// ---- regra do registro vigente (Furk, 22/12/2026): vale o updated_at mais recente, nao a maior emissao
$zerarDia();
$pdo->exec('DELETE FROM furk_reparo_bi');
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000005', 'issue_date' => '2026-02-10', 'ticket_status' => 'REFUNDED', 'updated_at' => '2026-12-20']);
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000005', 'issue_date' => '2026-02-15', 'ticket_status' => 'ISSUED', 'updated_at' => '2026-03-01']);
$pdo->prepare('INSERT INTO bi_insight (tkt_num, data_tkt, Status_Furkcycle) VALUES (?, ?, ?)')->execute(['1000000005', '2026-02-15', 'ISSUED']);
$conferencia()->runCycle();
$reparo()->runCycle();
check('vigente = updated_at mais recente (emissao mais antiga)', $statusDe('1000000005') === 'REFUNDED');
$pdo->exec("UPDATE furkapi_bilhetes_aereos SET updated_at = '2026-12-20' WHERE ticket_number = '9571000000005'");
$zerarDia();
$conferencia()->runCycle();
$reparo()->runCycle();
check('empate no updated_at: vence a maior emissao', $statusDe('1000000005') === 'ISSUED');

echo "\n" . ($fail === 0 ? 'TUDO OK' : "$fail FALHA(S)") . PHP_EOL;
exit($fail > 0 ? 1 : 0);
