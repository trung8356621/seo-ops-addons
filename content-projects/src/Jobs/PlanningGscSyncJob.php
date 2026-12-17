<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscRunService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;

/**
 * One job syncs one missing GSC month, then queues the next month.
 * HTTP timeout does not stop this job.
 */
final class PlanningGscSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 240;

    public int $tries = 1;

    public function __construct(public readonly string $runRef)
    {
        $this->onQueue('seo');
    }

    public function handle(SeoDatabaseConnectionService $databaseConnection, PlanningGscRunService $runs): void
    {
        $databaseConnection->bootstrapLegacySharedConnection();
        if ($runs->processNext($this->runRef)) {
            self::dispatch($this->runRef);
        }
    }
}
