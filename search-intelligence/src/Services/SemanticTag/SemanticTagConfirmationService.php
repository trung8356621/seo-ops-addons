<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Services\KeywordMetaRepository;
use Omnichannel\Addons\SearchFoundation\Services\KeywordPersistenceService;
use Omnichannel\Addons\SearchIntelligence\Jobs\SyncVocabularySemanticIndexJob;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTag;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTagKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticIndexService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;
use Throwable;

/**
 * Task 2A write side. Called ONLY after the caller verified: article permission, saved document_version,
 * the link persisted in saved content, target consistency and that every phrase occurs in the article.
 *
 * Idempotent by natural keys (keywords.phrase, tag (site, language, label_key), membership (tag, keyword)).
 * Additive only: never deletes or edits site-wide Keywords, never sets target_url / main article / Focus /
 * Anchor roles. Phrases become Suggest Keywords carrying the Vocabulary System Tag (Task 1 role).
 */
final class SemanticTagConfirmationService
{
    private const CONNECTION = 'omi_seo_ai';

    public function __construct(
        private readonly KeywordPersistenceService $persistence,
        private readonly VocabularySystemTagService $systemTag,
        private readonly KeywordMetaRepository $metas,
    ) {}

    /**
     * @param  list<array{phrase: string, source?: string}>  $phrases  verified phrases (anchor included)
     * @return array{tag_id: int, keyword_ids: list<int>, created_keywords: int, created_tag: bool, memberships_added: int, skipped_keywords: list<array{phrase: string, reason: string}>}
     */
    public function confirm(
        int $siteId,
        string $language,
        int $articleId,
        ?int $userId,
        string $label,
        ?int $persistedTagId,
        array $phrases,
    ): array {
        if ($siteId <= 0 || $articleId <= 0) {
            throw new InvalidArgumentException('site_id and article_id are required');
        }
        $label = SemanticTagLabelKey::label($label);
        $labelKey = SemanticTagLabelKey::of($label);
        if ($labelKey === '' && $persistedTagId === null) {
            throw new InvalidArgumentException('label is required');
        }
        $items = [];
        foreach ($phrases as $item) {
            $phrase = SemanticTagLabelKey::label((string) ($item['phrase'] ?? ''));
            $key = SemanticTagLabelKey::of($phrase);
            if ($key === '' || isset($items[$key])) {
                continue;
            }
            $source = ($item['source'] ?? '') === SeoSemanticTagKeyword::SOURCE_USER_ADDED
                ? SeoSemanticTagKeyword::SOURCE_USER_ADDED
                : SeoSemanticTagKeyword::SOURCE_DISCOVERED;
            $items[$key] = ['phrase' => $phrase, 'source' => $source];
        }
        if ($items === []) {
            throw new InvalidArgumentException('no phrases');
        }

        $result = DB::connection(self::CONNECTION)->transaction(function () use (
            $siteId, $language, $articleId, $userId, $label, $labelKey, $persistedTagId, $items
        ): array {
            $now = now();
            [$tag, $createdTag] = $this->resolveTag($siteId, $language, $label, $labelKey, $persistedTagId, $userId);

            $keywordIds = [];
            $createdKeywords = 0;
            $labelKeywordId = null;
            $skipped = [];
            foreach ($items as $key => $item) {
                $resolved = $this->resolveKeyword($item['phrase'], $siteId);
                if ($resolved === null) {
                    // keywords.phrase is unique under an accent-insensitive collation: a different-diacritic
                    // Keyword already owns this spelling. Never rewrite it; skip the phrase.
                    $skipped[] = ['phrase' => $item['phrase'], 'reason' => 'keyword_collation_conflict'];
                    unset($items[$key]);

                    continue;
                }
                [$keyword, $created] = $resolved;
                $createdKeywords += $created ? 1 : 0;
                $this->systemTag->stamp($keyword, $siteId);
                if (! $this->metas->keywordHasSiteMeta((int) $keyword->id, $siteId)) {
                    throw new \RuntimeException('keyword not attached to site');
                }
                $keywordIds[$key] = (int) $keyword->id;
                if ($key === SemanticTagLabelKey::of((string) $tag->label)) {
                    $labelKeywordId = (int) $keyword->id;
                }
            }

            $added = 0;
            foreach ($items as $key => $item) {
                $membership = SeoSemanticTagKeyword::query()->createOrFirst(
                    ['tag_id' => (int) $tag->id, 'keyword_id' => $keywordIds[$key]],
                    [
                        'site_id' => $siteId,
                        'source' => $item['source'],
                        'first_article_id' => $articleId,
                        'last_confirmed_at' => $now,
                    ],
                );
                if ($membership->wasRecentlyCreated) {
                    $added++;
                } else {
                    $membership->forceFill(['last_confirmed_at' => $now])->save();
                }
            }

            $updates = ['last_confirmed_at' => $now];
            if ($tag->label_keyword_id === null && $labelKeywordId !== null) {
                $updates['label_keyword_id'] = $labelKeywordId;
            }
            $tag->forceFill($updates)->save();

            return [
                'tag_id' => (int) $tag->id,
                'keyword_ids' => array_values($keywordIds),
                'created_keywords' => $createdKeywords,
                'created_tag' => $createdTag,
                'memberships_added' => $added,
                'skipped_keywords' => $skipped,
            ];
        }, 3);

        $this->scheduleVocabularySync($siteId);

        return $result;
    }

