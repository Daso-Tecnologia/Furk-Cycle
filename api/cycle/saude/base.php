<?php

declare(strict_types=1);

use FurkiCycle\Auth\JwtGuard;
use FurkiCycle\Config\Env;
use FurkiCycle\Database\MySqlConnection;
use FurkiCycle\Http\JsonResponse;
use FurkiCycle\Sync\AtualizaAlteracoesRepository;
use FurkiCycle\Sync\ConsolidadaAlerta;
use FurkiCycle\Sync\ImportGuard;
use FurkiCycle\Sync\ReparoBiRepository;
use FurkiCycle\Sync\ReparoBiService;
use FurkiCycle\Sync\RotinaExecucaoRepository;
use FurkiCycle\Sync\SaudeRecuperacao;
use FurkiCycle\Sync\SyncContinuoRepository;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    JsonResponse::send(['success' => false, 'message' => 'Método não permitido.'], 405);
}

try {
    $env = new Env();
    $claims = (new JwtGuard())->requireAuthenticatedUser($env);

    // SOMENTE LEITURA: exibe o CheckBase gravado pela rotina agendada (rotina_diaria.php). Só contagens/datas, sem dado pessoal.
    $pdo = MySqlConnection::create($env);
    $repo = new RotinaExecucaoRepository($pdo);
    if (!$repo->tableExists()) {
        JsonResponse::send(['success' => true, 'situacao' => 'sem_historico', 'status' => 'ATENCAO',
            'alertas' => ['A rotina agendada ainda não registrou nenhuma execução (o histórico é criado na primeira execução).'],
            'criticos' => ['A rotina agendada ainda não registrou nenhuma execução (o histórico é criado na primeira execução).'],
            'rotina_em_andamento' => false,
            'checkbase' => null, 'rotinas' => ['completa' => null, 'bi' => null], 'historico' => []]);
    }

    $completa = $repo->latest(RotinaExecucaoRepository::TIPO_COMPLETA);
    $horaria = $repo->latest(RotinaExecucaoRepository::TIPO_BI);
    $recente = $repo->latest();
    $alertas = [];

    // Agendador do projeto: executa a correção da bi_insight e a "Atualização por alterações" pedidas por esta tela.
    $reparoRepo = new ReparoBiRepository($pdo);
    $atualizacao = null;
    $atualizacaoErros = 0;
    $atualizacaoBatimento = null;
    try {
        $atualizaRepo = new AtualizaAlteracoesRepository($pdo);
        $atualizacao = $atualizaRepo->latest();
        if ($atualizacao !== null) {
            $atualizacaoErros = $atualizaRepo->counts((int) $atualizacao['id'])['ERRO'];
            if ((string) $atualizacao['estado'] === 'RUNNING') {
                $atualizacaoBatimento = $atualizaRepo->heartbeatAgeMinutes((int) $atualizacao['id']);
            }
        }
    } catch (\PDOException $error) {
        if ((string) $error->getCode() !== '42S02') {   // tabela criada no primeiro uso: ausência não é erro
            throw $error;
        }
    }
    $agendador = SaudeRecuperacao::agendador($reparoRepo->sinal(SaudeRecuperacao::SINAL), $atualizacaoBatimento);
    if ($agendador !== null) {
        $alertas[] = $agendador['alerta'];
    }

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
    if ($completa !== null) {
        $alertaDuracao = RotinaExecucaoRepository::alertaDuracao($repo->recentSeconds(RotinaExecucaoRepository::TIPO_COMPLETA, 14));
        if ($alertaDuracao !== null) {
            $alertas[] = $alertaDuracao;
        }
    }

    // Estado AGORA (locks/estados do banco, não o gravado na última conferência): a rotina diária não roda com estas ativas.
    $guard = new ImportGuard($env);
    $emAndamento = $guard->rotinaDiariaEmAndamento();
    if ($guard->recursivaAtiva()) {
        $alertas[] = 'A Sincronização Consolidada Contínua Recursiva está habilitada: a rotina diária se recusa a rodar enquanto ela estiver ativa. Um administrador deve interrompê-la.';
    }
    if (in_array('Sincronização Consolidada Contínua', $guard->outrasEmAndamento(), true)) {
        $alertas[] = 'A Sincronização Consolidada Contínua está em andamento: a rotina diária se recusa a rodar enquanto ela estiver ativa.';
    }
    // Leitura por período (Consolidada Contínua): parou, caiu ou deixou blocos com erro? Mostra o dia do ponto de retomada.
    $consolidada = ['alertas' => [], 'criticos' => [], 'recuperacao' => []];
    try {
        $contRepo = new SyncContinuoRepository($pdo);
        $jobCont = $contRepo->latest();
        if ($jobCont !== null) {
            $consolidada = ConsolidadaAlerta::avaliar(
                $jobCont,
                $contRepo->heartbeatAgeMinutes((int) $jobCont['id']),
                $contRepo->failedLogs((int) $jobCont['id']),
                date('Y-m-d', strtotime('-1 day')),
            );
        }
    } catch (\Throwable) {
        // tabela do job ainda não existe neste ambiente: sem alertas desta parte
    }
    array_push($alertas, ...$consolidada['alertas']);

    $criticos = $alertas;   // alertas de operação (faixa nas demais telas); os do CheckBase (dados) só aparecem nesta tela

    $checkbase = $recente['checkbase'] ?? null;
    $reparo = $reparoRepo->latest();
    $biSituacao = SaudeRecuperacao::bi(ReparoBiService::contarDivergentes($checkbase), (int) ($recente['id'] ?? 0), $reparo);
    foreach (($checkbase['alertas'] ?? []) as $alerta) {
        $alerta = (string) $alerta;
        if (str_starts_with($alerta, 'bi_insight.')) {
            if ($biSituacao['resolvido']) {
                continue;   // corrigida depois desta conferência
            }
            $alerta = str_replace(' (a correção horária deve resolver na próxima hora)', '', $alerta);
        }
        $alertas[] = $alerta;
    }

    // PERÍODO A LER MANUALMENTE (objetivo, destacado na tela): o que reler, de que data a que data e como. Reler é seguro (idempotente).
    $recuperacao = $consolidada['recuperacao'];
    if ($agendador !== null) {
        array_unshift($recuperacao, $agendador['item']);
    }
    $ontem = date('Y-m-d', strtotime('-1 day'));
    $telas = ['bilhetes' => 'Status Dinâmicos', 'sales' => 'Vendas', 'creditos' => 'Créditos', 'reembolsos' => 'Reembolsos'];
    foreach (($checkbase['cobertura'] ?? []) as $tabela => $dias) {
        $datas = array_column(is_array($dias) ? $dias : [], 'dia');
        if ($datas === []) {
            continue;
        }
        sort($datas);
        $periodo = $datas[0] === $datas[count($datas) - 1]
            ? date('d/m/Y', strtotime($datas[0]))
            : date('d/m/Y', strtotime($datas[0])) . ' a ' . date('d/m/Y', strtotime($datas[count($datas) - 1]));
        $recuperacao[] = [
            'titulo' => ucfirst((string) $tabela) . ': volume muito abaixo do normal',
            'inicio' => $datas[0], 'fim' => $datas[count($datas) - 1], 'dias' => $datas,
            'como' => 'Tela «' . ($telas[$tabela] ?? $tabela) . '» (leitura manual) ou Sincronização Consolidada, com este período (data de emissão).',
            'comando' => null,
            'passos' => [
                'Confirme que a rotina diária não está em andamento (se estiver, as telas de carga ficam bloqueadas: aguarde cerca de 10 minutos).',
                'Abra a tela «' . ($telas[$tabela] ?? $tabela) . '» no menu.',
                'Informe o período: ' . $periodo . ' (data de emissão).',
                'Inicie a leitura e aguarde terminar (a tela avisa quando acabar).',
                'O alerta some sozinho na próxima conferência (rotina diária das 06:00).',
            ],
        ];
    }
    $falhaRotina = $completa !== null && ($completa['idade_min'] > 30 * 60 || $completa['status'] !== 'OK');
    if ($falhaRotina) {
        $ultimaOk = $repo->lastOkDate(RotinaExecucaoRepository::TIPO_COMPLETA);
        $inicio = $ultimaOk !== null && $ultimaOk <= $ontem ? $ultimaOk : $ontem;
        $recuperacao[] = SaudeRecuperacao::rotinaDiaria($inicio, $ontem, $atualizacao, $atualizacaoErros);
    }
    if ($horaria !== null && $horaria['idade_min'] > 3 * 60) {
        $recuperacao[] = SaudeRecuperacao::horaria(substr((string) $horaria['finalizado_em'], 0, 10));
    }
    if ($biSituacao['item'] !== null) {
        $recuperacao[] = $biSituacao['item'];
    }
    if ($guard->recursivaAtiva()) {
        $recuperacao[] = [
            'titulo' => 'A Recursiva está ligada e bloqueia a rotina diária',
            'inicio' => '', 'fim' => '', 'dias' => [],
            'como' => 'Desligue a Recursiva.',
            'comando' => null,
            'passos' => [
                'Abra a tela «Sincronização Consolidada Contínua Recursiva».',
                'Clique em interromper e aguarde o estado ficar parado.',
                'Volte a esta tela: o alerta some. Sem isso, a rotina das 06:00 se recusa a rodar.',
            ],
        ];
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
        'criticos' => $criticos,
        'recuperacao' => $recuperacao,
        'pode_agir' => in_array($claims['role'] ?? null, ['ADMIN', 'SUPERVISOR'], true),
        'bi_corrigida_em' => $biSituacao['resolvido'] ? $reparo['finalizado_em'] : null,
        'rotina_em_andamento' => $emAndamento,
        'checkbase' => $checkbase,
        'rotinas' => ['completa' => $resumir($completa), 'bi' => $resumir($horaria)],
        'historico' => $repo->history(24),
    ]);
} catch (\Throwable $error) {
    JsonResponse::fromThrowable($error, 'Não foi possível consultar a saúde da base.');
}
