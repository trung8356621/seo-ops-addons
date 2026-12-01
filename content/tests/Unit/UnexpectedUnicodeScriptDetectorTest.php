<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\LanguageRepair\UnexpectedUnicodeScriptDetector;
use PHPUnit\Framework\TestCase;

final class UnexpectedUnicodeScriptDetectorTest extends TestCase
{
    public function test_detects_single_foreign_character_as_high_confidence(): void
    {
        $issues = (new UnexpectedUnicodeScriptDetector())->detect('Mẫu 変 hình robot tiện lợi.', 'vi');

        self::assertCount(1, $issues);
        self::assertSame('han', $issues[0]['script']);
        self::assertSame('変', $issues[0]['token']);
        self::assertSame('high', $issues[0]['confidence']);
    }

    public function test_detects_real_canary_14325_heading(): void
    {
        $fixture = json_decode((string) file_get_contents(
            __DIR__.'/../Fixtures/language-repair/canary-14325.json',
        ), true, flags: JSON_THROW_ON_ERROR);
        $issues = (new UnexpectedUnicodeScriptDetector())->detect(strip_tags($fixture['html']), 'vi');

        self::assertCount(1, $issues);
        self::assertSame($fixture['expected_script'], $issues[0]['script']);
        self::assertSame($fixture['expected_token'], $issues[0]['token']);
    }

    public function test_protects_known_entity_url_and_target_language_scripts(): void
    {
        $detector = new UnexpectedUnicodeScriptDetector();

        self::assertSame([], $detector->detect('Xiaomi 小米 giữ nguyên thương hiệu.', 'vi'));
        self::assertSame([], $detector->detect('Mã đã duyệt 小米', 'vi', [], ['Mã đã duyệt 小米']));
        self::assertSame([], $detector->detect('中文内容', 'zh'));
        self::assertSame([], $detector->detect('https://example.test/変-hinh', 'vi'));
    }

    public function test_detects_article_14429_devanagari_contamination(): void
    {
        $text = 'Áo hoodie oversized (dáng rộng, mũ lớn) phối với gile len oversized tạo hiệu ứng layer ढीला, '
            .'phù hợp phong cách streetwear; lưu ý kéo dây mũ và túi kangaroo gọn gàng.';

        $issues = (new UnexpectedUnicodeScriptDetector())->detect($text, 'vi');

        self::assertCount(1, $issues);
        self::assertSame('devanagari', $issues[0]['script']);
        self::assertSame('ढीला', $issues[0]['token']);
        self::assertSame(4, $issues[0]['char_count']);
        self::assertStringContainsString('layer ढीला', $issues[0]['sample']);
    }

    /** @return array<string, array{string, string}> */
    public static function newlySupportedScripts(): array
    {
        return [
            'greek word' => ['hiệu ứng λόγος rõ', 'greek'],
            'armenian' => ['chất liệu բարև bền', 'armenian'],
            'georgian' => ['balo ბალო nhẹ', 'georgian'],
            'devanagari' => ['layer ढीला thoải mái', 'devanagari'],
            'bengali' => ['màu রঙ đẹp', 'bengali'],
            'gurmukhi' => ['túi ਬੈਗ vải', 'gurmukhi'],
            'gujarati' => ['quai થેલી chắc', 'gujarati'],
            'oriya' => ['vải ବ୍ୟାଗ dày', 'oriya'],
            'tamil' => ['đường may ஹலோ kép', 'tamil'],
            'telugu' => ['khóa సంచి kéo', 'telugu'],
            'kannada' => ['ngăn ಚೀಲ phụ', 'kannada'],
            'malayalam' => ['dây ബാഗ് đeo', 'malayalam'],
            'sinhala' => ['túi බෑගය vải', 'sinhala'],
            'khmer' => ['balo កាបូប học sinh', 'khmer'],
            'lao' => ['túi ກະເປົາ đeo', 'lao'],
            'myanmar' => ['vải အိတ် bố', 'myanmar'],
            'ethiopic' => ['màu ቦርሳ trầm', 'ethiopic'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('newlySupportedScripts')]
    public function test_newly_supported_scripts_are_detected_in_vietnamese(string $text, string $script): void
    {
        $issues = (new UnexpectedUnicodeScriptDetector())->detect($text, 'vi');

        self::assertCount(1, $issues, $text);
        self::assertSame($script, $issues[0]['script']);
    }

    public function test_target_language_scripts_and_technical_symbols_are_not_flagged(): void
    {
        $detector = new UnexpectedUnicodeScriptDetector();

        self::assertSame([], $detector->detect('नमस्ते, यह बैग हल्का है।', 'hi'));
        self::assertSame([], $detector->detect('यह बैग हल्का है।', 'mr'));
        self::assertSame([], $detector->detect('Η τσάντα είναι ελαφριά.', 'el'));
        self::assertSame([], $detector->detect('இந்த பை இலகுவானது.', 'ta'));
        self::assertSame([], $detector->detect('ব্যাগটি হালকা।', 'bn'));
        self::assertSame([], $detector->detect('ჩანთა მსუბუქია.', 'ka'));
        self::assertSame([], $detector->detect('កាបូបនេះស្រាល។', 'km'));
        self::assertSame([], $detector->detect('ቦርሳው ቀላል ነው።', 'am'));
        // Lone Greek letters are technical symbols, not language drift.
        self::assertSame([], $detector->detect('Điện trở 10 Ω, hằng số π, sợi 5 μm và hệ số α = 0,3.', 'vi'));
        // Existing protections still apply to the new scripts.
        self::assertSame([], $detector->detect('https://example.test/ढीला', 'vi'));
        self::assertSame([], $detector->detect('Tên mẫu ढीला', 'vi', [], ['Tên mẫu ढीला']));
        self::assertSame([], $detector->detect('Outline gốc có ढीला nên giữ nguyên ढीला.', 'vi', ['ढीला']));
    }

    public function test_detects_all_known_canary_language_drift_fragments(): void
    {
        $issues = (new UnexpectedUnicodeScriptDetector())->detect(
            'hoặc夫妇 dùng chung; mồ hôi浸湿 áo; nhưng放弃 đệm lưng',
            'vi',
        );

        self::assertCount(3, $issues);
        self::assertSame(['夫妇', '浸湿', '放弃'], array_column($issues, 'token'));
    }
}
