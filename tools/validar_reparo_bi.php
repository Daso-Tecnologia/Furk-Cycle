<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida a correcao da bi_insight pela tela Saude da base (pedido -> worker) e os textos/acoes do roteiro, contra o
 * banco de TESTE (.env.test), SEM API da Furk e sem o banco externo. Sobe o servidor embutido do PHP em 127.0.0.1 para
 * testar as rotas reais. Zera tabelas DO TESTE. Uso: php tools/validar_reparo_bi.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use Firebase\JWT\JWT;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\ImportGuard;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\ReparoBiService;
use FurkiCycle\Sync\RotinaExecucaoRepository;
use FurkiCycle\Sync\SaudeRecuperacao;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$prefixo = (string) $env->optional('LOCK_PREFIX');
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

// ---- textos e acoes (logica pura)
check('agendador: sinal recente = sem alerta', SaudeRecuperacao::agendador(['visto_em' => '2026-12-17 10:00:00', 'idade_min' => 2]) === null);
check('agendador: sinal velho = alerta com a hora', str_contains(SaudeRecuperacao::agendador(['visto_em' => '2026-12-17 10:00:00', 'idade_min' => 11])['alerta'], '17/12/2026 10:00'));
check('agendador: ocupado com atualizacao longa = sem alerta', SaudeRecuperacao::agendador(['visto_em' => '2026-12-17 10:00:00', 'idade_min' => 90], 1) === null);
check('agendador: nunca deu sinal = alerta', SaudeRecuperacao::agendador(null) !== null);
$job = ['estado' => 'COMPLETED', 'modo' => 'GRAVAR', 'origem_job_id' => null, 'de' => '2026-12-14', 'ate' => '2026-12-16', 'tabelas' => 'sales,dynamicstatus,credit,refund'];
$acao = fn (?array $j, int $erros = 0): ?string => SaudeRecuperacao::rotinaDiaria('2026-12-15', '2026-12-16', $j, $erros)['acao']['tipo'] ?? null;
check('rotina: sem atualizacao = botao', $acao(null) === 'recuperar_periodo');
check('rotina: periodo ja recuperado = sem botao', $acao($job) === null);
check('rotina: so ENSAIO nao conta como recuperado', $acao(['modo' => 'ENSAIO'] + $job) === 'recuperar_periodo');
check('rotina: so parte das tabelas nao conta', $acao(['tabelas' => 'sales'] + $job) === 'recuperar_periodo');
check('rotina: periodo menor nao conta', $acao(['ate' => '2026-12-15'] + $job) === 'recuperar_periodo');
check('rotina: recuperacao com leituras falhas manda para a tela', isset(SaudeRecuperacao::rotinaDiaria('2026-12-15', '2026-12-16', $job, 2)['link']));
check('rotina: em andamento = sem botao', $acao(['estado' => 'RUNNING'] + $job) === null);

// ---- preparo
$repo = new ReparoBiRepository($pdo);
$repo->ensureSchema();
(new AtualizaAlteracoesRepository($pdo))->ensureSchema();
$hist = new RotinaExecucaoRepository($pdo);
$hist->ensureTable();
$pdo->exec((string) file_get_contents($root . '/database/002_furkapi_bilhetes_aereos.sql'));   // validar_bi_insight_sync.php apaga esta tabela no fim
$pdo = MySqlConnection::create($env);   // o arquivo pode ter varios comandos: conexao nova
$pdo->exec('CREATE TABLE IF NOT EXISTS bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))');
foreach (['furkapi_bilhetes_aereos', 'furkapi_sales', 'furkapi_creditos_elegiveis', 'furkapi_refunds_elegiveis', 'bi_insight', 'furk_rotina_execucao', 'furk_reparo_bi', 'furk_agendador_sinal', 'furk_atualiza_dia', 'furk_atualiza_job',
    'furk_sync_rotina', 'furk_dynamic_status_job', 'furk_sales_job', 'furk_sync_job', 'furk_sync_continuo_job'] as $t) { $pdo->exec("DELETE FROM `$t`"); }

