<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Enums;

enum KeywordMetaKey: string
{
    case MainArticleId = 'main_article_id';
    case Tags = 'tags';
    case QualityFlags = 'quality_flags';
    /** Soft-hide: excluded from clustering / SEO planning lists, data preserved. */
    case SeoHidden = 'seo_keyword_hidden';

    /** Soft-skip: still SEO-eligible, excluded from Site MCP payload / share / tokens. */
    case McpExcluded = 'mcp_keyword_excluded';

    /**
     * Site-scoped focus article (SoT). Legacy global {@see MainArticleId} is read fallback only.
     */
    public static function siteMainArticleId(int $siteId): string
    {
        return "site.{$siteId}.main_article_id";
    }

    public static function siteTargetUrl(int $siteId): string
    {
        return "site.{$siteId}.target_url";
    }

    public static function siteSearchVolume(int $siteId): string
    {
        return "site.{$siteId}.search_volume";
    }

    public static function siteDifficulty(int $siteId): string
    {
        return "site.{$siteId}.difficulty";
    }

    public static function siteRescrapeKeep(int $siteId): string
    {
        return "site.{$siteId}.rescrape_keep";
    }

    /**
     * Provenance for Domain Link List ↔ Keyword sync.
     * Values: domain_link_list | product_cat
     * product_cat must never be written into seo_domain_prompt_context.links.
     */
    public static function siteLinkPolicySource(int $siteId): string
    {
        return "site.{$siteId}.link_policy_source";
    }

    /**
     * Site-scoped System Tag: Vocabulary (durable inventory marker; not Suggest staging).
     */
    public static function siteSystemTagVocabulary(int $siteId): string
    {
        return "site.{$siteId}.system_tag.vocabulary";
    }

    public static function isSiteScopedKey(string $key): bool
    {
        return str_starts_with($key, 'site.');
    }

    public static function siteIdFromKey(string $key): ?int
    {
        if (! str_starts_with($key, 'site.')) {
            return null;
        }

        $parts = explode('.', $key, 3);
        if (count($parts) < 3 || ! is_numeric($parts[1])) {
            return null;
        }

        return (int) $parts[1];
    }
}
