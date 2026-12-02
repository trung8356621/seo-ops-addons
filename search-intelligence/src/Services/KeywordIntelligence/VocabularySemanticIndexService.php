<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence;

use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Models\KeywordMeta;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;

/**
 * Background sync of a site's Vocabulary System Tag inventory into the Semantic Service vocabulary index.
 *
 * Idempotent: the service skips unchanged (same hash + model) rows and reuses existing vectors before
 * encoding; prune removes keywords that lost the tag and vectors built by another model version.
 * Never called from Generate.
 */
final class VocabularySemanticIndexService
{
    public function __construct(
        private readonly SemanticAnalyticsClient $client,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('semantic.enabled', false) && (bool) config('semantic.vocabulary_retrieval.enabled', false);
    }

    /**
     * @return array{site_id:int, tagged:int, batches:int, unchanged:int, reused:int, embedded:int, written:int, deleted:int}
     */
    public function syncSite(int $siteId, ?string $language = null): array
    {
        $language ??= (string) config('semantic.vocabulary_retrieval.language', 'vi');
        $batchSize = (int) config('semantic.vocabulary_retrieval.index_batch_size', 500);
        $timeout = (int) config('semantic.vocabulary_retrieval.index_timeout', 300);
        $stats = ['site_id' => $siteId, 'tagged' => 0, 'batches' => 0, 'unchanged' => 0, 'reused' => 0, 'embedded' => 0, 'written' => 0, 'deleted' => 0];
        if ($siteId <= 0) {
            return $stats;
        }

        $items = $this->taggedItems($siteId);
        $stats['tagged'] = count($items);

        foreach (array_chunk($items, max(1, $batchSize)) as $chunk) {
            $response = $this->client->postJson('/v1/vocabulary/index', [
                'scope_ref' => (string) $siteId,
                'language' => $language,
                'items' => $chunk,
            ], timeoutSeconds: $timeout);
            $stats['batches']++;
            foreach (['unchanged', 'reused', 'embedded', 'written'] as $key) {
                $stats[$key] += (int) ($response[$key] ?? 0);
            }
        }

        // Always prune, also when the tag set is empty (keywords lost the tag / were deleted).
        $pruned = $this->client->postJson('/v1/vocabulary/prune', [
            'scope_ref' => (string) $siteId,
            'language' => $language,
            'keep_refs' => array_map(static fn (array $item): string => $item['ref'], $items),
        ], timeoutSeconds: $timeout);
        $stats['deleted'] = (int) ($pruned['deleted'] ?? 0);

        return $stats;
    }

    /**
     * @return list<array{ref:string, text:string}>
     */
    private function taggedItems(int $siteId): array
    {
        $ids = KeywordMeta::query()
            ->where('meta_key', KeywordMetaKey::siteSystemTagVocabulary($siteId))
            ->whereNotNull('meta_value')
            ->where('meta_value', '!=', '')
            ->pluck('keyword_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $items = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (Keyword::query()->whereIn('id', $chunk)->get(['id', 'phrase']) as $keyword) {
                $phrase = trim(Keyword::decodePhrase((string) $keyword->phrase));
                if ($phrase === '' || mb_strlen($phrase) > 500) {
                    continue;
                }
                $items[] = ['ref' => (string) $keyword->id, 'text' => $phrase];
            }
        }

        usort($items, static fn (array $a, array $b): int => (int) $a['ref'] <=> (int) $b['ref']);

        return $items;
    }
}
