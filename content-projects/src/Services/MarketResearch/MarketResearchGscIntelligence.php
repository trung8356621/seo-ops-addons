<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscCoverage;

/**
 * Internal search evidence for Market Research, read from data SEO-OPS already synced. Read-only, bounded:
 *
 *  - Website Performance (seo_gsc_site_daily_performance, fallback: sum of query rows) over the last 12 months:
 *    monthly series, seasonality index, long-term trend, last 28/90 days vs the previous 28/90 days.
 *    One grouped read per cluster, at most 366 rows per website.
 *  - Query intelligence (seo_gsc_daily_metrics, date×query rows) over the last 90 days: one grouped read per
 *    website capped at QUERY_POOL rows ordered by impressions, then derived lists (top, rising, declining, new,
 *    position 4–20 opportunities) plus totals over the whole window so coverage is explicit.
 *  - Targeted retrieval (queries()): terms/contains filter with its own limit, for anything outside the lists.
 *
 * Everything here is internal evidence about the Owner's websites, never market size.
 */
final class MarketResearchGscIntelligence
{
    private const C = 'omi_seo_ai';

    public const QUERY_POOL = 2000;

    public const LIST_SIZE = 50;

    /**
     * @param  list<int>  $siteIds
     * @return array{window: array<string, string>, sites: array<int, array<string, mixed>>}
     */
    public function forSites(array $siteIds, ?string $asOf = null): array
    {
        $end = Carbon::parse($asOf ?? now()->subDays(PlanningGscCoverage::DATA_LAG_DAYS)->toDateString())->startOfDay();
        $start = $end->copy()->subDays(364);
        $window = ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'days' => 365, 'query_window_days' => 90];
        $daily = $this->daily($siteIds, $window['start'], $window['end']);
        $sites = [];
        foreach ($siteIds as $siteId) {
            $rows = $daily['rows'][$siteId] ?? [];
            $perf = $this->performance($rows, $start, $end);
            $perf['source'] = $daily['source'];
            $queries = $this->queryIntelligence($siteId, $end);
            $sites[$siteId] = [
                'site_id' => $siteId,
                'available' => $perf['days_with_data'] > 0 || ($queries['distinct_queries'] ?? 0) > 0,
                'performance' => $perf,
                'queries' => $queries,
                'limitations' => array_values(array_filter([
                    $perf['days_with_data'] < 300 ? 'Dữ liệu hiệu suất có '.$perf['days_with_data'].'/365 ngày; mùa vụ và xu hướng dài hạn chỉ mang tính tham khảo.' : null,
                    'Chỉ có tối đa 12 tháng: không so sánh cùng kỳ năm trước (YoY).',
                    $daily['source'] === 'query_rows_sum' ? 'Tổng hiệu suất lấy từ tổng dòng truy vấn (thiếu truy vấn ẩn danh), thấp hơn số Website Performance thật.' : null,
                    ($queries['coverage']['pool_truncated'] ?? false) ? 'Danh sách truy vấn lấy từ '.self::QUERY_POOL.' truy vấn nhiều hiển thị nhất; dùng action gsc-queries để tra cứu truy vấn khác.' : null,
                ])),
                'captured_at' => now()->toIso8601String(),
            ];
        }

