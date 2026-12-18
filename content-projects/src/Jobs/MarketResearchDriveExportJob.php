<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchExportService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;

/**
 * Archives one Market Research export (session attempt or approved snapshot) to the Owner's Google Drive.
 * Never part of the approval transaction: Drive problems leave the export pending/failed for retry.
 */
final class MarketResearchDriveExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $exportId)
    {
        $this->onQueue('seo');
    }

    public function handle(MarketResearchExportService $exports): void
    {
        // Queue workers need the shared SEO connection; the test process already owns an isolated one.
        if (class_exists(SeoDatabaseConnectionService::class) && ! app()->runningUnitTests()) {
            app(SeoDatabaseConnectionService::class)->bootstrapLegacySharedConnection();
        }
        $exports->push($this->exportId);
    }
}
