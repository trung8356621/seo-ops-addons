<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\Content\Support\ArticleLanguageCode;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticTag\SemanticTagClient;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticBehaviorScorer;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackSignal;
use Omnichannel\Addons\Seo\Services\Linking\InternalLinkV2Guard;
use Omnichannel\Addons\Seo\Support\AnchorPhraseQuality;
use Omnichannel\Addons\Seo\Support\SeoSuggestionUrlNormalizer;
use Throwable;

/**
 * Task 2A: target articles for ONE (user-edited) Semantic Tag. Read-only, one Semantic call.
 *
 * - Pool: published articles of the same site and language with a permalink (Internal Link V2 eligibility),
 *   never the source; already linked targets go through the V2 guard as duplicate_source_target.
 * - Ranking: Semantic centroid of the CURRENT members + CSLS + lexical evidence (+ V2 distribution nudge).
 * - Anchors: only members that still have an unlinked body occurrence. No anchor is invented outside the group.
 * - Link State (UX 2026-12-03): members whose occurrence is ALREADY an internal link are returned separately as
 *   `linked_anchors` (never as insert anchors). The target such a link points to is returned once with
 *   link_state "linked" — only when it passes every V2 guard except the duplicate caused by that very link —
 *   so the editor can view / change / remove it after a reload. Other results stay link_state "unlinked".
 * - No per-member search; target vectors come from the Semantic cache, cold encoding is budgeted there.
 * - Coverage (Link Assistant priority): each returned target carries `inbound_sources` = distinct OTHER same-site
 *   articles already linking to it (null = no Internal Link data; see data.coverage.available). Read AFTER
 *   ranking, one batch query: it never changes the Semantic request, the pool or the order of results.
 */
final class SemanticTagTargetService
{
    private const CONNECTION = 'omi_seo_ai';

    private const MAX_PHRASES = 50;

    public function __construct(
        private readonly ArticleTagCandidateExtractor $extractor,
        private readonly SemanticTagSiteEvidence $evidence,
        private readonly SemanticTagClient $client,
        private readonly SemanticBehaviorScorer $behavior,
        private readonly SemanticFeedbackContext $feedbackContext,
        private readonly InternalLinkV2Guard $guard = new InternalLinkV2Guard(),
        private readonly ArticleInboundLinkGraphService $linkGraph = new ArticleInboundLinkGraphService(),
    ) {}

