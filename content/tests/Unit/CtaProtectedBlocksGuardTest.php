<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\CtaAutomation\CtaArticleSections;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaAutomationService;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaBlockRenderer;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaHtmlFingerprint;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaSectionMap;
use Omnichannel\Addons\Content\Services\CtaAutomation\LegacyCtaDetector;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * Shared CTA placement guard (internal Generator + External Agent): the FAQ position and the Featured
 * Snippet are never CTA sections / anchors, and FAQ generated / empty / failed bodies plan identically.
 */
final class CtaProtectedBlocksGuardTest extends TestCase
{
    private const FS = '<section data-omi-featured-snippet="phase2"><h2>Tiêu chí chọn</h2><table><tr><td>Vải</td><td>210D</td></tr></table><p>Liên hệ ngay để được tư vấn qua Zalo.</p></section>';

    private static function body(string $faqMarker): string
    {
        return '<p>Mở bài giới thiệu đủ dài để có nội dung.</p>'
            .'<h2>Chất liệu</h2><p>Vải 210D nhẹ, 420D bền hơn ở đáy và hai bên balo.</p>'
            .'<h2>Kiểm tra độ bền</h2><p>Kiểm tra khóa kéo, đường may và đáy sau vài tháng sử dụng.</p>'.self::FS
            .'<h2>Câu hỏi thường gặp</h2>'.$faqMarker
            .'<h2>Kết luận</h2><p>Chọn mẫu nhẹ vừa đủ mà vẫn chắc ở chỗ hay hư.</p>';
    }

    /** @return list<array{string, string, int}> */
    private static function rows(string $html): array
    {
        return array_map(static fn (array $s): array => [$s['section_id'], $s['heading'], $s['word_count']], (new CtaArticleSections)->extract($html));
    }

    public function test_faq_generated_empty_and_failed_bodies_plan_identically(): void
    {
        $paidSingle = self::body('<p></p><p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>');
        $freeSplitMaterialized = self::body('<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>');
        $freeSplitSlot = self::body('<!-- omi:faq-slot -->');
        $faqEmptyOrFailed = self::body('');
        $rawShortcode = self::body('<p>[omi_faq]</p>');

        $expected = self::rows($paidSingle);
        foreach ([$freeSplitMaterialized, $freeSplitSlot, $faqEmptyOrFailed, $rawShortcode] as $html) {
            self::assertSame($expected, self::rows($html));
        }
        // The FAQ position never forms its own section: it is part of the conclusion section.
        self::assertNotContains('Câu hỏi thường gặp', array_column($expected, 1));
        self::assertSame(['section_1', 'section_2', 'section_3', 'section_4'], array_column($expected, 0));
    }

    public function test_featured_snippet_text_is_not_cta_section_content(): void
    {
        $sections = (new CtaArticleSections)->extract(self::body(''));
        $durability = $sections[2];

        self::assertSame('Kiểm tra độ bền', $durability['heading']);
        self::assertStringNotContainsString('Tiêu chí chọn', $durability['content']);
        self::assertStringNotContainsString('Zalo', $durability['content']);
        self::assertSame(13, $durability['word_count'], 'only the section paragraph is counted');
    }

    public function test_legacy_detector_never_flags_snippet_or_faq_marker(): void
    {
        $html = self::body('<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>');
        foreach ((new LegacyCtaDetector)->detect($html) as $candidate) {
            self::assertStringNotContainsString('Zalo', $candidate['text']);
            self::assertStringNotContainsString('[omi_faq]', $candidate['text']);
        }
        self::assertTrue(true);
    }

