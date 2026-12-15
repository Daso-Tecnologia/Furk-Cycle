<?php

declare(strict_types=1);

namespace FurkiCycle\Sync;

use FurkiCycle\BiInsight\BiInsightSyncService;
use FurkiCycle\Config\Env;
use FurkiCycle\Credits\EligibleCreditRepository;
use FurkiCycle\DynamicStatus\DynamicStatusRepository;
use FurkiCycle\Furk\OAuthClient;
use FurkiCycle\Furk\RefundEligibleClient;
use FurkiCycle\Refunds\RefundEligibleRepository;
use FurkiCycle\Sales\SalesRepository;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Atualização INCREMENTAL por `updatedAt` (Furk): para um dia D, lê o que a Furk alterou naquele dia
 * (qualquer data de emissão) e grava SÓ isso, por chave, de forma idempotente (rodar duas vezes dá o
 * mesmo resultado). Depois sincroniza a bi_insight só para os bilhetes tocados.
 *
 * - sales / créditos / reembolsos: upsert (índice único existente).
 * - status dinâmico (bilhetes): chave = companhia + bilhete + emissão (a tabela não tem índice único e um
 *   mesmo número pode ter várias emissões legítimas): apaga a linha de mesma chave e regrava; os trechos
 *   do bilhete são regravados só se o item trouxer trechos.
 * - reembolsos: `estimated_credit` existente é preservado (o valor de crédito vive na tabela de créditos).
 *
 * MODO ENSAIO ($apply = false): sales e bilhetes (InnoDB) rodam dentro de transação com ROLLBACK por página;
 * créditos e reembolsos (MyISAM, sem transação) só são CLASSIFICADOS, nunca gravados. Contadores exatos. Não imprime dados pessoais nem número de bilhete.
 * Pré-requisito do chamador: Recursiva e Consolidada paradas (cota da Furk e exclusão entre cargas).
 */
final class IncrementalUpdateService
{
    public const TABLES = ['sales', 'dynamicstatus', 'credit', 'refund'];
    /** Registros ALTERADOS na Furk no dia (qualquer emissão). */
    public const MODE_UPDATED_AT = 'updatedAt';
    /** Registros EMITIDOS no dia (preenche buracos de cargas antigas). */
    public const MODE_ISSUE_DATE = 'emissao';
    /** Máximo de leituras do mesmo dia quando a Furk repete itens entre páginas. */
    private const MAX_PASSES = 5;

    /** @var array<string, true> registros já contados nesta tabela/dia (evita contar de novo nas releituras) */
    private array $classified = [];

    private const BI_SOURCE = [
        'sales' => 'furkapi_sales',
        'dynamicstatus' => 'furkapi_bilhetes_aereos',
        'credit' => 'furkapi_creditos_elegiveis',
        'refund' => 'furkapi_refunds_elegiveis',
    ];

    /** @var array<string, array{url: string, scope: ?string, key: string, size: string, size_default: int}> */
    private const CFG = [
        'sales' => ['url' => 'FURK_SALES_URL', 'scope' => 'FURK_SALES_SCOPE', 'key' => 'FURK_API_KEY', 'size' => 'FURK_SALES_PAGE_SIZE', 'size_default' => 100],
        'dynamicstatus' => ['url' => 'FURK_DYNAMIC_STATUS_URL', 'scope' => 'FURK_DYNAMIC_STATUS_SCOPE', 'key' => 'FURK_API_KEY', 'size' => 'FURK_DYNAMIC_STATUS_PAGE_SIZE', 'size_default' => 100],
        'credit' => ['url' => 'FURK_CREDITS_URL', 'scope' => null, 'key' => 'FURK_API_KEY', 'size' => 'FURK_CREDITS_PAGE_SIZE', 'size_default' => 100],
        'refund' => ['url' => 'FURK_REFUND_URL', 'scope' => null, 'key' => 'FURK_REFUND_API_KEY', 'size' => 'FURK_REFUND_PAGE_SIZE', 'size_default' => 100],
    ];

    private readonly SalesRepository $sales;
    private readonly EligibleCreditRepository $credits;
    private readonly RefundEligibleRepository $refunds;
    private readonly DynamicStatusRepository $status;

