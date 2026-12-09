<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\SearchFoundation\Services\SiteLink\VerifiedProductCatLinkSource;
use Omnichannel\Addons\SearchFoundation\Services\SiteMcp\SiteMcpProductCatIdentity;
use Omnichannel\Addons\SearchFoundation\Support\DomainListPresentation;
use Omnichannel\Addons\Seo\Services\Access\SeoAccessSiteKnowledgeComposer;
use Throwable;

/**
 * V0.6 RC2 — Official Site Context for Keyword Foundation (read-only compose).
 *
 * Official Knowledge Profile / Site meta win over Site MCP draft. Never writes site configuration.
 * When Site MCP draft Important Pages are empty for catalog sites, fall back to verified product_cat roots.
 */
final class FoundationSiteContextService
{
    public const METHODOLOGY_VERSION = 'foundation.v06.rc2';

    private const LINK_PREVIEW = 20;

    private const IMPORTANT_PREVIEW = 20;

    public function __construct(
        private readonly SeoAccessSiteKnowledgeComposer $knowledge,
        private readonly SiteDomainPromptContextService $promptContext,
        private readonly VerifiedProductCatLinkSource $productCats,
    ) {}

    /** @return array<string, mixed> */
    public function compose(int $siteId): array
    {
        $knowledge = $this->knowledge->compose($siteId);
        $site = Site::query()->find($siteId);
        $raw = $site instanceof Site ? $this->promptContext->getRawPayloadForSite($site) : [];
        $websiteType = trim((string) ($knowledge['identity']['website_type'] ?? ($site?->getMeta('seo_domain_type') ?? '')));
        $discovery = trim((string) ($knowledge['identity']['discovery_strategy'] ?? ''));
        $links = is_array($raw['links'] ?? null) ? $raw['links'] : [];
        $linkSample = [];
        foreach (array_slice($links, 0, self::LINK_PREVIEW) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kw = trim((string) ($row['keyword'] ?? ''));
            $url = trim((string) ($row['link'] ?? $row['url'] ?? ''));
            if ($kw === '' && $url === '') {
                continue;
            }
            $linkSample[] = ['keyword' => $kw !== '' ? $kw : null, 'link' => $url !== '' ? $url : null];
        }
        $important = $this->resolveImportantPages($knowledge, $site, $websiteType, $discovery);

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

        return [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'site_ref' => 'site:'.$siteId,
            'official' => true,
            'website_type' => $websiteType !== '' ? $websiteType : null,
            'website_type_label' => $typeLabel,
            'company' => $company,
            'short_description' => $shortDescription,
            'industry' => $industryKey !== '' ? $industryKey : ($typeLabel ?: null),
            'products_services' => null,
            'primary_language' => $primaryLanguage !== '' ? $primaryLanguage : null,
            'discovery_strategy' => $discovery !== '' ? $discovery : ($knowledge['identity']['discovery_strategy'] ?? null),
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
            ],
            'writing_context' => $knowledge['writing_context'] ?? null,
            'important_pages' => $important,
            'domain_link_list' => [
                'total' => count($links),
                'returned' => count($linkSample),
                'preview_limit' => self::LINK_PREVIEW,
                'truncated' => count($links) > count($linkSample),
                'items' => $linkSample,
                'source' => 'seo_domain_prompt_context.links',
                'availability' => count($links) > 0 ? 'available' : 'empty',
            ],
            'content_distribution' => $distribution,
            'available' => (bool) ($knowledge['available'] ?? false),
            'notes' => [
                'Official Site Configuration is the SSOT for business identity; Master Strategy must not overwrite it.',
                'Do not infer industry from anchor-text density; prefer Important Pages and Domain Link List.',
                'important_pages.returned / domain_link_list.returned are preview slices; use total for inventory counts.',
            ],
        ];
    }

    /**
     * Prefer Site MCP / Official Knowledge Important Pages; for Manufacturer/Ecommerce catalog sites
     * with an empty draft, fall back to verified root product_cat (not individual products).
     *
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
            $total = isset($raw['total']) ? (int) $raw['total'] : count($items);
            $preview = array_slice($items, 0, self::IMPORTANT_PREVIEW);

            return [
                'total' => $total,
                'returned' => count($preview),
                'preview_limit' => self::IMPORTANT_PREVIEW,
                'truncated' => $total > count($preview),
                'items' => $preview,
                'source' => 'site_knowledge',
                'availability' => 'available',
            ];
        }

        $isCatalog = in_array($discovery, ['production_catalog', 'ecommerce_catalog'], true)
            || ($discovery === '' && in_array($websiteType, ['production', 'e-commerce'], true));

        if (! $isCatalog || ! $site instanceof Site) {
            return [
                'total' => 0,
                'returned' => 0,
                'preview_limit' => self::IMPORTANT_PREVIEW,
                'truncated' => false,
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
        $tree = SiteMcpProductCatIdentity::countTree(array_map(static function (array $row): array {
            return [
                'taxonomy' => 'product_cat',
                'term_id' => $row['term_id'],
                'parent_term_id' => $row['parent_term_id'],
            ];
        }, $verified));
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
        $note = 'Site MCP draft had no Important Pages; using verified root product_cat.';
        if ($roots === [] && $verified !== []) {
            // Root rows may lack parent_term_id locally while children point at them.
            // Do not invent parent=0 on incomplete rows; resolve parents referenced by verified children.
            $roots = $this->importantPagesFromParentRefs((int) $site->getKey(), $verified);
            $source = 'verified_product_cat_parent_refs';
            $note = 'Verified root identity incomplete locally; Important Pages derived from parent_term_id referenced by verified child product_cat.';
        }
        $preview = array_slice($roots, 0, self::IMPORTANT_PREVIEW);
        $total = count($roots);
        if ($tree['root_product_cat'] > $total) {
            $total = $tree['root_product_cat'];
        }

        return [
            'total' => $total,
            'returned' => count($preview),
            'preview_limit' => self::IMPORTANT_PREVIEW,
            'truncated' => $total > count($preview),
            'items' => $preview,
            'source' => $source,
            'availability' => $total > 0 ? 'available' : ($verified !== [] ? 'incomplete' : 'empty'),
            'product_cat_tree' => $tree,
            'verified_product_cat_total' => count($verified),
            'note' => $total > 0
                ? $note
                : ($verified !== []
                    ? 'Catalog site has verified child product_cat but no resolvable Important Page roots.'
                    : 'Catalog site but no verified product_cat found locally.'),
        ];
    }

    /**
     * Resolve Important Page candidates from parent_term_id values referenced by verified children.
     *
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

        $db = DB::connection('omi_seo_ai');
        $linkTable = Schema::connection('omi_seo_ai')->hasTable('wordpress_article_links')
            ? 'wordpress_article_links'
            : (Schema::connection('omi_seo_ai')->hasTable('article_wordpress_links') ? 'article_wordpress_links' : null);
        if ($linkTable === null) {
            return [];
        }
        $linkQuery = $db->table($linkTable)->whereIn('wp_post_id', $need);
        if (Schema::connection('omi_seo_ai')->hasColumn($linkTable, 'site_id')) {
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
            // Only accept as Important Page root when parent is known-root (0) or parent meta absent but referenced as parent by children.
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
