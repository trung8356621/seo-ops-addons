<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairOutputValidator;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairPromptBuilder;
use Tests\TestCase;

final class LanguageRepairOutputValidatorTest extends TestCase
{
    /** @return array<string, array{string, string, bool, string|null}> */
    public static function cases(): array
    {
        return [
            'benchmark 14427 穿脱' => ['Mule đế thấp dễ穿脱 và vẫn giữ nét sang trọng.', 'Mule đế thấp dễ mang vào và vẫn giữ nét sang trọng.', true, null],
            'benchmark 14425 compound đối比' => ['Tạo sự đối比 hài hòa giữa vật liệu.', 'Tạo sự đối lập hài hòa giữa vật liệu.', true, null],
            'benchmark 14429 Devanagari' => ['Tạo hiệu ứng layer ढीला, hợp streetwear.', 'Tạo hiệu ứng layer rộng rãi, hợp streetwear.', true, null],
            'brand and Latin terms kept' => ['Ví clutch Chanel, металл hoặc beaded.', 'Ví clutch Chanel, kim loại hoặc beaded.', true, null],
            'rewrite elsewhere rejected' => ['Ví clutch da nhỏ, металл hoặc beaded phù hợp cầm tay.', 'Ví cầm tay nhỏ, kim loại hoặc beaded phù hợp cầm tay.', false, 'edit_outside_repair_window'],
            'brand dropped rejected' => ['Ví clutch Chanel, металл hoặc beaded.', 'Ví clutch, kim loại hoặc beaded.', false, 'edit_outside_repair_window'],
            'contamination remaining' => ['Dây đeo giúp tay 자유 thoải mái.', 'Dây đeo giúp tay 自由 thoải mái.', false, 'contamination_remaining'],
            'numbers changed' => ['Túi 30 cm có ngăn 대비 rộng.', 'Túi 35 cm có ngăn tương phản rộng.', false, 'numbers_changed'],
            'unchanged' => ['Dây đeo giúp tay 자유 thoải mái.', 'Dây đeo giúp tay 자유 thoải mái.', false, 'contamination_remaining'],
            'markup introduced' => ['Dây đeo giúp tay 자유 thoải mái.', 'Dây đeo giúp tay <b>tự do</b> thoải mái.', false, 'markup_introduced'],
            'empty' => ['Dây đeo giúp tay 자유 thoải mái.', '   ', false, 'repaired_text_empty'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_each_repair_is_validated_independently(string $source, string $repaired, bool $ok, ?string $code): void
    {
        $result = (new LanguageRepairOutputValidator())->validateOne(
            ['issue_id' => 1, 'text' => $source, 'target_language' => 'vi', 'protected_terms' => []],
            ['repaired_text' => $repaired],
        );

        self::assertSame($ok, $result['ok'], (string) $result['code']);
        self::assertSame($code, $result['code']);
    }

    public function test_response_level_failures(): void
    {
        $items = [
            ['issue_id' => 1, 'text' => 'Tay 자유 thoải mái.', 'target_language' => 'vi'],
            ['issue_id' => 2, 'text' => 'Màu 대비 nhẹ.', 'target_language' => 'vi'],
        ];
        $validator = new LanguageRepairOutputValidator();

        $invalid = $validator->validate($items, 'Sure! Here you go');
        self::assertFalse($invalid['decoded']);
        self::assertSame('invalid_json', $invalid['results'][1]['code']);

        $fenced = $validator->validate($items, "```json\n{\"repairs\":[{\"issue_id\":1,\"repaired_text\":\"Tay tự do thoải mái.\"},{\"issue_id\":1,\"repaired_text\":\"Tay tự do thoải mái.\"}]}\n```");
        self::assertTrue($fenced['decoded']);
        self::assertSame('duplicate_result', $fenced['results'][1]['code']);
        self::assertSame('missing_result', $fenced['results'][2]['code']);
    }

    public function test_hook_manifest_is_valid_and_prompt_is_compiled_from_it(): void
    {
        $loader = new PromptHookDefinitionLoader(
            PromptHookDefinitionLoader::defaultV01Directory(),
            PromptHookDefinitionLoader::defaultPhase1Directory(),
        );
        $indexed = $loader->indexed();
        self::assertArrayHasKey(LanguageRepairPromptBuilder::HOOK_KEY.'@'.LanguageRepairPromptBuilder::HOOK_VERSION, $indexed, 'v01 spec validator accepts the hook');

        $prompt = (new LanguageRepairPromptBuilder())->compile('vi', [[
            'issue_id' => 29,
            'text' => 'Đường may اليد hiện rõ.',
            'foreign_tokens' => ['اليد'],
            'section_heading' => 'Đặc điểm',
            'article_title' => 'Phối đồ vintage',
        ]]);
        self::assertStringContainsString('copy editor for Vietnamese', $prompt);
        self::assertStringContainsString('"issue_id":29', $prompt);
        self::assertStringContainsString('Đường may اليد hiện rõ.', $prompt);
        self::assertStringNotContainsString('{{', $prompt);
    }
}
