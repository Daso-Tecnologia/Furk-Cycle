<?php

declare(strict_types=1);

// Workers sao scripts de linha de comando: nunca devem executar via HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/*
 * Furk Cycle — Worker da "Atualização por alterações" (updatedAt da Furk).
 *
 * Processa a fila dia x tabela do job ativo (QUEUED/RUNNING). Se houver outra carga em andamento (Recursiva,
 * Consolidada, rotina diária, leitura manual), ESPERA e tenta de novo no próximo disparo, sem falhar.
 * Deve ser disparado pelo Agendador de Tarefas do Windows a cada minuto (tarefa "Furk Atualiza Alteracoes").
 * Só um worker processa por vez (GET_LOCK interno).
 *
 * Uso:
 *   php worker/atualiza_alteracoes_worker.php
 */

use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Support\WorkerLog;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\AtualizaAlteracoesService;

require dirname(__DIR__) . '/vendor/autoload.php';

// Sob o Agendador não há console: falhas e erros fatais ficam em furk_cycle_worker.log (pasta temporária).
WorkerLog::registerShutdown('atualiza_alteracoes_worker');

set_time_limit(0);
ini_set('memory_limit', '1024M');

try {
    $env = new Env();
    $pdo = MySqlConnection::create($env);
    $service = new AtualizaAlteracoesService($env, $pdo, new AtualizaAlteracoesRepository($pdo));

    $instance = gethostname() . ':' . getmypid();
    $result = $service->runCycle($instance);

    echo json_encode(['success' => true, 'instance' => $instance, 'result' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (\Throwable $error) {
    $message = $error->getMessage();
    if (!str_contains($message, 'em execução')) {
        WorkerLog::write('atualiza_alteracoes_worker', $message);
    }
    fwrite(STDERR, json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}
