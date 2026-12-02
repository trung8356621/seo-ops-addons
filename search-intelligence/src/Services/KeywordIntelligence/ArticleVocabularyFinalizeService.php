<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\Seo\Services\WorkflowKeywordResearchService;
use Throwable;

/**
 * After Article Generation success: ensure Keyword Vocabulary persistence, then drop intermediate article meta.
 * Does not attach Focus or mutate Anchor classification.
 */
final class ArticleVocabularyFinalizeService
{
    public function __construct(
        private readonly WorkflowKeywordResearchService $keywordResearch,
    ) {}

    /**
     * Load groups from article meta (Generator path after outline save).
     *
     * @param  array<string, mixed>  $provenance
     * @return array{
     *   ok: bool,
     *   cleaned: bool,
     *   reason: string,
     *   ki_feedback: array<string, mixed>|null
     * }
     */
    public function persistInventoryAndCleanupMeta(SeoArticle $article, array $provenance = []): array
    {
        return $this->persistGroupsAndCleanupMeta(
            $article,
            $this->loadGroupsFromArticleMeta($article),
            $provenance,
            ensureMetaWritten: false,
        );
    }

    /**
     * Persist provided groups (Native Agent / explicit payload), keep meta on failure for retry.
     *
     * @param  array<string, list<string>|mixed>  $groups
     * @param  array<string, mixed>  $provenance
     * @return array{
     *   ok: bool,
     *   cleaned: bool,
     *   reason: string,
     *   ki_feedback: array<string, mixed>|null
     * }
     */
    public function persistGroupsAndCleanupMeta(
        SeoArticle $article,
        array $groups,
        array $provenance = [],
        bool $ensureMetaWritten = true,
    ): array {
        if ($groups === []) {
            $groups = $this->loadGroupsFromArticleMeta($article);
        }

        if ($groups === []) {
            return [
                'ok' => true,
                'cleaned' => false,
                'reason' => 'no_article_vocabulary_meta',
                'ki_feedback' => null,
            ];
        }

        // Write/refresh intermediate meta first so persistence failure can retry without data loss.
        if ($ensureMetaWritten) {
            $article->articleMetas()->updateOrCreate(
                ['meta_key' => ArticleKeywordDistinctCounter::META_KEY],
                ['meta_value' => json_encode($groups, JSON_UNESCAPED_UNICODE)],
            );
        }

        try {
            $feedback = $this->keywordResearch->ingestVocabularySuggestGroupsSafe($article, $groups, $provenance);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'cleaned' => false,
                'reason' => 'persistence_failed',
                'ki_feedback' => [
                    'errors' => [mb_substr($exception->getMessage(), 0, 160)],
                ],
            ];
        }

        $errors = is_array($feedback['errors'] ?? null) ? $feedback['errors'] : [];
        if ($errors !== []) {
            return [
                'ok' => false,
                'cleaned' => false,
                'reason' => in_array('ingestion_service_unavailable', $errors, true)
                    ? 'ingestion_unavailable'
                    : 'persistence_errors',
                'ki_feedback' => $feedback,
            ];
        }

        $discovered = (int) ($feedback['discovered'] ?? 0);
        $stamped = (int) ($feedback['ingested'] ?? 0) + (int) ($feedback['duplicates'] ?? 0);

        // Partial / total filter-out: keep meta for retry; do not claim success cleanup.
        if ($discovered > 0 && $stamped === 0) {
            return [
                'ok' => false,
                'cleaned' => false,
                'reason' => 'persistence_partial_no_stamp',
                'ki_feedback' => $feedback,
            ];
        }

        $article->articleMetas()
            ->where('meta_key', ArticleKeywordDistinctCounter::META_KEY)
            ->delete();

        return [
            'ok' => true,
            'cleaned' => true,
            'reason' => 'persisted_and_cleaned',
            'ki_feedback' => $feedback,
        ];
    }

    /**
     * @return array<string, list<string>|mixed>
     */
    private function loadGroupsFromArticleMeta(SeoArticle $article): array
    {
        $raw = $article->articleMetas()
            ->where('meta_key', ArticleKeywordDistinctCounter::META_KEY)
            ->value('meta_value');

        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($decoded) || $decoded === []) {
            return [];
        }

        return $decoded;
    }
}
