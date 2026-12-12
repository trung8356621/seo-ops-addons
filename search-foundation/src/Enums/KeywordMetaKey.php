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

    /**
     * Keyword Foundation keys use the `kf.{siteId}.` prefix on purpose: `site.{id}.*` keys are read as website
     * membership evidence ({@see siteIdFromKey}, KeywordMultiSiteOwnership, InternalVocabularyReuseFilter), and a
     * Foundation marker must never change which website a keyword belongs to.
     *
     * Keyword Foundation acceptance marker (QĐ-3/QĐ-4b): the keyword belongs to a Verified Keyword Audit snapshot of
     * this website (value = run_ref). Independent of Quarantine. Absent while the website has a baseline ⇒ Pending.
     */
    public static function siteFoundationAccepted(int $siteId): string
    {
        return "kf.{$siteId}.accepted";
    }

    /**
     * System Tag "Quarantine Protected" (QĐ-3): set only when a user restores the keyword from Quarantine; the
     * Agent can never set it and Foundation never quarantines a protected keyword again. Value = JSON {at, by}.
     */
    public static function siteQuarantineProtected(int $siteId): string
    {
        return "kf.{$siteId}.quarantine_protected";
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
