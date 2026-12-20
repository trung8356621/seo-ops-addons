<?php

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * Gap ids a strategic decision may name in depends_on_gaps: the missing-evidence findings of the current approved
 * Market Research snapshot of a website's cluster. [] = no approved research; null = Market Research unreadable.
 */
class MarketResearchGapRefs
{
    /** @return list<string>|null */
    public function forSite(int $siteId): ?array
    {
        return app(MarketResearchService::class)->currentGapIdsForSite($siteId);
    }
}
