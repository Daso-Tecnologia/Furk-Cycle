<?php

declare(strict_types=1);

// Workers sao scripts de linha de comando: nunca devem executar via HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/*
 * Furk Cycle — agendador do projeto: UMA tarefa no servidor, a cada minuto (Agendador do Windows ou cron do Linux).
 *
 * A cada disparo: registra o sinal de vida (a tela Saúde da base avisa se ele parar), corrige a bi_insight se houver
 * divergência ou pedido, relê o dia anterior à tarde (uma vez por dia) e processa a "Atualização por alterações" pendente. Cada parte tem a própria trava e
 * espera as outras cargas; disparos simultâneos são inofensivos.
 *
 * Substitui a tarefa «Furk Atualiza Alteracoes» (worker/atualiza_alteracoes_worker.php não precisa ser agendado).
 *
 * Uso: php worker/agendador_worker.php
 */

use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Support\WorkerLog;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\AtualizaAlteracoesService;
use FurkiCycle\Sync\ConferenciaBiCompleta;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\ReparoBiService;
use FurkiCycle\Sync\SaudeRecuperacao;
use FurkiCycle\Sync\SegundaLeituraD1;

require dirname(__DIR__) . '/vendor/autoload.php';

WorkerLog::registerShutdown('agendador_worker');
set_time_limit(0);
ini_set('memory_limit', '1024M');

$falhas = 0;
$executar = static function (string $etapa, callable $tarefa) use (&$falhas): void {
    try {
        $resultado = $tarefa();
        echo json_encode(['etapa' => $etapa, 'success' => true, 'result' => $resultado], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } catch (\Throwable $error) {
        $falhas++;
        WorkerLog::write('agendador_worker', "{$etapa}: {$error->getMessage()}");
        fwrite(STDERR, json_encode(['etapa' => $etapa, 'success' => false, 'message' => $error->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    }
};

$env = new Env();

// Conexão própria por etapa: a falha de uma não derruba a outra.
$executar('sinal', static function () use ($env): string {
    $repo = new ReparoBiRepository(MySqlConnection::create($env));
    $repo->ensureSchema();
    $repo->sinalizar(SaudeRecuperacao::SINAL);

    return 'ok';
});
// Uma vez por dia (a partir das 05:00): confere a bi_insight inteira e, se houver diferença, enfileira a correção abaixo.
$executar('conferencia_bi', static function () use ($env): array {
    $pdo = MySqlConnection::create($env);

    return (new ConferenciaBiCompleta($env, $pdo, new ReparoBiRepository($pdo)))->runCycle();
});
$executar('reparo_bi', static function () use ($env): array {
    $pdo = MySqlConnection::create($env);

    return (new ReparoBiService($env, $pdo, new ReparoBiRepository($pdo)))->runCycle();
});
// Uma vez por dia (das 13:00 às 21:00): relê o dia anterior (vendas e status, pela emissão), como a Furk recomendou.
$executar('segunda_leitura_d1', static function () use ($env): array {
    $pdo = MySqlConnection::create($env);

    return (new SegundaLeituraD1($env, $pdo, new ReparoBiRepository($pdo)))->runCycle();
});
$executar('atualiza_alteracoes', static function () use ($env): array {
    $pdo = MySqlConnection::create($env);

    return (new AtualizaAlteracoesService($env, $pdo, new AtualizaAlteracoesRepository($pdo)))->runCycle(gethostname() . ':' . getmypid());
});

exit($falhas > 0 ? 1 : 0);
