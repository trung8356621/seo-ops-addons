<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Contracts;

/**
 * V0.6 Keyword Foundation — data scopes for SEO growth work (bound by the product addon that owns Quarantine).
 *
 * growth = inventory minus quarantined keywords; articles minus quarantined articles and articles whose focus keyword
 * is quarantined. remediation = only that excluded set. admin = everything (administrative totals never change).
 * Consumers apply it at query level (never only in a UI). When nothing is bound, every scope equals admin.
 */
interface GrowthScopeProvider
{
    public const GROWTH = 'growth';

    public const REMEDIATION = 'remediation';

    public const ADMIN = 'admin';

    /** @return list<int> keyword ids excluded from growth for this website */
    public function excludedKeywordIds(int $siteId): array;

    /** @return list<int> article ids excluded from growth for this website (quarantined + focus keyword quarantined) */
    public function excludedArticleIds(int $siteId, ?string $language = null): array;
}