    /**
     * Custom Tag (`custom: true`, Behavioral Learning V1): the user's label is added to the query as the topic,
     * and targets may be returned while no member has an occurrence yet (topic search). Such results carry no
     * insert anchors — a link still needs a valid occurrence (and the confirm gate re-checks the saved body).
     *
     * @param  array{ref?: string, label?: string, phrases?: list<mixed>, persisted_tag_id?: int|null, custom?: bool}  $tag
     * @param  list<mixed>  $existingInternal
     * @return array{status: string, data: array<string, mixed>, reason?: string}
     */
    public function targets(SeoArticle $article, string $html, array $tag, array $existingInternal = [], ?int $limit = null): array
    {
        $limit = max(1, min(20, $limit ?? (int) config('semantic_tags.target_limit', 10)));
        $siteId = (int) ($article->site_id ?? 0);
        $language = ArticleLanguageCode::normalizeForStorage((string) ($article->language ?? ''));
        $empty = ['results' => [], 'rejected' => [], 'anchors' => [], 'linked_anchors' => [], 'diagnostics' => []];
        if ($siteId <= 0) {
            return ['status' => 'empty', 'reason' => 'site_unresolved', 'data' => $empty];
        }

        $phrases = [];
        foreach ((array) ($tag['phrases'] ?? []) as $item) {
            $text = is_array($item) ? (string) ($item['phrase'] ?? '') : (string) $item;
            $key = SemanticTagText::key($text);
            if ($key !== '' && mb_strlen($key) <= 191 && ! isset($phrases[$key])) {
                $phrases[$key] = $text;
            }
            if (count($phrases) >= self::MAX_PHRASES) {
                break;
            }
        }
        $custom = ! empty($tag['custom']);
        $topicKey = $custom ? SemanticTagText::key((string) ($tag['label'] ?? '')) : '';
        $topicKey = mb_strlen($topicKey) <= 191 ? $topicKey : '';
        if ($phrases === [] && $topicKey === '') {
            return ['status' => 'empty', 'reason' => 'tag_without_phrases', 'data' => $empty];
        }
        $queryKeys = array_values(array_unique(array_filter([...array_keys($phrases), $topicKey])));

        $t0 = hrtime(true);
        $occ = $phrases === [] ? [] : $this->extractor->occurrences($html, array_values($phrases));
        $anchors = array_values(array_filter(
            $occ,
            static fn (array $o): bool => $o['occurrence_count'] > 0 && ! AnchorPhraseQuality::isGenericPhrase($o['key']),
        ));
        $empty['anchors'] = $anchors;
        $linkedRaw = array_values(array_filter(
            $phrases === [] ? [] : $this->extractor->linkedAnchors($html, array_values($phrases)),
            static fn (array $l): bool => ! AnchorPhraseQuality::isGenericPhrase($l['key']),
        ));
        if ($anchors === [] && $linkedRaw === [] && $topicKey === '') {
            return ['status' => 'empty', 'reason' => 'no_unlinked_anchor', 'data' => $empty];
        }
        if (! SemanticTagClient::enabled()) {
            return ['status' => 'unavailable', 'reason' => 'semantic_disabled', 'data' => $empty];
        }

        try {
            $evidence = $this->evidence->forSite($siteId, $language);
            $context = array_column(
                $this->extractor->extract($html, $evidence, (string) ($article->title ?? ''))['candidates'],
                'phrase',
            );
            $pool = $this->pool($article, $siteId, $language, $queryKeys, $existingInternal);
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'reason' => 'target_pool_unavailable', 'data' => $empty];
        }
        $tPool = hrtime(true);
        [$linkedAnchors, $linkedResults] = $this->linkState($article, $linkedRaw, $pool['rows']);
        if ($anchors === [] && $linkedAnchors === [] && $topicKey === '') {
            return ['status' => 'empty', 'reason' => 'no_unlinked_anchor', 'data' => $empty];
        }
        $empty['linked_anchors'] = $linkedAnchors;
        $guarded = $this->guard->filter('article:'.$article->id, $pool['rows']);
        if ($guarded['accepted'] === [] && $linkedResults !== []) {
            return ['status' => 'ok', 'reason' => null, 'data' => array_merge($empty, [
                'results' => $linkedResults,
                'rejected' => $this->mapRejected($guarded['rejected']),
                'diagnostics' => ['pool' => count($pool['rows']), 'semantic_calls' => 0],
            ])];
        }
        if ($guarded['accepted'] === []) {
            return ['status' => 'empty', 'reason' => 'no_eligible_target', 'data' => array_merge($empty, [
                'rejected' => $this->mapRejected($guarded['rejected']),
                'diagnostics' => ['pool' => count($pool['rows']), 'semantic_calls' => 0],
            ])];
        }

