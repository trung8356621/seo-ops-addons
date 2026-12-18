<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection\GscPaginatedCollector;

/**
 * Backfill one site × month with the paginated collector on queue "seo" (served by one flock'd worker).
 * Resumes from checkpoints: a month that exceeds the time budget re-queues itself; transient failures back off.
 */
final class CollectGscMonthJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const MAX_RETRY_DISPATCHES = 6;

    /** Collector budget 90 s + worst-case retried page ≈ 174 s; below the worker --timeout=300. */
    public int $timeout = 290;

    public int $tries = 1;

    /** @param list<string> $datasets */
    public function __construct(
        public readonly int $siteId,
        public readonly int $userId,
        public readonly string $month,
        public readonly array $datasets = [GscPaginatedCollector::DATASET_PERFORMANCE, GscPaginatedCollector::DATASET_QUERY],
        public readonly int $retryDispatches = 0,
        public readonly string $runRef = '',
    ) {
        $this->onQueue('seo');
    }

    public function handle(SeoDatabaseConnectionService $databaseConnection, GscPaginatedCollector $collector): void
    {
        $databaseConnection->bootstrapLegacySharedConnection();
        $options = ['datasets' => $this->datasets];
        if ($this->runRef !== '') {
            $options['run_ref'] = $this->runRef;
        }
        $result = $collector->syncMonth($this->siteId, $this->userId, $this->month, $options);
        Log::info('gsc.paginated.backfill_month', [
            'site_id' => $this->siteId,
            'month' => $this->month,
            'ok' => $result['ok'] ?? false,
            'complete' => $result['complete'] ?? false,
            'pages' => $result['pages'] ?? 0,
            'rows_fetched' => $result['rows_fetched'] ?? 0,
            'message' => mb_substr((string) ($result['message'] ?? ''), 0, 300),
        ]);

        if (($result['ok'] ?? false) === true && ($result['complete'] ?? false) === false) {
            // Time budget reached: continue from the saved checkpoint.
            self::dispatch($this->siteId, $this->userId, $this->month, $this->datasets, $this->retryDispatches, $this->runRef);

            return;
        }
        if (($result['ok'] ?? false) !== true && ($result['retryable'] ?? false) === true && $this->retryDispatches < self::MAX_RETRY_DISPATCHES) {
            self::dispatch($this->siteId, $this->userId, $this->month, $this->datasets, $this->retryDispatches + 1, $this->runRef)
                ->delay(now()->addSeconds(min(900, 60 * (2 ** $this->retryDispatches))));
        }
    }
}
