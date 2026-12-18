<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;
use Omnichannel\Addons\SearchIntelligence\Jobs\CollectGscMonthJob;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection\GscCollectionReadModel;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection\GscPaginatedCollector;

/**
 * Plans (default, read-only) or queues the paginated GSC backfill for the fixed 12-month window.
 * Nothing calls Google unless --execute is given; jobs run on queue "seo" one after another.
 */
final class GscCollectBackfillCommand extends Command
{
    protected $signature = 'seo:gsc-collect-backfill
        {--user= : Owner user id whose GSC connection is used (required)}
        {--site=* : Site ids (required)}
        {--dataset=all : all | performance | query}
        {--month=* : Limit to YYYY-MM months inside the window}
        {--capped-only : Query dataset only for months near the legacy 25000-row cap}
        {--execute : Queue the jobs. Without it the command only prints the plan}';

    protected $description = 'Plan or queue the paginated GSC backfill (Website Performance + Query rows) with checkpoints.';

    public function handle(SeoDatabaseConnectionService $databaseConnection, GscCollectionReadModel $readModel): int
    {
        $databaseConnection->bootstrapLegacySharedConnection();
        $userId = (int) $this->option('user');
        $siteIds = array_values(array_filter(array_map('intval', (array) $this->option('site'))));
        if ($userId <= 0 || $siteIds === []) {
            $this->error('Cần --user và ít nhất một --site.');

            return self::INVALID;
        }
        if (! $readModel->available()) {
            $this->error('Chưa có bảng seo_gsc_site_daily_performance / seo_gsc_collection_checkpoints. Chạy migration trước.');

            return self::FAILURE;
        }
        $dataset = (string) $this->option('dataset');
        if (! in_array($dataset, ['all', 'performance', 'query'], true)) {
            $this->error('--dataset phải là all, performance hoặc query.');

            return self::INVALID;
        }

        $end = now()->subDays(GscPaginatedCollector::DATA_LAG_DAYS)->startOfDay();
        $start = $end->copy()->subMonthsNoOverflow(12)->addDay();
        $window = [$start->toDateString(), $end->toDateString()];
        $months = [];
        for ($c = $start->copy()->startOfMonth(); $c->lte($end); $c->addMonthNoOverflow()) {
            $months[] = $c->format('Y-m');
        }
        $onlyMonths = array_values(array_filter((array) $this->option('month')));
        if ($onlyMonths !== []) {
            $months = array_values(array_intersect($months, $onlyMonths));
        }

        $summary = $readModel->summary($siteIds, $window[0], $window[1]);
        $plan = [];
        foreach ($siteIds as $siteId) {
            $site = $summary['sites'][$siteId] ?? null;
            $capped = $site['query']['legacy_capped_months'] ?? [];
            foreach ($months as $month) {
                $datasets = [];
                if (in_array($dataset, ['all', 'performance'], true)) {
                    $datasets[] = GscPaginatedCollector::DATASET_PERFORMANCE;
                }
                if (in_array($dataset, ['all', 'query'], true) && (! $this->option('capped-only') || in_array($month, $capped, true))) {
                    $datasets[] = GscPaginatedCollector::DATASET_QUERY;
                }
                if ($datasets === []) {
                    continue;
                }
                $plan[] = ['site_id' => $siteId, 'month' => $month, 'datasets' => $datasets, 'legacy_capped' => in_array($month, $capped, true)];
            }
        }

        $this->info('Window '.$window[0].' → '.$window[1].' · '.count($plan).' job(s) · '.($this->option('execute') ? 'EXECUTE' : 'DRY-RUN'));
        $this->table(['site', 'month', 'datasets', 'legacy capped'], array_map(static fn (array $p): array => [
            $p['site_id'], $p['month'], implode('+', $p['datasets']), $p['legacy_capped'] ? 'yes' : '',
        ], $plan));
        foreach ($summary['sites'] as $site) {
            $this->line(sprintf(
                'site %d · performance days %d/%d · query paginated days %d/%d (failed %d) · status %s · legacy capped %s',
                $site['site_id'],
                $site['performance']['days_complete'], $site['performance']['days_expected'],
                $site['query']['days_paginated'], $site['query']['days_expected'], $site['query']['days_failed'],
                $site['query']['status'],
                implode(',', $site['query']['legacy_capped_months']) ?: '-',
            ));
        }
        if (! $this->option('execute')) {
            $this->comment('Dry-run: không gọi Google, không queue job. Thêm --execute sau khi Owner xác nhận.');

            return self::SUCCESS;
        }

        $runRef = 'gscb_backfill_'.Str::lower((string) Str::ulid());
        foreach ($plan as $p) {
            CollectGscMonthJob::dispatch($p['site_id'], $userId, $p['month'], $p['datasets'], 0, $runRef);
        }
        $this->info('Đã queue '.count($plan).' job trên queue seo. run_ref='.$runRef);

        return self::SUCCESS;
    }
}
