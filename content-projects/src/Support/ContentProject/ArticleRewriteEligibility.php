<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\WordPress\Models\WordpressArticleLink;
use Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry;
use Omnichannel\Addons\WordPress\Support\ObservedWordPressPostStatus;

/**
 * Rewrite Eligibility — ONE policy for every Rewrite / Improve entry point
 * (SEO Audit suggestions, Content Plan, Plan V2, manual select, reconciler, sheet sync, agent).
 *
 * WordPress status is the WP-observed status on wordpress_article_links, never articles.status:
 * a SEO-OPS internal "draft" (editorial state) that is live on WP stays eligible, while a WP Draft
 * / Pending / Future / Private / Trash / Missing post is not.
 *
 * - Candidate lists (strict): a WP-backed article must be proven `publish`. Never observed →
 *   fall back to the last pulled mirror (articles.status published); otherwise excluded.
 * - Attach guard (non-strict): blocks only a *known* non-publish WP status (no live call).
 * - Articles without a WP post are not WordPress-managed: not blocked by this policy.
 */
final class ArticleRewriteEligibility
{
    public const REASON_WP_NOT_PUBLISHED = 'wp_not_published';

    public const REASON_WP_STATUS_UNVERIFIED = 'wp_status_unverified';

    public const REASON_WP_SYNC_EXCLUDED = 'wp_sync_excluded';

    /**
     * @return array{eligible: bool, reason: string|null, wp_status: string|null}
     */
    public static function evaluate(SeoArticle $article, bool $strict = false): array
    {
        if (! $article->relationLoaded('wordpressLink') && ! self::linksTableExists()) {
            return ['eligible' => true, 'reason' => null, 'wp_status' => null];
        }
        $link = $article->relationLoaded('wordpressLink')
            ? $article->wordpressLink
            : WordpressArticleLink::query()->where('article_id', (int) $article->getKey())->first();

        if (! $link instanceof WordpressArticleLink || (int) ($link->wp_post_id ?? 0) <= 0) {
            return ['eligible' => true, 'reason' => null, 'wp_status' => null];
        }

        $observed = strtolower(trim((string) ($link->observed_post_status ?? '')));

        // WP Sync Exclusions win over any WP status: excluded posts are never Rewrite / Improve candidates.
        if (app(WordPressSyncExclusionRegistry::class)->isArticleExcluded($article)) {
            return ['eligible' => false, 'reason' => self::REASON_WP_SYNC_EXCLUDED, 'wp_status' => $observed !== '' ? $observed : null];
        }

        if ($observed !== '') {
            if (ObservedWordPressPostStatus::isPublished($observed)) {
                return ['eligible' => true, 'reason' => null, 'wp_status' => $observed];
            }

            return [
                'eligible' => false,
                'reason' => $observed === ObservedWordPressPostStatus::UNKNOWN
                    ? self::REASON_WP_STATUS_UNVERIFIED
                    : self::REASON_WP_NOT_PUBLISHED,
                'wp_status' => $observed,
            ];
        }

        if (! $strict) {
            return ['eligible' => true, 'reason' => null, 'wp_status' => null];
        }

        $mirror = strtolower(trim((string) ($article->getAttributes()['status'] ?? '')));
        if (in_array($mirror, SeoArticle::PUBLISHED_STATUSES, true)) {
            return ['eligible' => true, 'reason' => null, 'wp_status' => null];
        }

        return ['eligible' => false, 'reason' => self::REASON_WP_STATUS_UNVERIFIED, 'wp_status' => null];
    }

