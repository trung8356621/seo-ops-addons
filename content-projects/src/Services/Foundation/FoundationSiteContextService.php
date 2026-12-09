<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Services\SiteLink\SiteLinkPolicyResolver;
use Omnichannel\Addons\SearchFoundation\Services\SiteLink\UnifiedSeoTargetProjector;
use Omnichannel\Addons\SearchFoundation\Services\SiteLink\VerifiedProductCatLinkSource;
use Omnichannel\Addons\SearchFoundation\Services\SiteMcp\SiteMcpProductCatIdentity;
use Omnichannel\Addons\SearchFoundation\Support\DomainListPresentation;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceLanguageScope;
use Omnichannel\Addons\Seo\Services\SeoMainDomainService;
use Omnichannel\Addons\Seo\Services\Access\SeoAccessSiteKnowledgeComposer;
use Throwable;

/**
 * V0.6 RC2 — Official Site Context for Keyword Foundation (read-only compose).
 *
 * Important Pages stay root-oriented. Agent also receives full verified product_cat hierarchy,
 * full Domain Link List, and compact Topic structure. UI may use preview slices; agent payloads use full items.
 */
final class FoundationSiteContextService
{
    /** Two-stage Initialization: Strategy orientations confirmed before Keyword Audit. */
    public const METHODOLOGY_VERSION = 'foundation.v06.twostage';

    private const LINK_PREVIEW = 20;

    private const IMPORTANT_PREVIEW = 20;

    private const PRODUCT_CAT_PREVIEW = 20;

    private const TOPIC_PREVIEW = 30;

    private const C = 'omi_seo_ai';

    public function __construct(
        private readonly SeoAccessSiteKnowledgeComposer $knowledge,
        private readonly SiteDomainPromptContextService $promptContext,
        private readonly VerifiedProductCatLinkSource $productCats,
        private readonly SeoMainDomainService $mainDomain,
    ) {}

