<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Normalizer;

/**
 * KF Semantic-assisted Group Audit (kf-survey.v6) — Candidate Groups, pure and deterministic (no IO, no AI).
 *
 * Three independent analyses are combined here; the IO (Semantic Engine calls, DB reads) lives in
 * FoundationSemanticGroupingService::candidateGroups():
 *   - Keyword ↔ Keyword: hybrid semantic + lexical groups of the Semantic Engine (used only for Keywords without a
 *     lexical Canonical Tag — never chained into Tag-anchored groups);
 *   - Keyword ↔ Canonical Tag: the most specific Tag whose label (or core label without "may / sản xuất") occurs as a
 *     whole-token sequence in the phrase anchors the group; semantic scores add candidate Tags;
 *   - Keyword ↔ Skill Catalog: Catalog Topics of the candidate Tags + Catalog Topic similarity → candidate Skill Node /
 *     Catalog Topic. Website Topic is never an input to Node / Catalog Topic candidates.
 *
 * Guarantees: every Keyword id appears at most once; a Keyword without a peer stays a singleton (never forced);
 * Keywords of different intent never share a group; groups are capped (default 25) so a batch never splits them.
 * Candidates are proposals only: nothing here (or downstream in the backend) writes a mapping from them.
 */
final class FoundationCandidateGroups
{
    public const POLICY = 'kf.grouping.candidate.v2';

    public const INTENT_VERSION = 'kf.intent.v2';

    public const DEFAULT_CAP = 25;

    /** v1 informational markers (kept word for word). A leading ^ anchors the marker at the start. */
    private const INFORMATIONAL = ['là gì', '^cách', 'hướng dẫn', 'tại sao', 'vì sao', 'như thế nào', 'thế nào', 'có nên', 'kinh nghiệm', 'so sánh', 'phân biệt', 'mẹo', 'ý nghĩa', 'what', 'how', 'why'];

    private const TRANSACTIONAL = ['báo giá', 'giá rẻ', 'giá sỉ', 'bao nhiêu', 'mua', 'bán', 'đặt hàng', 'đặt may', 'sỉ', 'order', 'price', 'buy', 'giá'];

    private const LOCAL = ['ở đâu', 'địa chỉ', 'gần đây', 'gần nhất', 'near me'];

    /** Token sequences that contain "giá" but are not about price (v1 false positives: "đánh giá năng lực xưởng"). */
    private const NOT_PRICE = ['đánh giá', 'giá trị', 'giá đỡ', 'giá treo', 'giá kệ', 'tỷ giá'];

    /** v2 informational additions, checked only when no v1 marker decided the intent. */
    private const INFORMATIONAL_EXTRA = ['nào', 'gì', 'bao lâu', 'có tốt không', 'có bền không', 'review', 'đánh giá'];

    private const VARIANT_PREFIX = '/^(xưởng may|xưởng sản xuất|công ty may|dịch vụ may|xưởng|sản xuất)\s+/u';

    /** Normalized, space-padded token text: " balo laptop " (NFC, lower case, "ba lô" → "balo", punctuation → space). */
    public static function norm(string $s): string
    {
        $s = Normalizer::normalize($s, Normalizer::FORM_C) ?: $s;
        $s = Normalizer::normalize(mb_strtolower($s), Normalizer::FORM_C) ?: mb_strtolower($s);
        $s = str_replace('ba lô', 'balo', $s);
        $s = (string) preg_replace('/[^\p{L}\p{M}\p{N}_]+/u', ' ', $s);

        return ' '.trim((string) preg_replace('/\s+/u', ' ', $s)).' ';
    }

    /** Whole-token match of a marker in padded text ("giá" never matches inside "giảm"; ^ = at the start). */
    private static function hasMarker(string $padded, string $marker): bool
    {
        return str_starts_with($marker, '^')
            ? str_starts_with($padded, ' '.substr($marker, 1).' ')
            : str_contains($padded, ' '.$marker.' ');
    }

