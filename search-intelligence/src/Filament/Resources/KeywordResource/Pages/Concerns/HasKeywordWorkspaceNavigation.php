<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource\Pages\Concerns;

use Livewire\Attributes\On;
use Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordDictionaryQuery;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceMetricCache;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

trait HasKeywordWorkspaceNavigation
{
    use InteractsWithKeywordWorkspaceLanguageFilter;

    public ?int $keywordWorkspaceSiteId = null;

    public bool $keywordWorkspaceStatisticsLoaded = false;

    /** @var array{total: int, dictionary: int, focus: int, groups: int, topics: int, tags: int, external: int}|null */
    public ?array $keywordWorkspaceTabCounts = null;

    /**
     * Request-scoped inventory tab counts (not table search/filter counts).
     *
     * @var array{total: int, dictionary: int, focus: int, groups: int, topics: int, tags: int}|null
     */
    private ?array $keywordWorkspaceTabCountsCache = null;

    private ?string $keywordWorkspaceTabCountsCacheKey = null;

    protected function initializeKeywordWorkspaceSiteFilter(): void
    {
        $this->syncKeywordWorkspaceSiteFromGlobal();
        $this->initializeKeywordWorkspaceLanguageFilter();
    }

    protected function clearKeywordWorkspaceTabCountsCache(): void
    {
        $this->keywordWorkspaceTabCountsCache = null;
        $this->keywordWorkspaceTabCountsCacheKey = null;
        $this->keywordWorkspaceTabCounts = null;
        $this->keywordWorkspaceStatisticsLoaded = false;

        if (method_exists($this, 'clearKeywordDictionaryStats')) {
            $this->clearKeywordDictionaryStats();
        }
    }

    public function loadKeywordWorkspaceStatistics(): void
    {
        if ($this->keywordLanguagePinned === false && method_exists($this, 'getGroupsPaginator')) {
            return;
        }

        $this->keywordWorkspaceTabCounts = $this->getKeywordWorkspaceTabCounts();

        if (method_exists($this, 'loadKeywordDictionaryStats')) {
            $this->loadKeywordDictionaryStats();
        }

        $this->keywordWorkspaceStatisticsLoaded = true;
    }

    protected function reloadKeywordWorkspaceStatisticsAfterRender(): void
    {
        $this->dispatch('keyword-workspace-statistics-reload');
    }

    #[On('domain-context-changed')]
    #[On('seoGlobalSiteChanged')]
    public function onDomainContextChanged(mixed $domain = null, mixed $siteId = null): void
    {
        $this->clearKeywordWorkspaceTabCountsCache();
        $this->syncKeywordWorkspaceSiteFromGlobal(is_numeric($siteId) ? (int) $siteId : null);
        $this->initializeKeywordWorkspaceLanguageFilter();

        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }

        if (method_exists($this, 'onKeywordWorkspaceSiteFilterChanged')) {
            $this->onKeywordWorkspaceSiteFilterChanged();
        }

