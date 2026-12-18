<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchNoticeService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;

/**
 * Market Research automation (Prepare Step 1.5): refresh notices + Drive export retry after reconnection.
 * Read-mostly: writes notices and re-dispatches exports only; never changes research, snapshots or Prepare state.
 *
 * Scheduled by SeoContentAiServiceProvider as seo-content-ai:market-research-maintain → hourly.
 */
final class MarketResearchMaintainCommand extends Command
{
    protected $signature = 'seo:market-research:maintain
        {--owner= : Only this Owner user id}';

    protected $description = 'Market Research refresh notices and Google Drive export retry';

    public function handle(SeoDatabaseConnectionService $databaseConnection, MarketResearchNoticeService $notices): int
    {
        $databaseConnection->bootstrapLegacySharedConnection();
        if (! MarketResearchNoticeService::ready()) {
            $this->line('market research tables missing; skipped');

            return self::SUCCESS;
        }
        $owner = $this->option('owner') !== null ? (int) $this->option('owner') : null;
        $siteIds = [];
        if (Schema::connection('omi_seo_ai')->hasTable('seo_site_foundations') && Schema::connection('omi_seo_ai')->hasColumn('seo_site_foundations', 'industry_context_key')) {
            $siteIds = DB::connection('omi_seo_ai')->table('seo_site_foundations')->whereNotNull('industry_context_key')
                ->whereNotNull('industry_confirmed_at')->limit(5000)->pluck('site_id')->map('intval')->all();
        }
        $stats = $notices->scan($owner, $siteIds);
        $this->line(json_encode($stats, JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
