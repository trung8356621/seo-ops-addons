<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Contracts\SemanticTagReadModel;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroupKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticTag\SemanticTagClient;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticBehaviorScorer;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackSignal;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagLabelKey;
use Throwable;

/**
 * Task 2A discovery for the Internal Link sidebar. Read-only for business data:
 * no Keyword / tag / membership / topic_analysis_runs writes. Only caches (Laravel evidence + result cache,
 * Semantic vector cache for phrases that already are Keywords) are touched.
 */
final class SemanticTagDiscoveryService
{
    private const RESULT_TTL = 600;

    public function __construct(
        private readonly ArticleTagCandidateExtractor $extractor,
        private readonly SemanticTagSiteEvidence $evidence,
        private readonly SemanticTagClient $client,
        private readonly SemanticTagReadModel $tags,
        private readonly SemanticBehaviorScorer $behavior,
        private readonly SemanticFeedbackContext $feedbackContext,
        private readonly SemanticTagTargetService $targets,
        private readonly ArticleInboundLinkGraphService $linkGraph = new ArticleInboundLinkGraphService(),
    ) {}

    public static function contentHash(SeoArticle $article, string $language, string $html): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $html));

        return hash('sha256', (int) $article->site_id.'|'.(int) $article->id.'|'.$language.'|'.$normalized);
    }

    /**
     * Discovery + this article's own feedback memory (dismissed / custom tags, phrase edits). Memory is read
     * fresh on every call (outside the result cache) so a refresh never resurrects a tag the editor removed.
     *
     * @return array{status: string, data: array<string, mixed>, reason?: string}
     */
    public function discover(SeoArticle $article, string $html, bool $refresh = false): array
    {
        $result = $this->discoverGroups($article, $html, $refresh);
        $result['data']['memory'] = SemanticTagFeedbackGate::enabled()
            ? $this->behavior->articleMemory(
                (int) ($article->site_id ?? 0),
                ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? '')),
                (int) $article->id,
            )
            : ['dismissed_tags' => [], 'custom_tags' => [], 'phrase_edits' => []];
        $result['data']['feedback_enabled'] = SemanticTagFeedbackGate::enabled();
        // Fresh on every call (outside the result cache): links saved elsewhere change the coverage.
        $result['data']['coverage'] = $this->coverage($article, (array) ($result['data']['candidates'] ?? []));

        return $result;
    }

    /**
     * Internal Link coverage for tag priority BEFORE any target search. Relevance stays the condition: the only
     * candidates here are the existing focus articles of member Keywords (keyword_meta site.{id}.main_article_id)
     * that pass the same eligibility as the target pool (same site + language, published, permalink, not the
     * source). Their inbound = distinct OTHER source articles; `urls` lets the UI drop targets the live editor
     * already links (saved or not). The UI derives the tag priority from its CURRENT members, and prefers the
     * Semantic target results once a tag was searched.
     *
     * Constant query count: 1 keyword_meta + pool eligibility (few batch queries) + 2 link-map queries.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return array{available: bool|null, medium_max: int, keyword_targets: array<string, list<int>>, inbound: array<string, int>, urls: array<string, string>}
     */
    private function coverage(SeoArticle $article, array $candidates): array
    {
        $out = ['available' => null, 'medium_max' => self::coverageMediumMax(), 'keyword_targets' => [], 'inbound' => [], 'urls' => []];
        $siteId = (int) ($article->site_id ?? 0);
        $keywordIds = array_values(array_unique(array_filter(array_map(
            static fn ($c): int => is_array($c) ? (int) ($c['keyword_id'] ?? 0) : 0,
            $candidates,
        ))));
        if ($siteId <= 0 || $keywordIds === []) {
            return $out;
        }
        try {
            $focus = [];
            foreach (array_chunk($keywordIds, 1000) as $chunk) {
                foreach (DB::connection('omi_seo_ai')->table('keyword_meta')
                    ->whereIn('keyword_id', $chunk)
                    ->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))
                    ->get(['keyword_id', 'meta_value']) as $row) {
                    $targetId = (int) $row->meta_value;
                    if ($targetId > 0 && $targetId !== (int) $article->id) {
                        $focus[(int) $row->keyword_id][$targetId] = $targetId;
                    }
                }
            }
            $allIds = array_values(array_unique(array_merge([], ...array_map('array_values', array_values($focus)))));
            if ($allIds === []) {
                return $out;
            }
            $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
            $eligible = [];
            foreach ($this->targets->pool($article, $siteId, $language, [], [], $allIds)['rows'] as $row) {
                $eligible[(int) $row['article_id']] = true;
                $out['urls'][(string) $row['article_id']] = (string) $row['url'];
            }
        } catch (Throwable $e) {
            report($e);

            return $out;
        }
        foreach ($focus as $keywordId => $ids) {
            $ids = array_values(array_filter($ids, static fn (int $id): bool => isset($eligible[$id])));
            if ($ids !== []) {
                $out['keyword_targets'][(string) $keywordId] = $ids;
            }
        }
        $coverage = $this->linkGraph->distinctSourceCounts($siteId, array_keys($eligible), (int) $article->id);
        $out['available'] = $coverage['available'];
        foreach ($coverage['counts'] as $id => $count) {
            $out['inbound'][(string) $id] = $count;
        }

        return $out;
    }

    /**
     * Coverage for the keywords of draft tags restored from the editor session (reopened article): same rules as
     * discovery, without extraction or a Semantic call, so links saved meanwhile in other articles are seen.
     *
     * @param  list<mixed>  $keywordIds
     * @return array{available: bool|null, medium_max: int, keyword_targets: array<string, list<int>>, inbound: array<string, int>, urls: array<string, string>}
     */
    public function coverageForKeywords(SeoArticle $article, array $keywordIds): array
    {
        return $this->coverage($article, array_map(static fn ($id): array => ['keyword_id' => (int) $id], $keywordIds));
    }

    /** Inbound distinct-source count up to which a relevant target is "medium" priority (0 = high). */
    public static function coverageMediumMax(): int
    {
        return max(1, (int) config('semantic_tags.coverage_medium_max', 2));
    }

    /**
     * @return array{status: string, data: array<string, mixed>, reason?: string}
     */
    private function discoverGroups(SeoArticle $article, string $html, bool $refresh): array
    {
        $siteId = (int) ($article->site_id ?? 0);
        $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
        $hash = self::contentHash($article, $language, $html);
        $empty = ['content_hash' => $hash, 'candidates' => [], 'tags' => [], 'unassigned_refs' => [], 'diagnostics' => []];
        if ($siteId <= 0) {
            return ['status' => 'empty', 'reason' => 'site_unresolved', 'data' => $empty];
        }
        if (trim(strip_tags($html)) === '') {
            return ['status' => 'empty', 'reason' => 'content_unavailable', 'data' => $empty];
        }
        if (! SemanticTagClient::enabled()) {
            return ['status' => 'unavailable', 'reason' => 'semantic_disabled', 'data' => $empty];
        }
        $cacheKey = 'semantic_tags:discover:'.$hash;
        if (! $refresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && ($cached['status'] ?? '') === 'ok') {
                $cached['data']['diagnostics']['result_cache'] = 'hit';

                return $cached;
            }
        }

        $t0 = hrtime(true);
        try {
            $evidence = $this->evidence->forSite($siteId, $language);
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'reason' => 'evidence_unavailable', 'data' => $empty];
        }
        $tEvidence = hrtime(true);
        $extracted = $this->extractor->extract($html, $evidence, (string) ($article->title ?? ''));
        $tExtract = hrtime(true);
        $candidates = $extracted['candidates'];

        $keywordIds = array_values(array_unique(array_filter(array_map(
            static fn (array $c): int => (int) ($c['keyword_id'] ?? 0),
            $candidates,
        ))));
        $groupsByKeyword = $this->keywordGroups($siteId, $language, $keywordIds);
        $persisted = $this->tags->tagsForKeywords($siteId, $language, $keywordIds);

        $byRef = [];
        $outCandidates = [];
        foreach ($candidates as $c) {
            $kid = $c['keyword_id'] !== null ? (int) $c['keyword_id'] : null;
            $row = [
                'ref' => $c['ref'],
                'phrase' => $c['phrase'],
                'sources' => $c['sources'],
                'keyword_id' => $kid,
                'system_tag' => (bool) $c['system_tag'],
                'keyword_group_ids' => $kid !== null ? ($groupsByKeyword[$kid] ?? []) : [],
                'persisted_tag_ids' => $kid !== null ? array_values(array_unique(array_column($persisted[$kid] ?? [], 'id'))) : [],
                'linkable' => (bool) $c['linkable'],
                'occurrence_count' => (int) $c['occurrence_count'],
                'linked_occurrences' => (int) $c['linked_occurrences'],
                'context' => $c['context'],
                'signals' => $c['signals'],
            ];
            $byRef[$c['ref']] = $row;
            $outCandidates[] = $row;
        }

        $diagnostics = [
            'candidates_total' => $extracted['total'],
            'truncated' => $extracted['truncated'],
            'blocks' => $extracted['blocks'],
            'tokens' => $extracted['tokens'],
            'evidence_cache' => $evidence['cache'] ?? 'n/a',
            'evidence_built_ms' => $evidence['built_ms'] ?? 0,
            'semantic_calls' => 0,
            'timings_ms' => [
                'evidence' => self::ms($t0, $tEvidence),
                'extract' => self::ms($tEvidence, $tExtract),
            ],
        ];
        if (count($outCandidates) < 2) {
            return [
                'status' => 'ok',
                'data' => ['content_hash' => $hash, 'candidates' => $outCandidates, 'tags' => [],
                    'unassigned_refs' => array_column($outCandidates, 'ref'), 'diagnostics' => $diagnostics],
            ];
        }

        $response = $this->client->discover([
            'scope_ref' => (string) $siteId,
            'language' => $language,
            'phrases' => array_map(static fn (array $c): array => array_filter([
                'ref' => $c['ref'],
                'text' => $c['phrase'],
                'keyword_id' => $c['keyword_id'],
                'sources' => $c['sources'],
                'title_df' => (float) ($c['signals']['title_df'] ?? 0.0),
            ], static fn ($v): bool => $v !== null), $outCandidates),
            'policy' => [
                'threshold' => (float) config('semantic_tags.cluster_threshold', 0.50),
                'multi_min' => (float) config('semantic_tags.multi_min', 0.45),
                'multi_margin' => (float) config('semantic_tags.multi_margin', 0.04),
                'title_df_high' => (float) config('semantic_tags.title_df_high', 0.15),
            ],
        ]);
        $tSemantic = hrtime(true);
        $diagnostics['semantic_calls'] = 1;
        $diagnostics['timings_ms']['semantic'] = self::ms($tExtract, $tSemantic);
        if ($response['status'] !== 'ok') {
            // Candidates stay usable (manual grouping in 2B); the Editor never breaks.
            return [
                'status' => 'unavailable',
                'reason' => $response['reason'] ?? 'semantic_unavailable',
                'data' => ['content_hash' => $hash, 'candidates' => $outCandidates, 'tags' => [],
                    'unassigned_refs' => array_column($outCandidates, 'ref'), 'diagnostics' => $diagnostics],
            ];
        }

        $data = $response['data'] ?? [];
        $tags = [];
        foreach ((array) ($data['groups'] ?? []) as $group) {
            if (! is_array($group)) {
                continue;
            }
            $members = array_values(array_filter(
                array_map('strval', (array) ($group['member_refs'] ?? [])),
                static fn (string $ref): bool => isset($byRef[$ref]),
            ));
            if (count($members) < 2) {
                continue;
            }
            $labelRef = (string) ($group['label_ref'] ?? '');
            if (! isset($byRef[$labelRef])) {
                $labelRef = $members[0];
            }
            $memberRows = array_map(static fn (string $ref): array => $byRef[$ref], $members);
            $cohesion = (float) ($group['cohesion'] ?? 0.0);
            $persistedTag = $this->persistedTagFor($memberRows, $persisted, $byRef[$labelRef]['phrase']);
            $tags[] = [
                'ref' => (string) ($group['ref'] ?? ('t:'.substr(sha1(implode('|', $members)), 0, 16))),
                'label' => $byRef[$labelRef]['phrase'],
                'label_ref' => $labelRef,
                'member_refs' => $members,
                'multi_refs' => array_values(array_intersect($members, array_map('strval', (array) ($group['multi_refs'] ?? [])))),
                'rank_score' => self::rankScore($memberRows, $cohesion),
                'cohesion' => round($cohesion, 4),
                'min_similarity' => round((float) ($group['min_similarity'] ?? 0.0), 4),
                'linkable_members' => count(array_filter($memberRows, static fn (array $r): bool => $r['linkable'])),
                'persisted_tag_id' => $persistedTag['id'] ?? null,
                'persisted_tag_label' => $persistedTag['label'] ?? null,
            ];
        }
        // Ranking only orders; no group is dropped for being outside the UI's top list.
        $tags = $this->applyBehavior($article, $siteId, $language, $tags, $diagnostics);
        usort($tags, static fn (array $a, array $b): int => $b['rank_score'] <=> $a['rank_score'] ?: strcmp($a['ref'], $b['ref']));

        $cache = (array) ($data['embedding_cache'] ?? []);
        $diagnostics['embedded_new'] = (int) ($cache['embedded'] ?? $cache['misses'] ?? 0);
        $diagnostics['embedding_reused'] = (int) ($cache['hits'] ?? 0);
        $diagnostics['semantic_timings_ms'] = (array) ($data['timings_ms'] ?? []);
        $diagnostics['timings_ms']['total'] = self::ms($t0, hrtime(true));
        $diagnostics['result_cache'] = 'miss';

        $result = [
            'status' => 'ok',
            'data' => [
                'content_hash' => $hash,
                'candidates' => $outCandidates,
                'tags' => $tags,
                'unassigned_refs' => array_values(array_filter(
                    array_map('strval', (array) ($data['unassigned_refs'] ?? [])),
                    static fn (string $ref): bool => isset($byRef[$ref]),
                )),
                'diagnostics' => $diagnostics,
            ],
        ];
        Cache::put($cacheKey, $result, self::RESULT_TTL);

        return $result;
    }

    /**
     * Behavioral tag-context score in the article's contexts. "shadow": diagnostics only; "apply": rank_score
     * nudged by at most behavior_max_adjust once enough distinct articles agree. Never drops a group.
     *
     * @param  list<array<string, mixed>>  $tags
     * @param  array<string, mixed>  $diagnostics
     * @return list<array<string, mixed>>
     */
    private function applyBehavior(SeoArticle $article, int $siteId, string $language, array $tags, array &$diagnostics): array
    {
        $mode = SemanticBehaviorScorer::mode();
        if ($mode === SemanticBehaviorScorer::MODE_OFF || $tags === []) {
            return $tags;
        }
        $scope = $this->feedbackContext->forArticle($article, $siteId, $language);
        $pairs = [];
        foreach ($tags as $tag) {
            $pairs[] = [SemanticTagLabelKey::of((string) ($tag['persisted_tag_label'] ?? $tag['label'])), ''];
        }
        $scores = $this->behavior->scores($siteId, $language, SemanticFeedbackSignal::KIND_TAG_CONTEXT, $scope['contexts'], $pairs);
        $rows = [];
        foreach ($tags as $i => $tag) {
            $score = $scores[$pairs[$i][0]."\x1f"] ?? null;
            if ($score === null) {
                continue;
            }
            $base = (float) $tag['rank_score'];
            $final = round($base + $score['adjustment'], 4);
            $rows[] = ['ref' => $tag['ref'], 'label' => $tag['label'], 'base' => $base, 'final' => $final] + $score;
            if ($mode === SemanticBehaviorScorer::MODE_APPLY && $score['adjustment'] != 0.0) {
                $tags[$i]['base_rank_score'] = $base;
                $tags[$i]['rank_score'] = $final;
            }
        }
        $diagnostics['behavior'] = [
            'mode' => $mode,
            'contexts' => $scope['contexts'],
            'scored' => count($rows),
            'eligible' => count(array_filter($rows, static fn (array $r): bool => $r['eligible'])),
            'rows' => array_slice($rows, 0, 50),
        ];

        return $tags;
    }

    /**
     * Sort key only (never a filter): specificity, lexical evidence, cohesion, size.
     *
     * @param  list<array<string, mixed>>  $members
     */
    public static function rankScore(array $members, float $cohesion): float
    {
        $n = count($members);
        if ($n === 0) {
            return 0.0;
        }
        $dfHigh = max(0.0001, (float) config('semantic_tags.title_df_high', 0.15));
        $specificity = 0.0;
        $evidence = 0;
        foreach ($members as $m) {
            $df = (float) ($m['signals']['title_df'] ?? 0.0);
            $specificity += 1.0 - min(1.0, $df / $dfHigh);
            if (array_intersect((array) $m['sources'], ['dictionary', 'system_tag', 'keyword', 'title_heading']) !== []) {
                $evidence++;
            }
        }
        $size = min(1.0, log(max(2, $n), 2) / 3.0);

        return round(0.35 * ($specificity / $n) + 0.30 * ($evidence / $n) + 0.25 * max(0.0, min(1.0, $cohesion)) + 0.10 * $size, 4);
    }

    /**
     * @param  list<array<string, mixed>>  $members
     * @param  array<int, list<array{id: int, label: string, label_key: string}>>  $persisted
     * @return array{id: int, label: string}|null
     */
    private function persistedTagFor(array $members, array $persisted, string $label): ?array
    {
        $labelKey = SemanticTagText::key($label);
        $score = [];
        $meta = [];
        foreach ($members as $m) {
            foreach ($persisted[(int) ($m['keyword_id'] ?? 0)] ?? [] as $tag) {
                $score[$tag['id']] = ($score[$tag['id']] ?? 0) + 1;
                $meta[$tag['id']] = $tag;
            }
        }
        if ($score === []) {
            return null;
        }
        uksort($score, static function (int $a, int $b) use ($score, $meta, $labelKey): int {
            return [$score[$b], SemanticTagText::key($meta[$b]['label']) === $labelKey, -$b]
                <=> [$score[$a], SemanticTagText::key($meta[$a]['label']) === $labelKey, -$a];
        });
        $id = (int) array_key_first($score);

        return ['id' => $id, 'label' => $meta[$id]['label']];
    }

    /**
     * @param  list<int>  $keywordIds
     * @return array<int, list<int>>
     */
    private function keywordGroups(int $siteId, string $language, array $keywordIds): array
    {
        if ($keywordIds === []) {
            return [];
        }
        $out = [];
        try {
            $rows = SeoKeywordGroupKeyword::query()
                ->where('site_id', $siteId)
                ->whereIn('keyword_id', $keywordIds)
                ->whereIn('language', [$language, ''])
                ->get(['keyword_id', 'group_id']);
        } catch (Throwable) {
            return [];
        }
        foreach ($rows as $row) {
            $out[(int) $row->keyword_id][] = (int) $row->group_id;
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $out);
    }

    private static function ms(int $from, int $to): int
    {
        return (int) round(($to - $from) / 1_000_000);
    }
}
