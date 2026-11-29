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