    /**
     * Intent v2: informational → transactional (without the NOT_PRICE sequences) → local → informational extras / "?"
     * → general. Token based, never a raw substring.
     */
    public static function intentOf(string $phrase): string
    {
        $text = self::norm($phrase);
        $priced = $text;
        foreach (self::NOT_PRICE as $seq) {
            $priced = str_replace(' '.$seq.' ', ' _ ', $priced);
        }
        foreach (['informational' => self::INFORMATIONAL, 'transactional' => self::TRANSACTIONAL, 'local' => self::LOCAL] as $intent => $markers) {
            foreach ($markers as $m) {
                if (self::hasMarker($priced, $m)) {
                    return $intent;
                }
            }
        }
        if (str_contains($phrase, '?')) {
            return 'informational';
        }
        foreach (self::INFORMATIONAL_EXTRA as $m) {
            if (self::hasMarker($text, $m)) {
                return 'informational';
            }
        }

        return 'general';
    }

    /** Equivalent-variant key: "xưởng may balo x" / "công ty may balo x" / "may balo x" share one key. */
    public static function variantKey(string $phrase): string
    {
        return (string) preg_replace(self::VARIANT_PREFIX, 'may ', trim(self::norm($phrase)));
    }

    /**
     * @param  list<array{id: int, phrase: string}>  $keywords  the run workload (any order)
     * @param  list<array{id: int, label: string, topics?: list<string>}>  $tags  active Canonical Tags of the scope
     * @param  list<list<int>>  $similarityGroups  Keyword ↔ Keyword groups (Semantic Engine, whole workload, before intent split)
     * @param  array<int, array<string, float>|string>  $scores  keyword id → concept key (tag:<id> | ct:<catalog topic id>) → similarity, or packScores() of it
     * @param  array<string, string>  $catalogTopicNode  catalog topic id → Skill Node id (pinned catalog)
     * @param  list<string>  $scoreKeys  concept keys of the packed rows
     * @return array<string, mixed>
     */
    public static function build(array $keywords, array $tags, array $similarityGroups, array $scores = [], array $catalogTopicNode = [], int $siteId = 0, int $cap = self::DEFAULT_CAP, array $scoreKeys = []): array
    {
        $cap = max(2, $cap);
        $phrases = [];
        foreach ($keywords as $k) {
            $id = (int) ($k['id'] ?? 0);
            $p = trim((string) ($k['phrase'] ?? ''));
            if ($id > 0 && $p !== '' && ! isset($phrases[$id])) {
                $phrases[$id] = $p;
            }
        }
        ksort($phrases);
        $norm = array_map([self::class, 'norm'], $phrases);
        $intent = array_map([self::class, 'intentOf'], $phrases);

        // Tag index: padded label, core label (without a leading "may" / "sản xuất"), Catalog / Website relations.
        $lab = [];
        $core = [];
        $tagCatalog = [];
        $tagWebsite = [];
        foreach ($tags as $t) {
            $tid = (int) ($t['id'] ?? 0);
            $label = trim((string) ($t['label'] ?? ''));
            if ($tid <= 0 || $label === '') {
                continue;
            }
            $lab[$tid] = self::norm($label);
            $core[$tid] = ' '.trim((string) preg_replace('/^ (may|sản xuất) /u', '', $lab[$tid])).' ';
            foreach ((array) ($t['topics'] ?? []) as $key) {
                $key = (string) $key;
                if (str_starts_with($key, 'catalog:')) {
                    $tagCatalog[$tid][] = substr($key, 8);
                } elseif (preg_match('/^site:(\d+):topic:([1-9]\d*)$/', $key, $m) === 1 && ($siteId <= 0 || (int) $m[1] === $siteId)) {
                    $tagWebsite[$tid][] = 'topic:'.(int) $m[2];
                }
            }
        }
        ksort($lab);

        $lexical = [];
        $primary = [];
        foreach ($norm as $id => $p) {
            $hits = [];
            foreach ($lab as $tid => $l) {
                if (str_contains($p, $l) || (count(explode(' ', trim($core[$tid]))) >= 2 && str_contains($p, $core[$tid]))) {
                    $hits[] = $tid;
                }
            }
            $lexical[$id] = $hits;
            $best = null;
            foreach ($hits as $tid) {
                if ($best === null || mb_strlen($lab[$tid]) > mb_strlen($lab[$best])) {
                    $best = $tid; // longest label wins; ties keep the lower id (ascending scan)
                }
            }
            $primary[$id] = $best;
        }

        // 1) Keyword ↔ Tag anchor units (tag, intent). 2) Keyword ↔ Keyword units only for Keywords without a lexical Tag.
        $units = [];
        $lexless = [];
        foreach ($phrases as $id => $_) {
            if ($primary[$id] === null) {
                $lexless[$id] = true;

                continue;
            }
            $units['tag|'.$primary[$id].'|'.$intent[$id]][] = $id;
        }
        $seen = [];
        foreach (array_values($similarityGroups) as $gi => $members) {
            foreach ((array) $members as $id) {
                $id = (int) $id;
                if (isset($lexless[$id]) && ! isset($seen[$id])) {
                    $seen[$id] = true;
                    $units['kk|'.$gi.'|'.$intent[$id]][] = $id;
                }
            }
        }
        // 3) Equivalent variants share one unit (the unit of the first sibling that already has one).
        $byVariant = [];
        foreach ($phrases as $id => $p) {
            $byVariant[self::variantKey($p)][] = $id;
        }
        $where = [];
        foreach ($units as $key => $ids) {
            foreach ($ids as $id) {
                $where[$id] = $key;
            }
        }
        $variantMerges = 0;
        foreach ($byVariant as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            $home = null;
            foreach ($ids as $id) {
                if (isset($where[$id])) {
                    $home = $where[$id];

                    break;
                }
            }
            if ($home === null) {
                $units['var|'.$ids[0].'|'.$intent[$ids[0]]] = $ids;

                continue;
            }
            foreach ($ids as $id) {
                if (($where[$id] ?? null) !== $home) {
                    if (isset($where[$id])) {
                        $units[$where[$id]] = array_values(array_diff($units[$where[$id]], [$id]));
                    }
                    $units[$home][] = $id;
                    $where[$id] = $home;
                    $variantMerges++;
                }
            }
        }

        // 4) Cap: split evenly, members ordered by normalized phrase so near-identical phrases stay together.
        $groups = [];
        foreach ($units as $key => $ids) {
            $ids = array_values(array_unique($ids));
            if (count($ids) < 2) {
                continue;
            }
            [$kind, $anchor, $unitIntent] = explode('|', $key) + [null, null, null];
            usort($ids, static fn (int $a, int $b): int => [$norm[$a], $a] <=> [$norm[$b], $b]);
            $n = (int) ceil(count($ids) / $cap);
            $len = count($ids);
            for ($i = 0; $i < $n; $i++) {
                $part = array_slice($ids, intdiv($i * $len, $n), intdiv(($i + 1) * $len, $n) - intdiv($i * $len, $n));
                if (count($part) < 2) {
                    continue;
                }
                sort($part);
                $groups[] = [
                    'kind' => match ($kind) { 'tag' => 'tag_anchor', 'kk' => 'keyword_similarity', default => 'variant' },
                    'intent' => $kind === 'var' ? $intent[$part[0]] : (string) $unitIntent,
                    'anchor_tag_id' => $kind === 'tag' ? (int) $anchor : null,
                    'members' => $part,
                ];
            }
        }
        usort($groups, static fn (array $a, array $b): int => $a['members'][0] <=> $b['members'][0]);

        // Per-keyword candidates (proposals only). Each keyword needs them once (its group or its singleton row), so they
        // are built on use: holding them for thousands of keywords costs more memory than the result.
        $kwCand = static fn (int $id): array => self::keywordCandidates($id, $lexical[$id], self::unpackScores($scores[$id] ?? [], $scoreKeys), $tagCatalog, $catalogTopicNode);

        $grouped = [];
        $outGroups = [];
        foreach ($groups as $i => $g) {
            foreach ($g['members'] as $id) {
                $grouped[$id] = true;
            }
            $repr = $g['members'][0];
            foreach ($g['members'] as $id) {
                if ($primary[$id] !== null && $primary[$id] === $g['anchor_tag_id']) {
                    $repr = $id;

                    break;
                }
            }
            $variantSets = [];
            foreach ($byVariant as $ids) {
                $in = array_values(array_intersect($ids, $g['members']));
                if (count($in) > 1) {
                    $variantSets[] = array_map(static fn (int $v): string => 'keyword:'.$v, $in);
                }
            }
            $outGroups[] = [
                'ref' => sprintf('cg:%04d', $i + 1),
                'kind' => $g['kind'],
                'intent' => $g['intent'],
                'representative' => 'keyword:'.$repr,
                'members' => array_map(static fn (int $v): string => 'keyword:'.$v, $g['members']),
                'size' => count($g['members']),
                'evidence' => array_filter(['anchor_tag_id' => $g['anchor_tag_id'], 'variant_sets' => $variantSets ?: null], static fn ($v) => $v !== null),
                'candidates' => self::aggregate(array_map($kwCand, $g['members']), $g['anchor_tag_id'], $tagWebsite),
            ];
        }
        $singletons = [];
        foreach ($phrases as $id => $_) {
            if (! isset($grouped[$id])) {
                $singletons['keyword:'.$id] = ['intent' => $intent[$id], 'candidates' => self::aggregate([$kwCand($id)], $primary[$id], $tagWebsite)];
            }
        }
        $groupedCount = count($grouped);

        return [
            'policy' => self::POLICY,
            'intent_policy' => self::INTENT_VERSION,
            'cap' => $cap,
            'keywords' => count($phrases),
            'groups' => $outGroups,
            'singletons' => $singletons,
            'group_count' => count($outGroups),
            'grouped_keywords' => $groupedCount,
            'singleton_count' => count($phrases) - $groupedCount,
            'decision_units' => count($outGroups) + (count($phrases) - $groupedCount),
            'variant_merges' => $variantMerges,
            'candidates_status' => $scores !== [] ? 'ok' : 'unavailable',
            'note' => 'Candidate Groups are proposals for the Group Audit. The Agent confirms every member by id; nothing is mapped from candidates.',
        ];
    }