/** Insere na tabela preenchendo as colunas obrigatorias que nao interessam ao teste. */
$inserir = function (string $tabela, array $v) use ($pdo): void {
    foreach ($pdo->query("SHOW COLUMNS FROM `$tabela`")->fetchAll() as $c) {
        if (isset($v[$c['Field']]) || $c['Null'] === 'YES' || $c['Default'] !== null || str_contains((string) $c['Extra'], 'auto_increment')) { continue; }
        $v[$c['Field']] = preg_match('/int|decimal|float|double/i', $c['Type']) ? 0 : (preg_match('/date|time/i', $c['Type']) ? '2026-01-01' : (string) random_int(1, PHP_INT_MAX >> 8));
    }
    $pdo->prepare("INSERT INTO `$tabela` (`" . implode('`,`', array_keys($v)) . '`) VALUES (' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v));
};
$bi = fn (string $tkt, string $data, ?string $status, ?string $orig = null) => $pdo->prepare('INSERT INTO bi_insight (tkt_num, data_tkt, Status_Furkcycle, originalTicketNumber) VALUES (?, ?, ?, ?)')->execute([$tkt, $data, $status, $orig]);
$statusDe = fn (string $tkt) => $pdo->query("SELECT Status_Furkcycle FROM bi_insight WHERE tkt_num = " . $pdo->quote($tkt))->fetchColumn();

$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000001', 'issue_date' => '2025-01-10', 'ticket_status' => 'ISSUED']);
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000001', 'issue_date' => '2026-12-01', 'ticket_status' => 'REFUNDED']);
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000002', 'issue_date' => '2025-02-10', 'ticket_status' => 'ISSUED']);
$inserir('furkapi_bilhetes_aereos', ['ticket_number' => '9571000000003', 'issue_date' => '2026-12-01', 'ticket_status' => 'ISSUED']);
$inserir('furkapi_sales', ['ticket_number' => '9571000000003', 'issue_date' => '2026-12-01', 'original_ticket_number' => null]);
$inserir('furkapi_creditos_elegiveis', ['ticket_number' => '9571000000003', 'issue_date' => '2026-12-01', 'estimated_credit' => '10.50']);
$bi('1000000001', '2026-12-01', 'ISSUED');            // deve virar REFUNDED (vence a emissao mais recente)
$bi('1000000002', '2025-02-10', null);                // divergente ANTIGA (fora dos 90 dias da conferencia)
$bi('1000000003', '2026-12-01', 'ISSUED', '999');     // status certo; original deve ser limpo e credito preenchido
$bi('2000000009', '2026-12-01', 'SO_ERP');            // a Furk nao cobre: nao pode ser tocada

$checkbase = fn (int $n): array => ['gerado_em' => date('Y-m-d H:i:s'), 'dias' => 45, 'dias_bi' => 90, 'cobertura' => [], 'defasagem' => [], 'jobs' => [],
    'bi' => ['linhas' => 4, 'colunas' => ['Status_Furkcycle' => ['cobertas' => 3, 'divergentes' => $n]]],
    'alertas' => $n > 0 ? ["bi_insight.Status_Furkcycle: $n linha(s) diferem da Furk (a correção horária deve resolver na próxima hora)."] : [], 'status' => $n > 0 ? 'ATENCAO' : 'OK'];
$registrar = fn (string $tipo, int $erros, int $div) => $hist->record($tipo, date('Y-m-d H:i:s'), $erros, 5, [], $checkbase($div));
$conexaoBi = fn (): PDO => MySqlConnection::create($env);   // nunca o banco externo
$servico = fn (int $limite = 5000): ReparoBiService => new ReparoBiService($env, $pdo, $repo, $conexaoBi, $limite);

