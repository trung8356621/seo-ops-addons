<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Models\KeywordMeta;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;

/**
 * Task 1B.1 — Vocabulary Retrieval for Writing: one Semantic call per article, Focus Keyword query,
 * pgvector nearest over the site Vocabulary System Tag inventory. Fail-open: any error → [].
 */
final class VocabularySemanticRetrievalService
{
    /** Canonical evidence group → Writing Codec heading. Heading provenance maps to Semantic keywords. */
    private const GROUP_HEADINGS = [
        VocabularyKeywordIngestionPolicy::GROUP_LONG_TAIL => 'Long-tail keywords',
        VocabularyKeywordIngestionPolicy::GROUP_SEMANTIC => 'Semantic keywords',
        VocabularyKeywordIngestionPolicy::GROUP_RELATED_TOPICS => 'Related topics',
        VocabularyKeywordIngestionPolicy::GROUP_HOLONYMY => 'Holonymy',
        VocabularyKeywordIngestionPolicy::GROUP_RELEVANT_ENTITIES => 'Relevant entities',
        VocabularyKeywordIngestionPolicy::GROUP_SEMANTIC_ENTITIES => 'Semantic entities',
        VocabularyKeywordIngestionPolicy::GROUP_RELATIONAL_ENTITIES => 'Relational entities',
        VocabularyKeywordIngestionPolicy::GROUP_CLOSE_ENTITIES => 'Close entities',
        VocabularyKeywordIngestionPolicy::GROUP_SALIENT_ENTITIES => 'Salient entities',
        VocabularyKeywordIngestionPolicy::GROUP_SALIENT_KEYWORDS => 'Salient keywords',
        VocabularyKeywordIngestionPolicy::GROUP_HEADING => 'Semantic keywords',
    ];

    public const DEFAULT_HEADING = 'Semantic keywords';

    /** Same values as config/semantic.php — used when the addon config is not merged. */
    private const DEFAULTS = [
        'language' => 'vi',
        'floor' => 0.70,
        'margin' => 0.12,
        'dup_cosine' => 0.90,
        'guard' => true,
        'guard_bypass_score' => 0.85,
        'high_df_ratio' => 0.05,
        'top_k' => 50,
        'limit' => 20,
        'timeout' => 5,
    ];

    public function __construct(
        private readonly SemanticAnalyticsClient $client,
    ) {}

    /**
     * @return list<array{keyword_id:int, phrase:string, score:float, heading:string}>
     */
    public function retrieve(int $siteId, string $focusKeyword, string $contextText = '', ?int $articleId = null): array
    {
        $focusKeyword = trim($focusKeyword);
        if ($siteId <= 0 || $focusKeyword === '' || ! VocabularySemanticIndexService::enabled()) {
            return [];
        }

        $cfg = array_replace(self::DEFAULTS, (array) config('semantic.vocabulary_retrieval', []));
        // A bypass score <= 0 disables the high-score guard bypass.
        $bypass = (float) $cfg['guard_bypass_score'];
        try {
            $response = $this->client->postJson('/v1/vocabulary/search', [
                'scope_ref' => (string) $siteId,
                'language' => (string) $cfg['language'],
                'query' => mb_substr($focusKeyword, 0, 500),
                'context_text' => mb_substr($contextText, 0, 20000),
                'top_k' => max(1, min(200, (int) $cfg['top_k'])),
                'limit' => max(1, min(50, (int) $cfg['limit'])),
                'floor' => (float) $cfg['floor'],
                'margin' => (float) $cfg['margin'],
                'dup_cosine' => (float) $cfg['dup_cosine'],
                'guard' => (bool) $cfg['guard'],
                'guard_bypass_score' => $bypass > 0 ? $bypass : null,
                'high_df_ratio' => (float) $cfg['high_df_ratio'],
            ], timeoutSeconds: max(1, (int) $cfg['timeout']));
        } catch (\Throwable $e) {
            $this->warn('search_failed', $siteId, $articleId, $e);

            return [];
        }

        $hits = is_array($response['hits'] ?? null) ? $response['hits'] : [];
        $scores = [];
        foreach ($hits as $hit) {
            $id = (int) ($hit['ref'] ?? 0);
            if ($id > 0 && ! isset($scores[$id])) {
                $scores[$id] = (float) ($hit['score'] ?? 0);
            }
        }
        if ($scores === []) {
            return [];
        }

        try {
            return $this->hydrate($siteId, $scores);
        } catch (\Throwable $e) {
            $this->warn('hydrate_failed', $siteId, $articleId, $e);

            return [];
        }
    }

    /**
     * Keep only keywords still tagged Vocabulary for this site (index may lag until the next sync).
     *
     * @param  array<int, float>  $scores  keyword_id => score, in rank order
     * @return list<array{keyword_id:int, phrase:string, score:float, heading:string}>
     */
    private function hydrate(int $siteId, array $scores): array
    {
        $ids = array_keys($scores);
        $tagKey = KeywordMetaKey::siteSystemTagVocabulary($siteId);
        $evidencePrefix = 'site.'.$siteId.'.vocab_evidence.';

        $tagged = [];
        $evidence = [];
        $metas = KeywordMeta::query()
            ->whereIn('keyword_id', $ids)
            ->where(static function ($q) use ($tagKey, $evidencePrefix): void {
                $q->where('meta_key', $tagKey)->orWhere('meta_key', 'like', $evidencePrefix.'%');
            })
            ->get(['keyword_id', 'meta_key', 'meta_value']);
        foreach ($metas as $meta) {
            $id = (int) $meta->keyword_id;
            $key = (string) $meta->meta_key;
            if ($key === $tagKey) {
                if (trim((string) $meta->meta_value) !== '') {
                    $tagged[$id] = true;
                }

                continue;
            }
            $evidence[$id][] = substr($key, strlen($evidencePrefix));
        }

        $phrases = Keyword::query()->whereIn('id', $ids)->pluck('phrase', 'id');
        $out = [];
        foreach ($scores as $id => $score) {
            if (! isset($tagged[$id]) || ! isset($phrases[$id])) {
                continue;
            }
            $phrase = trim(Keyword::decodePhrase((string) $phrases[$id]));
            if ($phrase === '') {
                continue;
            }
            $out[] = [
                'keyword_id' => $id,
                'phrase' => $phrase,
                'score' => $score,
                'heading' => $this->heading($evidence[$id] ?? []),
            ];
        }

        return $out;
    }

    /**
     * Original vocabulary_group when it is a canonical Writing group; heading provenance or unknown → Semantic keywords.
     *
     * @param  list<string>  $groups
     */
    public function heading(array $groups): string
    {
        foreach (array_keys(self::GROUP_HEADINGS) as $canonical) {
            if ($canonical !== VocabularyKeywordIngestionPolicy::GROUP_HEADING && in_array($canonical, $groups, true)) {
                return self::GROUP_HEADINGS[$canonical];
            }
        }

        return self::DEFAULT_HEADING;
    }

    private function warn(string $reason, int $siteId, ?int $articleId, \Throwable $e): void
    {
        try {
            Log::warning('Vocabulary semantic retrieval unavailable', [
                'reason' => $reason,
                'site_id' => $siteId,
                'article_id' => $articleId,
                'exception' => $e::class,
                'message' => mb_substr($e->getMessage(), 0, 300),
            ]);
        } catch (\Throwable) {
        }
    }
}
