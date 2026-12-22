<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

/**
 * Textos e ações da tela Saúde da base que dispensam o acesso ao servidor. Lógica pura (testável sem banco):
 * cada item segue o formato de `recuperacao[]`, com `acao` (botão da tela), `link` (outra tela) ou `texto_equipe`
 * (pronto para enviar a quem administra o servidor).
 */
final class SaudeRecuperacao
{
    public const SINAL = 'agendador';
    /** Minutos sem sinal para considerar o agendador parado (ele roda a cada minuto). */
    public const MINUTOS_PARADO = 10;

    /**
     * @param array{visto_em: string, idade_min: int}|null $sinal
     * @param int|null $batimentoAtualizacao minutos desde o batimento da atualização por alterações em curso (o mesmo
     *                                       processo a executa e só volta a dar sinal quando ela termina)
     * @return array{alerta: string, item: array<string, mixed>}|null null = agendador ativo
     */
    public static function agendador(?array $sinal, ?int $batimentoAtualizacao = null): ?array
    {
        $idades = array_filter([$sinal['idade_min'] ?? null, $batimentoAtualizacao], static fn (?int $i): bool => $i !== null);
        if ($idades !== [] && min($idades) <= self::MINUTOS_PARADO) {
            return null;
        }
        $desde = $sinal === null ? null : date('d/m/Y H:i', (int) strtotime($sinal['visto_em']));
        $alerta = ($desde === null ? 'O agendador do Furk Cycle ainda não deu nenhum sinal' : "O agendador do Furk Cycle está parado desde {$desde}")
            . ': as correções automáticas e os botões da tela Saúde da base não são executados.';

        return ['alerta' => $alerta, 'item' => self::item('O agendador do Furk Cycle não está rodando', [
            'Copie o texto abaixo e envie à equipe que administra o servidor.',
            'O alerta some sozinho poucos minutos depois que o agendador voltar. Os pedidos já feitos ficam guardados e são executados em seguida.',
        ], ['texto_equipe' => 'O agendamento do Furk Cycle ' . ($desde === null ? 'ainda não executou nenhuma vez' : "parou em {$desde}")
            . '. Favor verificar a tarefa que executa, a cada minuto, o comando "php worker/agendador_worker.php" na pasta da aplicação.'])];
    }

    /**
     * @param array<string, mixed>|null $reparo último pedido
     * @return array{resolvido: bool, item: array<string, mixed>|null}
     */
    public static function bi(int $divergentes, int $conferenciaId, ?array $reparo): array
    {
        if ($divergentes === 0) {
            return ['resolvido' => false, 'item' => null];
        }
        $titulo = "bi_insight: {$divergentes} linha(s) diferente(s) das tabelas de origem";
        $botao = ['acao' => ['tipo' => 'corrigir_bi', 'rotulo' => 'Corrigir agora']];
        $estado = (string) ($reparo['estado'] ?? '');

        if (in_array($estado, ['QUEUED', 'RUNNING'], true)) {
            $progresso = rtrim((string) ($reparo['progresso'] ?? ''), '.');

            return ['resolvido' => false, 'item' => self::item($titulo, [
                'A correção já foi pedida e está na fila ou em andamento' . ($progresso !== '' ? " ({$progresso})" : '') . '.',
                'Não é preciso fazer nada: esta tela se atualiza sozinha.',
            ])];
        }
        if ($estado === 'CONFIRMAR') {
            return ['resolvido' => false, 'item' => self::item($titulo, [
                'Considerando todas as datas, há ' . number_format((int) $reparo['encontradas'], 0, ',', '.') . ' linhas diferentes. Por ser um volume fora do normal, o sistema não corrigiu sozinho.',
                'Se houve uma carga grande há pouco, isso é esperado: clique em «Corrigir agora».',
                'Se não houve, avise o suporte antes de clicar.',
            ], $botao)];
        }
        if ($reparo !== null && (int) $reparo['conferencia_id'] >= $conferenciaId) {
            if ($estado === 'COMPLETED' && (int) $reparo['restantes'] === 0) {
                return ['resolvido' => true, 'item' => null];
            }
            $motivo = $estado === 'ERROR'
                ? 'A última correção falhou: ' . (string) $reparo['erro']
                : 'A última correção terminou, mas ' . (int) $reparo['restantes'] . ' linha(s) continuam diferentes.';

            return ['resolvido' => false, 'item' => self::item($titulo, [
                $motivo, 'Clique em «Corrigir agora» para tentar de novo.', 'Se o resultado se repetir, avise o suporte.',
            ], $botao)];
        }

        return ['resolvido' => false, 'item' => self::item($titulo, [
            'O sistema corrige sozinho em poucos minutos. Não consulta a Furk: só usa os dados que já estão na base.',
            'Se preferir não esperar, clique em «Corrigir agora».',
        ], $botao)];
    }