        return ['window' => $window, 'sites' => $sites];
    }

    /**
     * Targeted retrieval for the agent: queries containing any of $terms over the last $days days.
     *
     * @param  list<string>  $terms
     * @return array<string, mixed>
     */
    public function queries(int $siteId, array $terms, int $days = 90, int $limit = 200, string $sort = 'impressions', ?string $asOf = null): array
    {
        $terms = array_values(array_slice(array_unique(array_filter(array_map(static fn ($t): string => mb_strtolower(trim((string) $t)), $terms), static fn (string $t): bool => $t !== '' && mb_strlen($t) <= 100)), 0, MarketResearchContract::LIMITS['gsc_query_terms']));
        $days = in_array($days, [28, 90, 180, 365], true) ? $days : 90;
        $limit = max(1, min(MarketResearchContract::LIMITS['gsc_query_rows'], $limit));
        $sort = in_array($sort, ['impressions', 'clicks', 'position'], true) ? $sort : 'impressions';
        $end = Carbon::parse($asOf ?? now()->subDays(PlanningGscCoverage::DATA_LAG_DAYS)->toDateString())->startOfDay();
        $start = $end->copy()->subDays($days - 1);
        $out = ['site_id' => $siteId, 'window' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'days' => $days], 'terms' => $terms, 'sort' => $sort, 'limit' => $limit, 'rows' => [], 'truncated' => false, 'source_ref' => 'SYS-GSCQ-'.$siteId];
        if (! $this->hasQueryTable()) {
            return $out + ['available' => false];
        }
        $q = $this->queryRows($siteId, $start->toDateString(), $end->toDateString());
        if ($terms !== []) {
            $q->where(function ($w) use ($terms): void {
                foreach ($terms as $t) {
                    // LOWER() + LIKE: case-insensitive on PostgreSQL (LIKE is case-sensitive there), MySQL and sqlite.
                    $w->orWhereRaw("LOWER(query) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $t).'%']);
                }
            });
        }
        $rows = $q->selectRaw('query, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(COALESCE(position, 0) * impressions) AS pos_w')
            ->groupBy('query')
            ->orderBy($sort === 'position' ? 'impressions' : $sort, 'desc')
            ->limit($limit + 1)
            ->get();
        $out['truncated'] = $rows->count() > $limit;
        $out['rows'] = $rows->take($limit)->map(fn ($r): array => $this->queryRow($r))->values()->all();
        if ($sort === 'position') {
            usort($out['rows'], static fn (array $a, array $b): int => ($a['position'] ?? 999) <=> ($b['position'] ?? 999));
        }

        return $out + ['available' => true];
    }

    /** @return array{source: string, rows: array<int, list<array{date: string, clicks: int, impressions: int, pos_w: float}>>} */
    private function daily(array $siteIds, string $start, string $end): array
    {
        $out = ['source' => 'none', 'rows' => []];
        if ($siteIds === []) {
            return $out;
        }
        try {
            $schema = Schema::connection(self::C);
            if ($schema->hasTable('seo_gsc_site_daily_performance')) {
                $rows = DB::connection(self::C)->table('seo_gsc_site_daily_performance')
                    ->whereIn('site_id', $siteIds)->whereBetween('metric_date', [$start, $end])
                    ->where('search_type', 'web')
                    ->selectRaw('site_id, metric_date, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(COALESCE(position, 0) * impressions) AS pos_w')
                    ->groupBy('site_id', 'metric_date')->get();
                if ($rows->isNotEmpty()) {
                    $out['source'] = 'website_performance';
                    foreach ($rows as $r) {
                        $out['rows'][(int) $r->site_id][] = ['date' => substr((string) $r->metric_date, 0, 10), 'clicks' => (int) $r->clicks, 'impressions' => (int) $r->impressions, 'pos_w' => (float) $r->pos_w];
                    }

                    return $out;
                }
            }
            if ($this->hasQueryTable()) {
                $q = DB::connection(self::C)->table('seo_gsc_daily_metrics')->whereIn('site_id', $siteIds)->whereBetween('metric_date', [$start, $end]);
                if ($schema->hasColumn('seo_gsc_daily_metrics', 'page')) {
                    $q->where(fn ($w) => $w->whereNull('page')->orWhere('page', ''));
                }
                $rows = $q->selectRaw('site_id, metric_date, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(COALESCE(position, 0) * impressions) AS pos_w')
                    ->groupBy('site_id', 'metric_date')->get();
                if ($rows->isNotEmpty()) {
                    $out['source'] = 'query_rows_sum';
                    foreach ($rows as $r) {
                        $out['rows'][(int) $r->site_id][] = ['date' => substr((string) $r->metric_date, 0, 10), 'clicks' => (int) $r->clicks, 'impressions' => (int) $r->impressions, 'pos_w' => (float) $r->pos_w];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('market_research.gsc.daily_failed', ['error' => $e->getMessage()]);
            $out['source'] = 'error';
        }

        return $out;
    }

    /**
     * @param  list<array{date: string, clicks: int, impressions: int, pos_w: float}>  $rows
     * @return array<string, mixed>
     */
    private function performance(array $rows, Carbon $start, Carbon $end): array
    {
        $byDate = [];
        foreach ($rows as $r) {
            $byDate[$r['date']] = $r;
        }
        $sum = static function (Carbon $from, Carbon $to) use ($byDate): array {
            $c = 0;
            $i = 0;
            $p = 0.0;
            $d = 0;
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $r = $byDate[$day->toDateString()] ?? null;
                if ($r !== null) {
                    $c += $r['clicks'];
                    $i += $r['impressions'];
                    $p += $r['pos_w'];
                    $d++;
                }
            }

            return ['clicks' => $c, 'impressions' => $i, 'ctr' => $i > 0 ? round($c / $i, 4) : null, 'position' => $i > 0 ? round($p / $i, 1) : null, 'days' => $d];
        };
        $change = static fn (array $a, array $b): array => [
            'clicks_pct' => $b['clicks'] > 0 ? round(($a['clicks'] - $b['clicks']) / $b['clicks'] * 100, 1) : null,
            'impressions_pct' => $b['impressions'] > 0 ? round(($a['impressions'] - $b['impressions']) / $b['impressions'] * 100, 1) : null,
            'position_delta' => $a['position'] !== null && $b['position'] !== null ? round($a['position'] - $b['position'], 1) : null,
        ];
        $windows = [];
        foreach ([28, 90] as $n) {
            $cur = $sum($end->copy()->subDays($n - 1), $end);
            $prev = $sum($end->copy()->subDays(2 * $n - 1), $end->copy()->subDays($n));
            $windows['last_'.$n] = ['current' => $cur, 'previous' => $prev, 'change' => $change($cur, $prev)];
        }

        $monthly = [];
        for ($m = $start->copy()->startOfMonth(); $m->lte($end); $m->addMonth()) {
            $from = $m->copy()->max($start);
            $to = $m->copy()->endOfMonth()->min($end);
            $agg = $sum($from, $to);
            $monthly[] = ['month' => $m->format('Y-m'), 'days_in_window' => (int) $from->diffInDays($to) + 1] + $agg;
        }
        $complete = array_values(array_filter($monthly, static fn (array $m): bool => $m['days'] >= 25 && $m['days'] >= $m['days_in_window'] - 3));
        $seasonality = null;
        $trend = null;
        if (count($complete) >= 6) {
            $perDay = array_map(static fn (array $m): float => $m['impressions'] / max(1, $m['days']), $complete);
            $mean = array_sum($perDay) / count($perDay);
            $index = [];
            foreach ($complete as $i => $m) {
                $index[$m['month']] = $mean > 0 ? round($perDay[$i] / $mean, 2) : null;
            }
            arsort($index);
            $seasonality = [
                'basis' => 'impressions per day vs 12-month mean (1.00 = average)',
                'index' => $index,
                'peak_months' => array_slice(array_keys($index), 0, 3),
                'low_months' => array_slice(array_reverse(array_keys($index)), 0, 3),
                'complete_months' => count($complete),
            ];
            $n = count($perDay);
            $xMean = ($n - 1) / 2;
            $num = 0.0;
            $den = 0.0;
            foreach ($perDay as $x => $y) {
                $num += ($x - $xMean) * ($y - $mean);
                $den += ($x - $xMean) ** 2;
            }
            $slope = $den > 0 ? $num / $den : 0.0;
            $last3 = array_slice($perDay, -3);
            $prev3 = array_slice($perDay, -6, 3);
            $trend = [
                'basis' => 'linear fit of impressions per day across complete months',
                'slope_pct_per_month' => $mean > 0 ? round($slope / $mean * 100, 1) : null,
                'last3_vs_prev3_pct' => array_sum($prev3) > 0 ? round((array_sum($last3) - array_sum($prev3)) / array_sum($prev3) * 100, 1) : null,
                'direction' => $mean > 0 ? ($slope / $mean > 0.02 ? 'up' : ($slope / $mean < -0.02 ? 'down' : 'flat')) : 'unknown',
            ];
        }

        return [
            'days_with_data' => count($byDate),
            'first_date' => $byDate !== [] ? min(array_keys($byDate)) : null,
            'last_date' => $byDate !== [] ? max(array_keys($byDate)) : null,
            'total_12m' => $sum($start, $end),
            'windows' => $windows,
            'monthly' => $monthly,
            'seasonality' => $seasonality,
            'trend' => $trend,
        ];
    }

    /** @return array<string, mixed> */
    private function queryIntelligence(int $siteId, Carbon $end): array
    {
        $empty = ['available' => false, 'distinct_queries' => 0, 'lists' => [], 'coverage' => ['pool_truncated' => false]];
        try {
            if (! $this->hasQueryTable()) {
                return $empty;
            }
            $start90 = $end->copy()->subDays(89)->toDateString();
            $cur28 = $end->copy()->subDays(27)->toDateString();
            $prev28s = $end->copy()->subDays(55)->toDateString();
            $prev28e = $end->copy()->subDays(28)->toDateString();
            $base = $this->queryRows($siteId, $start90, $end->toDateString());
            $totals = (clone $base)->selectRaw('COUNT(DISTINCT query) AS q, SUM(clicks) AS c, SUM(impressions) AS i')->first();
            $distinct = (int) ($totals->q ?? 0);
            if ($distinct === 0) {
                return $empty;
            }
            $pool = (clone $base)
                ->selectRaw('query, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(COALESCE(position, 0) * impressions) AS pos_w,'
                    .' SUM(CASE WHEN metric_date >= ? THEN clicks ELSE 0 END) AS c28, SUM(CASE WHEN metric_date >= ? THEN impressions ELSE 0 END) AS i28,'
                    .' SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN clicks ELSE 0 END) AS cp28, SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN impressions ELSE 0 END) AS ip28',
                    [$cur28, $cur28, $prev28s, $prev28e, $prev28s, $prev28e])
                ->groupBy('query')->orderByDesc('impressions')->limit(self::QUERY_POOL)->get()
                ->map(fn ($r): array => $this->queryRow($r) + ['clicks_28d' => (int) $r->c28, 'impressions_28d' => (int) $r->i28, 'clicks_prev_28d' => (int) $r->cp28, 'impressions_prev_28d' => (int) $r->ip28])
                ->all();
            $poolImpr = array_sum(array_column($pool, 'impressions'));
            $by = static function (array $rows, callable $filter, callable $key, int $n = self::LIST_SIZE): array {
                $rows = array_values(array_filter($rows, $filter));
                usort($rows, static fn (array $a, array $b): int => $key($b) <=> $key($a));

                return array_slice($rows, 0, $n);
            };
            $slim = static fn (array $rows): array => array_map(static fn (array $r): array => array_intersect_key($r, array_flip(['query', 'clicks', 'impressions', 'ctr', 'position', 'impressions_28d', 'impressions_prev_28d', 'clicks_28d', 'clicks_prev_28d'])), $rows);

            return [
                'available' => true,
                'window_days' => 90,
                'distinct_queries' => $distinct,
                'totals_90d' => ['clicks' => (int) ($totals->c ?? 0), 'impressions' => (int) ($totals->i ?? 0)],
                'coverage' => [
                    'pool_size' => count($pool),
                    'pool_truncated' => $distinct > count($pool),
                    'pool_impressions_share' => (int) ($totals->i ?? 0) > 0 ? round($poolImpr / (int) $totals->i, 3) : null,
                ],
                'lists' => [
                    'top_impressions' => $slim(array_slice($pool, 0, self::LIST_SIZE)),
                    'top_clicks' => $slim($by($pool, static fn (array $r): bool => $r['clicks'] > 0, static fn (array $r): int => $r['clicks'])),
                    'rising_28d' => $slim($by($pool, static fn (array $r): bool => $r['impressions_28d'] > $r['impressions_prev_28d'] && $r['impressions_prev_28d'] > 0, static fn (array $r): int => $r['impressions_28d'] - $r['impressions_prev_28d'])),
                    'declining_28d' => $slim($by($pool, static fn (array $r): bool => $r['impressions_28d'] < $r['impressions_prev_28d'], static fn (array $r): int => $r['impressions_prev_28d'] - $r['impressions_28d'])),
                    'new_28d' => $slim($by($pool, static fn (array $r): bool => $r['impressions_prev_28d'] === 0 && $r['impressions_28d'] > 0, static fn (array $r): int => $r['impressions_28d'])),
                    'position_4_20_opportunities' => $slim($by($pool, static fn (array $r): bool => $r['position'] !== null && $r['position'] >= 4 && $r['position'] <= 20, static fn (array $r): int => $r['impressions'])),
                ],
                'source_ref' => 'SYS-GSCQ-'.$siteId,
            ];
        } catch (\Throwable $e) {
            Log::warning('market_research.gsc.queries_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return $empty + ['error' => 'read_failed'];
        }
    }

    private function queryRows(int $siteId, string $start, string $end): \Illuminate\Database\Query\Builder
    {
        $q = DB::connection(self::C)->table('seo_gsc_daily_metrics')
            ->where('site_id', $siteId)
            ->whereBetween('metric_date', [$start, $end])
            ->whereNotNull('query')->where('query', '<>', '');
        if (Schema::connection(self::C)->hasColumn('seo_gsc_daily_metrics', 'page')) {
            $q->where(fn ($w) => $w->whereNull('page')->orWhere('page', ''));
        }
        if (Schema::connection(self::C)->hasColumn('seo_gsc_daily_metrics', 'search_type')) {
            $q->where('search_type', 'web');
        }

        return $q;
    }

    /** @return array{query: string, clicks: int, impressions: int, ctr: ?float, position: ?float} */
    private function queryRow(object $r): array
    {
        $i = (int) $r->impressions;

        return ['query' => (string) $r->query, 'clicks' => (int) $r->clicks, 'impressions' => $i, 'ctr' => $i > 0 ? round((int) $r->clicks / $i, 4) : null, 'position' => $i > 0 ? round((float) $r->pos_w / $i, 1) : null];
    }

    /** Throws when the database cannot be asked: that is not "there is no such table". */
    private function hasQueryTable(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_gsc_daily_metrics') && Schema::connection(self::C)->hasColumn('seo_gsc_daily_metrics', 'query');
    }
}