    /**
     * Task-creation gate (model guard, manual, Agent, reconciler): when the WP status was never
     * observed, observe WordPress live once. Fail-closed: if WordPress still gives no status
     * (observe failed / unreachable), the article is NOT eligible — the articles.status mirror is
     * never used here (sampling showed ~4% of mirror-"published" posts are missing/inherit on WP).
     *
     * @return array{eligible: bool, reason: string|null, wp_status: string|null}
     */
    public static function verify(SeoArticle $article): array
    {
        $first = self::evaluate($article, false);
        if (! $first['eligible'] || $first['wp_status'] !== null || ! self::linksTableExists()) {
            return $first;
        }

        $link = WordpressArticleLink::query()->where('article_id', (int) $article->getKey())->first();
        if (! $link instanceof WordpressArticleLink || (int) ($link->wp_post_id ?? 0) <= 0) {
            return $first;
        }

        try {
            app(\Omnichannel\Addons\WordPress\Services\WordPressObservedReconcileService::class)->observeArticle($article);
        } catch (\Throwable) {
            // fall through: still unobserved → strict decision below
        }
        $article->unsetRelation('wordpressLink');
        $after = self::evaluate($article, false);
        if ($after['eligible'] && $after['wp_status'] === null) {
            return ['eligible' => false, 'reason' => self::REASON_WP_STATUS_UNVERIFIED, 'wp_status' => null];
        }

        return $after;
    }

    public static function message(array $evaluation): string
    {
        $status = (string) ($evaluation['wp_status'] ?? '');

        return match ((string) ($evaluation['reason'] ?? '')) {
            self::REASON_WP_NOT_PUBLISHED => 'Bài trên WordPress đang ở trạng thái "'.$status.'" (không phải Publish) — không đủ điều kiện Viết lại/Cải thiện.',
            self::REASON_WP_STATUS_UNVERIFIED => 'Chưa xác minh được bài đang Publish trên WordPress — hãy "Kiểm tra lại trạng thái" trước khi đưa vào Viết lại/Cải thiện.',
            self::REASON_WP_SYNC_EXCLUDED => 'Bài WordPress đang bị loại trừ đồng bộ trong WP Bridge Settings — không đủ điều kiện Viết lại/Cải thiện.',
            default => '',
        };
    }

    /**
     * Strict candidate filter for article queries (Eloquent or Query builder).
     * Excludes WP-backed articles whose WP status is not proven `publish`.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder  $query
     */
    public static function applyCandidateFilter(mixed $query, string $articleAlias = 'articles'): void
    {
        WordPressSyncExclusionRegistry::scopeNotExcluded($query, $articleAlias);

        if (! self::linksTableExists()) {
            return;
        }
        $published = SeoArticle::PUBLISHED_STATUSES;

        $query->whereNotExists(static function ($sub) use ($articleAlias, $published): void {
            $sub->selectRaw('1')
                ->from('wordpress_article_links as rwe_l')
                ->whereColumn('rwe_l.article_id', $articleAlias.'.id')
                ->where('rwe_l.wp_post_id', '>', 0)
                ->where(static function ($w) use ($articleAlias, $published): void {
                    $w->where(static function ($known): void {
                        $known->whereNotNull('rwe_l.observed_post_status')
                            ->where('rwe_l.observed_post_status', '!=', '')
                            ->where('rwe_l.observed_post_status', '!=', ObservedWordPressPostStatus::PUBLISH);
                    })->orWhere(static function ($unobserved) use ($articleAlias, $published): void {
                        $unobserved->where(static function ($empty): void {
                            $empty->whereNull('rwe_l.observed_post_status')->orWhere('rwe_l.observed_post_status', '');
                        })->where(static function ($mirror) use ($articleAlias, $published): void {
                            $mirror->whereNotIn($articleAlias.'.status', $published)
                                ->orWhereNull($articleAlias.'.status');
                        });
                    });
                });
        });
    }

    private static function linksTableExists(): bool
    {
        try {
            $schema = \Illuminate\Support\Facades\Schema::connection('omi_seo_ai');

            // Older schemas without observed state cannot be judged: policy is a no-op there.
            return $schema->hasTable('wordpress_article_links')
                && $schema->hasColumn('wordpress_article_links', 'observed_post_status');
        } catch (\Throwable) {
            // Fail-closed: a schema probe error must not silently disable the policy.
            return true;
        }
    }
}
