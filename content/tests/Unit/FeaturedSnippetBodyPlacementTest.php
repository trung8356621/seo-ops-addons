<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleFeaturedSnippetWorkflowIntegration;
use Omnichannel\Addons\Content\Support\FeaturedSnippetBodyPlacement as P;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * Featured Snippet canonical position: before the FAQ section for both FAQ markers, before the
 * conclusion without FAQ, end only without a conclusion; never inside FAQ; idempotent.
 */
final class FeaturedSnippetBodyPlacementTest extends TestCase
{
    private const SNIPPET = '<h2>Tiêu chí chọn balo</h2><table><tr><td>Vải</td></tr></table>';

    private const SECTION = '<section data-omi-featured-snippet="phase2">'.self::SNIPPET.'</section>';

    /** Paid Single / External Agent body as persisted (Article 14431 layout). */
    public function test_paid_single_omi_faq_placeholder_goes_before_faq_heading(): void
    {
        $body = "<p>Mở bài</p>\n<h2>Phần 1</h2>\n<p>Nội dung</p>\n<h2>Câu hỏi thường gặp</h2>\n"
            ."<p></p><p class=\"omi-faq-placeholder\" data-omi-faq=\"1\">[omi_faq]</p>\n<h2>Kết luận</h2>\n<p>Chốt.</p>";

        $out = P::place($body, self::SNIPPET);

        self::assertSame(P::POSITION_BEFORE_FAQ, $out['position']);
        self::assertStringContainsString(self::SECTION."\n<h2>Câu hỏi thường gặp</h2>\n<p></p><p class=\"omi-faq-placeholder\"", $out['body']);
        self::assertLessThan(strpos($out['body'], '<h2>Kết luận</h2>'), strpos($out['body'], self::SECTION));
        self::assertSame($body, self::withoutSnippet($out['body']));
    }

    /** Free Split planned slot (before FAQ materialize): snippet must not split heading and slot. */
    public function test_free_split_slot_goes_before_faq_heading_not_between(): void
    {
        $body = "<h2>Phần 1</h2>\n<p>A</p>\n<h2>Câu hỏi thường gặp</h2>\n<!-- omi:faq-slot -->\n<h2>Kết luận</h2>\n<p>B</p>";

        $out = P::insert($body, self::SNIPPET);

        self::assertStringContainsString(self::SECTION."\n<h2>Câu hỏi thường gặp</h2>\n<!-- omi:faq-slot -->", $out);
        self::assertSame($body, self::withoutSnippet($out));
    }

    public function test_marker_without_faq_heading_goes_right_before_marker_element(): void
    {
        $body = "<h2>Phần 1</h2>\n<p>A</p>\n<p class=\"omi-faq-placeholder\" data-omi-faq=\"1\">[omi_faq]</p>\n<h2>Kết luận</h2>";

        $out = P::insert($body, self::SNIPPET);

        self::assertStringContainsString("<p>A</p>\n".self::SECTION."\n<p class=\"omi-faq-placeholder\"", $out);
    }

    public function test_raw_markdown_shortcode_with_heading(): void
    {
        $body = "## Phần 1\n\nA\n\n## Câu hỏi thường gặp\n\n[omi_faq]\n\n## Kết luận\n\nB";

        $out = P::insert($body, self::SNIPPET);

        self::assertStringContainsString("A\n\n".self::SECTION."\n## Câu hỏi thường gặp\n\n[omi_faq]", $out);
    }

    public function test_no_faq_goes_before_conclusion(): void
    {
        $body = "<p>Mở</p>\n<h2>Phần 1</h2>\n<p>A</p>\n<h2>Kết luận</h2>\n<p>Chốt.</p>";

        $out = P::place($body, self::SNIPPET);

        self::assertSame(P::POSITION_BEFORE_CONCLUSION, $out['position']);
        self::assertStringContainsString("<p>A</p>\n".self::SECTION."\n<h2>Kết luận</h2>", $out['body']);
    }

    public function test_no_faq_and_no_conclusion_falls_back_to_end(): void
    {
        $body = "<h2>Phần 1</h2>\n<p>A</p>\n<h2>Phần 2</h2>\n<p>B</p>";

        $out = P::place($body, self::SNIPPET);

        self::assertSame(P::POSITION_END, $out['position']);
        self::assertStringEndsWith("<p>B</p>\n\n".self::SECTION, $out['body']);
    }

    public function test_retry_does_not_duplicate_snippet(): void
    {
        $body = "<h2>Câu hỏi thường gặp</h2>\n<p class=\"omi-faq-placeholder\" data-omi-faq=\"1\">[omi_faq]</p>\n<h2>Kết luận</h2>";
        $once = P::insert($body, self::SNIPPET);
        $twice = P::place($once, '<h2>Khác</h2>');

        self::assertSame(P::POSITION_ALREADY_PRESENT, $twice['position']);
        self::assertSame($once, $twice['body']);
        self::assertSame(1, substr_count($twice['body'], 'data-omi-featured-snippet'));
    }

    public function test_other_markers_and_faq_placeholder_are_preserved(): void
    {
        $body = "<p>Mở [[cta:phone]]</p>\n<!-- omi:keep -->\n<h2>Câu hỏi thường gặp</h2>\n"
            ."<p class=\"omi-faq-placeholder\" data-omi-faq=\"1\">[omi_faq]</p>\n<h2>Kết luận</h2>\n<p>[[cta:zalo]]</p>";

        $out = P::insert($body, self::SNIPPET);

        foreach (['[[cta:phone]]', '<!-- omi:keep -->', '[[cta:zalo]]', 'data-omi-faq="1">[omi_faq]</p>'] as $marker) {
            self::assertSame(1, substr_count($out, $marker), $marker);
        }
        self::assertSame($body, self::withoutSnippet($out));
    }

    public function test_integration_and_external_agent_compile_use_the_same_placement(): void
    {
        $body = "<h2>Câu hỏi thường gặp</h2>\n[omi_faq]\n<h2>Kết luận</h2>";
        self::assertSame(P::insert($body, self::SNIPPET), ArticleFeaturedSnippetWorkflowIntegration::insertIntoBody($body, self::SNIPPET));

        $ea = (string) file_get_contents(ProjectRoot::addonsPath().'/content-projects/src/Services/ExternalAgent/ExternalAgentSpecializedFeatureService.php');
        self::assertStringContainsString('ArticleFeaturedSnippetWorkflowIntegration::insertIntoBody(', $ea);
    }

    private static function withoutSnippet(string $body): string
    {
        return str_replace([self::SECTION."\n", "\n\n".self::SECTION], '', $body);
    }
}
