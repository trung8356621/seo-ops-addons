<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\Models\Site;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\SearchFoundation\Support\DomainListPresentation;
use Omnichannel\Addons\Seo\Services\Access\SeoAccessSiteKnowledgeComposer;

/**
 * V0.6 RC2 — Official Site Context for Keyword Foundation (read-only compose).
 *
 * Official Knowledge Profile / Site meta win over Site MCP draft. Never writes site configuration.
 */
final class FoundationSiteContextService
{
    public const METHODOLOGY_VERSION = 'foundation.v06.rc2';

    public function __construct(
        private readonly SeoAccessSiteKnowledgeComposer $knowledge,
        private readonly SiteDomainPromptContextService $promptContext,
    ) {}

    /** @return array<string, mixed> */
    public function compose(int $siteId): array
    {
        $knowledge = $this->knowledge->compose($siteId);
        $site = Site::query()->find($siteId);
        $raw = $site instanceof Site ? $this->promptContext->getRawPayloadForSite($site) : [];
        $websiteType = trim((string) ($knowledge['identity']['website_type'] ?? ($site?->getMeta('seo_domain_type') ?? '')));
        $links = is_array($raw['links'] ?? null) ? $raw['links'] : [];
        $linkSample = [];
        foreach (array_slice($links, 0, 20) as $row) {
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
        $important = is_array($knowledge['important_pages'] ?? null) ? $knowledge['important_pages'] : [];
        $importantItems = array_values(array_filter(array_map(static function ($p): ?array {
            if (! is_array($p)) {
                return null;
            }

            return [
                'title' => $p['title'] ?? $p['name'] ?? null,
                'url' => $p['url'] ?? null,
                'taxonomy' => $p['taxonomy'] ?? null,
                'term_id' => isset($p['term_id']) ? (int) $p['term_id'] : null,
                'parent_term_id' => array_key_exists('parent_term_id', $p) ? (int) $p['parent_term_id'] : null,
                'page_type' => $p['page_type'] ?? $p['type'] ?? null,
            ];
        }, $important['items'] ?? [])));

        $company = $knowledge['identity']['company_short_identity']
            ?? $knowledge['identity']['brand']
            ?? $knowledge['identity']['site_title']
            ?? null;
        $shortDescription = $knowledge['identity']['short_description']
            ?? (is_array($knowledge['writing_context'] ?? null) ? ($knowledge['writing_context']['business_summary'] ?? null) : null);
        $industryKey = $site instanceof Site ? trim((string) ($site->getMeta('seo_industry_context_key') ?? '')) : '';
        $primaryLanguage = $site instanceof Site ? trim((string) ($site->getMeta('seo_primary_language') ?? '')) : '';
        $typeLabel = DomainListPresentation::websiteTypeLabel($websiteType);

        return [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'site_ref' => 'site:'.$siteId,
            'official' => true,
            // Flat convenience fields for Desktop Native Manager / prompts (SSOT remains Site Configuration).
            'website_type' => $websiteType !== '' ? $websiteType : null,
            'website_type_label' => $typeLabel,
            'company' => $company,
            'short_description' => $shortDescription,
            'industry' => $industryKey !== '' ? $industryKey : ($typeLabel ?: null),
            'products_services' => null,
            'primary_language' => $primaryLanguage !== '' ? $primaryLanguage : null,
            'discovery_strategy' => $knowledge['identity']['discovery_strategy'] ?? null,
            'identity' => [
                'domain' => $knowledge['identity']['domain'] ?? ($site?->domain),
                'site_title' => $knowledge['identity']['site_title'] ?? null,
                'brand' => $knowledge['identity']['brand'] ?? null,
                'website_type' => $websiteType !== '' ? $websiteType : null,
                'website_type_label' => $typeLabel,
                'discovery_strategy' => $knowledge['identity']['discovery_strategy'] ?? null,
                'company_short_identity' => $knowledge['identity']['company_short_identity'] ?? null,
                'short_description' => $knowledge['identity']['short_description'] ?? null,
                'cms' => $knowledge['identity']['cms'] ?? null,
                'primary_language' => $primaryLanguage !== '' ? $primaryLanguage : null,
                'industry_context_key' => $industryKey !== '' ? $industryKey : null,
            ],
            'writing_context' => $knowledge['writing_context'] ?? null,
            'important_pages' => [
                'total' => $important['total'] ?? count($importantItems),
                'returned' => count($importantItems),
                'items' => $importantItems,
                'source' => 'site_knowledge',
            ],
            'domain_link_list' => [
                'total' => count($links),
                'returned' => count($linkSample),
                'items' => $linkSample,
                'source' => 'seo_domain_prompt_context.links',
            ],
            'content_distribution' => $knowledge['content_distribution'] ?? null,
            'available' => (bool) ($knowledge['available'] ?? false),
            'notes' => [
                'Official Site Configuration is the SSOT for business identity; Master Strategy must not overwrite it.',
                'Do not infer industry from anchor-text density; prefer Important Pages and Domain Link List.',
            ],
        ];
    }
}
