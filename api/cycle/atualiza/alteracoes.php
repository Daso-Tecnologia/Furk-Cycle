<?php

declare(strict_types=1);

use FurkiCycle\Auth\JwtGuard;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Http\JsonResponse;
use FurkiCycle\Sync\AtualizaAlteracoesAlerta;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\AtualizaAlteracoesService;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Rota somente POST (todas as ações, inclusive a leitura de status). Só ADMIN/SUPERVISOR.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    JsonResponse::send(['success' => false, 'message' => 'Método não permitido.'], 405);
}

try {
    $env = new Env();
    $claims = (new JwtGuard())->requireAuthenticatedUser($env);
    (new JwtGuard())->requireRole($claims, ['ADMIN', 'SUPERVISOR']);

    $pdo = MySqlConnection::create($env);
    $service = new AtualizaAlteracoesService($env, $pdo, new AtualizaAlteracoesRepository($pdo));

    $body = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body)) {
        throw new RuntimeException('O corpo da requisição deve ser um objeto JSON.');
    }

    $id = isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : null;
    // O worker do Agendador faz o trabalho; aqui só se cria/controla o job. Se houver outra carga ativa, o worker ESPERA.
    $job = match ($body['action'] ?? null) {
        'status' => $service->status($id),
        'start' => $service->start(
            (string) ($body['initialDate'] ?? ''),
            (string) ($body['finalDate'] ?? ''),
            (string) ($body['mode'] ?? 'ENSAIO'),
            array_values(array_filter((array) ($body['tables'] ?? []), 'is_string')),
        ),
        'applyFound' => $service->applyFound((int) ($body['ensaioId'] ?? 0)),
        'stop' => $service->stop(),
        'resume' => $service->resume(),
        'retryFailed' => $service->requestRetryFailed(),
        default => throw new RuntimeException('Ação inválida. Use status, start, applyFound, stop, resume ou retryFailed.'),
    };

    JsonResponse::send(['success' => true, 'job' => $job, 'alertas' => AtualizaAlteracoesAlerta::avaliar($job)]);
} catch (\Throwable $error) {
    JsonResponse::fromThrowable($error, 'Não foi possível concluir a operação da atualização por alterações.');
}