// ---- ciclo automatico
$registrar('completa', 0, 0);
check('sem divergencia: nada a fazer', $servico()->runCycle()['message'] === 'Nada a corrigir.' && $repo->latest() === null);
$registrar('bi', 0, 1);
$outra = MySqlConnection::create($env);
$outra->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . ImportGuard::ROTINA_DIARIA_LOCK]);
$r = $servico()->runCycle();
check('rotina diaria rodando: espera sem gravar', isset($r['aguardando']) && $repo->latest()['estado'] === 'QUEUED' && $statusDe('1000000001') === 'ISSUED' && (int) $repo->latest()['tentativas'] === 0);
$outra = null;
$r = $servico(2)->runCycle();
check('acima do limite: automatico nao grava e pede confirmacao', $r['estado'] === 'CONFIRMAR' && $statusDe('1000000001') === 'ISSUED');
$registrar('bi', 0, 1);
check('aguardando confirmacao: nao cria outro automatico', ($servico()->runCycle()['message'] ?? '') === 'Nada a corrigir.');
$servico()->solicitar(1);
$id = (int) $repo->latest()['id'];
$servico()->solicitar(1);
check('segundo clique nao duplica o pedido', (int) $repo->latest()['id'] === $id);
$r = $servico(2)->runCycle();
check('manual grava mesmo acima do limite; nada restante', $r['estado'] === 'COMPLETED' && $r['encontradas'] === 4 && $r['restantes'] === 0);
check('vence a emissao mais recente', $statusDe('1000000001') === 'REFUNDED');
check('corrige divergencia antiga', $statusDe('1000000002') === 'ISSUED');
$l = $pdo->query("SELECT * FROM bi_insight WHERE tkt_num = '1000000003'")->fetch();
check('limpa o original e preenche o credito', $l['originalTicketNumber'] === null && (float) $l['Valor_estimado_credito'] === 10.5);
check('linha sem dado da Furk intacta', $statusDe('2000000009') === 'SO_ERP');
check('nao repete para a mesma conferencia', ($servico()->runCycle()['message'] ?? '') === 'Nada a corrigir.');
$registrar('bi', 0, 1);
$pdo->exec("UPDATE bi_insight SET Status_Furkcycle = NULL WHERE tkt_num = '1000000001'");
$r = $servico()->runCycle();
check('conferencia nova com divergencia: corrige sozinho', $r['estado'] === 'COMPLETED' && $r['encontradas'] === 1 && $repo->latest()['origem'] === 'AUTO' && $statusDe('1000000001') === 'REFUNDED');

// ---- bi_insight em uso por outro processo (o ERP grava nela o tempo todo)
$pdo->exec("UPDATE bi_insight SET Status_Furkcycle = NULL WHERE tkt_num IN ('1000000001','1000000002')");
$erp = MySqlConnection::create($env);
$erp->beginTransaction();
$erp->exec("UPDATE bi_insight SET localizador = 'ERP' WHERE tkt_num = '1000000001'");
$servico()->solicitar(1);
$r = $servico()->runCycle();
$u = $repo->latest();
check('linha em uso: volta para a fila, sem erro nem tentativa contada', isset($r['aguardando']) && $u['estado'] === 'QUEUED' && $u['erro'] === null && (int) $u['tentativas'] === 0);
check('linha em uso: as livres ja foram corrigidas', $statusDe('1000000002') === 'ISSUED');
check('linha em uso: a tela diz que espera, sem botao', !isset(SaudeRecuperacao::bi(2, 1, $u)['item']['acao']) && str_contains(json_encode(SaudeRecuperacao::bi(2, 1, $u), JSON_UNESCAPED_UNICODE), 'em uso por outro processo'));
$pdo->exec("UPDATE furk_reparo_bi SET criado_em = DATE_SUB(NOW(), INTERVAL 61 MINUTE) ORDER BY id DESC LIMIT 1");
check('em uso ha mais de uma hora: desiste com ERROR claro', $servico()->runCycle()['estado'] === 'ERROR' && str_contains((string) $repo->latest()['erro'], 'em uso'));
$servico()->solicitar(1);
$servico()->runCycle();
$erp->commit();
$r = $servico()->runCycle();
check('linha liberada: conclui sozinho, sem novo pedido', $r['estado'] === 'COMPLETED' && $r['restantes'] === 0 && $statusDe('1000000001') === 'REFUNDED');
check('nao desfez a gravacao do outro processo', $pdo->query("SELECT localizador FROM bi_insight WHERE tkt_num = '1000000001'")->fetchColumn() === 'ERP');
$erp = null;

