<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Contract for Prepare Step 1.5 — Market Research.
 *
 * Not implemented yet. While nothing is bound in the container the Planning gate reports Market Research as
 * "not_implemented" (never PASS, never blocking). Once the module binds an implementation, Market Research becomes
 * a required Prepare step for every website in the plan scope.
 *
 * site(): ['ready' => bool, 'state' => string, 'reasons' => list<string>, 'version' => ?string, 'confirmed_at' => ?string]
 */
interface PlanningMarketResearchReadiness
{
    public const CONTRACT_VERSION = 'market-research-readiness.v1';

    /** @return array{ready: bool, state: string, reasons: list<string>, version: ?string, confirmed_at: ?string} */
    public function site(int $ownerId, int $siteId): array;
}
