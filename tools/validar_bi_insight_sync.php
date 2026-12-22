<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/*
 * Valida o BiInsightSyncService (vencedor pela TABELA INTEIRA, não só pela faixa) num MySQL de TESTE.
 * Cria/zera tabelas furkapi_bilhetes_aereos e bi_insight DENTRO do banco de teste (trava: "test" no nome).
 * Uso: php tools/validar_bi_insight_sync.php [C:\caminho\.env.test]
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/_teste_banco.php';

use FurkiCycle\BiInsight\BiInsightSyncService;
use FurkiCycle\Database\MySqlConnection;

[$env, $banco] = carregarEnvTeste($root, $argv[1] ?? null);
echo "Banco de TESTE: {$banco}\n";
$pdo = MySqlConnection::create($env);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec('DROP TABLE IF EXISTS bi_insight');
$pdo->exec('DROP TABLE IF EXISTS furkapi_bilhetes_aereos');
$pdo->exec('CREATE TABLE furkapi_bilhetes_aereos (id BIGINT AUTO_INCREMENT PRIMARY KEY, airline_code VARCHAR(10) NULL, ticket_number VARCHAR(50) NOT NULL, locator_code VARCHAR(50) NULL, ticket_status VARCHAR(50) NULL, issue_date DATE NULL, updated_at DATETIME NULL)');
$pdo->exec('CREATE TABLE bi_insight (tkt_num VARCHAR(10), localizador VARCHAR(25), data_tkt DATETIME, Status_Furkcycle VARCHAR(50) NULL, Valor_estimado_reembolso DECIMAL(10,2) NULL, Valor_estimado_credito DECIMAL(10,2) NULL, originalTicketNumber VARCHAR(50) NULL, KEY (tkt_num))');

$ins = $pdo->prepare('INSERT INTO furkapi_bilhetes_aereos (airline_code, ticket_number, locator_code, ticket_status, issue_date) VALUES (?,?,?,?,?)');
// A: emissão antiga (jan, ISSUED) e nova (mar, NO_SHOW) -> vencedor NO_SHOW mesmo sincronizando só janeiro
$ins->execute(['957', '9572300000001', 'AAAAAA', 'ISSUED', '2026-01-10']);
$ins->execute(['957', '9572300000001', 'AAAAAA', 'NO_SHOW', '2026-03-10']);
// B: só janeiro
$ins->execute(['957', '9572300000002', 'BBBBBB', 'ISSUED', '2026-01-12']);
// C: só março (fora do período sincronizado) -> não pode ser tocado
$ins->execute(['957', '9572300000003', 'CCCCCC', 'REFUNDED', '2026-03-15']);
$bi = $pdo->prepare('INSERT INTO bi_insight (tkt_num, localizador, data_tkt, Status_Furkcycle) VALUES (?,?,?,?)');
$bi->execute(['2300000001', 'AAAAAA', '2026-01-10', null]);
$bi->execute(['2300000002', 'BBBBBB', '2026-01-12', null]);
$bi->execute(['2300000003', 'CCCCCC', '2026-03-15', 'VELHO']);

$svc = new BiInsightSyncService($env, $pdo, $pdo);
$svc->sync('furkapi_bilhetes_aereos', '2026-01-01', '2026-01-31');
$st = fn (string $k) => $pdo->query("SELECT Status_Furkcycle s FROM bi_insight WHERE tkt_num = '$k'")->fetchColumn();
$ok = 0; $falhas = 0;
$confere = function (string $nome, $obtido, $esperado) use (&$ok, &$falhas): void {
    $bom = $obtido === $esperado; $bom ? $ok++ : $falhas++;
    echo ($bom ? 'OK   ' : 'FALHA') . " $nome (obtido=" . var_export($obtido, true) . ")\n";
};
$confere('A: período antigo NÃO sobrescreve a emissão mais recente', $st('2300000001'), 'NO_SHOW');
$confere('B: chave só do período recebe o status', $st('2300000002'), 'ISSUED');
$confere('C: chave fora do período não é tocada', $st('2300000003'), 'VELHO');
$svc->sync('furkapi_bilhetes_aereos', '2026-03-01', '2026-03-31');
$confere('A após sincronizar março: continua NO_SHOW', $st('2300000001'), 'NO_SHOW');
$confere('C após sincronizar março: recebe REFUNDED', $st('2300000003'), 'REFUNDED');
$svc->sync('furkapi_bilhetes_aereos');
$confere('sem período: mesmo resultado para A', $st('2300000001'), 'NO_SHOW');

// syncKeys: só os bilhetes informados são tocados
$pdo->exec("UPDATE bi_insight SET Status_Furkcycle = 'VELHO'");
$svc->syncKeys('furkapi_bilhetes_aereos', ['9572300000001']);
$confere('syncKeys: bilhete informado (com prefixo IATA) é atualizado', $st('2300000001'), 'NO_SHOW');
$confere('syncKeys: bilhete NÃO informado não é tocado', $st('2300000002'), 'VELHO');
$confere('syncKeys: lista vazia não faz nada', $svc->syncKeys('furkapi_bilhetes_aereos', [])['keys'], 0);

// nova tentativa em deadlock/timeout: um PDO que falha 2x no UPDATE com 1205 e depois funciona
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $env->required('MYSQL_HOST'), $env->int('MYSQL_PORT', 3306), $env->required('MYSQL_DATABASE'));
$flaky = new class($dsn, $env->required('MYSQL_USERNAME'), $env->required('MYSQL_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public int $falhas = 2;
    public function exec(string $statement): int|false
    {
        if ($this->falhas > 0 && str_starts_with(ltrim($statement), 'UPDATE `bi_insight`')) {
            $this->falhas--;
            $e = new PDOException('Lock wait timeout exceeded; try restarting transaction');
            $e->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
            throw $e;
        }
        return parent::exec($statement);
    }
};
$pdo->exec("UPDATE bi_insight SET Status_Furkcycle = 'VELHO'");
(new BiInsightSyncService($env, $pdo, $flaky, [0, 0, 0]))->syncKeys('furkapi_bilhetes_aereos', ['9572300000001']);
$confere('retry: 2 timeouts de bloqueio e a 3a tentativa funciona', $st('2300000001'), 'NO_SHOW');
$confere('retry: falhas consumidas', $flaky->falhas, 0);
$flaky->falhas = 9; $pdo->exec("UPDATE bi_insight SET Status_Furkcycle = 'VELHO'");
$erro = null;
try { (new BiInsightSyncService($env, $pdo, $flaky, [0, 0]))->syncKeys('furkapi_bilhetes_aereos', ['9572300000001']); } catch (\Throwable $e) { $erro = $e; }
$confere('retry: esgotadas as tentativas, o erro sobe', $erro instanceof PDOException, true);
$confere('retry: nada foi gravado quando falhou', $st('2300000001'), 'VELHO');

$pdo->exec('DROP TABLE IF EXISTS bi_insight');
$pdo->exec('DROP TABLE IF EXISTS furkapi_bilhetes_aereos');
echo "\nResultado: $ok OK, $falhas FALHA(S)\n";
exit($falhas === 0 ? 0 : 1);
