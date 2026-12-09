<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Tests\Unit\SiteLink;

use Omnichannel\Addons\SearchFoundation\Services\SiteLink\UnifiedSeoTargetProjector;
use PHPUnit\Framework\TestCase;

final class UnifiedSeoTargetProjectorTest extends TestCase
{
    public function test_same_url_product_cat_and_domain_link_dedupe_keeps_cat_metadata_and_alias(): void
    {
        $p = new UnifiedSeoTargetProjector;
        $out = $p->project(
            [[
                'term_id' => 10,
                'parent_term_id' => 0,
                'depth' => 0,
                'name' => 'Balo học sinh',
                'url' => 'https://www.congtybalo.com/balo-hoc-sinh/',
                'focus_keyword' => ['phrase' => 'balo học sinh'],
            ]],
            [[
                'keyword' => 'Balo học sinh giá rẻ',
                'link' => 'https://congtybalo.com/balo-hoc-sinh',
            ]],
            [[
                'title' => 'Balo học sinh',
                'url' => 'https://congtybalo.com/balo-hoc-sinh/',
                'term_id' => 10,
                'parent_term_id' => 0,
            ]],
        );

        self::assertSame(1, $out['stats']['unique_seo_targets']);
        self::assertSame(1, $out['stats']['overlap_domain_link_with_product_cat']);
        self::assertSame(1, $out['stats']['overlap_important_with_product_cat']);
        self::assertCount(1, $out['targets']);
        $t = $out['targets'][0];
        self::assertSame('product_cat:10', $t['id']);
        self::assertSame('Balo học sinh', $t['name']);
        self::assertSame(10, $t['term_id']);
        self::assertSame(0, $t['parent_term_id']);
        self::assertNotEmpty($t['aliases']);
        self::assertSame('alias', $out['domain_links_annotated'][0]['role']);
        self::assertSame('product_cat:10', $out['domain_links_annotated'][0]['target_ref']);
        self::assertSame('reference', $out['important_pages_annotated'][0]['role']);
    }

    public function test_multiple_domain_labels_same_url_and_independent_link(): void
    {
        $p = new UnifiedSeoTargetProjector;
        $out = $p->project(
            [],
            [
                ['keyword' => 'Label A', 'link' => 'https://example.test/page'],
                ['keyword' => 'Label B', 'link' => 'https://example.test/page/'],
                ['keyword' => 'Other', 'link' => 'https://example.test/other'],
            ],
            [],
        );
        self::assertSame(2, $out['stats']['unique_seo_targets']);
        self::assertSame(1, $out['stats']['domain_link_extra_labels_same_url']);
        $byName = [];
        foreach ($out['targets'] as $t) {
            $byName[$t['name']] = $t;
        }
        self::assertArrayHasKey('Label A', $byName);
        self::assertNotEmpty($byName['Label A']['aliases']);
        self::assertArrayHasKey('Other', $byName);
    }

    public function test_same_name_different_url_not_merged(): void
    {
        $p = new UnifiedSeoTargetProjector;
        $out = $p->project(
            [
                ['term_id' => 1, 'parent_term_id' => 0, 'depth' => 0, 'name' => 'Balo', 'url' => 'https://a.test/balo-a'],
                ['term_id' => 2, 'parent_term_id' => 1, 'depth' => 1, 'name' => 'Balo', 'url' => 'https://a.test/balo-b'],
            ],
            [],
            [],
        );
        self::assertSame(2, $out['stats']['unique_seo_targets']);
        self::assertSame(1, $out['targets'][1]['parent_term_id']);
        self::assertSame(1, $out['targets'][1]['depth']);
    }

    public function test_parent_child_hierarchy_preserved_after_domain_overlap(): void
    {
        $p = new UnifiedSeoTargetProjector;
        $out = $p->project(
            [
                ['term_id' => 1, 'parent_term_id' => 0, 'depth' => 0, 'name' => 'Root', 'url' => 'https://a.test/root'],
                ['term_id' => 2, 'parent_term_id' => 1, 'depth' => 1, 'name' => 'Child', 'url' => 'https://a.test/child'],
            ],
            [['keyword' => 'Root alias', 'link' => 'https://a.test/root/']],
            [],
        );
        self::assertSame(2, $out['stats']['unique_seo_targets']);
        $child = null;
        foreach ($out['targets'] as $t) {
            if (($t['term_id'] ?? null) === 2) {
                $child = $t;
            }
        }
        self::assertNotNull($child);
        self::assertSame(1, $child['parent_term_id']);
        self::assertSame(1, $child['depth']);
    }

    public function test_aliases_are_not_keyword_merge_signals(): void
    {
        $p = new UnifiedSeoTargetProjector;
        $out = $p->project(
            [['term_id' => 9, 'parent_term_id' => 0, 'depth' => 0, 'name' => 'Official', 'url' => 'https://x.test/p']],
            [['keyword' => 'Synonym-looking label', 'link' => 'https://x.test/p']],
            [],
        );
        $t = $out['targets'][0];
        self::assertSame('Official', $t['name']);
        self::assertSame('Synonym-looking label', $t['aliases'][0]['label']);
        self::assertArrayNotHasKey('merged_keyword_ids', $t);
        self::assertArrayNotHasKey('synonyms', $t);
    }
}
