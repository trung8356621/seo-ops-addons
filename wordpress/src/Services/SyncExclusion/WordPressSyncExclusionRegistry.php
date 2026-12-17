<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SyncExclusion;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;

/**
 * WP Sync Exclusions — read side, ONE answer for every gate (intake, outbound writes,
 * Rewrite / SEO Audit candidates, internal-link targets, V3 stale sweep).
 *
 * The rule set is owned by WP Bridge Settings (plugin) and stored by
 * {@see WordPressSyncExclusionReconciler}. Only WordPress *posts* are excluded: a taxonomy-term
 * article whose term id numerically equals an excluded post id is never excluded.
 *
 * Bound as a scoped instance: the per-site cache lives for one request / one queue job.
 */
final class WordPressSyncExclusionRegistry
{
    public const TABLE = 'wordpress_sync_exclusions';

    public const SET_TABLE = 'wordpress_sync_exclusion_sets';

    /** article_meta marker: copy soft-deleted by an exclusion (restored when the exclusion is removed). */
    public const META_SOFT_DELETED = 'wp_sync_exclusion_soft_deleted_at';

    /** @var array<int, array<int, true>> */
    private array $bySite = [];

    private ?bool $tableExists = null;

    /** @var array<int, bool> */
    private array $restorePending = [];

    public function flush(): void
    {
        $this->bySite = [];
        $this->tableExists = null;
        $this->restorePending = [];
    }

    public function tableExists(): bool
    {
        if ($this->tableExists !== null) {
            return $this->tableExists;
        }

        try {
            return $this->tableExists = Schema::connection('omi_seo_ai')->hasTable(self::TABLE);
        } catch (\Throwable) {
            return $this->tableExists = false;
        }
    }

    /**
     * @return array<int, true> wp_post_id => true
     */
    public function excludedWpPostIds(int $siteId): array
    {
        if ($siteId <= 0 || ! $this->tableExists()) {
            return [];
        }
        if (isset($this->bySite[$siteId])) {
            return $this->bySite[$siteId];
        }

        $map = [];
        foreach (DB::connection('omi_seo_ai')->table(self::TABLE)->where('site_id', $siteId)->pluck('wp_post_id') as $id) {
            $map[(int) $id] = true;
        }

        return $this->bySite[$siteId] = $map;
    }

    public function isExcluded(int $siteId, int $wpPostId): bool
    {
        return $wpPostId > 0 && isset($this->excludedWpPostIds($siteId)[$wpPostId]);
    }

    public function isArticleExcluded(SeoArticle $article): bool
    {
        $siteId = (int) ($article->site_id ?? 0);
        $wpPostId = $this->wpPostId($article);
        if (! $this->isExcluded($siteId, $wpPostId)) {
            return false;
        }

        return ! ArticleContentClassification::for($article)->isTerm();
    }

    /**
     * Excludes articles linked to an excluded WP post (Eloquent or Query builder).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder  $query
     */
    public function applyNotExcludedScope(mixed $query, string $articleAlias = 'articles'): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $query->whereNotExists(static function ($sub) use ($articleAlias): void {
            $sub->selectRaw('1')
                ->from('wordpress_article_links as wse_l')
                ->join(self::TABLE.' as wse_x', 'wse_x.wp_post_id', '=', 'wse_l.wp_post_id')
                ->whereColumn('wse_l.article_id', $articleAlias.'.id')
                ->whereColumn('wse_x.site_id', $articleAlias.'.site_id')
                ->where('wse_l.wp_post_id', '>', 0)
                ->whereNotExists(static function ($term) use ($articleAlias): void {
                    $term->selectRaw('1')
                        ->from('article_meta as wse_m')
                        ->whereColumn('wse_m.article_id', $articleAlias.'.id')
                        ->where('wse_m.meta_key', ArticleContentClassification::META_WP_IS_TERM)
                        ->where('wse_m.meta_value', '1');
                });
        });
    }

    /**
     * Static entry for static scopes (Filament resources, eligibility policies).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder  $query
     */
    public static function scopeNotExcluded(mixed $query, string $articleAlias = 'articles'): void
    {
        app(self::class)->applyNotExcludedScope($query, $articleAlias);
    }

    /**
     * Cheap pre-check for intake: does this site hold any exclusion soft-deleted copy at all?
     */
    public function hasSoftDeletedCopies(int $siteId): bool
    {
        if ($siteId <= 0 || ! $this->tableExists()) {
            return false;
        }
        if (array_key_exists($siteId, $this->restorePending)) {
            return $this->restorePending[$siteId];
        }

        try {
            $exists = DB::connection('omi_seo_ai')->table('articles')
                ->where('site_id', $siteId)
                ->whereNotNull('deleted_at')
                ->whereExists(static function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('article_meta')
                        ->whereColumn('article_meta.article_id', 'articles.id')
                        ->where('article_meta.meta_key', self::META_SOFT_DELETED);
                })
                ->exists();
        } catch (\Throwable) {
            $exists = false;
        }

        return $this->restorePending[$siteId] = $exists;
    }

    private function wpPostId(SeoArticle $article): int
    {
        $article->loadMissing('wordpressLink');
        $fromLink = (int) ($article->wordpressLink?->wp_post_id ?? 0);

        return $fromLink > 0 ? $fromLink : (int) ($article->getAttribute('wp_post_id') ?? 0);
    }
}