// ---- queda e erro
$servico()->solicitar(1);
$pdo->exec("UPDATE furk_reparo_bi SET estado = 'RUNNING', tentativas = 1 ORDER BY id DESC LIMIT 1");
check('worker caiu no meio: refaz', $servico()->runCycle()['estado'] === 'COMPLETED' && (int) $repo->latest()['tentativas'] === 2);
$servico()->solicitar(1);
$pdo->exec("UPDATE furk_reparo_bi SET estado = 'RUNNING', tentativas = 3 ORDER BY id DESC LIMIT 1");
check('tres quedas: para com ERROR', $servico()->runCycle()['estado'] === 'ERROR');
$servico()->solicitar(1);
$propagou = false;
try { (new ReparoBiService($env, $pdo, $repo, fn () => throw new RuntimeException('host-interno')))->runCycle(); } catch (RuntimeException) { $propagou = true; }
check('erro de conexao: registrado sem detalhe interno', $propagou && $repo->latest()['estado'] === 'ERROR' && !str_contains((string) $repo->latest()['erro'], 'host-interno'));
$trava = MySqlConnection::create($env);
$trava->prepare('SELECT GET_LOCK(?, 0)')->execute([$prefixo . 'furk_reparo_bi']);
check('dois workers: o segundo sai', str_contains($servico()->runCycle()['message'] ?? '', 'em execução'));
$trava = null;