    /**
     * Official Site Context for one website.
     *
     * @param  list<int>|null  $allowedSiteIds  When set (Agent authorized scope), Primary Domain is filtered — never leaks out-of-scope domains.
     * @return array<string, mixed>
     */
    public function compose(int $siteId, ?array $allowedSiteIds = null): array
    {
        $site = Site::query()->find($siteId);
        $errors = [];
        try {
            $knowledge = $this->knowledge->compose($siteId);
        } catch (Throwable $e) {
            $knowledge = ['available' => false, 'identity' => [], 'writing_context' => null, 'important_pages' => ['items' => []]];
            $errors[] = ['component' => 'official_knowledge', 'message' => $e->getMessage()];
        }
        $raw = [];
        if ($site instanceof Site) {
            try {
                $raw = $this->promptContext->getRawPayloadForSite($site);
            } catch (Throwable $e) {
                $errors[] = ['component' => 'domain_prompt_context', 'message' => $e->getMessage()];
            }
        }
        $websiteType = trim((string) ($knowledge['identity']['website_type'] ?? ($site?->getMeta('seo_domain_type') ?? '')));
        $discovery = trim((string) ($knowledge['identity']['discovery_strategy'] ?? ''));
        $isCatalog = $this->isCatalogSite($websiteType, $discovery);

        $company = $knowledge['identity']['company_short_identity']
            ?? $knowledge['identity']['brand']
            ?? $knowledge['identity']['site_title']
            ?? null;
        $shortDescription = $knowledge['identity']['short_description']
            ?? (is_array($knowledge['writing_context'] ?? null) ? ($knowledge['writing_context']['business_summary'] ?? null) : null);
        $industryKey = $site instanceof Site ? trim((string) ($site->getMeta('seo_industry_context_key') ?? '')) : '';
        $primaryLanguage = $site instanceof Site ? trim((string) ($site->getMeta('seo_primary_language') ?? '')) : '';
        $typeLabel = DomainListPresentation::websiteTypeLabel($websiteType);
        $distribution = is_array($knowledge['content_distribution'] ?? null) ? $knowledge['content_distribution'] : null;
        $langVariants = null;
        if ($primaryLanguage !== '') {
            try {
                $langVariants = KeywordWorkspaceLanguageScope::variantsForCode($primaryLanguage);
            } catch (Throwable $e) {
                $errors[] = ['component' => 'language_scope', 'message' => $e->getMessage()];
            }
        }
        $industryContext = $this->composeIndustryContext($siteId);

        try {
            $important = $this->resolveImportantPages($knowledge, $site, $websiteType, $discovery);
        } catch (Throwable $e) {
            $important = $this->unavailableBucket('important_pages', $e->getMessage());
            $errors[] = ['component' => 'important_pages', 'message' => $e->getMessage()];
        }
        try {
            $domainLinks = $this->composeDomainLinkList($raw);
        } catch (Throwable $e) {
            $domainLinks = $this->unavailableBucket('domain_link_list', $e->getMessage());
            $errors[] = ['component' => 'domain_link_list', 'message' => $e->getMessage()];
        }
        if ($isCatalog && $site instanceof Site) {
            try {
                $productCatStructure = $this->composeVerifiedProductCats($site, $langVariants);
            } catch (Throwable $e) {
                $productCatStructure = $this->unavailableBucket('verified_product_cats', $e->getMessage(), ['applicable' => true]);
                $errors[] = ['component' => 'verified_product_cats', 'message' => $e->getMessage()];
            }
        } else {
            $productCatStructure = [
                'applicable' => false,
                'total' => null,
                'returned' => 0,
                'preview_limit' => self::PRODUCT_CAT_PREVIEW,
                'truncated' => false,
                'preview' => [],
                'items' => [],
                'tree' => null,
                'source' => 'not_applicable',
                'availability' => 'n/a',
                'note' => 'Catalog product_cat structure is not applied for this Website Type (e.g. News).',
            ];
        }
        try {
            $topics = $this->composeTopics($siteId, $langVariants);
        } catch (Throwable $e) {
            $topics = $this->unavailableBucket('topics', $e->getMessage());
            $errors[] = ['component' => 'topics', 'message' => $e->getMessage()];
        }

        $productCatItems = is_array($productCatStructure['items'] ?? null) ? $productCatStructure['items'] : [];
        $domainLinkItems = is_array($domainLinks['items'] ?? null) ? $domainLinks['items'] : [];
        $importantItems = is_array($important['items'] ?? null) ? $important['items'] : [];
        $projected = (new UnifiedSeoTargetProjector)->project($productCatItems, $domainLinkItems, $importantItems);
        $domainLinks['items'] = $projected['domain_links_annotated'];
        $domainLinks['returned'] = count($projected['domain_links_annotated']);
        $domainLinks['preview'] = array_slice($projected['domain_links_annotated'], 0, self::LINK_PREVIEW);
        $important['items'] = $projected['important_pages_annotated'];
        $important['returned'] = count($projected['important_pages_annotated']);
        $important['preview'] = array_slice($projected['important_pages_annotated'], 0, self::IMPORTANT_PREVIEW);
        $seoTargets = [
            'total' => count($projected['targets']),
            'returned' => count($projected['targets']),
            'truncated' => false,
            'items' => $projected['targets'],
            'stats' => $projected['stats'],
            'availability' => $projected['targets'] === [] ? 'empty' : 'available',
            'source' => 'unified_seo_target_projection',
            'note' => 'Unique SEO Targets after URL/term dedupe. product_cat hierarchy remains authoritative in verified_product_cats.items. Aliases ≠ Keyword merge.',
        ];

        $ownerId = $site instanceof Site ? (int) $site->user_id : 0;
        $scope = $allowedSiteIds !== null
            ? array_values(array_unique(array_filter(array_map('intval', $allowedSiteIds), static fn (int $id): bool => $id > 0)))
            : ($ownerId > 0 ? Site::query()->where('user_id', $ownerId)->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all() : []);
        $primaryDomain = $this->mainDomain->scopedEcosystem($ownerId, $scope, $siteId > 0 ? $siteId : null);

        return [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'site_ref' => 'site:'.$siteId,
            'official' => true,
            'website_type' => $websiteType !== '' ? $websiteType : null,
            'website_type_label' => $typeLabel,
            'company' => $company,
            'short_description' => $shortDescription,
            'industry' => $industryKey !== '' ? $industryKey : ($typeLabel ?: null),
            'industry_context' => $industryContext,
            'products_services' => null,
            'primary_language' => $primaryLanguage !== '' ? $primaryLanguage : null,
            'discovery_strategy' => $discovery !== '' ? $discovery : null,
            'primary_domain' => $primaryDomain,
            'identity' => [
                'domain' => $knowledge['identity']['domain'] ?? ($site?->domain),
                'site_title' => $knowledge['identity']['site_title'] ?? null,
                'brand' => $knowledge['identity']['brand'] ?? null,
                'website_type' => $websiteType !== '' ? $websiteType : null,
                'website_type_label' => $typeLabel,
                'discovery_strategy' => $discovery !== '' ? $discovery : null,
                'company_short_identity' => $knowledge['identity']['company_short_identity'] ?? null,
                'short_description' => $knowledge['identity']['short_description'] ?? null,
                'cms' => $knowledge['identity']['cms'] ?? null,
                'primary_language' => $primaryLanguage !== '' ? $primaryLanguage : null,
                'industry_context_key' => $industryKey !== '' ? $industryKey : null,
                'is_primary_domain' => $primaryDomain['current_site_is_primary'] ?? null,
            ],
            'writing_context' => $knowledge['writing_context'] ?? null,
            'important_pages' => $important,
            'domain_link_list' => $domainLinks,
            'verified_product_cats' => $productCatStructure,
            'seo_targets' => $seoTargets,
            'topics' => $topics,
            'seo_structure' => [
                'important_pages_are_roots_only' => true,
                'catalog_strategy_applied' => $isCatalog,
                'domain_link_list_total' => $domainLinks['total'] ?? null,
                'verified_product_cat_total' => $productCatStructure['total'] ?? null,
                'topics_total' => $topics['total'] ?? null,
                'seo_targets_total' => $seoTargets['total'],
                'seo_target_stats' => $projected['stats'],
            ],
            'content_distribution' => $distribution,
            'available' => (bool) ($knowledge['available'] ?? false) && $errors === [],
            'composition_errors' => $errors,
            'notes' => [
                'Official Site Configuration is the SSOT for business identity; Master Strategy must not overwrite it.',
                'Important Pages (root product_cat) do not represent the full SEO structure.',
                'Use seo_targets for unique landing targets; verified_product_cats.items remains the full hierarchy (do not truncate).',
                'Domain Link aliases are labels only — never Keyword synonym merges.',
                'Do not infer industry from anchor-text density.',
                'Industry Context (industry_context.core) is shared industry knowledge; do not treat it as a hard topic whitelist.',
                'Primary Domain (seo_is_main) is strategic context from Domain List — not a hard traffic/backlink rule.',
                'totals null + availability=unavailable means composition failure — not an empty catalog.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function unavailableBucket(string $source, string $message, array $extra = []): array
    {
        return array_merge([
            'total' => null,
            'returned' => 0,
            'preview_limit' => 0,
            'truncated' => false,
            'preview' => [],
            'items' => [],
            'source' => $source,
            'availability' => 'unavailable',
            'error' => $message,
            'note' => 'Composition failed — do not treat totals as zero.',
        ], $extra);
    }

    /** @return array<string, mixed> */
    private function composeIndustryContext(int $siteId): array
    {
        try {
            return app(IndustryContextNativeService::class)->payloadForSite($siteId, compact: false);
        } catch (Throwable) {
            return ['available' => false, 'industry_context_key' => null, 'reason' => 'unavailable'];
        }
    }

    private function isCatalogSite(string $websiteType, string $discovery): bool
    {
        if (in_array($discovery, ['production_catalog', 'ecommerce_catalog'], true)) {
            return true;
        }
        if ($discovery === 'news_manual' || $websiteType === 'news') {
            return false;
        }

        return $discovery === '' && in_array($websiteType, ['production', 'e-commerce'], true);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function composeDomainLinkList(array $raw): array
    {
        $links = is_array($raw['links'] ?? null) ? $raw['links'] : [];
        $items = [];
        foreach ($links as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kw = trim((string) ($row['keyword'] ?? ''));
            $url = trim((string) ($row['link'] ?? $row['url'] ?? ''));
            if ($kw === '' && $url === '') {
                continue;
            }
            $items[] = [
                'keyword' => $kw !== '' ? $kw : null,
                'link' => $url !== '' ? $url : null,
                'source' => SiteLinkPolicyResolver::SOURCE_DOMAIN_LINK_LIST,
            ];
        }
        $preview = array_slice($items, 0, self::LINK_PREVIEW);

        return [
            'total' => count($items),
            'returned' => count($items),
            'preview_limit' => self::LINK_PREVIEW,
            'truncated' => false,
            'preview' => $preview,
            'items' => $items,
            'source' => 'seo_domain_prompt_context.links',
            'availability' => $items === [] ? 'empty' : 'available',
        ];
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return array<string, mixed>
     */
    private function composeVerifiedProductCats(Site $site, ?array $languageVariants): array
    {
        $siteId = (int) $site->getKey();
        try {
            $verified = $this->productCats->forSite($site);
        } catch (Throwable) {
            $verified = [];
        }
        $tree = SiteMcpProductCatIdentity::countTree(array_map(static fn (array $row): array => [
            'taxonomy' => 'product_cat',
            'term_id' => $row['term_id'],
            'parent_term_id' => $row['parent_term_id'],
        ], $verified));

        $enriched = $this->enrichProductCatRows($siteId, $verified, $languageVariants);
        $preview = array_slice($enriched, 0, self::PRODUCT_CAT_PREVIEW);

        return [
            'applicable' => true,
            'total' => count($enriched),
            'returned' => count($enriched),
            'preview_limit' => self::PRODUCT_CAT_PREVIEW,
            'truncated' => count($enriched) > count($preview),
            'preview' => $preview,
            'items' => $enriched,
            'tree' => $tree,
            'source' => 'verified_product_cat',
            'availability' => $enriched === [] ? 'empty' : 'available',
            'link_policy_source' => SiteLinkPolicyResolver::SOURCE_PRODUCT_CAT,
            'note' => 'Full verified product_cat hierarchy (root + children). Compact rows only — no article bodies.',
        ];
    }

    /**
     * @param  list<array{keyword: string, url: string, taxonomy: string, term_id: int, parent_term_id: int}>  $verified
     * @param  list<string>|null  $languageVariants
     * @return list<array<string, mixed>>
     */
    private function enrichProductCatRows(int $siteId, array $verified, ?array $languageVariants): array
    {
        if ($verified === [] || $siteId <= 0) {
            return [];
        }
        $db = DB::connection(self::C);
        $termIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['term_id'], $verified)));
        $linkTable = Schema::connection(self::C)->hasTable('wordpress_article_links')
            ? 'wordpress_article_links'
            : (Schema::connection(self::C)->hasTable('article_wordpress_links') ? 'article_wordpress_links' : null);
        $termToArticle = [];
        if ($linkTable !== null) {
            $q = $db->table($linkTable)->whereIn('wp_post_id', $termIds);
            if (Schema::connection(self::C)->hasColumn($linkTable, 'site_id')) {
                $q->where('site_id', $siteId);
            }
            foreach ($q->get(['wp_post_id', 'article_id']) as $row) {
                $termToArticle[(int) $row->wp_post_id] = (int) $row->article_id;
            }
        }
        $articleIds = array_values(array_unique(array_filter(array_values($termToArticle))));
        $articles = [];
        if ($articleIds !== []) {
            $aq = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->whereIn('id', $articleIds);
            if ($languageVariants !== null && $languageVariants !== [] && Schema::connection(self::C)->hasColumn('articles', 'language')) {
                $aq->whereIn('language', $languageVariants);
            }
            $articles = $aq->get(['id', 'title', 'language'])->keyBy('id')->all();
        }
        // Drop term→article maps whose article was language-filtered out.
        foreach ($termToArticle as $tid => $aid) {
            if (! isset($articles[$aid])) {
                unset($termToArticle[$tid]);
            }
        }
        $articleIds = array_values(array_unique(array_map('intval', $termToArticle)));

        $focusByArticle = [];
        $topicByKeyword = [];
        $policyByKeyword = [];
        if ($articleIds !== []) {
            $focusKey = KeywordMetaKey::siteMainArticleId($siteId);
            $policyKey = KeywordMetaKey::siteLinkPolicySource($siteId);
            $focusRows = $db->table('keyword_meta')->where('meta_key', $focusKey)->whereIn('meta_value', array_map('strval', $articleIds))->get(['keyword_id', 'meta_value']);
            $focusKidByArticle = [];
            foreach ($focusRows as $fr) {
                $aid = (int) $fr->meta_value;
                $kid = (int) $fr->keyword_id;
                if ($aid > 0 && $kid > 0 && ! isset($focusKidByArticle[$aid])) {
                    $focusKidByArticle[$aid] = $kid;
                }
            }
            $kids = array_values(array_unique(array_values($focusKidByArticle)));
            $phrases = $kids === [] ? [] : $db->table('keywords')->whereIn('id', $kids)->pluck('phrase', 'id')->all();
            foreach ($focusKidByArticle as $aid => $kid) {
                $focusByArticle[$aid] = [
                    'keyword_ref' => 'keyword:'.$kid,
                    'phrase' => isset($phrases[$kid]) ? (string) $phrases[$kid] : null,
                ];
            }
            if ($kids !== []) {
                foreach ($db->table('seo_topic_keywords as tk')
                    ->leftJoin('seo_topics as t', 't.id', '=', 'tk.topic_id')
                    ->where('tk.site_id', $siteId)
                    ->whereIn('tk.keyword_id', $kids)
                    ->get(['tk.keyword_id', 'tk.topic_id', 't.name']) as $tr) {
                    $topicByKeyword[(int) $tr->keyword_id] = [
                        'ref' => 'topic:'.(int) $tr->topic_id,
                        'name' => (string) $tr->name,
                    ];
                }
                foreach ($db->table('keyword_meta')->where('meta_key', $policyKey)->whereIn('keyword_id', $kids)->get(['keyword_id', 'meta_value']) as $pr) {
                    $v = trim((string) $pr->meta_value);
                    if ($v !== '') {
                        $policyByKeyword[(int) $pr->keyword_id] = $v;
                    }
                }
            }
            // Article meta focus phrase fallback when no keyword binding.
            $metaFocus = [];
            foreach ($db->table('article_meta')->whereIn('article_id', $articleIds)->whereIn('meta_key', ['seo_focus_keyword', 'rank_math_focus_keyword', 'focus_keyword'])->get(['article_id', 'meta_key', 'meta_value']) as $m) {
                $v = trim((string) $m->meta_value);
                if ($v === '' || isset($metaFocus[(int) $m->article_id])) {
                    continue;
                }
                $metaFocus[(int) $m->article_id] = $v;
            }
            foreach ($metaFocus as $aid => $phrase) {
                if (! isset($focusByArticle[$aid])) {
                    $focusByArticle[$aid] = ['keyword_ref' => null, 'phrase' => $phrase];
                }
            }
        }

        $parentOf = [];
        foreach ($verified as $row) {
            $parentOf[(int) $row['term_id']] = (int) $row['parent_term_id'];
        }
        $depthOf = static function (int $termId) use (&$depthOf, $parentOf): int {
            $parent = $parentOf[$termId] ?? 0;
            if ($parent <= 0) {
                return 0;
            }
            if (! isset($parentOf[$parent])) {
                return 1;
            }

            return 1 + $depthOf($parent);
        };

        $out = [];
        foreach ($verified as $row) {
            $termId = (int) $row['term_id'];
            $aid = $termToArticle[$termId] ?? null;
            $focus = $aid && isset($focusByArticle[$aid]) ? $focusByArticle[$aid] : null;
            $kid = null;
            if ($focus && isset($focus['keyword_ref']) && preg_match('/^keyword:(\d+)$/', (string) $focus['keyword_ref'], $m) === 1) {
                $kid = (int) $m[1];
            }
            $out[] = array_filter([
                'term_id' => $termId,
                'parent_term_id' => (int) $row['parent_term_id'],
                'depth' => $depthOf($termId),
                'name' => $row['keyword'] ?? null,
                'url' => $row['url'] ?? null,
                'taxonomy' => 'product_cat',
                'page_type' => 'product_category',
                'article_ref' => $aid ? 'article:'.$aid : null,
                'focus_keyword' => $focus,
                'topic' => $kid && isset($topicByKeyword[$kid]) ? $topicByKeyword[$kid] : null,
                'link_policy_source' => ($kid && isset($policyByKeyword[$kid]))
                    ? $policyByKeyword[$kid]
                    : SiteLinkPolicyResolver::SOURCE_PRODUCT_CAT,
            ], static fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return array<string, mixed>
     */
    private function composeTopics(int $siteId, ?array $languageVariants): array
    {
        $db = DB::connection(self::C);
        if (! Schema::connection(self::C)->hasTable('seo_topics')) {
            return ['total' => 0, 'returned' => 0, 'preview' => [], 'items' => [], 'availability' => 'empty'];
        }
        $rows = $db->table('seo_topics as t')
            ->leftJoin('seo_topic_keywords as tk', static function ($j): void {
                $j->on('tk.topic_id', '=', 't.id')->on('tk.site_id', '=', 't.site_id');
            })
            ->where('t.site_id', $siteId)
            ->groupBy('t.id', 't.name')
            ->orderBy('t.name')
            ->get(['t.id', 't.name', DB::raw('COUNT(tk.keyword_id) as keyword_count')]);
        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'ref' => 'topic:'.(int) $r->id,
                'name' => (string) $r->name,
                'keyword_count' => (int) $r->keyword_count,
            ];
        }
        // languageVariants reserved for future topic/keyword language join; topics are site-scoped today.
        unset($languageVariants);
        $preview = array_slice($items, 0, self::TOPIC_PREVIEW);

        return [
            'total' => count($items),
            'returned' => count($items),
            'preview_limit' => self::TOPIC_PREVIEW,
            'truncated' => count($items) > count($preview),
            'preview' => $preview,
            'items' => $items,
            'availability' => $items === [] ? 'empty' : 'available',
            'source' => 'seo_topics',
        ];
    }

    /**
     * @param  array<string, mixed>  $knowledge
     * @return array<string, mixed>
     */
    private function resolveImportantPages(array $knowledge, ?Site $site, string $websiteType, string $discovery): array
    {
        $raw = is_array($knowledge['important_pages'] ?? null) ? $knowledge['important_pages'] : [];
        $items = array_values(array_filter(array_map(static function ($p): ?array {
            if (! is_array($p)) {
                return null;
            }

            return [
                'title' => $p['title'] ?? $p['name'] ?? $p['keyword'] ?? null,
                'url' => $p['url'] ?? null,
                'taxonomy' => $p['taxonomy'] ?? null,
                'term_id' => isset($p['term_id']) ? (int) $p['term_id'] : null,
                'parent_term_id' => array_key_exists('parent_term_id', $p) ? (int) $p['parent_term_id'] : null,
                'page_type' => $p['page_type'] ?? $p['type'] ?? null,
                'keyword' => $p['keyword'] ?? null,
            ];
        }, $raw['items'] ?? [])));

        if ($items !== []) {
            $preview = array_slice($items, 0, self::IMPORTANT_PREVIEW);

            return [
                'total' => isset($raw['total']) ? (int) $raw['total'] : count($items),
                'returned' => count($items),
                'preview_limit' => self::IMPORTANT_PREVIEW,
                'truncated' => count($items) > count($preview),
                'preview' => $preview,
                'items' => $items,
                'source' => 'site_knowledge',
                'availability' => 'available',
                'note' => 'Important Pages only (typically root product_cat). Not the full SEO category tree.',
            ];
        }

        if (! $this->isCatalogSite($websiteType, $discovery) || ! $site instanceof Site) {
            return [
                'total' => 0,
                'returned' => 0,
                'preview_limit' => self::IMPORTANT_PREVIEW,
                'truncated' => false,
                'preview' => [],
                'items' => [],
                'source' => 'site_knowledge',
                'availability' => 'empty',
                'note' => 'No Important Pages in Official Knowledge / Site MCP draft.',
            ];
        }

        try {
            $verified = $this->productCats->forSite($site);
        } catch (Throwable) {
            $verified = [];
        }
        $tree = SiteMcpProductCatIdentity::countTree(array_map(static fn (array $row): array => [
            'taxonomy' => 'product_cat',
            'term_id' => $row['term_id'],
            'parent_term_id' => $row['parent_term_id'],
        ], $verified));
        $roots = [];
        foreach ($verified as $row) {
            if ((int) ($row['parent_term_id'] ?? -1) !== 0) {
                continue;
            }
            $roots[] = [
                'title' => $row['keyword'] ?? null,
                'keyword' => $row['keyword'] ?? null,
                'url' => $row['url'] ?? null,
                'taxonomy' => 'product_cat',
                'term_id' => (int) $row['term_id'],
                'parent_term_id' => 0,
                'page_type' => 'product_category',
            ];
        }
        $source = 'verified_product_cat_roots';
        $note = 'Site MCP draft had no Important Pages; using verified root product_cat only.';
        if ($roots === [] && $verified !== []) {
            $roots = $this->importantPagesFromParentRefs((int) $site->getKey(), $verified);
            $source = 'verified_product_cat_parent_refs';
            $note = 'Root identity incomplete; Important Pages from parent_term_id referenced by verified children (roots only).';
        }
        $preview = array_slice($roots, 0, self::IMPORTANT_PREVIEW);
        $total = count($roots);

        return [
            'total' => $total,
            'returned' => count($roots),
            'preview_limit' => self::IMPORTANT_PREVIEW,
            'truncated' => $total > count($preview),
            'preview' => $preview,
            'items' => $roots,
            'source' => $source,
            'availability' => $total > 0 ? 'available' : ($verified !== [] ? 'incomplete' : 'empty'),
            'product_cat_tree' => $tree,
            'verified_product_cat_total' => count($verified),
            'note' => $total > 0
                ? $note.' Full hierarchy is in verified_product_cats.'
                : ($verified !== []
                    ? 'No resolvable Important Page roots; see verified_product_cats for full hierarchy.'
                    : 'Catalog site but no verified product_cat found locally.'),
        ];
    }

    /**
     * @param  list<array{keyword: string, url: string, taxonomy: string, term_id: int, parent_term_id: int}>  $verified
     * @return list<array<string, mixed>>
     */
    private function importantPagesFromParentRefs(int $siteId, array $verified): array
    {
        $parentIds = [];
        $childIds = [];
        foreach ($verified as $row) {
            $tid = (int) ($row['term_id'] ?? 0);
            $pid = (int) ($row['parent_term_id'] ?? -1);
            if ($tid > 0) {
                $childIds[$tid] = true;
            }
            if ($pid > 0) {
                $parentIds[$pid] = true;
            }
        }
        $need = [];
        foreach (array_keys($parentIds) as $pid) {
            if (! isset($childIds[$pid])) {
                $need[] = $pid;
            }
        }
        if ($need === [] || $siteId <= 0) {
            return [];
        }

        $db = DB::connection(self::C);
        $linkTable = Schema::connection(self::C)->hasTable('wordpress_article_links')
            ? 'wordpress_article_links'
            : (Schema::connection(self::C)->hasTable('article_wordpress_links') ? 'article_wordpress_links' : null);
        if ($linkTable === null) {
            return [];
        }
        $linkQuery = $db->table($linkTable)->whereIn('wp_post_id', $need);
        if (Schema::connection(self::C)->hasColumn($linkTable, 'site_id')) {
            $linkQuery->where('site_id', $siteId);
        }
        $links = $linkQuery->pluck('article_id', 'wp_post_id')->all();
        if ($links === []) {
            return [];
        }
        $articleIds = array_values(array_unique(array_map('intval', $links)));
        $articles = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->whereIn('id', $articleIds)->get(['id', 'title', 'slug'])->keyBy('id');
        $metaRows = $db->table('article_meta')->whereIn('article_id', $articleIds)->whereIn('meta_key', ['wp_permalink', 'wp_parent_id'])->get(['article_id', 'meta_key', 'meta_value']);
        $meta = [];
        foreach ($metaRows as $m) {
            $meta[(int) $m->article_id][(string) $m->meta_key] = (string) $m->meta_value;
        }

        $out = [];
        foreach ($need as $termId) {
            $aid = isset($links[$termId]) ? (int) $links[$termId] : 0;
            $a = $aid > 0 ? ($articles[$aid] ?? null) : null;
            if (! $a) {
                continue;
            }
            $am = $meta[$aid] ?? [];
            if (array_key_exists('wp_parent_id', $am) && (int) $am['wp_parent_id'] !== 0) {
                continue;
            }
            $url = trim((string) ($am['wp_permalink'] ?? ''));
            if ($url === '') {
                $slug = trim((string) ($a->slug ?? ''), '/');
                $url = $slug !== '' ? '/'.$slug.'/' : null;
            }
            $title = trim((string) ($a->title ?? ''));
            if ($title === '') {
                continue;
            }
            $out[] = [
                'title' => $title,
                'keyword' => $title,
                'url' => $url,
                'taxonomy' => 'product_cat',
                'term_id' => $termId,
                'parent_term_id' => 0,
                'page_type' => 'product_category',
            ];
        }

        return $out;
    }
}
