<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchIntelligence\Models\SeoGscProperty;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection\GscCollectionReadModel;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection\GscPaginatedCollector;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\GscFactHashService;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\GscLegacySyncDailyFactsWriter;
use Tests\TestCase;

/**
 * Safe pagination: rowLimit 5000, startRow paging until a short page, per-day checkpoints, resume, no duplicates.
 * Google is faked at the HTTP layer; nothing leaves the process.
 */
final class GscPaginatedCollectorTest extends TestCase
{
    private const SITE = 901;

    private const MONTH = '2026-03';

    /** @var array<string, int> rows Google holds per day */
    private array $rowsPerDay = [];

    /** @var array<string, array{clicks: int, impressions: int}> */
    private array $perfPerDay = [];

    /** @var list<array{dimensions: list<string>, start: string, end: string, start_row: int, row_limit: int}> */
    private array $calls = [];

    /** @var array<string, int> "day:startRow" → HTTP status to return once */
    private array $failOnce = [];

    /** @var list<int> */
    private array $sleeps = [];

    private GscPaginatedCollector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection('omi_seo_ai');
        foreach (['seo_gsc_collection_checkpoints', 'seo_gsc_site_daily_performance', 'seo_gsc_query_mappings', 'seo_gsc_daily_metrics', 'seo_gsc_sync_runs', 'seo_gsc_properties'] as $t) {
            $schema->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_07_28_180000_create_gsc_intelligence_tables.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_220000_create_gsc_collection_tables.php')->up();

        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(5, 0));
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->fakeGoogle($request));

        $this->collector = app(GscPaginatedCollector::class);
        $this->collector->setSleeper(function (int $s): void {
            $this->sleeps[] = $s;
        });
        $this->collector->setContextResolver(static fn (): array => [
            'ok' => true, 'message' => '', 'token' => 'test-token', 'encoded_property' => rawurlencode('sc-domain:site.test'),
            'property_url' => 'sc-domain:site.test', 'mapping_id' => 0,
        ]);
    }

    public function test_page_boundaries_zero_under_exact_and_many_pages(): void
    {
        $this->rowsPerDay = ['2026-03-01' => 0, '2026-03-02' => 1234, '2026-03-03' => 5000, '2026-03-04' => 12345];
        $this->perfPerDay = ['2026-03-02' => ['clicks' => 40, 'impressions' => 9000]];

        $result = $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertTrue($result['ok']);
        self::assertTrue($result['complete']);
        self::assertSame(1234 + 5000 + 12345, $this->queryRowCount());
        self::assertSame(1234 + 5000 + 12345, $result['query_count']);

        // 0 rows → one page; < 5000 → one page; exactly 5000 → a second, empty page; 12345 → 5000/5000/2345.
        self::assertSame([0], $this->startRowsFor('2026-03-01'));
        self::assertSame([0], $this->startRowsFor('2026-03-02'));
        self::assertSame([0, 5000], $this->startRowsFor('2026-03-03'));
        self::assertSame([0, 5000, 10000], $this->startRowsFor('2026-03-04'));
        foreach ($this->calls as $call) {
            self::assertSame(5000, $call['row_limit']);
            if ($call['dimensions'] === ['date', 'query']) {
                self::assertSame($call['start'], $call['end'], 'query pages are requested one day at a time');
            }
        }

        $cp = $this->checkpoint('2026-03-04');
        self::assertSame('complete', $cp->status);
        self::assertSame(3, (int) $cp->pages_fetched);
        self::assertSame(12345, (int) $cp->rows_fetched);
        self::assertSame(2345, (int) $cp->last_page_rows);
        self::assertSame(12345, (int) $cp->next_start_row);
        self::assertSame('complete', $this->checkpoint('2026-03-01')->status);
        self::assertSame(31, DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')->where('dataset', 'query')->where('status', 'complete')->count());

        // Website Performance comes from the date-only request, not from summing query rows.
        $perf = DB::connection('omi_seo_ai')->table('seo_gsc_site_daily_performance')->where('metric_date', '2026-03-02')->first();
        self::assertSame(9000, (int) $perf->impressions);
        self::assertSame(31, DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')->where('dataset', 'performance')->where('status', 'complete')->count());
    }

    public function test_error_mid_pagination_keeps_checkpoint_and_resume_continues_without_duplicates(): void
    {
        $this->rowsPerDay = ['2026-03-05' => 12000];
        $this->failOnce = ['2026-03-05:5000' => 403];

        $first = $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertFalse($first['ok']);
        self::assertFalse($first['retryable'], '403 is not retried');
        self::assertSame('2026-03-05', $first['failed_day']);
        self::assertSame(5000, $first['failed_start_row']);
        self::assertSame(5000, $this->queryRowCount(), 'the first page stays saved');
        $cp = $this->checkpoint('2026-03-05');
        self::assertSame('failed', $cp->status);
        self::assertSame(5000, (int) $cp->next_start_row);
        self::assertSame('403', $cp->last_error_code);

        $this->calls = [];
        $second = $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertTrue($second['complete']);
        self::assertSame([5000, 10000], $this->startRowsFor('2026-03-05'), 'resume starts at the saved startRow');
        self::assertSame([], $this->startRowsFor('2026-03-01'), 'completed days are not requested again');
        self::assertSame(12000, $this->queryRowCount());
        self::assertSame(0, $this->duplicateCount());

        // A third run finds everything complete and calls Google only for nothing.
        $this->calls = [];
        $third = $this->collector->syncMonth(self::SITE, 2, self::MONTH);
        self::assertTrue($third['complete']);
        self::assertSame([], $this->calls);
        self::assertSame(12000, $this->queryRowCount());
    }

    public function test_rate_limit_and_server_errors_retry_with_backoff(): void
    {
        $this->rowsPerDay = ['2026-03-06' => 7000];
        $this->failOnce = ['2026-03-06:5000' => 429, '2026-03-06:0' => 503];

        $result = $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertTrue($result['complete']);
        self::assertSame([0, 0, 5000, 5000], $this->startRowsFor('2026-03-06'));
        self::assertSame([2, 10], $this->sleeps, '503 backs off 2 s, 429 backs off 10 s');
        self::assertSame(7000, $this->queryRowCount());
    }

    public function test_time_budget_saves_checkpoint_between_pages_and_next_call_resumes(): void
    {
        $this->rowsPerDay = ['2026-03-01' => 11000];

        $first = $this->collector->syncMonth(self::SITE, 2, self::MONTH, ['time_budget_seconds' => 0]);

        self::assertTrue($first['ok']);
        self::assertFalse($first['complete']);
        self::assertSame('2026-03-01', $first['resume_day']);
        self::assertSame(5000, $this->queryRowCount());
        self::assertSame('running', $this->checkpoint('2026-03-01')->status);
        self::assertSame(5000, (int) $this->checkpoint('2026-03-01')->next_start_row);

        $this->calls = [];
        $second = $this->collector->syncMonth(self::SITE, 2, self::MONTH, ['time_budget_seconds' => 0]);
        self::assertFalse($second['complete']);
        self::assertSame([5000], $this->startRowsFor('2026-03-01'));

        $this->calls = [];
        $third = $this->collector->syncMonth(self::SITE, 2, self::MONTH);
        self::assertTrue($third['complete']);
        self::assertSame([10000], $this->startRowsFor('2026-03-01'));
        self::assertSame(11000, $this->queryRowCount());
        self::assertSame(0, $this->duplicateCount());
    }

    public function test_existing_legacy_rows_are_updated_in_place_and_aggregates_are_exact(): void
    {
        // A row from the old 25000-row collector, hashed the same way as GscLegacySyncDailyFactsWriter.
        $property = app(GscLegacySyncDailyFactsWriter::class)->ensureProperty(self::SITE, 'sc-domain:site.test');
        self::assertInstanceOf(SeoGscProperty::class, $property);
        $hash = app(GscFactHashService::class)->dataHash((string) $property->public_ref, '2026-03-07', 'q0', '', '', '', 'none');
        DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->insert([
            'site_id' => self::SITE, 'property_id' => $property->id, 'metric_date' => '2026-03-07', 'search_type' => 'web',
            'query' => 'q0', 'normalized_query' => 'q0', 'normalized_query_hash' => hash('sha256', 'q0'),
            'clicks' => 99, 'impressions' => 999, 'ctr' => 0.1, 'position' => 9.0,
            'source' => 'gsc_api', 'source_ref' => 'legacy_sync:2026-03:1', 'data_hash' => $hash,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->rowsPerDay = ['2026-03-07' => 3];
        $this->perfPerDay = ['2026-03-07' => ['clicks' => 50, 'impressions' => 700]];

        $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertSame(3, $this->queryRowCount(), 'legacy row is reused, not duplicated');
        $row = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->where('data_hash', $hash)->first();
        self::assertSame(1, (int) $row->clicks, 'values replaced by the fresh API value');
        self::assertSame(10, (int) $row->impressions);

        $summary = app(GscCollectionReadModel::class)->summary([self::SITE], '2026-03-01', '2026-03-31');
        $site = $summary['sites'][self::SITE];
        self::assertTrue($site['performance']['complete']);
        self::assertSame(50, $site['performance']['clicks']);
        self::assertSame(700, $site['performance']['impressions']);
        self::assertSame(['2026-03' => ['clicks' => 50, 'impressions' => 700]], $site['performance']['monthly']);
        self::assertSame('paginated', $site['query']['status']);
        self::assertSame(31, $site['query']['days_paginated']);
        self::assertSame([], $site['query']['legacy_capped_months']);
    }

    public function test_case_variants_in_one_page_merge_into_one_row(): void
    {
        $this->rowsPerDay = ['2026-03-08' => 2];
        $this->caseVariants = true;

        $this->collector->syncMonth(self::SITE, 2, self::MONTH);

        self::assertSame(1, $this->queryRowCount());
        $row = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->first();
        self::assertSame(2, (int) $row->clicks);
        self::assertSame(20, (int) $row->impressions);
    }

    public function test_read_model_flags_legacy_capped_months_until_paginated(): void
    {
        $property = app(GscLegacySyncDailyFactsWriter::class)->ensureProperty(self::SITE, 'sc-domain:site.test');
        $rows = [];
        for ($i = 0; $i < 23750; $i++) {
            $rows[] = [
                'site_id' => self::SITE, 'property_id' => $property->id, 'metric_date' => '2026-02-'.str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT),
                'search_type' => 'web', 'query' => 'k'.$i, 'clicks' => 0, 'impressions' => 1, 'source' => 'gsc_api', 'data_hash' => hash('sha256', 'k'.$i),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->insert($chunk);
        }

        $summary = app(GscCollectionReadModel::class)->summary([self::SITE], '2026-01-01', '2026-03-31');
        self::assertSame(['2026-02'], $summary['sites'][self::SITE]['query']['legacy_capped_months']);
        self::assertSame('legacy_capped', $summary['sites'][self::SITE]['query']['status']);
        self::assertFalse($summary['sites'][self::SITE]['performance']['complete']);

        // Window starting mid-month: the cap is judged on the whole month, the tail inside the window is what was cut.
        $tail = app(GscCollectionReadModel::class)->summary([self::SITE], '2026-02-16', '2026-03-31');
        self::assertSame(['2026-02'], $tail['sites'][self::SITE]['query']['legacy_capped_months']);
    }

    private bool $caseVariants = false;

    private function fakeGoogle(Request $request): \GuzzleHttp\Promise\PromiseInterface
    {
        $body = $request->data();
        $dims = $body['dimensions'] ?? [];
        $start = (string) $body['startDate'];
        $startRow = (int) ($body['startRow'] ?? 0);
        $limit = (int) $body['rowLimit'];
        $this->calls[] = ['dimensions' => $dims, 'start' => $start, 'end' => (string) $body['endDate'], 'start_row' => $startRow, 'row_limit' => $limit];

        $key = $start.':'.$startRow;
        if ($dims === ['date', 'query'] && isset($this->failOnce[$key])) {
            $status = $this->failOnce[$key];
            unset($this->failOnce[$key]);

            return Http::response(['error' => ['message' => 'fake '.$status]], $status);
        }
        if ($dims === ['date']) {
            $rows = [];
            foreach ($this->perfPerDay as $day => $m) {
                if ($day >= $start && $day <= $body['endDate']) {
                    $rows[] = ['keys' => [$day], 'clicks' => $m['clicks'], 'impressions' => $m['impressions'], 'ctr' => $m['clicks'] / max(1, $m['impressions']), 'position' => 4.5];
                }
            }

            return Http::response(['rows' => $rows]);
        }
        $total = $this->rowsPerDay[$start] ?? 0;
        $rows = [];
        for ($i = $startRow; $i < min($total, $startRow + $limit); $i++) {
            $query = $this->caseVariants ? ($i === 0 ? 'Balo' : 'balo') : 'q'.$i;
            $rows[] = ['keys' => [$start, $query], 'clicks' => 1, 'impressions' => 10, 'ctr' => 0.1, 'position' => 3.0];
        }

        return Http::response($rows === [] ? [] : ['rows' => $rows]);
    }

    /** @return list<int> */
    private function startRowsFor(string $day): array
    {
        return array_values(array_map(
            static fn (array $c): int => $c['start_row'],
            array_filter($this->calls, static fn (array $c): bool => $c['dimensions'] === ['date', 'query'] && $c['start'] === $day),
        ));
    }

    private function checkpoint(string $day): object
    {
        return DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')
            ->where('site_id', self::SITE)->where('dataset', 'query')->where('metric_date', $day)->first();
    }

    private function queryRowCount(): int
    {
        return DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->where('site_id', self::SITE)->count();
    }

    private function duplicateCount(): int
    {
        return (int) DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
            ->selectRaw('COUNT(*) - COUNT(DISTINCT data_hash) AS d')->value('d');
    }
}
