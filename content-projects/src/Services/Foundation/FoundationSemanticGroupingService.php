<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;

/**
 * KF Architecture Revision P4 — Semantic Grouping of the whole Audit snapshot before any batch (QĐ-5).
 *
 * Calls the existing Semantic Engine keyword-group analysis (hybrid semantic + lexical, CPU, no Provider) with the
 * run's workload and returns a Foundation-local read model. Nothing is written to `seo_keyword_groups` (the website's
 * Keyword Groups stay as they are). A minimal lexical Intent Guard then splits groups whose members carry different
 * intent markers. Similarity is never a business decision: groups only order batches and give the Agent membership
 * context; every keyword keeps its own id and is evaluated on its own.
 */
final class FoundationSemanticGroupingService
{
    public const POLICY = 'kf.grouping.hybrid+intent_guard.v1';

    /**
     * Lexical intent markers (language data, no brand). Order = precedence: "cách mua …" is informational.
     * A leading ^ anchors the marker at the start ("cách chọn …" yes, "túi cách nhiệt" no). A false positive only
     * splits a group (more decision units); the guard can never merge keywords.
     *
     * @var array<string, list<string>>
     */
    private const INTENT_MARKERS = [
        'informational' => ['là gì', '^cách', 'hướng dẫn', 'tại sao', 'vì sao', 'như thế nào', 'thế nào', 'có nên', 'kinh nghiệm', 'so sánh', 'phân biệt', 'mẹo', 'ý nghĩa', 'what', 'how', 'why'],
        'transactional' => ['giá', 'bao nhiêu', 'báo giá', 'mua', 'bán', 'đặt hàng', 'đặt may', 'giá rẻ', 'giá sỉ', 'sỉ', 'order', 'price', 'buy'],
        'local' => ['ở đâu', 'địa chỉ', 'gần đây', 'gần nhất', 'near me'],
    ];

    public function __construct(private readonly ?SemanticAnalyticsClient $client = null) {}

    public static function intentOf(string $phrase): string
    {
        $text = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(trim($phrase))).' ';
        foreach (self::INTENT_MARKERS as $intent => $markers) {
            foreach ($markers as $m) {
                $hit = str_starts_with($m, '^') ? str_starts_with($text, ' '.substr($m, 1).' ') : str_contains($text, ' '.$m.' ');
                if ($hit) {
                    return $intent;
                }
            }
        }