// ---- rotas reais e worker (processos filhos com o ambiente de TESTE; credenciais externas anuladas)
$amb = getenv();
foreach (['MYSQL_HOST', 'MYSQL_PORT', 'MYSQL_DATABASE', 'MYSQL_USERNAME', 'MYSQL_PASSWORD', 'MYSQL_CHARSET', 'LOCK_PREFIX', 'JWT_SECRET', 'JWT_ISSUER', 'APP_TIMEZONE'] as $c) { $v = $env->optional($c); if ($v !== null) { $amb[$c] = $v; } }
foreach (['HOST' => 'MYSQL_HOST', 'PORT' => 'MYSQL_PORT', 'NAME' => 'MYSQL_DATABASE', 'USERNAME' => 'MYSQL_USERNAME', 'PASSWORD' => 'MYSQL_PASSWORD'] as $c => $origem) { $amb["FOREIGN_DB_$c"] = (string) $env->optional($origem, '3306'); }
foreach (['FURK_CLIENT_ID', 'FURK_CLIENT_SECRET', 'FURK_API_KEY', 'FURK_REFUND_CLIENT_ID', 'FURK_REFUND_CLIENT_SECRET', 'FURK_REFUND_API_KEY', 'GATE_DB_HOST', 'GATE_DB_USER', 'GATE_DB_PASSWORD'] as $c) { $amb[$c] = 'DESABILITADO'; }
$amb['SESSION_RECHECK_SECONDS'] = '0';
$usuarios = [];
$pdo->exec("DELETE FROM users WHERE email LIKE 'reparo-%@teste.invalid'");
foreach (['ADMIN', 'OPERATOR'] as $perfil) {   // usuarios ficticios, apagados no fim
    $inserir('users', ['name' => "Teste $perfil", 'email' => 'reparo-' . strtolower($perfil) . '@teste.invalid', 'role' => $perfil, 'is_active' => 1]);
    $usuarios[$perfil] = $pdo->lastInsertId();
}
$porta = 8107;
$nulo = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$porta", '-t', 'public', 'public/router.php'], [1 => $nulo, 2 => $nulo], $p, $root, $amb);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $porta, $e1, $e2, 0.2); $i++) { usleep(100000); }
$http = function (string $metodo, string $rota, ?string $perfil) use ($porta, $env, $usuarios): array {
    $h = ['Content-Type: application/json'];
    if ($perfil !== null) { $h[] = 'Authorization: Bearer ' . JWT::encode(['sub' => (string) $usuarios[$perfil], 'role' => $perfil, 'iss' => $env->required('JWT_ISSUER'), 'exp' => time() + 600], $env->required('JWT_SECRET'), 'HS256'); }
    $c = curl_init("http://127.0.0.1:$porta$rota");
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => $metodo === 'POST' ? '{}' : null]);
    $corpo = (string) curl_exec($c);
    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($corpo, true) ?? []];
};
$worker = function () use ($root, $amb, $nulo, $repo): int {
    // A segunda leitura do D-1 (13h-21h) usaria a Furk REAL (endereco e chave vem do .env da raiz): marca-a como feita hoje.
    $repo->sinalizar(\FurkiCycle\Sync\SegundaLeituraD1::SINAL);
    $w = proc_open([PHP_BINARY, 'worker/agendador_worker.php'], [1 => $nulo, 2 => $nulo], $p, $root, $amb);
    return proc_close($w);
};
try {
    check('rota: GET recusado (405)', $http('GET', '/api/cycle/saude/reparo.php', null)[0] === 405);
    check('rota: sem login (401)', $http('POST', '/api/cycle/saude/reparo.php', null)[0] === 401);
    check('rota: perfil sem permissao (403)', $http('POST', '/api/cycle/saude/reparo.php', 'OPERATOR')[0] === 403);
    $pdo->exec('DELETE FROM furk_reparo_bi');
    $registrar('completa', 1, 1);
    $pdo->exec("UPDATE bi_insight SET Status_Furkcycle = NULL WHERE tkt_num = '1000000001'");
    [$cod, $s] = $http('GET', '/api/cycle/saude/base.php', 'ADMIN');
    $tipos = array_column(array_column($s['recuperacao'] ?? [], 'acao'), 'tipo');
    check('tela: 200 com os dois botoes', $cod === 200 && in_array('corrigir_bi', $tipos, true) && in_array('recuperar_periodo', $tipos, true) && $s['pode_agir'] === true);
    check('tela: avisa que o agendador nunca rodou', str_contains(implode(' ', $s['criticos'] ?? []), 'agendador'));
    $texto = json_encode($s['recuperacao'] ?? [], JSON_UNESCAPED_UNICODE);
    check('tela: nenhum comando, PowerShell ou servidor interno', preg_match('/PowerShell|SERVIDOR_INTERNO|rotina_diaria\.php|atualizar_incremental/', (string) $texto) === 0 && array_filter(array_column($s['recuperacao'], 'comando')) === []);
    check('rota: ADMIN registra o pedido', $http('POST', '/api/cycle/saude/reparo.php', 'ADMIN')[1]['success'] === true && $repo->latest()['origem'] === 'MANUAL');
    check('worker do projeto termina sem falha', $worker() === 0);
    check('worker corrigiu a bi_insight', $statusDe('1000000001') === 'REFUNDED' && $repo->latest()['estado'] === 'COMPLETED');
    [, $s] = $http('GET', '/api/cycle/saude/base.php', 'ADMIN');
    $alertas = implode(' ', $s['alertas'] ?? []);
    check('tela: alertas da bi_insight e do agendador sumiram', !str_contains($alertas, 'bi_insight.') && !str_contains($alertas, 'agendador') && $s['bi_corrigida_em'] !== null);
    check('tela: alerta da rotina continua', str_contains($alertas, 'terminou com erro'));
} finally {
    $pdo->exec("DELETE FROM users WHERE email LIKE 'reparo-%@teste.invalid'");
    proc_terminate($srv);
}

echo "\n" . ($fail === 0 ? 'TUDO OK' : "$fail FALHA(S)") . PHP_EOL;
exit($fail > 0 ? 1 : 0);
