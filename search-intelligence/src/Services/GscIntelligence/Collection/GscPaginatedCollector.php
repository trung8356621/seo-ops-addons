<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Omnichannel\Addons\SearchIntelligence\Models\SeoGscProperty;
use Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleSyncService;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\GscLegacySyncDailyFactsWriter;
use Omnichannel\Addons\SearchIntelligence\Support\GscIntelligence\GscMonthlyPeriod;

/**
 * Safe GSC collection for one site and one calendar month, resumable from checkpoints.
 *
 * Dataset "performance" (Website Performance): dimensions [date] → seo_gsc_site_daily_performance.
 * Dataset "query" (Query & Page Intelligence): dimensions [date, query], one request series per day,
 * rowLimit 5000, startRow += rows until a page returns fewer than 5000 rows → seo_gsc_daily_metrics.
 *
 * A finished pagination means Google returned every row it exposes through the API for that day. It does not
 * mean every real query is present: Google omits anonymized queries and applies its own data limits.
 */
final class GscPaginatedCollector
{
    public const ROW_LIMIT = 5000;

    public const WRITE_CHUNK = 1000;

    public const DATASET_PERFORMANCE = 'performance';

    public const DATASET_QUERY = 'query';

    public const MAX_ATTEMPTS = 4;

    public const DATA_LAG_DAYS = 2;

    /**
     * Checked between pages. Worst case after the budget: one page with all retries
     * (4 × 40 s HTTP timeout + 2/4/8 s backoff ≈ 174 s), so budget + 174 s must stay under the job timeout.
     */
    public const DEFAULT_TIME_BUDGET_SECONDS = 90;

    /** @var callable(int): void */
    private $sleeper;