    public function test_cta_is_anchored_before_a_trailing_snippet_and_never_inside_blocks(): void
    {
        $html = self::body('<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>');
        $renderer = new CtaBlockRenderer;
        $block = $renderer->blockHtml('cta_001', 'section_3', 'consultation', 'zalo', 'generated', 'Cần tư vấn chọn balo? Nhắn [zalo] nhé.', 'consultation', 'run-1');
        $out = $renderer->apply($html, [['id' => 'insert_cta_001', 'kind' => 'insert', 'section_id' => 'section_3', 'placement_id' => 'cta_001', 'html' => $block]]);

        self::assertTrue($out['ok']);
        $saved = $out['html'];
        $cta = strpos($saved, 'data-cta-placement="cta_001"');
        self::assertLessThan(strpos($saved, 'data-omi-featured-snippet'), $cta, 'CTA before the snippet');
        self::assertGreaterThan(strpos($saved, 'Kiểm tra khóa kéo'), $cta);
        // Snippet still directly before the FAQ heading, placeholder and table intact.
        self::assertMatchesRegularExpression('#</section>\s*<h2>Câu hỏi thường gặp</h2>\s*<p class="omi-faq-placeholder" data-omi-faq="1">\[omi_faq\]</p>#u', $saved);
        self::assertSame(1, substr_count($saved, '<table>'));
        self::assertStringNotContainsString('<td><div', $saved);
    }

    public function test_conclusion_cta_goes_after_conclusion_text_not_into_faq(): void
    {
        $html = self::body('<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>');
        $renderer = new CtaBlockRenderer;
        $block = $renderer->blockHtml('cta_002', 'section_4', 'comparison', 'website', 'generated', 'So sánh thêm mẫu tại [website].', 'soft', 'run-1');
        $saved = $renderer->apply($html, [['id' => 'i', 'kind' => 'insert', 'section_id' => 'section_4', 'placement_id' => 'cta_002', 'html' => $block]])['html'];

        self::assertGreaterThan(strpos($saved, 'chỗ hay hư.'), strpos($saved, 'data-cta-placement="cta_002"'));
        self::assertLessThan(strpos($saved, 'data-cta-placement="cta_002"'), strpos($saved, '[omi_faq]'));
    }

    public function test_guard_rejects_sections_without_eligible_text_and_keeps_valid_ones(): void
    {
        $service = (new \ReflectionClass(CtaAutomationService::class))->newInstanceWithoutConstructor();
        $guard = new \ReflectionMethod($service, 'guardPlacements');
        $sections = [
            ['section_id' => 'section_1', 'start_word' => 0, 'word_count' => 120],
            ['section_id' => 'section_2', 'start_word' => 120, 'word_count' => 0],
            ['section_id' => 'section_3', 'start_word' => 400, 'word_count' => 150],
        ];
        $placements = [
            ['placement_id' => 'cta_001', 'section_id' => 'section_1', 'intent' => 'consultation'],
            ['placement_id' => 'cta_002', 'section_id' => 'section_2', 'intent' => 'conversion'],
            ['placement_id' => 'cta_003', 'section_id' => 'section_3', 'intent' => 'product_discovery'],
        ];

        self::assertSame(['cta_001', 'cta_003'], array_column($guard->invoke($service, $placements, $sections), 'placement_id'));
    }

    public function test_protected_detection(): void
    {
        $root = CtaSectionMap::root(self::FS.'<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p><p>[omi_faq]</p><p>Đoạn thường.</p>');
        $flags = [];
        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $flags[] = CtaSectionMap::isProtected($node);
            }
        }
        self::assertSame([true, true, true, false], $flags);
    }

    public function test_fingerprint_and_blr_a_rescan_are_preserved(): void
    {
        self::assertSame(CtaHtmlFingerprint::hash(self::body('')), CtaHtmlFingerprint::hash(self::body('')));
        $src = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/CtaAutomation/CtaAutomationService.php');
        self::assertSame(2, substr_count($src, '$this->refreshLanguageIssuesAfterCta($article, (string)'), 'internal attach + External Agent apply');
        self::assertStringContainsString("'source' => 'cta_terminal'", $src);
        self::assertStringContainsString('private function refreshLanguageIssuesAfterCta(SeoArticle $article, string $ctaRunId): void', $src);
    }
}
