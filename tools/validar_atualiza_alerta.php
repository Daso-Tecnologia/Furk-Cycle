<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Somente linha de comando.'); }

/* Valida os alertas/roteiro da "Atualizacao por alteracoes" (logica pura, sem banco). Uso: php tools/validar_atualiza_alerta.php */
require dirname(__DIR__) . '/vendor/autoload.php';

use FurkiCycle\Sync\AtualizaAlteracoesAlerta;

$fail = 0;
function check(string $n, bool $ok): void { global $fail; echo ($ok ? 'OK    ' : 'FALHA ') . $n . PHP_EOL; if (!$ok) { $fail++; } }
$base = ['estado' => 'RUNNING', 'proxima' => ['dia' => '2026-06-10', 'tabela' => 'refund'], 'minutos_sem_sinal' => 0, 'pendentes' => 10, 'com_erro' => 0, 'falhas' => [], 'erro' => null];

$r = AtualizaAlteracoesAlerta::avaliar(['estado' => 'NONE']);
check('sem job: nada', $r['alertas'] === [] && $r['roteiro'] === []);
$r = AtualizaAlteracoesAlerta::avaliar($base);
check('rodando com sinal recente: nada', $r['alertas'] === [] && $r['roteiro'] === []);
$r = AtualizaAlteracoesAlerta::avaliar(['minutos_sem_sinal' => 10] + $base);
check('10 min exatos: ainda nao alerta (espera bate sinal a cada minuto)', $r['alertas'] === []);
$r = AtualizaAlteracoesAlerta::avaliar(['minutos_sem_sinal' => 11] + $base);
check('11 min sem sinal: alerta com o ponto de retomada', count($r['alertas']) === 1 && str_contains($r['alertas'][0], '10/06/2026') && str_contains($r['alertas'][0], 'Reembolsos'));
check('sem sinal: roteiro com espera, Retomar e suporte', count($r['roteiro'][0]['passos']) === 3 && str_contains(implode(' ', $r['roteiro'][0]['passos']), 'Retomar'));
$r = AtualizaAlteracoesAlerta::avaliar(['estado' => 'ERROR', 'erro' => 'Falha sistêmica em 2026-06-10 (refund): HTTP 401'] + $base);
check('erro: motivo e ponto no alerta', str_contains($r['alertas'][0], 'PAROU COM ERRO') && str_contains($r['alertas'][0], 'HTTP 401') && str_contains($r['alertas'][0], '10/06/2026'));
check('erro: roteiro manda Retomar', str_contains(implode(' ', $r['roteiro'][0]['passos']), 'Retomar'));
$r = AtualizaAlteracoesAlerta::avaliar(['estado' => 'PAUSED'] + $base);
check('pausada: alerta e roteiro curto', count($r['alertas']) === 1 && count($r['roteiro'][0]['passos']) === 2);
$r = AtualizaAlteracoesAlerta::avaliar(['estado' => 'COMPLETED', 'proxima' => null, 'pendentes' => 0, 'minutos_sem_sinal' => 500] + $base);
check('concluida limpa (mesmo com sinal antigo): nada', $r['alertas'] === []);
$falhas = array_map(fn ($i) => ['dia' => '2026-03-0' . $i, 'tabela' => 'sales'], range(1, 7));
$r = AtualizaAlteracoesAlerta::avaliar(['estado' => 'COMPLETED', 'proxima' => null, 'pendentes' => 0, 'com_erro' => 7, 'falhas' => $falhas] + $base);
check('concluida com erros: lista ate 5 e reticencias', str_contains($r['alertas'][0], '7 leitura(s)') && str_contains($r['alertas'][0], '01/03/2026 (Vendas)') && str_contains($r['alertas'][0], '...') && !str_contains($r['alertas'][0], '06/03/2026'));
check('concluida com erros: roteiro manda Reprocessar falhos', str_contains(implode(' ', $r['roteiro'][0]['passos']), 'Reprocessar falhos'));

echo PHP_EOL . ($fail === 0 ? 'TUDO OK' : "{$fail} FALHA(S)") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
