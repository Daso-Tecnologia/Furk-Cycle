<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida o PRAZO MAXIMO da sessao (22/12/2026): o login grava a hora do login (auth_time) no token e a renovacao
 * (api/auth/refresh.php) recusa depois de SESSION_MAX_SECONDS (padrao 12 h). Sobe o servidor embutido do PHP em
 * 127.0.0.1 com o banco de TESTE (.env.test) e chama as rotas reais. Usuario ficticio, com senha aleatoria gerada aqui
 * e apagado no fim. Credenciais externas anuladas. Uso: php tools/validar_sessao_prazo.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use FurkiCycle\Database\MySqlConnection;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n\n";
$pdo = MySqlConnection::create($env);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }

$segredo = $env->required('JWT_SECRET');
$emissor = $env->required('JWT_ISSUER');
$email = 'sessao-prazo@teste.invalid';
$senha = bin2hex(random_bytes(12));   // so existe durante o teste
$pdo->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
$colunas = ['name' => 'Teste Sessao', 'email' => $email, 'role' => 'ADMIN', 'is_active' => 1, 'password_hash' => password_hash($senha, PASSWORD_DEFAULT)];
foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC) as $c) {
    if (isset($colunas[$c['Field']]) || $c['Null'] === 'YES' || $c['Default'] !== null || str_contains((string) $c['Extra'], 'auto_increment')) { continue; }
    $colunas[$c['Field']] = preg_match('/int|decimal/i', $c['Type']) ? 0 : (preg_match('/date|time/i', $c['Type']) ? date('Y-m-d H:i:s') : 'x');
}
$pdo->prepare('INSERT INTO users (`' . implode('`,`', array_keys($colunas)) . '`) VALUES (' . implode(',', array_fill(0, count($colunas), '?')) . ')')->execute(array_values($colunas));
$id = (string) $pdo->lastInsertId();

$token = fn (array $extra): string => JWT::encode(['sub' => $id, 'role' => 'ADMIN', 'iss' => $emissor, 'exp' => time() + 600] + $extra, $segredo, 'HS256');
$ler = fn (string $t): array => (array) JWT::decode($t, new Key($segredo, 'HS256'));

$amb = getenv();
foreach (['MYSQL_HOST', 'MYSQL_PORT', 'MYSQL_DATABASE', 'MYSQL_USERNAME', 'MYSQL_PASSWORD', 'MYSQL_CHARSET', 'LOCK_PREFIX', 'JWT_SECRET', 'JWT_ISSUER', 'APP_TIMEZONE'] as $c) { $v = $env->optional($c); if ($v !== null) { $amb[$c] = $v; } }
foreach (['FURK_CLIENT_ID', 'FURK_CLIENT_SECRET', 'FURK_API_KEY', 'FURK_REFUND_CLIENT_ID', 'FURK_REFUND_CLIENT_SECRET', 'FURK_REFUND_API_KEY', 'GATE_DB_HOST', 'GATE_DB_USER', 'GATE_DB_PASSWORD'] as $c) { $amb[$c] = 'DESABILITADO'; }
$amb['SESSION_RECHECK_SECONDS'] = '0';
$nulo = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$servidores = [];
$subir = function (int $porta, array $extra = []) use ($root, $amb, $nulo, &$servidores): void {
    $servidores[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:$porta", '-t', 'public', 'public/router.php'], [1 => $nulo, 2 => $nulo], $p, $root, $extra + $amb);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $porta, $e1, $e2, 0.2); $i++) { usleep(100000); }
};
$post = function (int $porta, string $rota, ?string $bearer, array $corpo = []): array {
    $h = ['Content-Type: application/json'];
    if ($bearer !== null) { $h[] = 'Authorization: Bearer ' . $bearer; }
    $c = curl_init("http://127.0.0.1:$porta$rota");
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode($corpo)]);
    $resposta = (string) curl_exec($c);

    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($resposta, true) ?? []];
};

$porta = 8108;
$portaCurta = 8109;
try {
    $subir($porta);
    $subir($portaCurta, ['SESSION_MAX_SECONDS' => '700']);

    // ---- login grava a hora do login
    $antes = time();
    [$cod, $r] = $post($porta, '/api/auth/login.php', null, ['email' => $email, 'senha' => $senha]);
    $c = $cod === 200 ? $ler((string) $r['token']) : [];
    check('login: 200 e o token traz auth_time (hora do login)', $cod === 200 && isset($c['auth_time']) && $c['auth_time'] >= $antes && $c['auth_time'] <= time());

    // ---- renovacao dentro do prazo mantem a hora do login
    $hora = time() - 3600;
    [$cod, $r] = $post($porta, '/api/auth/refresh.php', $token(['auth_time' => $hora]));
    check('renovacao 1 h depois do login: 200 e mantem a hora do login', $cod === 200 && ($ler((string) $r['token'])['auth_time'] ?? null) === $hora);

    // ---- depois do prazo maximo (12 h): recusa com 401
    [$cod, $r] = $post($porta, '/api/auth/refresh.php', $token(['auth_time' => time() - 43201]));
    check('renovacao depois de 12 h: 401 com aviso de limite de horas', $cod === 401 && str_contains((string) ($r['message'] ?? ''), 'limite de horas'));
    [$cod] = $post($porta, '/api/auth/refresh.php', $token(['auth_time' => time() - 43000]));
    check('renovacao pouco antes de 12 h: ainda renova', $cod === 200);

    // ---- token antigo (sem auth_time): ninguem e derrubado no deploy; o prazo comeca a contar
    $antes = time();
    [$cod, $r] = $post($porta, '/api/auth/refresh.php', $token([]));
    check('token emitido antes da regra: renova e passa a contar o prazo', $cod === 200 && ($ler((string) $r['token'])['auth_time'] ?? 0) >= $antes);

    // ---- SESSION_MAX_SECONDS no ambiente muda o prazo
    [$cod] = $post($portaCurta, '/api/auth/refresh.php', $token(['auth_time' => time() - 800]));
    check('SESSION_MAX_SECONDS=700: 800 s depois do login recusa', $cod === 401);
    [$cod] = $post($portaCurta, '/api/auth/refresh.php', $token(['auth_time' => time() - 300]));
    check('SESSION_MAX_SECONDS=700: 300 s depois do login renova', $cod === 200);

    // ---- o que ja existia continua
    [$cod] = $post($porta, '/api/auth/refresh.php', JWT::encode(['sub' => $id, 'role' => 'ADMIN', 'iss' => $emissor, 'exp' => time() - 10, 'auth_time' => time()], $segredo, 'HS256'));
    check('token expirado continua recusado (401)', $cod === 401);
    $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$id]);
    [$cod] = $post($porta, '/api/auth/refresh.php', $token(['auth_time' => time()]));
    check('usuario desativado continua sem renovar (401)', $cod === 401);
} finally {
    foreach ($servidores as $s) { proc_terminate($s); }
    $pdo->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
}

echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