    /**
     * @return array{0: SeoSemanticTag, 1: bool}
     */
    private function resolveTag(int $siteId, string $language, string $label, string $labelKey, ?int $persistedTagId, ?int $userId): array
    {
        if ($persistedTagId !== null) {
            $tag = SeoSemanticTag::query()->whereKey($persistedTagId)
                ->where('site_id', $siteId)->where('language', $language)
                ->lockForUpdate()->first();
            if (! $tag instanceof SeoSemanticTag) {
                throw new SemanticTagScopeException('site_or_language_mismatch');
            }

            return [$tag, false];
        }

        $tag = SeoSemanticTag::query()->createOrFirst(
            ['site_id' => $siteId, 'language' => $language, 'label_key' => $labelKey],
            ['label' => $label, 'source' => SeoSemanticTag::SOURCE_CONFIRMED, 'created_by' => $userId],
        );

        return [$tag, $tag->wasRecentlyCreated];
    }

    /**
     * Existing Keywords are reused untouched (type, target_url, metas stay as they are).
     *
     * @return array{0: Keyword, 1: bool}|null  null = spelling owned by a different-diacritic Keyword
     */
    private function resolveKeyword(string $phrase, int $siteId): ?array
    {
        $key = SemanticTagLabelKey::of($phrase);
        $existing = $this->persistence->findByPhrase($phrase);
        if ($existing instanceof Keyword) {
            return SemanticTagLabelKey::of(Keyword::decodePhrase((string) $existing->phrase)) === $key ? [$existing, false] : null;
        }
        try {
            $created = $this->persistence->upsert($phrase, Keyword::TYPE_SUGGEST, $siteId);
        } catch (UniqueConstraintViolationException) {
            $created = null; // concurrent confirm created it first
        }
        if ($created instanceof Keyword) {
            return [$created, true]; // findByPhrase was empty just before: this call created it
        }
        $existing = $this->persistence->findByPhrase($phrase);
        if (! $existing instanceof Keyword) {
            throw new InvalidArgumentException('phrase cannot be stored as keyword: '.$phrase);
        }

        return SemanticTagLabelKey::of(Keyword::decodePhrase((string) $existing->phrase)) === $key ? [$existing, false] : null;
    }

    /** Same dispatch as Task 1 ingestion: unique per site, after commit, never fails the confirm. */
    private function scheduleVocabularySync(int $siteId): void
    {
        try {
            if (! VocabularySemanticIndexService::enabled()) {
                return;
            }
            SyncVocabularySemanticIndexJob::dispatch($siteId)->afterCommit();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