    /**
     * Rotina diária falhou: recupera o período pela "Atualização por alterações".
     *
     * @param array<string, mixed>|null $atualizacao último job (furk_atualiza_job)
     * @return array<string, mixed>
     */
    public static function rotinaDiaria(string $inicio, string $fim, ?array $atualizacao, int $leiturasComErro = 0): array
    {
        $titulo = 'Rotina diária falhou ou não rodou: alterações da Furk sem leitura';
        $acompanhar = ['inicio' => $inicio, 'fim' => $fim, 'link' => ['href' => 'atualiza-alteracoes.html', 'rotulo' => 'Acompanhar']];
        $estado = (string) ($atualizacao['estado'] ?? '');

        if (in_array($estado, ['QUEUED', 'RUNNING', 'STOP_REQUESTED'], true)) {
            return self::item($titulo, [
                'Já há uma atualização por alterações em andamento (' . self::data((string) $atualizacao['de']) . ' a ' . self::data((string) $atualizacao['ate']) . '). Aguarde terminar.',
            ], $acompanhar);
        }
        $cobre = $atualizacao !== null && $atualizacao['modo'] === 'GRAVAR' && $atualizacao['origem_job_id'] === null
            && (string) $atualizacao['de'] <= $inicio && (string) $atualizacao['ate'] >= $fim
            && count(explode(',', (string) $atualizacao['tabelas'])) === count(AtualizaAlteracoesRepository::ORDEM_TABELAS);
        if ($cobre && $estado === 'COMPLETED' && $leiturasComErro === 0) {
            return self::item($titulo, [
                'O período já foi recuperado. Não é preciso repetir.',
                'O alerta some quando a próxima rotina diária (06:00) terminar sem erro. Se ele continuar depois disso, avise o suporte.',
            ], $acompanhar);
        }
        if ($cobre) {
            return self::item($titulo, [
                'A recuperação deste período parou ou ficou com leituras sem concluir.',
                'Abra a tela pelo botão abaixo e siga o roteiro dela («Retomar» ou «Reprocessar falhos»).',
            ], $acompanhar);
        }

        return self::item($titulo, [
            'Clique em «Recuperar período»: o sistema busca na Furk o que mudou nessas datas e atualiza a base, em segundo plano.',
            'Pode fechar a tela: a leitura continua e retoma sozinha se houver queda.',
            'O alerta some quando a próxima rotina diária (06:00) terminar sem erro.',
        ], ['inicio' => $inicio, 'fim' => $fim, 'acao' => ['tipo' => 'recuperar_periodo', 'rotulo' => 'Recuperar período', 'inicio' => $inicio, 'fim' => $fim]]);
    }

    /** @return array<string, mixed> */
    public static function horaria(string $desde): array
    {
        return self::item('Correção horária da bi_insight parada', [
            'Clique em «Corrigir agora» para deixar a bi_insight em dia.',
            'Copie o texto abaixo e envie à equipe que administra o servidor, para a tarefa voltar a rodar.',
        ], [
            'acao' => ['tipo' => 'corrigir_bi', 'rotulo' => 'Corrigir agora'],
            'texto_equipe' => 'A tarefa agendada «Furk BI Horaria» do Furk Cycle não executa desde ' . self::data($desde) . '. Favor verificar se ela está habilitada e se terminou com erro.',
        ]);
    }

    /**
     * @param list<string> $passos
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function item(string $titulo, array $passos, array $extra = []): array
    {
        return $extra + ['titulo' => $titulo, 'inicio' => '', 'fim' => '', 'dias' => [], 'como' => '', 'comando' => null, 'passos' => $passos];
    }

    private static function data(string $data): string
    {
        return date('d/m/Y', (int) strtotime($data));
    }
}