    /**
     * One keyword's similarities as 8 bytes per concept (NAN = not returned). A large website has millions of them
     * (6,840 keywords × 398 concepts): as PHP arrays they exceed the web memory limit.
     *
     * @param  array<string, float>  $score
     * @param  list<string>  $keys
     */
    public static function packScores(array $score, array $keys): string
    {
        return pack('e*', ...array_map(static fn (string $k): float => $score[$k] ?? NAN, $keys));
    }

    /**
     * @param  array<string, float>|string  $score
     * @param  list<string>  $keys
     * @return array<string, float>
     */
    private static function unpackScores(array|string $score, array $keys): array
    {
        if (is_array($score)) {
            return $score;
        }

        return array_filter(array_combine($keys, array_values((array) unpack('e*', $score))), static fn (float $v): bool => ! is_nan($v));
    }

    /**
     * @param  list<int>  $lexical
     * @param  array<string, float>  $score
     * @param  array<int, list<string>>  $tagCatalog
     * @param  array<string, string>  $catalogTopicNode
     * @return array{tags: list<array{id: int, score: ?float, lexical: bool}>, nodes: list<array{id: string, via: list<string>}>, catalog_topics: list<array{id: string, node_id: ?string, score: ?float, via: list<string>}>}
     */
    private static function keywordCandidates(int $id, array $lexical, array $score, array $tagCatalog, array $catalogTopicNode): array
    {
        $tagScores = [];
        $ctScores = [];
        foreach ($score as $key => $v) {
            if (str_starts_with((string) $key, 'tag:')) {
                $tagScores[(int) substr((string) $key, 4)] = (float) $v;
            } elseif (str_starts_with((string) $key, 'ct:')) {
                $ctScores[substr((string) $key, 3)] = (float) $v;
            }
        }
        arsort($tagScores);
        arsort($ctScores);
        $tagIds = array_values(array_unique(array_merge($lexical, array_slice(array_keys($tagScores), 0, 5))));
        $tagIds = array_slice($tagIds, 0, max(5, count($lexical)));
        $tags = array_map(static fn (int $t): array => ['id' => $t, 'score' => isset($tagScores[$t]) ? round($tagScores[$t], 4) : null, 'lexical' => in_array($t, $lexical, true)], $tagIds);

        $nodes = [];
        $cts = [];
        foreach ($tagIds as $t) {
            foreach ($tagCatalog[$t] ?? [] as $ct) {
                $cts[$ct]['via']['tag:'.$t] = true;
                $nid = $catalogTopicNode[$ct] ?? null;
                if ($nid !== null) {
                    $nodes[$nid]['tag:'.$t] = true;
                }
            }
        }
        $nodeBySim = [];
        foreach ($ctScores as $ct => $_) {
            $nid = $catalogTopicNode[$ct] ?? null;
            if ($nid !== null && ! in_array($nid, $nodeBySim, true)) {
                $nodeBySim[] = $nid;
            }
            if (count($nodeBySim) === 2) {
                break;
            }
        }
        foreach ($nodeBySim as $nid) {
            $nodes[$nid]['catalog_topic_similarity'] = true;
        }
        foreach (array_slice(array_keys($ctScores), 0, 3) as $ct) {
            $cts[$ct]['via']['catalog_topic_similarity'] = true;
        }
        $ctOut = [];
        foreach (array_slice($cts, 0, 5, true) as $ct => $c) {
            $ctOut[] = ['id' => (string) $ct, 'node_id' => $catalogTopicNode[(string) $ct] ?? null, 'score' => isset($ctScores[$ct]) ? round($ctScores[$ct], 4) : null, 'via' => array_keys($c['via'])];
        }

        return [
            'tags' => $tags,
            'nodes' => array_map(static fn (string $n, array $via): array => ['id' => $n, 'via' => array_keys($via)], array_keys($nodes), $nodes),
            'catalog_topics' => $ctOut,
        ];
    }

