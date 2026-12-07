<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\QuickFixBatchService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;

/**
 * V0.4 Quick Fix: one job = one item; dispatches itself for the next item (concurrency 1 per batch).
 * tries = 1: a failed item is recorded as failed and retried only by an explicit Manager retry.
 */
final class RunQuickFixItemJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public readonly string $runRef)
    {
        $this->onQueue('seo');
    }

    public function handle(SeoDatabaseConnectionService $databaseConnection, QuickFixBatchService $batches): void
    {
        $databaseConnection->bootstrapLegacySharedConnection();
        if ($batches->processNext($this->runRef)) {
            self::dispatch($this->runRef);
        }
    }
}