    public function __construct(
        private readonly GoogleSearchConsoleSyncService $api,
        private readonly GscLegacySyncDailyFactsWriter $properties,
        private readonly GscQueryRowsBulkWriter $writer,
        private readonly GscCollectionCheckpointStore $checkpoints,
    ) {
        $this->sleeper = static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @var (callable(int, int): array<string, mixed>)|null */
    private $contextResolver = null;

    /** Tests replace real sleeping. */
    public function setSleeper(callable $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    /** Tests replace mapping/OAuth resolution; the HTTP call itself still goes through fetchSearchAnalytics. */
    public function setContextResolver(?callable $resolver): void
    {
        $this->contextResolver = $resolver;
    }

    /**
     * @param  array{datasets?: list<string>, time_budget_seconds?: int, run_ref?: string, heartbeat?: callable}  $options
     * @return array<string, mixed> ok, complete, retryable, message, query_count, daily_facts_count, …
     */
    public function syncMonth(int $siteId, int $userId, string $month, array $options = []): array
    {
        $month = GscMonthlyPeriod::normalize($month);
        [$from, $endOfMonth] = GscMonthlyPeriod::bounds($month);
        $maxEnd = now()->subDays(self::DATA_LAG_DAYS)->toDateString();
        $to = $endOfMonth <= $maxEnd ? $endOfMonth : $maxEnd;
        $base = ['period_key' => $month, 'date_from' => $from, 'date_to' => $to, 'collector' => 'paginated_v1'];
        if ($from > $to) {
            return $base + ['ok' => false, 'complete' => false, 'retryable' => false, 'message' => 'Tháng chưa có dữ liệu GSC hoàn chỉnh.', 'query_count' => 0];
        }
        $datasets = $options['datasets'] ?? [self::DATASET_PERFORMANCE, self::DATASET_QUERY];
        $deadline = microtime(true) + max(0.0, (float) ($options['time_budget_seconds'] ?? self::DEFAULT_TIME_BUDGET_SECONDS));
        $runRef = (string) ($options['run_ref'] ?? ('gscc_'.Str::lower((string) Str::ulid())));
        $heartbeat = $options['heartbeat'] ?? null;

        $lock = Cache::lock('gsc-collect:'.$siteId, 600);
        if (! $lock->get()) {
            return $base + ['ok' => false, 'complete' => false, 'retryable' => true, 'busy' => true, 'message' => 'Website này đang có job thu thập GSC khác.', 'query_count' => 0];
        }
        try {
            $ctx = $this->contextResolver !== null
                ? ($this->contextResolver)($siteId, $userId)
                : $this->api->apiContextForSite($siteId, $userId);
            if (($ctx['ok'] ?? false) !== true) {
                return $base + ['ok' => false, 'complete' => false, 'retryable' => false, 'message' => (string) ($ctx['message'] ?? 'gsc_context_unavailable'), 'query_count' => 0];
            }
            $property = $this->properties->ensureProperty($siteId, (string) $ctx['property_url'], (int) ($ctx['mapping_id'] ?? 0) ?: null);
            if (! $property instanceof SeoGscProperty) {
                return $base + ['ok' => false, 'complete' => false, 'retryable' => false, 'message' => 'Không tạo được GSC property nội bộ.', 'query_count' => 0];
            }

            $stats = ['pages' => 0, 'rows_fetched' => 0, 'days_completed' => 0, 'performance_days' => 0];
            if (in_array(self::DATASET_PERFORMANCE, $datasets, true)) {
                $perf = $this->collectPerformance($property, $ctx, $from, $to, $runRef);
                if ($perf['ok'] !== true) {
                    return $base + $perf + ['complete' => false, 'query_count' => 0];
                }
                $stats['performance_days'] = $perf['days'];
            }

            if (in_array(self::DATASET_QUERY, $datasets, true)) {
                foreach ($this->datesBetween($from, $to) as $day) {
                    // At least one page per call, so every job run makes progress.
                    if ($stats['pages'] > 0 && microtime(true) >= $deadline) {
                        return $base + $this->monthCounts($property, $from, $to) + $stats + [
                            'ok' => true,
                            'complete' => false,
                            'message' => 'Đã lưu checkpoint đến ngày '.$day.'. Lần chạy tiếp sẽ đọc tiếp từ đây.',
                            'resume_day' => $day,
                        ];
                    }
                    $result = $this->collectQueryDay($property, $ctx, $day, $runRef, $deadline, $heartbeat, $stats);
                    if ($result['ok'] !== true) {
                        return $base + $this->monthCounts($property, $from, $to) + $stats + $result + ['complete' => false];
                    }
                    if (($result['complete'] ?? true) === false) {
                        return $base + $this->monthCounts($property, $from, $to) + $stats + [
                            'ok' => true,
                            'complete' => false,
                            'message' => 'Đã lưu checkpoint giữa ngày '.$day.'. Lần chạy tiếp sẽ đọc tiếp từ startRow đã lưu.',
                            'resume_day' => $day,
                        ];
                    }
                }
            }

            $property->last_synced_at = now();
            $property->save();

            return $base + $this->monthCounts($property, $from, $to) + $stats + [
                'ok' => true,
                'complete' => true,
                'message' => 'Đã thu thập đủ các trang Google trả về cho tháng '.$month.'.',
            ];
        } catch (\Throwable $e) {
            Log::error('gsc.paginated.sync_failed', ['site_id' => $siteId, 'month' => $month, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return $base + ['ok' => false, 'complete' => false, 'retryable' => true, 'message' => mb_substr($e->getMessage(), 0, 300), 'query_count' => 0];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{ok: bool, days?: int, message?: string, retryable?: bool, status?: int}
     */
    private function collectPerformance(SeoGscProperty $property, array $ctx, string $from, string $to, string $runRef): array
    {
        $siteId = (int) $property->site_id;
        $done = $this->checkpoints->forRange($siteId, self::DATASET_PERFORMANCE, $from, $to);
        $days = $this->datesBetween($from, $to);
        $pending = array_values(array_filter($days, static fn (string $d): bool => ($done[$d]->status ?? '') !== 'complete'));
        if ($pending === []) {
            return ['ok' => true, 'days' => count($days)];
        }
        $start = $pending[0];
        $end = $pending[count($pending) - 1];
        $returned = [];
        $startRow = 0;
        do {
            $page = $this->fetchPage($ctx, $start, $end, ['date'], $startRow);
            if ($page['ok'] !== true) {
                foreach ($pending as $day) {
                    $this->checkpoints->save($siteId, (int) $property->id, self::DATASET_PERFORMANCE, $day, [
                        'status' => 'failed', 'run_ref' => $runRef, 'attempts' => (int) ($page['attempts'] ?? 1),
                        'last_error_code' => (string) ($page['status'] ?? ''), 'last_error' => mb_substr((string) $page['message'], 0, 500),
                    ]);
                }

                return ['ok' => false, 'message' => (string) $page['message'], 'retryable' => (bool) ($page['retryable'] ?? false), 'status' => $page['status'] ?? null];
            }
            $rows = $page['rows'];
            $this->writer->writePerformance($property, $rows, $runRef);
            foreach ($rows as $row) {
                $returned[(string) ($row['keys'][0] ?? '')] = true;
            }
            $count = count($rows);
            $startRow += $count;
            unset($rows, $page);
        } while ($count >= self::ROW_LIMIT);

        foreach ($pending as $day) {
            // A day Google did not return has no impressions: queried and complete, not missing.
            $this->checkpoints->save($siteId, (int) $property->id, self::DATASET_PERFORMANCE, $day, [
                'status' => 'complete', 'run_ref' => $runRef, 'pages_fetched' => 1,
                'rows_fetched' => isset($returned[$day]) ? 1 : 0, 'last_page_rows' => isset($returned[$day]) ? 1 : 0,
                'next_start_row' => 0, 'attempts' => 0, 'last_error_code' => null, 'last_error' => null,
                'completed_at' => now(),
            ]);
        }

        return ['ok' => true, 'days' => count($days)];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, int>  $stats
     * @return array<string, mixed>
     */
    private function collectQueryDay(SeoGscProperty $property, array $ctx, string $day, string $runRef, float $deadline, ?callable $heartbeat, array &$stats): array
    {
        $siteId = (int) $property->site_id;
        $propertyId = (int) $property->id;
        $cp = $this->checkpoints->get($siteId, self::DATASET_QUERY, $day);
        if ($cp !== null && $cp->status === 'complete') {
            return ['ok' => true, 'complete' => true];
        }
        $startRow = (int) ($cp->next_start_row ?? 0);
        $pages = (int) ($cp->pages_fetched ?? 0);
        $fetched = (int) ($cp->rows_fetched ?? 0);
        $this->checkpoints->save($siteId, $propertyId, self::DATASET_QUERY, $day, [
            'status' => 'running',
            'run_ref' => $runRef,
            'started_at' => $cp->started_at ?? now(),
        ]);

        while (true) {
            $page = $this->fetchPage($ctx, $day, $day, ['date', 'query'], $startRow);
            if ($page['ok'] !== true) {
                $this->checkpoints->save($siteId, $propertyId, self::DATASET_QUERY, $day, [
                    'status' => 'failed',
                    'next_start_row' => $startRow,
                    'attempts' => (int) ($page['attempts'] ?? 1),
                    'last_error_code' => (string) ($page['status'] ?? ''),
                    'last_error' => mb_substr((string) $page['message'], 0, 500),
                ]);

                return [
                    'ok' => false,
                    'retryable' => (bool) ($page['retryable'] ?? false),
                    'status' => $page['status'] ?? null,
                    'message' => 'GSC lỗi khi đọc ngày '.$day.' từ dòng '.$startRow.': '.$page['message'],
                    'failed_day' => $day,
                    'failed_start_row' => $startRow,
                ];
            }
            $count = count($page['rows']);
            $this->writer->write($property, $page['rows'], $runRef);
            unset($page);
            $startRow += $count;
            $pages++;
            $fetched += $count;
            $stats['pages']++;
            $stats['rows_fetched'] += $count;
            $complete = $count < self::ROW_LIMIT;
            $this->checkpoints->save($siteId, $propertyId, self::DATASET_QUERY, $day, [
                'status' => $complete ? 'complete' : 'running',
                'next_start_row' => $startRow,
                'pages_fetched' => $pages,
                'rows_fetched' => $fetched,
                'last_page_rows' => $count,
                'attempts' => 0,
                'last_error_code' => null,
                'last_error' => null,
                'completed_at' => $complete ? now() : null,
            ]);
            if ($heartbeat !== null) {
                $heartbeat(['day' => $day, 'start_row' => $startRow, 'pages' => $pages]);
            }
            if ($complete) {
                $stats['days_completed']++;

                return ['ok' => true, 'complete' => true];
            }
            if (microtime(true) >= $deadline) {
                return ['ok' => true, 'complete' => false];
            }
        }
    }

    /**
     * One API page with bounded retry/backoff for rate limits, transient server errors and connection errors.
     *
     * @param  array<string, mixed>  $ctx
     * @param  list<string>  $dimensions
     * @return array{ok: bool, rows: list<array<string, mixed>>, message: string, status?: int|null, retryable?: bool, attempts: int}
     */
    private function fetchPage(array $ctx, string $from, string $to, array $dimensions, int $startRow): array
    {
        $last = ['ok' => false, 'rows' => [], 'message' => 'not_called', 'status' => null, 'retryable' => true, 'attempts' => 0];
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $res = $this->api->fetchSearchAnalytics((string) $ctx['token'], (string) $ctx['encoded_property'], $from, $to, $dimensions, self::ROW_LIMIT, $startRow);
            } catch (\Throwable $e) {
                $res = ['ok' => false, 'rows' => [], 'message' => mb_substr($e->getMessage(), 0, 240), 'status' => 0, 'retryable' => true];
            }
            if (($res['ok'] ?? false) === true) {
                return ['ok' => true, 'rows' => $res['rows'] ?? [], 'message' => '', 'status' => $res['status'] ?? 200, 'attempts' => $attempt];
            }
            $last = [
                'ok' => false,
                'rows' => [],
                'message' => (string) ($res['message'] ?? 'gsc_error'),
                'status' => $res['status'] ?? null,
                'retryable' => (bool) ($res['retryable'] ?? false),
                'attempts' => $attempt,
            ];
            if (! $last['retryable'] || $attempt === self::MAX_ATTEMPTS) {
                break;
            }
            $base = ((int) $last['status']) === 429 ? 10 : 2;
            ($this->sleeper)(min(60, $base * (2 ** ($attempt - 1))));
        }

        return $last;
    }

    /** @return array{query_count: int, daily_facts_count: int} */
    private function monthCounts(SeoGscProperty $property, string $from, string $to): array
    {
        $count = (int) DB::connection('omi_seo_ai')->table(GscQueryRowsBulkWriter::TABLE)
            ->where('property_id', (int) $property->id)
            ->whereBetween('metric_date', [$from, $to])
            ->count();

        return ['query_count' => $count, 'daily_facts_count' => $count];
    }

    /** @return list<string> */
    private function datesBetween(string $from, string $to): array
    {
        $out = [];
        $cursor = new \DateTimeImmutable($from);
        $last = new \DateTimeImmutable($to);
        while ($cursor <= $last) {
            $out[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }

        return $out;
    }
}