        $this->dispatchKeywordWorkspaceLanguageContext();
        $this->reloadKeywordWorkspaceStatisticsAfterRender();
    }

    public function shouldShowKeywordWorkspaceSiteFilter(): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    public function getKeywordWorkspaceSiteFilterOptions(): array
    {
        return KeywordResource::siteSelectOptions();
    }

    public function resolveKeywordWorkspaceSiteId(): ?int
    {
        $this->syncKeywordWorkspaceSiteFromGlobal();
        $siteId = $this->keywordWorkspaceSiteId;

        return ($siteId !== null && $siteId > 0) ? $siteId : null;
    }

    public function getKeywordModuleDomainLabel(): string
    {
        $siteId = $this->resolveKeywordWorkspaceSiteId();
        if ($siteId === null || $siteId <= 0) {
            return '';
        }

        $options = $this->getKeywordWorkspaceSiteFilterOptions();

        return trim((string) ($options[$siteId] ?? $options[(string) $siteId] ?? ''));
    }

    public function getKeywordModuleHeading(): string
    {
        $domain = $this->getKeywordModuleDomainLabel();
        if ($domain === '') {
            return (string) __('seo-content-ai::filament.keyword.module_heading_fallback');
        }

        return (string) __('seo-content-ai::filament.keyword.module_heading', ['domain' => $domain]);
    }

    /**
     * Unique keyword inventory for the module header badge.
     * Same SSOT as Dictionary base ({@see KeywordUiInventoryQuery}) — not Dictionary+Focus.
     * Respects global Keywords language selector.
     */
    public function getKeywordWorkspaceTotalKeywords(): ?int
    {
        return $this->keywordWorkspaceTabCounts['total'] ?? null;
    }

    /**
     * Inventory counts for Dictionary / Focus / Groups / Topics / Tags tabs + header Total badge.
     * Scoped by site + language filter only — ignores table search/filters.
     * Topics tab count = Topics with ≥1 keyword in the selected language inventory
     * (Topics have no language column; membership is the language gate).
     * Tags tab count = custom Topic tags for current site only (not built-in badges).
     *
     * @return array{total: int, dictionary: int, focus: int, groups: int, topics: int, tags: int, external: int}
     */
    public function getKeywordWorkspaceTabCounts(): array
    {
        $siteId = $this->resolveKeywordWorkspaceSiteId();
        $languageVariants = $this->resolveKeywordLanguageFilterVariants();
        $cacheKey = ($siteId ?? 0).'|'.implode(',', $languageVariants ?? ['*']);

        if (
            $this->keywordWorkspaceTabCountsCache !== null
            && $this->keywordWorkspaceTabCountsCacheKey === $cacheKey
        ) {
            return $this->keywordWorkspaceTabCountsCache;
        }

        $metricCache = app(KeywordWorkspaceMetricCache::class);
        $languageCode = $this->keywordLanguageFilter;
        $scopedLanguage = is_string($languageCode) && $languageCode !== '' ? $languageCode : null;
        $acceptLegacyLanguage = $scopedLanguage !== null
            && $scopedLanguage === $this->resolveKeywordWorkspacePrimaryLanguage();
        $dictionaryMetrics = $metricCache->rememberMetrics(
            (int) ($siteId ?? 0),
            $languageCode,
            KeywordWorkspaceMetricCache::DICTIONARY,
            ['total'],
            fn (): array => [
                'total' => app(KeywordUiInventoryQuery::class)->count($siteId, $languageVariants),
            ],
        );
        $focusMetrics = $metricCache->rememberMetrics(
            (int) ($siteId ?? 0),
            $languageCode,
            KeywordWorkspaceMetricCache::FOCUS,
            ['total'],
            fn (): array => [
                'total' => (int) app(KeywordDictionaryQuery::class)
                    ->filteredForSummary($siteId, $languageVariants, ['focus' => true])
                    ->count(),
            ],
        );
        $total = (int) ($dictionaryMetrics['total'] ?? 0);
        $dictionary = $total;
        $focus = (int) ($focusMetrics['total'] ?? 0);
        $topics = 0;
        $groups = 0;
        $tags = 0;
        $external = 0;
        if ($siteId !== null && $siteId > 0) {
            $groups = (int) ($metricCache->rememberMetrics(
                $siteId,
                $languageCode,
                KeywordWorkspaceMetricCache::GROUPS,
                ['total'],
                fn (): array => [
                    'total' => app(\Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupReadModel::class)
                        ->groupCount($siteId, $languageVariants, $scopedLanguage, $acceptLegacyLanguage),
                ],
            )['total'] ?? 0);
            $topics = (int) ($metricCache->rememberMetrics(
                $siteId,
                $languageCode,
                KeywordWorkspaceMetricCache::TOPICS,
                ['total'],
                fn (): array => [
                    'total' => (int) app(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicListQuery::class)
                        ->summary($siteId, $languageVariants)['topic_count'],
                ],
            )['total'] ?? 0);
            $tags = (int) ($metricCache->rememberMetrics(
                $siteId,
                null,
                KeywordWorkspaceMetricCache::TAGS,
                ['total'],
                fn (): array => [
                    'total' => app(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicUserTagService::class)
                        ->countForSite($siteId),
                ],
            )['total'] ?? 0);
            $external = (int) ($metricCache->rememberMetrics(
                $siteId,
                null,
                KeywordWorkspaceMetricCache::EXTERNAL,
                ['total'],
                function () use ($siteId): array {
                    $riskCounts = app(\Omnichannel\Addons\SearchIntelligence\Services\Topic\KeywordExternalRelationshipReadModel::class)
                        ->riskCounts($siteId);

                    return ['total' => (int) $riskCounts['all']];
                },
            )['total'] ?? 0);
        }

        $this->keywordWorkspaceTabCountsCacheKey = $cacheKey;

        return $this->keywordWorkspaceTabCountsCache = [
            'total' => $total,
            'dictionary' => $dictionary,
            'focus' => $focus,
            'groups' => $groups,
            'topics' => $topics,
            'tags' => $tags,
            'external' => $external,
        ];
    }

    /**
     * @return list<array{key: string, label: string, url: string, count?: int|null}>
     */
    public function getKeywordWorkspaceNavItems(): array
    {
        $counts = $this->keywordWorkspaceTabCounts;

        return [
            [
                'key' => 'index',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_dictionary'),
                'url' => KeywordResource::getUrl('index'),
                'count' => $counts['dictionary'] ?? null,
            ],
            [
                'key' => 'focus',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_focus'),
                'url' => KeywordResource::getUrl('focus'),
                'count' => $counts['focus'] ?? null,
            ],
            [
                'key' => 'groups',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_groups'),
                'url' => KeywordResource::getUrl('groups'),
                'count' => $counts['groups'] ?? null,
            ],
            [
                'key' => 'clusters',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_two'),
                'url' => KeywordResource::getUrl('clusters'),
                'count' => $counts['topics'] ?? null,
            ],
            [
                'key' => 'tags',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_tags'),
                'url' => KeywordResource::getUrl('topic-tags'),
                'count' => $counts['tags'] ?? null,
            ],
            [
                'key' => 'external',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_external'),
                'url' => KeywordResource::getUrl('external'),
                'count' => $counts['external'] ?? null,
            ],
            [
                'key' => 'anchor-audit',
                'label' => __('seo-content-ai::filament.keyword.workspace_nav_anchor_audit'),
                'url' => KeywordResource::getUrl('anchor-audit'),
            ],
            [
                'key' => 'rank',
                'label' => 'Rank Check',
                'url' => KeywordResource::getUrl('rank'),
            ],
        ];
    }

    protected function appendKeywordWorkspaceSiteToUrl(string $url): string
    {
        return $url;
    }

    private function syncKeywordWorkspaceSiteFromGlobal(?int $siteId = null): void
    {
        $resolved = $siteId !== null && $siteId > 0
            ? $siteId
            : SeoAccessControl::globalSiteId();

        if ($resolved === null || $resolved <= 0) {
            // Never leave Keyword Intelligence on All domains (unscoped = heavy).
            $first = SeoAccessControl::accessibleSitesQuery()->orderBy('domain')->value('id');
            $resolved = is_numeric($first) ? (int) $first : null;
        }

        $this->keywordWorkspaceSiteId = ($resolved !== null && $resolved > 0) ? $resolved : null;
    }

    abstract protected function getActiveKeywordWorkspaceKey(): string;
}
