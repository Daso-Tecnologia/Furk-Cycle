<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

/**
 * Alertas da Sincronização Consolidada Contínua para a tela Saúde da base e a faixa de aviso das telas.
 *
 * Responde, em linguagem simples, "a leitura do período parou? em que dia? o que fazer?". Só texto e datas: sem dado pessoal.
 * Lógica pura (recebe o job, a idade do batimento e os blocos com erro), para ser testada sem banco.
 *
 * Quedas: o worker é disparado a cada minuto pelo Agendador e retoma sozinho um job RUNNING do ponto gravado (cursor); por isso
 * "sem batimento há mais de N minutos" significa que o worker/Agendador/servidor NÃO está andando.
 */
final class ConsolidadaAlerta
{
    /** Minutos sem batimento para considerar a leitura parada (um bloco leva no máximo ~2 min; 5 dias podem levar mais). */
    public const MINUTOS_PARADA = 15;

    /**
     * @param array<string, mixed>|null $job linha do job mais recente (furk_sync_continuo_job)
     * @param array<int, array<string, mixed>> $falhos linhas do log com status ERRO (tabela, bloco_inicio, bloco_fim)
     * @return array{alertas: list<string>, criticos: list<string>, recuperacao: list<array<string, mixed>>}
     */
    public static function avaliar(?array $job, ?int $minutosSemBatimento, array $falhos, string $ontem): array
    {
        $saida = ['alertas' => [], 'criticos' => [], 'recuperacao' => []];
        if ($job === null) {
            return $saida;
        }

        $estado = (string) $job['estado'];
        $cursor = (string) $job['cursor_date'];
        $fim = min((string) $job['final_date'], $ontem);
        $faltaLer = $cursor <= $fim;
        $periodo = self::br($cursor) . ' a ' . self::br($fim);
        $nome = 'Sincronização Consolidada Contínua';

        $item = static fn (string $titulo, array $passos, ?string $inicio = null, ?string $fimItem = null): array => [
            'titulo' => $titulo, 'inicio' => $inicio ?? '', 'fim' => $fimItem ?? '', 'dias' => [],
            'como' => $passos[0] ?? '', 'comando' => null, 'passos' => $passos,
        ];

        if ($estado === 'ERROR' && $faltaLer) {
            $motivo = trim((string) ($job['erro'] ?? ''));
            $motivo = $motivo === '' ? 'motivo não registrado' : mb_substr($motivo, 0, 160);
            $texto = "A leitura por período PAROU COM ERRO no dia " . self::br($cursor) . " (faltam {$periodo}). Motivo: {$motivo}";
            $saida['alertas'][] = $texto;
            $saida['criticos'][] = $texto;
            $saida['recuperacao'][] = $item(
                'Leitura por período parada com erro: retomar do dia ' . self::br($cursor),
                [
                    "Abra a tela «{$nome}» no menu.",
                    'Clique em «Retomar»: ela continua do dia ' . self::br($cursor) . ' (o que já foi lido não é refeito).',
                    'Se parar de novo no mesmo dia, avise o suporte informando o motivo: ' . $motivo,
                ],
                $cursor,
                $fim,
            );
        } elseif (in_array($estado, ['RUNNING', 'QUEUED', 'STOP_REQUESTED'], true)
            && $minutosSemBatimento !== null && $minutosSemBatimento > self::MINUTOS_PARADA) {
            $texto = "A leitura por período não dá sinal há {$minutosSemBatimento} min (provável queda do servidor ou tarefa do Agendador parada). Parou no dia " . self::br($cursor) . '.';
            $saida['alertas'][] = $texto;
            $saida['criticos'][] = $texto;
            $saida['recuperacao'][] = $item(
                'Leitura por período sem sinal: ponto de retomada ' . self::br($cursor),
                [
                    'Aguarde 2 minutos e atualize esta tela: o sistema tenta retomar sozinho a cada minuto.',
                    "Se continuar parada, abra a tela «{$nome}» e clique em «Retomar» (continua do dia " . self::br($cursor) . ').',
                    'Se ainda assim não andar, o servidor precisa ser verificado: avise o suporte (tarefa do Agendador do worker da Consolidada).',
                ],
                $cursor,
                $fim,
            );
        } elseif ($estado === 'PAUSED' && $faltaLer) {
            $saida['alertas'][] = 'A leitura por período está PAUSADA no dia ' . self::br($cursor) . " (faltam {$periodo}).";
            $saida['recuperacao'][] = $item(
                'Leitura por período pausada: continuar do dia ' . self::br($cursor),
                ["Abra a tela «{$nome}» no menu.", 'Clique em «Retomar».'],
                $cursor,
                $fim,
            );
        }

        if ($falhos !== []) {
            $porTabela = [];
            foreach ($falhos as $f) {
                $porTabela[(string) $f['tabela']][] = self::br((string) $f['bloco_inicio'])
                    . ($f['bloco_inicio'] === $f['bloco_fim'] ? '' : ' a ' . self::br((string) $f['bloco_fim']));
            }
            $partes = [];
            foreach ($porTabela as $tabela => $blocos) {
                $partes[] = $tabela . ' (' . implode(', ', array_slice($blocos, 0, 4)) . (count($blocos) > 4 ? ', ...' : '') . ')';
            }
            $texto = count($falhos) . ' bloco(s) da leitura por período terminaram com erro e ficaram SEM leitura: ' . implode('; ', $partes) . '.';
            $saida['alertas'][] = $texto;
            $saida['criticos'][] = $texto;
            $saida['recuperacao'][] = $item(
                'Blocos com erro na leitura por período: reprocessar',
                [
                    "Abra a tela «{$nome}» no menu.",
                    'Clique em «Reprocessar falhos» (refaz só os blocos que falharam, listados acima).',
                    'Ao terminar, volte aqui: o alerta some. Se o mesmo bloco falhar de novo, avise o suporte.',
                ],
            );
        }

        return $saida;
    }

    private static function br(string $data): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $data, $m) === 1 ? "{$m[3]}/{$m[2]}/{$m[1]}" : $data;
    }
}
