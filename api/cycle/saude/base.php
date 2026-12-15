<?php

declare(strict_types=1);

use FurkiCycle\Auth\JwtGuard;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Http\JsonResponse;
use FurkiCycle\Sync\RotinaExecucaoRepository;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    JsonResponse::send(['success' => false, 'message' => 'Método não permitido.'], 405);
}

try {
    $env = new Env();
    (new JwtGuard())->requireAuthenticatedUser($env);

    // SOMENTE LEITURA: exibe o CheckBase gravado pela rotina agendada (rotina_diaria.php). Só contagens/datas, sem dado pessoal.
    $repo = new RotinaExecucaoRepository(MySqlConnection::create($env));
    if (!$repo->tableExists()) {
        JsonResponse::send(['success' => true, 'situacao' => 'sem_historico', 'status' => 'ATENCAO',
            'alertas' => ['A rotina agendada ainda não registrou nenhuma execução (o histórico é criado na primeira execução).'],
            'checkbase' => null, 'rotinas' => ['completa' => null, 'bi' => null], 'historico' => []]);
    }

    $completa = $repo->latest(RotinaExecucaoRepository::TIPO_COMPLETA);
    $horaria = $repo->latest(RotinaExecucaoRepository::TIPO_BI);
    $recente = $repo->latest();
    $alertas = [];

    // Alertas calculados NA CONSULTA: se o servidor parar de executar as tarefas, nada novo é gravado e só isto avisa.
    if ($completa === null) {
        $alertas[] = 'A rotina diária completa ainda não registrou nenhuma execução.';
    } else {
        if ($completa['idade_min'] > 30 * 60) {
            $alertas[] = sprintf('A rotina diária não roda há %d h (esperado: a cada 24 h).', intdiv($completa['idade_min'], 60));
        }
        if ($completa['status'] !== 'OK') {
            $alertas[] = 'A última rotina diária terminou com erro(s).';
        }
    }
    if ($horaria === null) {
        $alertas[] = 'A correção horária da bi_insight ainda não registrou nenhuma execução.';
    } elseif ($horaria['idade_min'] > 3 * 60) {
        $alertas[] = sprintf('A correção horária da bi_insight não roda há %d h (esperado: a cada hora).', intdiv($horaria['idade_min'], 60));
    }
    $checkbase = $recente['checkbase'] ?? null;
    foreach (($checkbase['alertas'] ?? []) as $alerta) {
        $alertas[] = (string) $alerta;
    }

    $resumir = static fn (?array $r): ?array => $r === null ? null : [
        'finalizado_em' => $r['finalizado_em'], 'status' => $r['status'], 'erros' => (int) $r['erros'],
        'segundos' => (int) $r['segundos'], 'idade_min' => $r['idade_min'], 'resumo' => $r['resumo'],
    ];

    JsonResponse::send([
        'success' => true,
        'situacao' => 'ok',
        'status' => $alertas === [] ? 'OK' : 'ATENCAO',
        'alertas' => $alertas,
        'checkbase' => $checkbase,
        'rotinas' => ['completa' => $resumir($completa), 'bi' => $resumir($horaria)],
        'historico' => $repo->history(24),
    ]);
} catch (\Throwable $error) {
    JsonResponse::fromThrowable($error, 'Não foi possível consultar a saúde da base.');
}