        $response = $this->client->targets([
            'scope_ref' => (string) $siteId,
            'language' => $language,
            'source_ref' => 'article:'.$article->id,
            'query_phrases' => $queryKeys,
            'context_phrases' => array_slice($context, 0, 300),
            'candidates' => array_map(static fn (array $row): array => [
                'ref' => $row['ref'],
                'url' => $row['url'],
                'title' => $row['title'],
                'representation' => $row['representation'],
                'eligible' => true,
                'inbound_count' => $row['inbound_count'],
                'outbound_count' => 0,
                'same_as_source' => false,
                'already_linked_from_source' => $row['already_linked_from_source'],
            ], $pool['rows']),
            'policy' => [
                'lexical_weight' => (float) config('semantic_tags.target_lexical_weight', 0.15),
                'csls_k' => (int) config('semantic_tags.target_csls_k', 10),
                'limit' => $limit,
                'max_cold_embed' => (int) config('semantic_tags.target_max_cold_embed', 64),
            ],
        ]);
        $tSemantic = hrtime(true);
        $diagnostics = [
            'pool' => count($pool['rows']),
            'pool_total' => $pool['total'],
            'pool_truncated' => $pool['truncated'],
            'semantic_calls' => 1,
            'timings_ms' => ['pool' => (int) round(($tPool - $t0) / 1e6), 'semantic' => (int) round(($tSemantic - $tPool) / 1e6)],
        ];
        if ($response['status'] !== 'ok') {
            return ['status' => 'unavailable', 'reason' => $response['reason'] ?? 'semantic_unavailable',
                'data' => array_merge($empty, ['diagnostics' => $diagnostics])];
        }

        $data = $response['data'] ?? [];
        $byRef = [];
        foreach ($pool['rows'] as $row) {
            $byRef[$row['ref']] = $row;
        }
        $results = [];
        foreach ((array) ($data['suggestions'] ?? []) as $s) {
            $row = is_array($s) ? ($byRef[(string) ($s['ref'] ?? '')] ?? null) : null;
            if ($row === null || $row['article_id'] === (int) $article->id || $row['already_linked_from_source']) {
                continue;
            }
            $lexical = array_values(array_map('strval', (array) ($s['evidence']['lexical_matches'] ?? [])));
            $results[] = [
                'target_article_id' => $row['article_id'],
                'title' => $row['title'],
                'url' => $row['url'],
                'link_state' => 'unlinked',
                'anchors' => $this->anchorsFor($anchors, $lexical),
                // members linked to ANOTHER group target: this target can take over that link (href only)
                'linked_anchors' => $linkedAnchors,
                'score' => round((float) ($s['score'] ?? 0.0), 4),
                'components' => (array) ($s['components'] ?? []),
                'lexical_matches' => $lexical,
                'reason' => $lexical !== []
                    ? 'Tiêu đề bài đích chứa “'.$lexical[0].'”'
                    : 'Gần nghĩa với nhóm (cos '.number_format((float) ($s['components']['cosine'] ?? 0.0), 2).')',
            ];
        }
        $results = array_merge($linkedResults, $this->applyBehavior($article, $siteId, $language, array_keys($phrases), $results, $diagnostics));
        $coverage = $this->linkGraph->distinctSourceCounts($siteId, array_column($results, 'target_article_id'), (int) $article->id);
        foreach ($results as $i => $r) {
            $results[$i]['inbound_sources'] = $coverage['available'] === true ? ($coverage['counts'][(int) $r['target_article_id']] ?? 0) : null;
        }
        $diagnostics['deferred'] = count((array) ($data['deferred_refs'] ?? []));
        $diagnostics['embedding'] = (array) ($data['embedding'] ?? []);
        $diagnostics['semantic_timings_ms'] = (array) ($data['timings_ms'] ?? []);