        return 'general';
    }

    /**
     * @param  list<array{id: int, phrase: string}>  $keywords
     * @return array<string, mixed>
     */
    public function group(int $siteId, string $runRef, array $keywords, ?string $language = null): array
    {
        $phrases = [];
        foreach ($keywords as $k) {
            $id = (int) ($k['id'] ?? 0);
            $text = trim((string) ($k['phrase'] ?? ''));
            if ($id > 0 && $text !== '' && ! isset($phrases[$id])) {
                $phrases[$id] = $text;
            }
        }
        if (count($phrases) < 2) {
            return $this->result([], $phrases, 0, null);
        }
        $scope = 'kf:'.$siteId.':'.$runRef;
        $body = ['scope_ref' => mb_substr($scope, 0, 128), 'language' => $language,
            'keywords' => array_map(static fn (int $id, string $t): array => ['ref' => (string) $id, 'text' => mb_substr($t, 0, 2000)], array_keys($phrases), $phrases)];
        $response = $this->request($body, $scope);
        if (($response['status'] ?? '') !== 'completed' || ! is_array($response['groups'] ?? null)) {
            throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: '.mb_substr((string) ($response['error'] ?? ($response['status'] ?? 'invalid response')), 0, 200), 502);
        }

        $groups = [];
        $seen = [];
        $intentSplits = 0;
        foreach ($response['groups'] as $i => $g) {
            $members = [];
            foreach ((array) ($g['members'] ?? []) as $m) {
                $id = (int) (is_array($m) ? ($m['ref'] ?? 0) : $m);
                if ($id <= 0 || ! isset($phrases[$id])) {
                    throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: unknown keyword ref in group '.$i, 502);
                }
                if (isset($seen[$id])) {
                    throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: duplicate keyword ref '.$id, 502);
                }
                $seen[$id] = true;
                $members[] = $id;
            }
            if (count($members) < 2) {
                continue;
            }
            // Intent Guard: members with different lexical intent never share a group.
            $byIntent = [];
            foreach ($members as $id) {
                $byIntent[self::intentOf($phrases[$id])][] = $id;
            }
            if (count($byIntent) > 1) {
                $intentSplits++;
            }
            $baseRef = mb_substr(trim((string) ($g['group_ref'] ?? 'g'.$i)), 0, 100);
            $repr = (int) ($g['representative_ref'] ?? 0);
            foreach ($byIntent as $intent => $ids) {
                if (count($ids) < 2) {
                    continue; // becomes a singleton
                }
                sort($ids);
                $groups[] = [
                    'ref' => count($byIntent) > 1 ? $baseRef.':'.$intent : $baseRef,
                    'intent' => $intent,
                    'representative' => 'keyword:'.(in_array($repr, $ids, true) ? $repr : $ids[0]),
                    'members' => array_map(static fn (int $id): string => 'keyword:'.$id, $ids),
                    'cohesion' => isset($g['cohesion']) && is_numeric($g['cohesion']) ? round((float) $g['cohesion'], 4) : null,
                ];
            }
        }
        $diag = is_array($response['diagnostics'] ?? null) ? $response['diagnostics'] : [];

        return $this->result($groups, $phrases, $intentSplits, isset($diag['algorithm']) ? (string) $diag['algorithm'] : null);
    }

    /**
     * kf-survey.v6 Candidate Groups (policy kf.grouping.candidate.v2): Keyword ↔ Keyword groups of the Semantic Engine
     * (whole workload, same transport as group()), Keyword ↔ Tag and Keyword ↔ Catalog Topic similarity from
     * `/v1/concept-matches`, combined deterministically by FoundationCandidateGroups. A failed similarity call fails
     * like group(); failed concept matches only leave the candidates empty (`candidates_status: unavailable`).
     *
     * @param  list<array{id: int, phrase: string}>  $keywords
     * @param  list<array{id: int, label: string, topics?: list<string>}>  $tags
     * @param  list<array{id: string, name: string, description?: string, node_id: string}>  $catalogTopics
     * @return array<string, mixed>
     */
    public function candidateGroups(int $siteId, string $runRef, array $keywords, ?string $language, array $tags, array $catalogTopics): array
    {
        $phrases = [];
        foreach ($keywords as $k) {
            $id = (int) ($k['id'] ?? 0);
            $text = trim((string) ($k['phrase'] ?? ''));
            if ($id > 0 && $text !== '' && ! isset($phrases[$id])) {
                $phrases[$id] = $text;
            }
        }
        $topicNode = [];
        foreach ($catalogTopics as $t) {
            $topicNode[(string) $t['id']] = (string) $t['node_id'];
        }
        $similarity = [];
        if (count($phrases) >= 2) {
            $scope = 'kf:'.$siteId.':'.$runRef;
            $body = ['scope_ref' => mb_substr($scope, 0, 128), 'language' => $language,
                'keywords' => array_map(static fn (int $id, string $t): array => ['ref' => (string) $id, 'text' => mb_substr($t, 0, 2000)], array_keys($phrases), $phrases)];
            $response = $this->request($body, $scope);
            if (($response['status'] ?? '') !== 'completed' || ! is_array($response['groups'] ?? null)) {
                throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: '.mb_substr((string) ($response['error'] ?? ($response['status'] ?? 'invalid response')), 0, 200), 502);
            }
            $seen = [];
            foreach ($response['groups'] as $i => $g) {
                $members = [];
                foreach ((array) ($g['members'] ?? []) as $m) {
                    $id = (int) (is_array($m) ? ($m['ref'] ?? 0) : $m);
                    if ($id <= 0 || ! isset($phrases[$id])) {
                        throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: unknown keyword ref in group '.$i, 502);
                    }
                    if (isset($seen[$id])) {
                        throw new \RuntimeException('SEMANTIC_GROUPING_FAILED: duplicate keyword ref '.$id, 502);
                    }
                    $seen[$id] = true;
                    $members[] = $id;
                }
                $similarity[] = $members;
            }
        }
        unset($response, $body, $seen);
        [$scoreKeys, $scores] = $this->conceptScores($siteId, $phrases, $tags, $catalogTopics);

        return FoundationCandidateGroups::build(array_map(static fn (int $id, string $p): array => ['id' => $id, 'phrase' => $p], array_keys($phrases), $phrases),
            $tags, $similarity, $scores, $topicNode, $siteId, scoreKeys: $scoreKeys);
    }

    /**
     * Keyword ↔ Canonical Tag and Keyword ↔ Catalog Topic similarity (positive_max), keyed tag:<id> / ct:<id>.
     * Semantic unavailable ⇒ no rows (Candidate Groups still form; candidates are hints, never required).
     *
     * @param  array<int, string>  $phrases
     * @param  list<array<string, mixed>>  $tags
     * @param  list<array<string, mixed>>  $catalogTopics
     * @return array{0: list<string>, 1: array<int, string>} concept keys, keyword id → FoundationCandidateGroups::packScores()
     */
    private function conceptScores(int $siteId, array $phrases, array $tags, array $catalogTopics): array
    {
        if ($phrases === [] || ! (bool) config('semantic.enabled', false)) {
            return [[], []];
        }
        $concepts = [];
        foreach ($tags as $t) {
            if ((int) ($t['id'] ?? 0) > 0 && trim((string) ($t['label'] ?? '')) !== '') {
                $concepts[] = ['key' => 'tag:'.(int) $t['id'], 'positive_examples' => [(string) $t['label']], 'match_mode' => 'semantic', 'matching_strategy' => 'semantic'];
            }
        }
        foreach ($catalogTopics as $t) {
            $text = trim((string) ($t['name'] ?? '').(trim((string) ($t['description'] ?? '')) !== '' ? '. '.trim((string) $t['description']) : ''));
            if ($text !== '') {
                $concepts[] = ['key' => 'ct:'.(string) $t['id'], 'positive_examples' => [$text], 'match_mode' => 'semantic', 'matching_strategy' => 'semantic'];
            }
        }
        if ($concepts === []) {
            return [[], []];
        }
        $keys = array_column($concepts, 'key');
        $client = $this->client ?? app(SemanticAnalyticsClient::class);
        $out = [];
        try {
            foreach (array_chunk($phrases, 50, true) as $n => $chunk) {
                $response = $ent = null; // free the previous chunk before the next one is decoded
                @set_time_limit(60); // per chunk: thousands of keywords pass the web CPU limit in total
                $entities = [];
                foreach ($chunk as $id => $phrase) {
                    $entities[] = ['ref' => 'keyword:'.$id, 'text' => mb_substr($phrase, 0, 2000)];
                }
                $response = $client->postJson('/v1/concept-matches/analyses', ['scope_ref' => mb_substr('kf-candidates:site:'.$siteId, 0, 128), 'entities' => $entities, 'concepts' => $concepts], 'kf-candidates-'.$siteId.'-'.($n + 1));
                foreach ((array) ($response['entities'] ?? []) as $ent) {
                    $kid = (int) substr((string) ($ent['ref'] ?? ''), 8);
                    if (! isset($chunk[$kid])) {
                        continue;
                    }
                    $row = [];
                    foreach ((array) ($ent['concepts'] ?? []) as $c) {
                        if (isset($c['key'], $c['positive_max']) && is_numeric($c['positive_max'])) {
                            $row[(string) $c['key']] = (float) $c['positive_max'];
                        }
                    }
                    if ($row !== []) {
                        $out[$kid] = FoundationCandidateGroups::packScores($row, $keys);
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return [[], []];
        }

        return [$keys, $out];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  array<int, string>  $phrases
     * @return array<string, mixed>
     */
    private function result(array $groups, array $phrases, int $intentSplits, ?string $algorithm): array
    {
        usort($groups, static fn (array $a, array $b): int => (int) substr($a['members'][0], 8) <=> (int) substr($b['members'][0], 8));
        $grouped = array_sum(array_map(static fn (array $g): int => count($g['members']), $groups));

        return [
            'policy' => self::POLICY,
            'algorithm' => $algorithm,
            'keywords' => count($phrases),
            'groups' => $groups,
            'group_count' => count($groups),
            'grouped_keywords' => $grouped,
            'singletons' => count($phrases) - $grouped,
            'decision_units' => count($groups) + (count($phrases) - $grouped),
            'intent_splits' => $intentSplits,
            'note' => 'Groups order batches and give membership context only. Every keyword is still evaluated on its own.',
        ];
    }

    /**
     * Same transport as the website Keyword Group refresh: one call up to the embedding batch size, otherwise embed in
     * bounded batches then cluster from cache.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function request(array $body, string $scope): array
    {
        $client = $this->client ?? app(SemanticAnalyticsClient::class);
        $size = max(1, min(2000, (int) config('semantic.keyword_group_batch_size', 1000)));
        if (count($body['keywords']) <= $size) {
            return $client->postJson('/v1/keyword-groups/analyses', $body, 'kf-group-'.$scope);
        }
        foreach (array_chunk($body['keywords'], $size) as $n => $chunk) {
            $client->postJson('/v1/keyword-groups/embedding-batches', ['scope_ref' => $body['scope_ref'], 'language' => $body['language'], 'keywords' => array_values($chunk)], 'kf-group-'.$scope.'-embed-'.($n + 1));
        }

        return $client->postJson('/v1/keyword-groups/analyses/from-cache', $body, 'kf-group-'.$scope.'-cluster', max(120, (int) config('semantic.keyword_group_cluster_timeout', 1800)));
    }
}
