<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCandidateGroups as G;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSemanticGroupingService;
use PHPUnit\Framework\TestCase;

/** kf-survey.v6 Semantic-assisted Group Audit — Candidate Groups (pure, deterministic, no IO). */
final class FoundationCandidateGroupsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/kf-v6-candidate-groups-site2.json'), true);
    }

    /** @return list<string> every ref of a build result (groups + singletons) */
    private static function refs(array $out): array
    {
        $all = [];
        foreach ($out['groups'] as $g) {
            array_push($all, ...$g['members']);
        }

        return array_merge($all, array_keys($out['singletons']));
    }

    public function test_intent_v2_fixes_price_false_positive_and_stays_token_based(): void
    {
        $cases = [
            'Đánh Giá Năng Lực Xưởng May Cặp Laptop' => 'informational', // v1 bug: transactional because of "giá"
            'đánh giá năng lực cung ứng của xưởng' => 'informational',
            'giá trị thương hiệu balo' => 'general',
            'giá đỡ laptop' => 'general',
            'báo giá balo quà tặng' => 'transactional',
            'balo giá rẻ' => 'transactional',
            'giá balo laptop' => 'transactional',
            'mua balo laptop' => 'transactional',
            'cách mua balo laptop' => 'informational',   // v1 precedence kept
            'xưởng may balo ở đâu' => 'local',
            'vải oxford là gì' => 'informational',
            'Túi xách Michael Kors của nước nào?' => 'informational',
            'balo loại nào bền' => 'informational',
            'giảm giá balo' => 'transactional',          // whole token "giá"
            'giảm cân' => 'general',                      // no token "giá" inside "giảm"
            'túi cách nhiệt' => 'general',                // ^cách only at the start
            'balo mầm non' => 'general',
            'Ba Lô Mầm Non' => 'general',
        ];
        foreach ($cases as $phrase => $intent) {
            self::assertSame($intent, G::intentOf($phrase), $phrase);
        }
        // V5.2 (policy v1) is untouched: its guard still reads "đánh giá" as transactional.
        self::assertSame('transactional', FoundationSemanticGroupingService::intentOf('đánh giá năng lực xưởng may balo'));
    }

    public function test_variant_key_and_norm(): void
    {
        self::assertSame(G::variantKey('Xưởng may balo mầm non'), G::variantKey('may balo mầm non'));
        self::assertSame(G::variantKey('CÔNG TY MAY BALO MẦM NON'), G::variantKey('May Ba Lô Mầm Non'));
        self::assertNotSame(G::variantKey('balo mầm non'), G::variantKey('may balo mầm non'));
        self::assertSame(' balo laptop 15 6 ', G::norm('Ba lô  Laptop, 15.6'));
    }

    public function test_real_run_1168_keywords_integrity_and_reproduces_offline_verification(): void
    {
        $fx = self::fixture();
        $out = G::build($fx['keywords'], $fx['tags'], $fx['similarity_groups'], [], $fx['catalog_topic_node'], 2);
        $refs = self::refs($out);
        $expected = array_map(static fn (array $k): string => 'keyword:'.$k['id'], $fx['keywords']);
        sort($refs);
        sort($expected);
        self::assertSame($expected, $refs, 'every keyword id exactly once: none lost, none duplicated, none foreign');
        self::assertSame(1168, $out['keywords']);
        self::assertSame([106, 808, 360, 466], [$out['group_count'], $out['grouped_keywords'], $out['singleton_count'], $out['decision_units']], 'design report §2.1 (v4, cap 25)');
        foreach ($out['groups'] as $g) {
            self::assertGreaterThanOrEqual(2, $g['size']);
            self::assertLessThanOrEqual(G::DEFAULT_CAP, $g['size']);
            self::assertSame($g['size'], count($g['members']));
            self::assertContains($g['representative'], $g['members']);
            $intents = array_unique(array_map(static fn (string $r): string => G::intentOf($fx['keywords'][array_search((int) substr($r, 8), array_column($fx['keywords'], 'id'), true)]['phrase']), $g['members']));
            self::assertCount(1, $intents, 'never two intents in one group: '.$g['ref']);
            self::assertSame($g['intent'], reset($intents));
        }
        self::assertSame(array_keys($fx['expected']['intent_v2']), array_map('intval', array_keys($fx['expected']['intent_v2'])));
        foreach ($fx['keywords'] as $k) {
            self::assertSame($fx['expected']['intent_v2'][(string) $k['id']], G::intentOf($k['phrase']), $k['phrase']);
        }
        self::assertSame('unavailable', $out['candidates_status'], 'no similarity scores given: candidates come only from lexical Tags');
        // Deterministic: same input, same output (Checkpoint / resume reuse the same groups).
        self::assertSame($out, G::build(array_reverse($fx['keywords']), $fx['tags'], $fx['similarity_groups'], [], $fx['catalog_topic_node'], 2));
    }

    public function test_equivalent_variants_join_one_group_and_singletons_are_never_forced(): void
    {
        $kw = [
            ['id' => 1, 'phrase' => 'may balo mầm non'],
            ['id' => 2, 'phrase' => 'Xưởng may balo mầm non'],
            ['id' => 3, 'phrase' => 'balo mầm non hình thú'],
            ['id' => 4, 'phrase' => 'báo giá balo mầm non'],
            ['id' => 5, 'phrase' => 'vải nylon là gì'],
            ['id' => 6, 'phrase' => 'cách tẩy vết mực trên balo'],
            ['id' => 7, 'phrase' => 'xưởng may túi tote'],
            ['id' => 8, 'phrase' => 'công ty may túi tote'],
        ];
        $tags = [['id' => 10, 'label' => 'May balo mầm non', 'topics' => ['catalog:t_kid', 'site:2:topic:31']], ['id' => 11, 'label' => 'Vải nylon', 'topics' => ['catalog:t_mat']]];
        $out = G::build($kw, $tags, [[5, 6]], [], ['t_kid' => 'node_school', 't_mat' => 'node_mat'], 2);
        $byRef = [];
        foreach ($out['groups'] as $g) {
            foreach ($g['members'] as $m) {
                $byRef[$m] = $g;
            }
        }
        self::assertSame(['keyword:1', 'keyword:2', 'keyword:3'], $byRef['keyword:1']['members'], 'Tag anchor + variant');
        self::assertSame('tag_anchor', $byRef['keyword:1']['kind']);
        self::assertSame(10, $byRef['keyword:1']['evidence']['anchor_tag_id']);
        self::assertSame([['keyword:1', 'keyword:2']], $byRef['keyword:1']['evidence']['variant_sets']);
        self::assertSame([['ref' => 'topic:31', 'via' => ['tag:10']]], $byRef['keyword:1']['candidates']['website_topics']);
        self::assertSame('node_school', $byRef['keyword:1']['candidates']['nodes'][0]['id']);
        self::assertArrayHasKey('keyword:4', $out['singletons'], 'transactional "báo giá" never joins the general group');
        self::assertArrayHasKey('keyword:5', $out['singletons'], 'has its own Tag (Vải nylon): not chained to the Keyword↔Keyword group');
        self::assertArrayHasKey('keyword:6', $out['singletons'], 'similarity peer left the group: stays alone, never forced');
        self::assertSame(['keyword:7', 'keyword:8'], $byRef['keyword:7']['members'], 'variants without any Tag still share a unit');
        self::assertSame('variant', $byRef['keyword:7']['kind']);
        self::assertSame(8, count(self::refs($out)));
    }

    public function test_packed_scores_build_the_same_result_as_plain_scores(): void
    {
        $tags = [['id' => 1, 'label' => 'balo laptop', 'topics' => ['catalog:a']], ['id' => 2, 'label' => 'túi vải', 'topics' => ['catalog:b']]];
        $keywords = [['id' => 10, 'phrase' => 'may balo laptop'], ['id' => 11, 'phrase' => 'xưởng may balo laptop'], ['id' => 12, 'phrase' => 'túi vải bố'], ['id' => 13, 'phrase' => 'quà tặng']];
        $keys = ['tag:1', 'tag:2', 'ct:a', 'ct:b'];
        $scores = [10 => ['tag:1' => 0.91234567, 'tag:2' => 0.2, 'ct:a' => 0.7, 'ct:b' => 0.1], 11 => ['tag:1' => 0.8, 'ct:b' => 0.3], 12 => ['tag:1' => 0.3, 'tag:2' => 0.3, 'ct:a' => 0.4, 'ct:b' => 0.4]];
        $packed = array_map(static fn (array $s): string => G::packScores($s, $keys), $scores);
        $node = ['a' => 'n1', 'b' => 'n2'];

        self::assertSame(G::build($keywords, $tags, [[10, 11]], $scores, $node, 6), G::build($keywords, $tags, [[10, 11]], $packed, $node, 6, scoreKeys: $keys));
        self::assertLessThan(4000, strlen(G::packScores([], array_fill(0, 398, 'tag:1'))));
    }

    public function test_cap_splits_evenly_and_keeps_every_member(): void
    {
        $kw = [];
        for ($i = 1; $i <= 60; $i++) {
            $kw[] = ['id' => $i, 'phrase' => 'may balo quà tặng mẫu '.$i];
        }
        $out = G::build($kw, [['id' => 1, 'label' => 'May balo quà tặng', 'topics' => []]], [], [], [], 2, 25);
        self::assertSame([20, 20, 20], array_column($out['groups'], 'size'));
        self::assertSame(60, count(array_unique(self::refs($out))));
        self::assertSame(0, $out['singleton_count']);
    }

    public function test_candidates_rank_tags_nodes_and_catalog_topics_without_website_topic_input(): void
    {
        $kw = [['id' => 1, 'phrase' => 'balo chống nước đi mưa'], ['id' => 2, 'phrase' => 'balo chống nước giá rẻ']];
        $tags = [['id' => 7, 'label' => 'Vải chống nước', 'topics' => ['catalog:t_mat', 'site:2:topic:5']], ['id' => 8, 'label' => 'Balo du lịch', 'topics' => ['site:2:topic:6']]];
        $scores = [1 => ['tag:7' => 0.82, 'tag:8' => 0.61, 'ct:t_use' => 0.7, 'ct:t_mat' => 0.5]];
        $out = G::build($kw, $tags, [], $scores, ['t_mat' => 'node_mat', 't_use' => 'node_use'], 2);
        self::assertSame('ok', $out['candidates_status']);
        $c = $out['singletons']['keyword:1']['candidates'];
        self::assertSame([7, 8], array_column($c['tags'], 'id'));
        self::assertSame(['node_mat', 'node_use'], array_column($c['nodes'], 'id'), 'Catalog Topic of the candidate Tag first, then Catalog Topic similarity');
        self::assertSame(['tag:7', 'catalog_topic_similarity'], $c['nodes'][0]['via'], 'both sources are reported');
        self::assertSame('node_use', $c['catalog_topics'][array_search('t_use', array_column($c['catalog_topics'], 'id'), true)]['node_id']);
        self::assertSame(['topic:5', 'topic:6'], array_column($c['website_topics'], 'ref'), 'Website Topics only through Website relations of candidate Tags');
        self::assertSame([], $out['singletons']['keyword:2']['candidates']['tags'], 'no scores and no lexical Tag: no candidate is invented');
    }
}