    /**
     * Group candidates = rank-weighted support of the members' own candidates (top 3 each). `support` = members that
     * list the candidate; `score` = weight / (3 × members), 0..1. Website Topics come only from Website relations of
     * the anchor / candidate Tags of this site.
     *
     * @param  list<array<string, mixed>>  $members
     * @param  array<int, list<string>>  $tagWebsite
     * @return array<string, list<array<string, mixed>>>
     */
    private static function aggregate(array $members, ?int $anchorTag, array $tagWebsite): array
    {
        $n = max(1, count($members));
        $acc = ['nodes' => [], 'catalog_topics' => [], 'tags' => []];
        $meta = ['nodes' => [], 'catalog_topics' => [], 'tags' => []];
        foreach ($members as $c) {
            foreach (['nodes' => 3, 'catalog_topics' => 3, 'tags' => 3] as $kind => $top) {
                foreach (array_slice((array) ($c[$kind] ?? []), 0, $top) as $rank => $item) {
                    $key = (string) $item['id'];
                    $acc[$kind][$key] = ($acc[$kind][$key] ?? ['weight' => 0, 'support' => 0]);
                    $acc[$kind][$key]['weight'] += $top - $rank;
                    $acc[$kind][$key]['support']++;
                    $meta[$kind][$key] ??= $item;
                    if (isset($item['via'])) {
                        $meta[$kind][$key]['via'] = array_values(array_unique(array_merge((array) ($meta[$kind][$key]['via'] ?? []), (array) $item['via'])));
                    }
                }
            }
        }
        $out = [];
        foreach (['nodes' => 3, 'catalog_topics' => 4, 'tags' => 5] as $kind => $limit) {
            uksort($acc[$kind], static fn ($a, $b): int => [$acc[$kind][$b]['weight'], (string) $a] <=> [$acc[$kind][$a]['weight'], (string) $b]);
            $rows = [];
            foreach (array_slice($acc[$kind], 0, $limit, true) as $key => $a) {
                $m = $meta[$kind][$key];
                $row = ['id' => $kind === 'tags' ? (int) $key : (string) $key, 'support' => $a['support'], 'score' => round($a['weight'] / (3 * $n), 3)];
                if ($kind === 'catalog_topics') {
                    $row['node_id'] = $m['node_id'] ?? null;
                }
                if ($kind === 'tags') {
                    $row['lexical'] = (bool) ($m['lexical'] ?? false);
                }
                if (isset($m['via'])) {
                    $row['via'] = $m['via'];
                }
                $rows[] = $row;
            }
            $out[$kind] = $rows;
        }
        $website = [];
        $tagIds = array_merge($anchorTag !== null ? [$anchorTag] : [], array_map(static fn (array $t): int => (int) $t['id'], $out['tags']));
        foreach (array_unique($tagIds) as $t) {
            foreach ($tagWebsite[$t] ?? [] as $ref) {
                $website[$ref]['via'][] = 'tag:'.$t;
            }
        }
        $out['website_topics'] = array_slice(array_map(static fn (string $ref, array $w): array => ['ref' => $ref, 'via' => array_values(array_unique($w['via']))], array_keys($website), $website), 0, 3);

        return $out;
    }
}
