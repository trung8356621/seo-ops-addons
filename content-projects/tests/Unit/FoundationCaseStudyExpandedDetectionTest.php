<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCaseStudyDetector;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use PHPUnit\Framework\TestCase;

final class FoundationCaseStudyExpandedDetectionTest extends TestCase
{
    public function test_985_keyword_snapshot_union_counts_and_existing_four_overlap(): void
    {
        $raw = (string) file_get_contents(__DIR__.'/../Fixtures/case_study_run_985_fixture.json');
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        /** @var list<array<string, mixed>> $rows */
        $rows = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(985, $rows);

        $detector = new FoundationCaseStudyDetector();
        $productIds = [];
        $namedEntityIds = [];
        $bothIds = [];
        $unionIds = [];

        foreach ($rows as $row) {
            $kid = (int) $row['keyword_id'];
            $res = $detector->detect((string) $row['phrase'], [
                'wp_post_type' => $row['wp_post_type'] ?? null,
                'page_type' => $row['content_type'] ?? null,
                'title' => $row['article_title'] ?? null,
                'seo_focus_keyword' => $row['seo_focus_keyword'] ?? null,
            ], isset($row['group_ref']) ? (string) $row['group_ref'] : null);

            if ($res === null) {
                continue;
            }
            self::assertArrayNotHasKey($kid, $unionIds, 'Duplicate candidate for keyword_id '.$kid);
            self::assertNotEmpty($res['reason']);
            self::assertNotEmpty($res['evidence']);
            $unionIds[$kid] = $res;

            $isA = in_array('post_type_product', $res['signals'], true);
            $isB = in_array('named_entity', $res['signals'], true);
            if ($isA) {
                $productIds[$kid] = true;
            }
            if ($isB) {
                $namedEntityIds[$kid] = true;
            }
            if ($isA && $isB) {
                $bothIds[$kid] = true;
            }
        }

        // Exact Signal A count from official article_meta.wp_post_type == 'product'
        self::assertCount(70, $productIds);
        // Signal B captures all 108+ real named entities (over-inclusive by design)
        self::assertGreaterThanOrEqual(108, count($namedEntityIds));
        // Set-theoretic UNION identity: |A ∪ B| = |A| + |B| - |A ∩ B|
        self::assertSame(
            count($productIds) + count($namedEntityIds) - count($bothIds),
            count($unionIds)
        );
        // All 4 legacy Case Study proposals are included in UNION without duplicates
        foreach ([1430, 2069, 2070, 2447] as $legacyId) {
            self::assertArrayHasKey($legacyId, $unionIds, "Legacy Case Study {$legacyId} must be included");
        }
    }

    public function test_signal_variants_and_noise_exclusion(): void
    {
        $detector = new FoundationCaseStudyDetector();

        // 1. Product-only (generic catalog product post) -> included as low confidence
        $prodOnly = $detector->detect('balo thời trang', ['wp_post_type' => 'product', 'title' => 'May Balo Thời Trang Cá Tính']);
        self::assertNotNull($prodOnly);
        self::assertSame(['post_type_product'], $prodOnly['signals']);
        self::assertSame('product_only', $prodOnly['candidate_type']);
        self::assertSame('low', $prodOnly['confidence']);

        // 2. Named-entity-only (no product post_type) -> included
        $entityOnly = $detector->detect('May Balo Quảng Cáo BIDV', []);
        self::assertNotNull($entityOnly);
        self::assertSame(['named_entity'], $entityOnly['signals']);
        self::assertSame('named_entity_only', $entityOnly['candidate_type']);
        self::assertSame('BIDV', $entityOnly['evidence']['entity']);

        $schoolPost = $detector->detect('balo học sinh trường cao đẳng viễn đông', ['wp_post_type' => 'post', 'title' => 'May Balo Học Sinh trường Cao Đẳng Viễn Đông']);
        self::assertNotNull($schoolPost);
        self::assertSame('named_entity_only', $schoolPost['candidate_type']);
        self::assertSame('school_org', $schoolPost['evidence']['entity_kind']);

        // 3. Both (product + named customer) -> high confidence
        $both = $detector->detect('May Balo quà tặng Honda Sông Trà', ['wp_post_type' => 'product', 'title' => 'May Balo Quà Tặng Honda Sông Trà'], 'cg:10');
        self::assertNotNull($both);
        self::assertSame(['post_type_product', 'named_entity'], $both['signals']);
        self::assertSame('both', $both['candidate_type']);
        self::assertSame('high', $both['confidence']);

        // 4. Retail/competitor brand -> kept with low confidence & warning, not dropped
        $retail = $detector->detect('túi xách Gucci giá rẻ', ['wp_post_type' => 'post', 'title' => '6 lưu ý để mua đúng túi xách Gucci giá rẻ hàng thật']);
        self::assertNotNull($retail);
        self::assertSame('low', $retail['confidence']);
        self::assertSame('retail_or_info_brand', $retail['evidence']['entity_kind']);

        // 5. False-positive noise (own-brand generic, materials, geo, product_cat without entity, trailing punctuation 1780/1836/1985) -> null
        self::assertNull($detector->detect('khóa kéo YKK'));
        self::assertNull($detector->detect('Vải Canvas'));
        self::assertNull($detector->detect('Xưởng May Balo Hợp Phát'));
        self::assertNull($detector->detect('balo học sinh tiểu học', ['wp_post_type' => 'post', 'title' => 'Balo học sinh tiểu học siêu rẻ siêu bền']));
        self::assertNull($detector->detect('balo laptop', ['wp_post_type' => 'product_cat', 'title' => 'Balo Laptop']));
        self::assertNull($detector->detect('Có bao nhiêu loại balo Tiếng Anh mà người sử dụng cần biết đến.'));
        self::assertNull($detector->detect('Công ty may balo túi xách Hợp Phát.'));
        self::assertNull($detector->detect('công ty may ba lô Hợp Phát.'));

        // 6. Case-insensitive product prefix regression (ID 2472: Balo anh ngữ CIE)
        $cie = $detector->detect('Balo anh ngữ CIE', ['wp_post_type' => 'post', 'title' => 'May Balo Anh Ngữ CIE']);
        self::assertNotNull($cie);
        self::assertSame('named_entity_only', $cie['candidate_type']);
        self::assertSame('CIE', $cie['evidence']['entity']);

        // 7. Ambiguous/internal/export/sample candidates (573, 2059, 2062, 2390, 2441) kept at medium confidence, never dropped
        foreach ([
            ['TÚI ĐỰNG MỸ PHẨM HỢP PHÁT', 'May Túi đựng mỹ phẩm Dưa Hấu Đỏ'],
            ['May Balo Qùa Tặng Công Đoàn Hợp Phát', 'May Balo Qùa Tặng Công Đoàn Hợp Phát'],
            ['May Balo Quà Tặng Xuất Khẩu Malaysia', 'May Balo quà tặng xuất khẩu Malaysia'],
            ['balo mầm non kuromi', 'Balo Mầm Non Kuromi'],
            ['túi xách du lịch cá tính', 'May Túi Xách Du Lịch Canvas Camel'],
        ] as [$phrase, $title]) {
            $res = $detector->detect($phrase, ['wp_post_type' => 'product', 'title' => $title]);
            self::assertNotNull($res, "Candidate {$phrase} must be kept");
            self::assertSame('both', $res['candidate_type']);
            self::assertSame('medium', $res['confidence'], "Candidate {$phrase} must be medium confidence");
        }
    }
}
