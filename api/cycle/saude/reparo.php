<?php

declare(strict_types=1);

use FurkiCycle\Auth\JwtGuard;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Http\JsonResponse;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\ReparoBiService;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Só registra o pedido de correção da bi_insight; quem executa é worker/agendador_worker.php.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    JsonResponse::send(['success' => false, 'message' => 'Método não permitido.'], 405);
}

try {
    $env = new Env();
    $claims = (new JwtGuard())->requireAuthenticatedUser($env);
    (new JwtGuard())->requireRole($claims, ['ADMIN', 'SUPERVISOR']);

    $pdo = MySqlConnection::create($env);
    $pedido = (new ReparoBiService($env, $pdo, new ReparoBiRepository($pdo)))->solicitar((int) $claims['sub']);

    JsonResponse::send(['success' => true, 'pedido' => ['id' => (int) $pedido['id'], 'estado' => $pedido['estado']]]);
} catch (\Throwable $error) {
    JsonResponse::fromThrowable($error, 'Não foi possível pedir a correção da bi_insight.');
}
