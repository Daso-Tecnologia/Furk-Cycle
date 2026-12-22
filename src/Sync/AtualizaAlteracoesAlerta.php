<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

/**
 * Alertas e roteiro da "Atualização por alterações": parou? onde? o que fazer? Lógica pura (recebe o resultado de
 * AtualizaAlteracoesService::status), testável sem banco. Só datas e contagens.
 */
final class AtualizaAlteracoesAlerta
{
    /** Minutos sem batimento para considerar a atualização parada. O worker espera e bate o batimento a cada minuto. */
    public const MINUTOS_PARADA = 10;

    private const NOMES = ['sales' => 'Vendas', 'dynamicstatus' => 'Status Dinâmicos (bilhetes)', 'credit' => 'Créditos', 'refund' => 'Reembolsos'];

    /**
     * @param array<string, mixed> $s resultado de status()
     * @return array{alertas: list<string>, roteiro: list<array{titulo: string, passos: list<string>}>}
     */
    public static function avaliar(array $s): array
    {
        $saida = ['alertas' => [], 'roteiro' => []];
        if (($s['estado'] ?? 'NONE') === 'NONE') {
            return $saida;
        }
        $estado = (string) $s['estado'];
        $proxima = is_array($s['proxima'] ?? null) ? $s['proxima'] : null;
        $onde = $proxima !== null ? self::br((string) $proxima['dia']) . ' (' . (self::NOMES[$proxima['tabela']] ?? $proxima['tabela']) . ')' : '';
        $tela = '«Atualização por alterações»';

        if ($estado === 'ERROR') {
            $motivo = trim((string) ($s['erro'] ?? '')) ?: 'motivo não registrado';
            $saida['alertas'][] = "A atualização PAROU COM ERRO" . ($onde !== '' ? " em {$onde}" : '') . ". Motivo: " . mb_substr($motivo, 0, 200);
            $saida['roteiro'][] = ['titulo' => 'Atualização parada com erro' . ($onde !== '' ? ": retomar em {$onde}" : ''), 'passos' => [
                "Abra a tela {$tela} no menu.",
                'Clique em «Retomar»: ela continua do ponto onde parou (o que já foi feito não é refeito).',
                'Se parar de novo no mesmo ponto, avise o suporte informando o motivo: ' . mb_substr($motivo, 0, 200),
            ]];
        } elseif (in_array($estado, ['RUNNING', 'QUEUED', 'STOP_REQUESTED'], true)
            && ($s['minutos_sem_sinal'] ?? null) !== null && (int) $s['minutos_sem_sinal'] > self::MINUTOS_PARADA) {
            $min = (int) $s['minutos_sem_sinal'];
            $saida['alertas'][] = "A atualização não dá sinal há {$min} min (queda do servidor ou tarefa do Agendador parada)" . ($onde !== '' ? ". Ponto de retomada: {$onde}." : '.');
            $saida['roteiro'][] = ['titulo' => 'Atualização sem sinal', 'passos' => [
                'Aguarde 2 minutos e atualize a tela: o sistema retoma sozinho do ponto gravado.',
                "Se continuar parada, abra a tela {$tela} e clique em «Retomar».",
                'Se ainda assim não andar, avise o suporte: a tarefa «Furk Atualiza Alteracoes» do Agendador do servidor precisa ser verificada.',
            ]];
        } elseif ($estado === 'PAUSED' && ($s['pendentes'] ?? 0) > 0) {
            $saida['alertas'][] = 'A atualização está PAUSADA' . ($onde !== '' ? " em {$onde}" : '') . ' (faltam ' . (int) $s['pendentes'] . ' leituras).';
            $saida['roteiro'][] = ['titulo' => 'Atualização pausada', 'passos' => ["Abra a tela {$tela}.", 'Clique em «Retomar».']];
        }

        $comErro = (int) ($s['com_erro'] ?? 0);
        if ($comErro > 0) {
            $partes = [];
            foreach (array_slice((array) ($s['falhas'] ?? []), 0, 5) as $f) {
                $partes[] = self::br((string) $f['dia']) . ' (' . (self::NOMES[$f['tabela']] ?? $f['tabela']) . ')';
            }
            $saida['alertas'][] = "{$comErro} leitura(s) terminaram com erro e ficaram SEM atualizar: " . implode(', ', $partes) . ($comErro > 5 ? ', ...' : '') . '.';
            $saida['roteiro'][] = ['titulo' => 'Leituras com erro: reprocessar', 'passos' => [
                "Abra a tela {$tela}.",
                'Clique em «Reprocessar falhos» (refaz só as leituras que falharam).',
                'Ao terminar, o alerta some. Se a mesma leitura falhar de novo, avise o suporte.',
            ]];
        }

        return $saida;
    }

    private static function br(string $data): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $data, $m) === 1 ? "{$m[3]}/{$m[2]}/{$m[1]}" : $data;
    }
}