        return [
            'status' => $results === [] ? 'empty' : 'ok',
            'reason' => $results === [] ? 'no_ranked_target' : null,
            'data' => [
                'results' => $results,
                'rejected' => $this->mapRejected(array_merge(
                    $guarded['rejected'],
                    array_values(array_filter((array) ($data['rejected'] ?? []), 'is_array')),
                )),
                'anchors' => $anchors,
                'linked_anchors' => $linkedAnchors,
                'coverage' => ['available' => $coverage['available']],
                'diagnostics' => $diagnostics,
            ],
        ];
    }

    /**
     * Anchor → target behavioral score (best-evidenced member phrase per target) in the source article's
     * contexts, site level at half weight as fallback. "shadow" only reports; "apply" re-orders the already
     * guarded results by score + adjustment. Never adds or removes a target.
     *
     * @param  list<string>  $phraseKeys
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, mixed>  $diagnostics
     * @return list<array<string, mixed>>
     */
    private function applyBehavior(SeoArticle $article, int $siteId, string $language, array $phraseKeys, array $results, array &$diagnostics): array
    {
        $mode = SemanticBehaviorScorer::mode();
        if ($mode === SemanticBehaviorScorer::MODE_OFF || $results === [] || $phraseKeys === []) {
            return $results;
        }
        $scope = $this->feedbackContext->forArticle($article, $siteId, $language);
        $pairs = [];
        foreach ($results as $r) {
            foreach (array_slice($phraseKeys, 0, 20) as $key) {
                $pairs[] = [$key, (string) $r['target_article_id']];
            }
        }
        $scores = $this->behavior->scores($siteId, $language, SemanticFeedbackSignal::KIND_ANCHOR_TARGET, $scope['contexts'], $pairs, true);
        $rows = [];
        foreach ($results as $i => $r) {
            $best = null;
            foreach (array_slice($phraseKeys, 0, 20) as $key) {
                $s = $scores[$key."\x1f".$r['target_article_id']] ?? null;
                if ($s !== null && ($best === null || $s['evidence'] > $best['evidence'])) {
                    $best = $s + ['anchor' => $key];
                }
            }
            if ($best === null) {
                continue;
            }
            $base = (float) ($r['score'] ?? 0.0);
            $rows[] = ['target_article_id' => $r['target_article_id'], 'base' => $base, 'final' => round($base + $best['adjustment'], 4)] + $best;
            if ($mode === SemanticBehaviorScorer::MODE_APPLY && $best['adjustment'] != 0.0) {
                $results[$i]['base_score'] = $base;
                $results[$i]['score'] = round($base + $best['adjustment'], 4);
            }
        }
        if ($mode === SemanticBehaviorScorer::MODE_APPLY && $rows !== []) {
            usort($results, static fn (array $a, array $b): int => (float) $b['score'] <=> (float) $a['score']);
        }
        $diagnostics['behavior'] = [
            'mode' => $mode,
            'contexts' => $scope['contexts'],
            'scored' => count($rows),
            'eligible' => count(array_filter($rows, static fn (array $r): bool => $r['eligible'])),
            'rows' => $rows,
        ];

        return $results;
    }

    /**
     * Resolve linked member occurrences to pool targets. A link whose href is not a pool article (external,
     * manual, unpublished, other site / language) is NOT an Internal Link of this group and is left alone.
     * The linked target must pass the V2 guard with its own duplicate flag cleared (self / ineligible /
     * invalid URL still reject it).
     *
     * @param  list<array{phrase: string, key: string, href: string, linked_count: int}>  $linkedRaw
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function linkState(SeoArticle $article, array $linkedRaw, array $rows): array
    {
        if ($linkedRaw === []) {
            return [[], []];
        }
        $byUrl = [];
        foreach ($rows as $row) {
            $byUrl[SeoSuggestionUrlNormalizer::normalize((string) $row['url'])] ??= $row;
        }
        $linkedAnchors = [];
        $targets = [];
        foreach ($linkedRaw as $link) {
            $row = $byUrl[SeoSuggestionUrlNormalizer::normalize(trim($link['href']))] ?? null;
            if ($row === null) {
                continue;
            }
            $id = (int) $row['article_id'];
            if (! isset($targets[$id])) {
                $check = $this->guard->filter('article:'.$article->id, [array_merge($row, ['already_linked_from_source' => false])]);
                $targets[$id] = $check['accepted'] !== [] ? ['row' => $row, 'anchors' => []] : null;
            }
            if ($targets[$id] === null) {
                continue;
            }
            $entry = [
                'phrase' => $link['phrase'],
                'href' => $link['href'],
                'target_article_id' => $id,
                'linked_count' => $link['linked_count'],
            ];
            $linkedAnchors[] = $entry;
            $targets[$id]['anchors'][] = $entry;
        }
        $results = [];
        foreach (array_filter($targets) as $id => $target) {
            $results[] = [
                'target_article_id' => $id,
                'title' => $target['row']['title'],
                'url' => $target['row']['url'],
                'link_state' => 'linked',
                'anchors' => [], // already linked from this article: never a new insert target
                'linked_anchors' => $target['anchors'],
                'score' => null,
                'components' => [],
                'lexical_matches' => [],
                'reason' => 'Đang được link trong bài',
            ];
        }

        return [$linkedAnchors, $results];
    }

    /**
     * Members with unlinked occurrences; members found in the target title first, then by occurrence count.
     *
     * @param  list<array<string, mixed>>  $anchors
     * @param  list<string>  $lexical
     * @return list<array{phrase: string, occurrence_count: int, context: string}>
     */
    private function anchorsFor(array $anchors, array $lexical): array
    {
        $lex = array_flip(array_map(static fn (string $p): string => SemanticTagText::key($p), $lexical));
        usort($anchors, static fn (array $a, array $b): int => [isset($lex[$b['key']]), $b['occurrence_count'], mb_strlen($b['key'])]
            <=> [isset($lex[$a['key']]), $a['occurrence_count'], mb_strlen($a['key'])]);

        return array_map(static fn (array $a): array => [
            'phrase' => $a['phrase'],
            'occurrence_count' => $a['occurrence_count'],
            'context' => $a['context'],
        ], array_slice($anchors, 0, 3));
    }

    /**
     * @param  list<array{ref: string, reason: string}>  $rejected
     * @return list<array{target_article_id: int|null, reason: string}>
     */
    private function mapRejected(array $rejected): array
    {
        $out = [];
        foreach ($rejected as $r) {
            $ref = (string) ($r['ref'] ?? '');
            $out[] = [
                'target_article_id' => str_starts_with($ref, 'article:') ? (int) substr($ref, 8) : null,
                'reason' => (string) ($r['reason'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $phraseKeys
     * @param  list<mixed>  $existingInternal
     * @param  list<int>|null  $onlyIds  restrict the eligibility check to these articles (null = whole site)
     * @return array{rows: list<array<string, mixed>>, total: int, truncated: int}
     */
    public function pool(SeoArticle $article, int $siteId, string $language, array $phraseKeys, array $existingInternal, ?array $onlyIds = null): array
    {
        if ($onlyIds !== null) {
            $onlyIds = array_values(array_unique(array_filter(array_map('intval', $onlyIds), static fn (int $id): bool => $id > 0)));
            if ($onlyIds === []) {
                return ['rows' => [], 'total' => 0, 'truncated' => 0];
            }
        }
        $db = DB::connection(self::CONNECTION);
        if (! Schema::connection(self::CONNECTION)->hasTable('publishing_article_states')) {
            return ['rows' => [], 'total' => 0, 'truncated' => 0];
        }
        $rows = $db->table('articles as a')
            ->join('publishing_article_states as p', 'p.article_id', '=', 'a.id')
            ->where('a.site_id', $siteId)
            ->where('a.id', '!=', (int) $article->id)
            ->when($onlyIds !== null, static fn ($q) => $q->whereIn('a.id', $onlyIds))
            ->whereNull('a.deleted_at')
            ->where(static function ($q): void {
                $q->where(static function ($w): void {
                    $w->whereRaw('lower(p.publication_status) = ?', ['published'])->whereNotNull('p.published_at');
                })->orWhereRaw('lower(p.publication_status) = ?', ['publish']);
            })
            ->orderByDesc('a.id')
            ->get(['a.id', 'a.title', 'a.language'])
            ->unique('id');

        $candidates = [];
        foreach ($rows as $row) {
            if (ArticleLanguageCode::normalize((string) ($row->language ?? '')) !== $language) {
                continue; // same rule as InternalLinkV2Suggester::sameLanguage
            }
            $candidates[(int) $row->id] = trim((string) $row->title);
        }
        if ($candidates === []) {
            return ['rows' => [], 'total' => 0, 'truncated' => 0];
        }
        $ids = array_keys($candidates);

        $permalinks = [];
        $mainPhrase = [];
        $inbound = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($db->table('article_meta')->whereIn('article_id', $chunk)->where('meta_key', 'wp_permalink')
                ->get(['article_id', 'meta_value']) as $m) {
                $url = trim((string) $m->meta_value);
                if ($url !== '') {
                    $permalinks[(int) $m->article_id] = $url;
                }
            }
            if (Schema::connection(self::CONNECTION)->hasTable('seo_link_maps')) {
                foreach ($db->table('seo_link_maps')->whereIn('target_article_id', $chunk)->where('link_type', 'internal')
                    ->groupBy('target_article_id')->selectRaw('target_article_id, count(*) as c')->get() as $r) {
                    $inbound[(int) $r->target_article_id] = (int) $r->c;
                }
            }
            foreach ($db->table('keyword_meta as m')->join('keywords as k', 'k.id', '=', 'm.keyword_id')
                ->where('m.meta_key', KeywordMetaKey::siteMainArticleId($siteId))->whereIn('m.meta_value', array_map('strval', $chunk))
                ->orderBy('m.id')->get(['m.meta_value', 'k.phrase']) as $r) {
                $mainPhrase[(int) $r->meta_value] ??= trim((string) $r->phrase);
            }
        }

        $existing = [];
        foreach ($existingInternal as $item) {
            $href = is_array($item) ? (string) ($item['href'] ?? $item['url'] ?? '') : (string) $item;
            $key = SeoSuggestionUrlNormalizer::normalize(trim($href));
            if ($key !== '') {
                $existing[$key] = true;
            }
        }
        $linkedTargets = [];
        if (Schema::connection(self::CONNECTION)->hasTable('seo_link_maps')) {
            foreach ($db->table('seo_link_maps')->where('source_article_id', (int) $article->id)
                ->whereNotNull('target_article_id')->pluck('target_article_id') as $id) {
                $linkedTargets[(int) $id] = true;
            }
        }

        $out = [];
        foreach ($candidates as $id => $title) {
            $url = $permalinks[$id] ?? '';
            if ($url === '' || $title === '') {
                continue; // not eligible (V2 needs a permalink)
            }
            $titleKey = SemanticTagText::key($title);
            $lexical = 0;
            foreach ($phraseKeys as $key) {
                if (SemanticTagText::countIn($titleKey, $key) > 0) {
                    $lexical++;
                }
            }
            $out[] = [
                'ref' => 'article:'.$id,
                'article_id' => $id,
                'url' => $url,
                'title' => $title,
                'representation' => trim($title.' '.($mainPhrase[$id] ?? '')),
                'eligible' => true,
                'inbound_count' => $inbound[$id] ?? 0,
                'same_as_source' => false,
                'already_linked_from_source' => isset($linkedTargets[$id])
                    || isset($existing[SeoSuggestionUrlNormalizer::normalize($url)]),
                'lexical' => $lexical,
            ];
        }
        $total = count($out);
        $max = max(1, (int) config('semantic_tags.target_pool_limit', 3000));
        if ($total > $max) {
            // Soft prefilter only when the site is larger than the pool budget: lexical evidence first, then recency.
            usort($out, static fn (array $a, array $b): int => [$b['lexical'], $b['article_id']] <=> [$a['lexical'], $a['article_id']]);
            $out = array_slice($out, 0, $max);
        }

        return ['rows' => $out, 'total' => $total, 'truncated' => max(0, $total - $max)];
    }
}
