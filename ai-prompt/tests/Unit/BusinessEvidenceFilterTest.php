<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\Vocabulary\BusinessEvidenceFilter;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyRelevanceFilter;
use PHPUnit\Framework\TestCase;

/**
 * Business Context evidence must be a meaningful phrase match with Focus/Title (or an intact phrase in the
 * Outline) — never a single shared token ("kéo" in "vali kéo" vs "khóa kéo"). No industry lists.
 */
final class BusinessEvidenceFilterTest extends TestCase
{
    /** Real congtybalo.com (site 3) Domain Link List + the brief's regression phrases. */
    private const SITE_LINKS = [
        'Xưởng May Cặp', 'Xưởng May Khẩu Trang', 'Xưởng May Túi Xách', 'Xưởng may túi xách nhựa dẻo',
        'Xưởng Sản Xuất Vali Kéo', 'cặp sách học sinh', 'Xưởng may túi xách du lịch', 'Xưởng May Túi Giữ Nhiệt',
        'Cặp học sinh', 'sản xuất balo túi xách', 'in ấn logo', 'balo laptop quà tặng', 'xưởng may balo dây rút',
        'dịch vụ may balo quà tặng', 'Xưởng may balo anh ngữ',
        'Xưởng may balo', 'May balo theo yêu cầu', 'Sản xuất túi mỹ phẩm',
    ];

    private const FOCUS = 'may balo chống nước cho doanh nghiệp';

    private const TITLE = 'May balo chống nước cho doanh nghiệp: vật liệu, đường may và kiểm tra mẫu';

    private const OUTLINE = "# May balo chống nước cho doanh nghiệp\n## Vật liệu cho balo chống nước\n### Vải tráng TPU\n## Đường may, khóa kéo và phụ kiện\n## Cách kiểm tra mẫu balo chống nước";

    public function test_brief_regression_examples(): void
    {
        $kept = (new BusinessEvidenceFilter)->filter(self::SITE_LINKS, self::FOCUS, self::TITLE, self::OUTLINE);

        self::assertContains('Xưởng may balo', $kept);
        self::assertContains('May balo theo yêu cầu', $kept);
        self::assertNotContains('Xưởng Sản Xuất Vali Kéo', $kept, 'one shared token ("kéo" of "khóa kéo") is not evidence');
        self::assertNotContains('Sản xuất túi mỹ phẩm', $kept);
        self::assertNotContains('in ấn logo', $kept, 'complementary service needs Outline context');
        // Generic list wording ("xưởng may" in 9 of 18 links) never admits unrelated offerings.
        foreach (['Xưởng May Khẩu Trang', 'Xưởng May Cặp', 'Xưởng May Túi Xách', 'cặp sách học sinh', 'balo laptop quà tặng'] as $unrelated) {
            self::assertNotContains($unrelated, $kept, $unrelated);
        }
    }

    public function test_complementary_service_is_kept_when_the_outline_carries_the_intact_phrase(): void
    {
        $outline = self::OUTLINE."\n## In ấn logo lên balo theo nhận diện doanh nghiệp";

        $kept = (new BusinessEvidenceFilter)->filter(self::SITE_LINKS, self::FOCUS, self::TITLE, $outline);

        self::assertContains('in ấn logo', $kept, 'not dropped just because the Title does not mention it');
        self::assertNotContains('Xưởng Sản Xuất Vali Kéo', $kept);
        // Words scattered in the Outline (not the intact phrase) are not enough.
        $scattered = (new BusinessEvidenceFilter)->filter(['in ấn logo'], self::FOCUS, self::TITLE, "## In nhanh\n## Logo thương hiệu\n## Ấn tượng");
        self::assertSame([], $scattered);
    }

    public function test_consumer_article_on_a_manufacturing_site_gets_no_evidence(): void
    {
        $kept = (new BusinessEvidenceFilter)->filter(
            self::SITE_LINKS,
            'balo chống nước đi mưa',
            'Balo chống nước đi mưa có thật sự tốt không',
            "# Balo chống nước đi mưa\n## Vải phủ PU và TPU\n## Đường may dán seam và khóa kéo chống nước",
        );

        self::assertSame([], $kept, 'selling something on the site is not evidence for this article');
    }

    public function test_core_offering_is_kept_even_when_its_wording_is_generic_in_the_list(): void
    {
        // A site where "may balo" appears in most links: the generic pair alone admits only all-generic phrases.
        $links = ['May balo', 'Xưởng may balo', 'May balo học sinh giá rẻ', 'May balo du lịch', 'May balo quà tặng', 'May balo Anh Văn'];

        $kept = (new BusinessEvidenceFilter)->filter($links, 'may balo chống nước', 'Xưởng may balo chống nước theo yêu cầu', '');

        self::assertContains('May balo', $kept);
        self::assertContains('Xưởng may balo', $kept);
        self::assertNotContains('May balo Anh Văn', $kept);
        self::assertNotContains('May balo học sinh giá rẻ', $kept);
    }

    public function test_industry_agnostic(): void
    {
        $links = ['Dịch vụ kế toán thuế', 'Dịch vụ thành lập công ty', 'Dịch vụ kế toán trọn gói', 'Thuê văn phòng ảo', 'Dịch vụ bảo hiểm xã hội'];

        $kept = (new BusinessEvidenceFilter)->filter(
            $links,
            'dịch vụ kế toán cho doanh nghiệp nhỏ',
            'Dịch vụ kế toán cho doanh nghiệp nhỏ: chi phí và quy trình',
            '## Báo cáo thuế hằng tháng',
        );

        self::assertSame(['Dịch vụ kế toán thuế', 'Dịch vụ kế toán trọn gói'], $kept);
    }

    public function test_general_relevance_filter_is_unchanged(): void
    {
        // Relevant entities keep their existing (looser) filter; only Business evidence is stricter.
        $relevant = (new VocabularyRelevanceFilter)->filter(self::SITE_LINKS, self::FOCUS."\n".self::OUTLINE);
        self::assertContains('Xưởng Sản Xuất Vali Kéo', $relevant);
    }
}
