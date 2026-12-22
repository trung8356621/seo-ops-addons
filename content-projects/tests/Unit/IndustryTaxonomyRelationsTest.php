<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogPromptCompiler;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryTaxonomyRelations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Names and topics taken from the active bag-manufacturing Industry Context. */
final class IndustryTaxonomyRelationsTest extends TestCase
{
    private const MATCH = [
        'taxonomy' => [
            'products' => [
                ['canonical' => 'túi vải tái chế', 'aliases' => ['túi vải rPET', 'túi vải tái sử dụng']],
                ['canonical' => 'balo chống thấm', 'aliases' => ['ba lô chống thấm', 'balo trượt nước']],
                ['canonical' => 'túi đeo', 'aliases' => ['túi trống']],
                ['canonical' => 'túi thể thao', 'aliases' => ['túi trống']],
            ],
            'materials' => [['canonical' => 'vải canvas', 'aliases' => ['canvas']]],
        ],
        'aliases' => [],
    ];

    /** @return iterable<string, array{string, string, string}> */
    public static function pairs(): iterable
    {
        yield 'spelling' => ['balo laptop', 'ba lô laptop', 'variant'];
        yield 'material' => ['túi tote', 'túi tote canvas', 'material'];
        yield 'child' => ['vải cotton', 'vải cotton hữu cơ', 'narrower'];
        yield 'parent' => ['vải tái chế rPET', 'vải tái chế', 'broader'];
        yield 'synonym' => ['túi bao tử', 'túi đeo hông', 'synonym'];
        yield 'recycled is not reusable' => ['túi vải tái chế', 'túi vải tái sử dụng', 'distinct'];
        yield 'waterproof is not repellent' => ['vải dù trượt nước', 'vải dù chống thấm', 'distinct'];
        yield 'oem is not odm' => ['gia công OEM', 'gia công ODM', 'distinct'];
    }

    #[DataProvider('pairs')]
    public function test_relation(string $canonical, string $alias, string $expected): void
    {
        $this->assertSame($expected, IndustryTaxonomyRelations::relation($canonical, $alias, [['canvas']]));
    }

    public function test_check_reports_without_changing_anything(): void
    {
        $discovery = ['items' => [['id' => 'd1', 'topic' => 'Thói quen đi chợ không túi nilon'], ['id' => 'd2', 'topic' => 'Hành trang nhiếp ảnh đường phố'], ['id' => 'd3', 'topic' => 'Mang đồ đi xe máy mùa mưa']]];
        $breakout = ['items' => [['id' => 'b1', 'topic' => 'Thói quen đi chợ không túi nilon'], ['id' => 'b2', 'topic' => 'Nhiếp ảnh đường phố và sáng tạo số'], ['id' => 'b3', 'topic' => 'Văn hóa giao đồ ăn mang đi']]];
        $r = IndustryTaxonomyRelations::check(self::MATCH, $discovery, $breakout);
        $this->assertSame([['duplicate', 'd1', 'b1'], ['related', 'd2', 'b2']], array_map(static fn (array $l): array => [$l['relation'], $l['discovery']['id'], $l['breakout']['id']], $r['topic_links']));
        $this->assertSame(['túi vải tái sử dụng', 'balo trượt nước', 'túi trống', 'túi trống'], array_column($r['review'], 'alias'));
        $this->assertSame(['túi thể thao'], $r['review'][2]['also_in']);
        $this->assertSame([], IndustryTaxonomyRelations::check(null, null, null)['review'], 'a missing branch is not an error');
    }

    /** The four errors found in the active Match (2026-12-22) and what a regenerated draft makes of them. */
    public function test_separate_gives_each_concept_its_own_entry_and_loses_no_name(): void
    {
        $e = static fn (string $c, array $a): array => ['canonical' => $c, 'aliases' => $a, 'match_mode' => 'phrase'];
        $match = ['taxonomy' => [
            'products' => [$e('balo chống thấm', ['ba lô chống thấm', 'balo trượt nước', 'balo chống nước']), $e('túi vải tái chế', ['túi vải rPET', 'túi vải tái sử dụng'])],
            'materials' => [$e('vải dù trượt nước', ['vải dù', 'vải dù chống thấm'])],
            'features' => [$e('chống thấm nước và trượt nước', ['chống thấm nước', 'trượt nước', 'hạn chế thấm nước']), $e('chống sốc', [])],
        ], 'aliases' => [], 'topic_rules' => ['generic_cores' => [$e('túi vải', ['túi tái sử dụng'])]]];
        $names = static function (array $m): array {
            $all = [];
            foreach ($m['taxonomy'] as $rows) {
                foreach ($rows as $r) {
                    $all = array_merge($all, [$r['canonical']], $r['aliases']);
                }
            }
            sort($all);

            return $all;
        };
        ['match' => $out, 'changes' => $changes] = IndustryTaxonomyRelations::separate($match);
        $this->assertCount(4, IndustryTaxonomyRelations::check($match, null, null)['review']);
        $this->assertSame([], IndustryTaxonomyRelations::check($out, null, null)['review']);
        $this->assertCount(4, $changes);
        $this->assertSame(['balo chống thấm', 'túi vải tái chế', 'balo trượt nước', 'túi vải tái sử dụng'], array_column($out['taxonomy']['products'], 'canonical'));
        $this->assertSame(['chống sốc', 'chống thấm nước', 'trượt nước', 'hạn chế thấm nước'], array_column($out['taxonomy']['features'], 'canonical'));
        // Only the name that said both concepts at once is gone.
        $this->assertSame(['chống thấm nước và trượt nước'], array_values(array_diff($names($match), $names($out))));
        $this->assertSame($match['topic_rules'], $out['topic_rules']);
        $this->assertSame('phrase', $out['taxonomy']['products'][2]['match_mode']);
        $this->assertSame($out, IndustryTaxonomyRelations::separate($out)['match'], 'a clean Match stays as it is');

        $notes = IndustryTaxonomyRelations::generationNotes($match);
        $this->assertStringContainsString('"vải dù trượt nước" ≠ "vải dù chống thấm"', $notes);
        $this->assertSame('', IndustryTaxonomyRelations::generationNotes($out));
    }

    public function test_skill_catalog_prompt_covers_overlaps_once_and_separates_capability(): void
    {
        $item = ['items' => [['id' => 'x', 'topic' => 'Thói quen đi chợ không túi nilon']]];
        $prompt = (new IndustrySkillCatalogPromptCompiler)->compile(['industry_context_key' => 'bags', 'industry_name' => 'Balo', 'core' => ['a' => 1], 'discovery' => $item, 'breakout' => $item, 'match' => self::MATCH])['prompt'];
        $this->assertStringContainsString('"relation":"duplicate"', $prompt);
        $this->assertStringContainsString('cover each pair once', $prompt);
        $this->assertStringContainsString('not verified business capabilities', $prompt);
    }
}