    public function __construct(
        private readonly Env $env,
        private readonly PDO $connection,
        private readonly ?BiInsightSyncService $biInsight = null,
        /** @var (\Closure(array<string, mixed>, string, int, int, string): array<string, mixed>)|null leitor alternativo (testes, sem API) */
        private readonly ?\Closure $fetcher = null,
    ) {
        $this->sales = new SalesRepository($connection);
        $this->credits = new EligibleCreditRepository($connection);
        $this->refunds = new RefundEligibleRepository($connection);
        $this->status = new DynamicStatusRepository($connection);
    }

    /**
     * @param list<string> $tables subconjunto de self::TABLES
     * @param (callable(string): void)|null $log
     * @return array<string, array<string, int|string>>
     */
    public function runDay(string $day, array $tables, bool $apply, int $delayMs = 300, ?callable $log = null, string $mode = self::MODE_UPDATED_AT): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || $day > date('Y-m-d')) {
            throw new RuntimeException('Dia inválido (use AAAA-MM-DD, não futuro).');
        }
        $log ??= static function (string $m): void {
        };
        $result = [];
        foreach ($tables as $name) {
            if (!isset(self::CFG[$name])) {
                throw new RuntimeException("Tabela desconhecida: {$name}.");
            }
            $result[$name] = $this->runTable($name, $day, $apply, $delayMs, $log, $mode);
        }

        return $result;
    }

    /** @return array<string, int|string> */
    private function runTable(string $name, string $day, bool $apply, int $delayMs, callable $log, string $mode): array
    {
        $cfg = self::CFG[$name];
        $oauth = null;
        $token = '';
        if ($this->fetcher === null) {
            $oauth = new OAuthClient($this->env, $cfg['scope'] !== null ? $this->env->required($cfg['scope']) : null);
            $token = $name === 'refund' ? (new RefundEligibleClient($this->env))->accessToken() : $oauth->accessToken();
        }
        $size = $this->env->int($cfg['size'], $cfg['size_default']);

        $r = ['api' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'pages' => 0, 'errors' => 0, 'bi_updated_rows' => 0, 'error' => '', 'extra_passes' => 0, 'unique_keys' => 0];
        $touched = [];
        $this->classified = [];
        $seenKeys = [];
        try {
            // A Furk pode repetir itens entre páginas (e deixar outros de fora) quando há várias páginas. Ao detectar
            // repetição entre páginas, relê o dia com outro tamanho de página até a leitura parar de trazer chaves novas
            // (a gravação é idempotente, então a união das leituras é segura).
            $sizeNow = $size;
            for ($pass = 1; ; $pass++) {
                $newKeys = 0;
                $overlap = false;
                $pageOf = [];
                $page = 1;
                $totalPages = 1;
                do {
                    $response = $this->fetcher !== null
                        ? ($this->fetcher)($cfg, $day, $page, $sizeNow, $mode)
                        : $this->fetchPage($cfg, $oauth, $token, $day, $page, $sizeNow, $mode);
                    $totalPages = max($totalPages, (int) ($response['totalPages'] ?? ($response['pagination']['totalPages'] ?? 1)));
                    $items = $response['data'] ?? $response['content'] ?? [];
                    if (isset($items['tickets']) && is_array($items['tickets'])) {
                        $items = $items['tickets'];
                    }
                    $items = array_values(array_filter((array) $items, 'is_array'));
                    $r['pages']++;
                    $r['api'] += count($items);

                    foreach ($items as $item) {
                        $key = $this->recordKey($item);
                        if ($key === '') {
                            continue;
                        }
                        if (isset($pageOf[$key]) && $pageOf[$key] !== $page) {
                            $overlap = true;
                        }
                        $pageOf[$key] ??= $page;
                        if (!isset($seenKeys[$key])) {
                            $seenKeys[$key] = true;
                            $newKeys++;
                        }
                    }

                    $this->connection->beginTransaction();
                    try {
                        $this->applyPage($name, $items, $r, $touched, $apply);
                        $apply ? $this->connection->commit() : $this->connection->rollBack();
                    } catch (Throwable $error) {
                        $this->connection->rollBack();
                        throw $error;
                    }

                    $log(sprintf('  [%s] %s (%s) leitura %d, página %d/%d: %d registros', $name, $day, $mode, $pass, $page, $totalPages, count($items)));
                    $page++;
                    if ($items === []) {
                        break;
                    }
                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                } while ($page <= $totalPages);

                if ($pass === 1 ? !$overlap : ($newKeys === 0 || $pass >= self::MAX_PASSES)) {
                    break;
                }
                $r['extra_passes']++;
                $sizeNow = max(50, $size - 50 * $pass);
                $log(sprintf('  [%s] %s: a Furk repetiu itens entre páginas; relendo com página de %d.', $name, $day, $sizeNow));
            }
        } catch (Throwable $error) {
            $r['errors']++;
            $r['error'] = mb_substr($error->getMessage(), 0, 160);
            $log("  [{$name}] {$day}: FALHA — {$r['error']}");
        }
        $r['unique_keys'] = count($seenKeys);

        if ($apply && $touched !== []) {
            try {
                $service = $this->biInsight ?? new BiInsightSyncService($this->env, $this->connection);
                $bi = $service->syncKeys(self::BI_SOURCE[$name], array_keys($touched));
                $r['bi_updated_rows'] = (int) $bi['updated_rows'];
            } catch (Throwable $error) {
                $r['errors']++;
                $r['error'] = 'bi_insight: ' . mb_substr($error->getMessage(), 0, 140);
                $log("  [{$name}] {$day}: FALHA na bi_insight — {$r['error']}");
            }
        }
        $r['bilhetes_tocados'] = count($touched);

        return $r;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<string, int|string> $r
     * @param array<string, true> $touched
     */
    private function applyPage(string $name, array $items, array &$r, array &$touched, bool $apply = true): void
    {
        if ($items === []) {
            return;
        }
        $this->classify($name, $items, $r);
        if ($name === 'dynamicstatus') {
            foreach ($items as $ticket) {
                $this->status->validate($ticket);
            }
            $deleted = $this->status->deleteTicketRecords($items);
            $this->status->insertTickets($items);

            // trechos: só dos bilhetes que trouxeram trechos; um item por bilhete (evita trecho repetido)
            $withSegments = [];
            foreach ($items as $ticket) {
                $number = $this->ticketNumber($ticket);
                if ($number !== '' && !isset($withSegments[$number]) && is_array($ticket['segments'] ?? null) && $ticket['segments'] !== []) {
                    $withSegments[$number] = $ticket;
                }
            }
            if ($withSegments !== []) {
                $this->status->deleteSegmentsForTickets(array_keys($withSegments));
                $this->status->insertSegmentsBatch(array_values($withSegments));
            }
            $r['deleted'] += $deleted;
        } else {
            // ATENÇÃO: furkapi_creditos_elegiveis e furkapi_refunds_elegiveis são MyISAM (sem transação): o
            // ROLLBACK do ensaio NÃO as desfaz. No ensaio elas só são CLASSIFICADAS, nunca gravadas.
            $writes = $apply || $name === 'sales';
            $preserved = $name === 'refund' && $writes ? $this->existingEstimatedCredit($items) : [];
            foreach ($items as $item) {
                if (!$writes) {
                    break;
                }
                $number = $this->ticketNumber($item);
                match ($name) {
                    'sales' => $this->sales->upsert($item),
                    'credit' => $this->credits->upsert($item),
                    default => $this->refunds->upsert($item, $preserved[$number] ?? null),
                };
            }
        }
        foreach ($items as $item) {
            $number = $this->ticketNumber($item);
            if ($number !== '') {
                $touched[$number] = true;
            }
        }
    }

    /**
     * Classifica cada item ANTES de gravar: novo (não existe), atualizado (o updated_at do banco é mais antigo
     * que o updatedAt da Furk) ou igual. O contador do repositório não serve: ele sempre toca `last_synced_at`.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, int|string> $r
     */
    private function classify(string $name, array $items, array &$r): void
    {
        $table = ['sales' => 'furkapi_sales', 'dynamicstatus' => 'furkapi_bilhetes_aereos', 'credit' => 'furkapi_creditos_elegiveis', 'refund' => 'furkapi_refunds_elegiveis'][$name];
        $byEmission = $name === 'dynamicstatus';
        $numbers = [];
        foreach ($items as $item) {
            $n = $this->ticketNumber($item);
            if ($n !== '') {
                $numbers[$n] = true;
            }
        }
        $existing = [];
        foreach (array_chunk(array_keys($numbers), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->connection->prepare("SELECT ticket_number, updated_at" . ($byEmission ? ', issue_date' : '') . " FROM {$table} WHERE ticket_number IN ($in)");
            $statement->execute($chunk);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $row['ticket_number'] . ($byEmission ? '|' . $row['issue_date'] : '');
                if (!isset($existing[$key]) || (string) $row['updated_at'] > $existing[$key]) {
                    $existing[$key] = (string) $row['updated_at'];
                }
            }
        }
        foreach ($items as $item) {
            $n = $this->ticketNumber($item);
            $id = $item['ticketID'] ?? ($item['ticket']['ticketID'] ?? $item);
            $key = $n . ($byEmission ? '|' . substr((string) (is_array($id) ? ($id['issueDate'] ?? '') : ''), 0, 10) : '');
            if (isset($this->classified[$key])) {
                continue;   // o mesmo registro repetido (na página ou em releitura) conta uma vez
            }
            $this->classified[$key] = true;
            $up = isset($item['updatedAt']) ? str_replace('T', ' ', substr((string) $item['updatedAt'], 0, 19)) : null;
            if (!isset($existing[$key])) {
                $r['inserted']++;
            } elseif ($up !== null && $existing[$key] < $up) {
                $r['updated']++;
            } else {
                $r['unchanged']++;
            }
        }
    }

    /** @param array<int, array<string, mixed>> $items @return array<string, string> */
    private function existingEstimatedCredit(array $items): array
    {
        $numbers = [];
        foreach ($items as $item) {
            $number = $this->ticketNumber($item);
            if ($number !== '') {
                $numbers[$number] = true;
            }
        }
        $out = [];
        foreach (array_chunk(array_keys($numbers), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->connection->prepare("SELECT ticket_number, estimated_credit FROM furkapi_refunds_elegiveis WHERE ticket_number IN ($in)");
            $statement->execute($chunk);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['estimated_credit'] !== null) {
                    $out[(string) $row['ticket_number']] = (string) $row['estimated_credit'];
                }
            }
        }

        return $out;
    }

    /** Chave do registro (companhia|bilhete|emissão) para detectar repetição entre páginas. @param array<string, mixed> $item */
    private function recordKey(array $item): string
    {
        $id = $item['ticketID'] ?? ($item['ticket']['ticketID'] ?? $item);
        if (!is_array($id)) {
            return '';
        }
        $number = $this->ticketNumber($item);
        if ($number === '') {
            return '';
        }

        return (string) ($id['airlineCode'] ?? '') . '|' . $number . '|' . substr((string) ($id['issueDate'] ?? ''), 0, 10);
    }

    /** @param array<string, mixed> $item */
    private function ticketNumber(array $item): string
    {
        $id = $item['ticketID'] ?? ($item['ticket']['ticketID'] ?? $item);
        if (!is_array($id)) {
            return '';
        }
        $value = $id['ticketNumber'] ?? null;

        return is_string($value) || is_numeric($value) ? trim((string) $value) : '';
    }

    /**
     * @param array{url: string, scope: ?string, key: string, size: string, size_default: int} $cfg
     * @return array<string, mixed>
     */
    private function fetchPage(array $cfg, ?OAuthClient $oauth, string $token, string $day, int $page, int $size, string $mode = self::MODE_UPDATED_AT): array
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = $oauth->request(
                    $this->env->required($cfg['url']) . '?' . http_build_query($mode === self::MODE_ISSUE_DATE
                        ? ['initialIssueDate' => $day, 'finalIssueDate' => $day, 'page' => $page, 'size' => $size]
                        : ['updatedAt' => $day, 'page' => $page, 'size' => $size], '', '&', PHP_QUERY_RFC3986),
                    'GET',
                    ['Accept: application/json', 'Authorization: Bearer ' . $token, 'x-api-key: ' . $this->env->required($cfg['key'])],
                );
                $decoded = json_decode((string) $response['body'], true);
                if (!is_array($decoded)) {
                    throw new RuntimeException('Resposta da Furk em formato inesperado.');
                }
                if (($decoded['success'] ?? null) === 'NOK') {
                    throw new RuntimeException('A Furk informou falha na consulta.');
                }

                return $decoded;
            } catch (Throwable $error) {
                if ($attempt === 3) {
                    throw $error;
                }
                sleep(6 * $attempt);
            }
        }

        throw new RuntimeException('Não foi possível consultar a Furk.');
    }
}
