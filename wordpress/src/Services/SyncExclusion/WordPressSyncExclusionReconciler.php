<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SyncExclusion;

use App\Models\Site;
use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\WordPress\Services\WordPressInternalLinkTargetPolicy;

/**
 * WP Sync Exclusions — write side. Applies the full rule set sent by WP Bridge Settings.
 *
 * Idempotent (same payload → same state), so the plugin can retry freely after a connection
 * failure. Never touches WordPress: only SEO-OPS copies are soft-deleted / restored.
 *
 * - Newly excluded post, imported copy without local work → soft-deleted (marked for restore).
 * - Imported copy with local edits / workflow data → preserved, reasons reported back.
 * - Exclusion removed → exclusion soft-deleted copies are restored (same article id, no duplicate);
 *   the plugin then re-pushes the post so content is refreshed.
 */
final class WordPressSyncExclusionReconciler
{
    public const OUTCOME_NOT_IMPORTED = 'not_imported';

    public const OUTCOME_SOFT_DELETED = 'soft_deleted';

    public const OUTCOME_PRESERVED = 'preserved';

    public const OUTCOME_ALREADY_TRASHED = 'already_trashed';

    public const MAX_EXCLUSIONS = 50000;

    public function __construct(
        private readonly WordPressSyncExclusionRegistry $registry,
        private readonly WordPressSyncExclusionRetentionPolicy $retention,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  {revision, category_ids[], post_ids[], exclusions[{wp_id, source, term_ids[]}]}
     * @return array<string, mixed>
     */
    public function apply(Site $site, array $payload): array
    {
        $siteId = (int) $site->getKey();
        $entries = $this->normalizeEntries($payload['exclusions'] ?? []);
        if (count($entries) > self::MAX_EXCLUSIONS) {
            return ['success' => false, 'message' => 'Quá nhiều bài bị loại trừ (tối đa '.self::MAX_EXCLUSIONS.').'];
        }
        $revision = mb_substr(trim((string) ($payload['revision'] ?? '')), 0, 64);
        $categoryIds = $this->intList($payload['category_ids'] ?? []);
        $postIds = $this->intList($payload['post_ids'] ?? []);

        $result = DB::connection('omi_seo_ai')->transaction(function () use ($siteId, $entries, $revision, $categoryIds, $postIds): array {
            $db = DB::connection('omi_seo_ai');
            $now = now();

            $existing = [];
            foreach ($db->table(WordPressSyncExclusionRegistry::TABLE)->where('site_id', $siteId)->get() as $row) {
                $existing[(int) $row->wp_post_id] = $row;
            }

            // 1) Released exclusions → restore copies soft-deleted by an exclusion, drop the row.
            $released = array_values(array_diff(array_keys($existing), array_keys($entries)));
            sort($released);
            $restored = 0;
            foreach (array_chunk($released, 500) as $chunk) {
                foreach ($this->postArticles($siteId, $chunk) as $article) {
                    if ($article->trashed() && $this->hasSoftDeleteMarker($article)) {
                        $article->restore();
                        $article->articleMetas()->where('meta_key', WordPressSyncExclusionRegistry::META_SOFT_DELETED)->delete();
                        $restored++;
                    }
                }
                $db->table(WordPressSyncExclusionRegistry::TABLE)->where('site_id', $siteId)->whereIn('wp_post_id', $chunk)->delete();
            }

            // 2) Current exclusions → soft-delete safe copies, preserve the rest.
            $counts = [
                self::OUTCOME_NOT_IMPORTED => 0,
                self::OUTCOME_SOFT_DELETED => 0,
                self::OUTCOME_PRESERVED => 0,
                self::OUTCOME_ALREADY_TRASHED => 0,
            ];
            $softDeletedNow = 0;
            $preserved = [];

            foreach (array_chunk(array_keys($entries), 500) as $chunk) {
                $byWpId = [];
                foreach ($this->postArticles($siteId, $chunk) as $article) {
                    $byWpId[$this->linkedWpPostId($article)][] = $article;
                }

                foreach ($chunk as $wpId) {
                    $decision = $this->decide($byWpId[$wpId] ?? [], $now, $softDeletedNow);
                    $counts[$decision['outcome']]++;
                    if ($decision['outcome'] === self::OUTCOME_PRESERVED) {
                        $preserved[] = [
                            'wp_post_id' => $wpId,
                            'article_id' => $decision['article_id'],
                            'title' => $decision['title'],
                            'reasons' => $decision['reasons'],
                            'reason_labels' => array_map(
                                static fn (string $r): string => WordPressSyncExclusionRetentionPolicy::label($r),
                                $decision['reasons'],
                            ),
                        ];
                    }

                    $entry = $entries[$wpId];
                    $values = [
                        'source' => $entry['source'],
                        'term_ids' => $entry['term_ids'] === [] ? null : json_encode($entry['term_ids']),
                        'article_id' => $decision['article_id'],
                        'outcome' => $decision['outcome'],
                        'preserve_reasons' => $decision['reasons'] === [] ? null : json_encode($decision['reasons']),
                        'updated_at' => $now,
                    ];
                    if (isset($existing[$wpId])) {
                        $db->table(WordPressSyncExclusionRegistry::TABLE)->where('id', $existing[$wpId]->id)->update($values);
                    } else {
                        $db->table(WordPressSyncExclusionRegistry::TABLE)->insert($values + [
                            'site_id' => $siteId,
                            'wp_post_id' => $wpId,
                            'excluded_at' => $now,
                            'created_at' => $now,
                        ]);
                    }
                }
            }

            $summary = [
                'excluded' => count($entries),
                'released' => count($released),
                'restored' => $restored,
                'soft_deleted_now' => $softDeletedNow,
                'outcomes' => $counts,
            ];
            $db->table(WordPressSyncExclusionRegistry::SET_TABLE)->updateOrInsert(
                ['site_id' => $siteId],
                [
                    'revision' => $revision !== '' ? $revision : null,
                    'category_ids' => json_encode($categoryIds),
                    'post_ids' => json_encode($postIds),
                    'excluded_count' => count($entries),
                    'summary' => json_encode($summary),
                    'applied_at' => $now,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );

            return $summary + [
                'released_wp_ids' => array_values(array_map('intval', $released)),
                'preserved' => $preserved,
            ];
        });

        $this->registry->flush();
        WordPressInternalLinkTargetPolicy::forgetSiteIndexCache($siteId);

        RuntimeLogger::info('wordpress.sync_exclusions.applied', [
            'site_id' => $siteId,
            'revision' => $revision,
            'excluded' => $result['excluded'],
            'released' => $result['released'],
            'restored' => $result['restored'],
            'soft_deleted_now' => $result['soft_deleted_now'],
            'preserved' => count($result['preserved']),
        ]);

        return ['success' => true, 'revision' => $revision] + $result;
    }

    /**
     * Intake safety net: an exclusion soft-deleted copy whose post is no longer excluded is restored
     * before identity lookup, so a re-import never creates a duplicate article.
     */
    public function restoreReleasedCopy(int $siteId, int $wpPostId): bool
    {
        if ($wpPostId <= 0
            || ! $this->registry->hasSoftDeletedCopies($siteId)
            || $this->registry->isExcluded($siteId, $wpPostId)
        ) {
            return false;
        }

        $restored = false;
        foreach ($this->postArticles($siteId, [$wpPostId]) as $article) {
            if ($article->trashed() && $this->hasSoftDeleteMarker($article)) {
                $article->restore();
                $article->articleMetas()->where('meta_key', WordPressSyncExclusionRegistry::META_SOFT_DELETED)->delete();
                $restored = true;
            }
        }

        return $restored;
    }

    /**
     * @param  list<SeoArticle>  $articles
     * @return array{outcome: string, article_id: int|null, title: string|null, reasons: list<string>}
     */
    private function decide(array $articles, \DateTimeInterface $now, int &$softDeletedNow): array
    {
        if ($articles === []) {
            return ['outcome' => self::OUTCOME_NOT_IMPORTED, 'article_id' => null, 'title' => null, 'reasons' => []];
        }

        $preserved = null;
        $softDeleted = null;
        $trashed = null;
        foreach ($articles as $article) {
            if ($article->trashed()) {
                if ($this->hasSoftDeleteMarker($article)) {
                    $softDeleted ??= $article;
                } else {
                    $trashed ??= $article;
                }

                continue;
            }

            $reasons = $this->retention->preserveReasons($article);
            if ($reasons !== []) {
                $preserved ??= ['article' => $article, 'reasons' => $reasons];

                continue;
            }

            $article->articleMetas()->updateOrCreate(
                ['meta_key' => WordPressSyncExclusionRegistry::META_SOFT_DELETED],
                ['meta_value' => $now->format(DATE_ATOM)],
            );
            $article->delete();
            $softDeletedNow++;
            $softDeleted ??= $article;
        }

        if ($preserved !== null) {
            return [
                'outcome' => self::OUTCOME_PRESERVED,
                'article_id' => (int) $preserved['article']->getKey(),
                'title' => (string) ($preserved['article']->title ?? ''),
                'reasons' => $preserved['reasons'],
            ];
        }
        $pick = $softDeleted ?? $trashed;

        return [
            'outcome' => $softDeleted !== null ? self::OUTCOME_SOFT_DELETED : self::OUTCOME_ALREADY_TRASHED,
            'article_id' => $pick instanceof SeoArticle ? (int) $pick->getKey() : null,
            'title' => null,
            'reasons' => [],
        ];
    }

    /**
     * Non-term articles (active + trashed) linked to the given WP post ids.
     *
     * @param  list<int>  $wpPostIds
     * @return list<SeoArticle>
     */
    private function postArticles(int $siteId, array $wpPostIds): array
    {
        if ($wpPostIds === []) {
            return [];
        }

        $articles = SeoArticle::withTrashed()
            ->where('site_id', $siteId)
            ->whereWpPostIdIn($wpPostIds)
            ->with(['articleMetas', 'wordpressLink'])
            ->get();

        $out = [];
        foreach ($articles as $article) {
            if (! ArticleContentClassification::for($article)->isTerm()) {
                $out[] = $article;
            }
        }

        return $out;
    }

    private function linkedWpPostId(SeoArticle $article): int
    {
        $fromLink = (int) ($article->wordpressLink?->wp_post_id ?? 0);

        return $fromLink > 0 ? $fromLink : (int) ($article->getAttribute('wp_post_id') ?? 0);
    }

    private function hasSoftDeleteMarker(SeoArticle $article): bool
    {
        return $article->articleMetas()->where('meta_key', WordPressSyncExclusionRegistry::META_SOFT_DELETED)->exists();
    }

    /**
     * @return array<int, array{source: string, term_ids: list<int>}>
     */
    private function normalizeEntries(mixed $raw): array
    {
        $entries = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $wpId = (int) (is_array($item) ? ($item['wp_id'] ?? 0) : $item);
            if ($wpId <= 0) {
                continue;
            }
            $source = is_array($item) ? strtolower(trim((string) ($item['source'] ?? 'post'))) : 'post';
            $entries[$wpId] = [
                'source' => in_array($source, ['post', 'category', 'both'], true) ? $source : 'post',
                'term_ids' => is_array($item) ? $this->intList($item['term_ids'] ?? []) : [],
            ];
        }
        ksort($entries);

        return $entries;
    }

    /**
     * @return list<int>
     */
    private function intList(mixed $raw): array
    {
        $ids = array_filter(array_map('intval', is_array($raw) ? $raw : []), static fn (int $id): bool => $id > 0);
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
