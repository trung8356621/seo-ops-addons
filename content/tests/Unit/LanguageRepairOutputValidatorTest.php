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

    /** @return array<string, array{string, array<string, mixed>, bool, string|null, string|null}> */
    public static function replacementCases(): array
    {
        return [
            '#29 single fragment' => ['Đường may اليد (hand‑stitched) hiện rõ nét.', ['status' => 'resolved', 'replacements' => [['fragment' => 'اليد', 'replacement' => 'tay']]], true, null, 'Đường may tay (hand‑stitched) hiện rõ nét.'],
            '#30 two fragments with adjacent word' => ['Độ bền nhờ viền補 강 (reinforced) giúp túi chịu tải.', ['status' => 'resolved', 'replacements' => [['fragment' => 'viền補 강', 'replacement' => 'viền gia cố']]], true, null, 'Độ bền nhờ viền gia cố (reinforced) giúp túi chịu tải.'],
            '#31 model cannot touch other words' => ['Điểm nhấn cho bộ cánh retro. Tạo sự đối比 hài hòa.', ['status' => 'resolved', 'replacements' => [['fragment' => 'đối比', 'replacement' => 'đối lập']]], true, null, 'Điểm nhấn cho bộ cánh retro. Tạo sự đối lập hài hòa.'],
            '#33 uncovered token' => ['Túi họa tiết幾何. Kiểm tra độ đối比 màu.', ['status' => 'resolved', 'replacements' => [['fragment' => '幾何', 'replacement' => ' hình học']]], false, 'contamination_remaining', null],
            'unresolved consumes an attempt' => ['Dây đeo giúp tay 자유 thoải mái.', ['status' => 'unresolved', 'reason' => 'meaning unclear'], false, 'unresolved', null],
            'fragment not in text' => ['Màu 대비 nhẹ.', ['status' => 'resolved', 'replacements' => [['fragment' => 'Màu 대비 đậm', 'replacement' => 'Màu tương phản đậm']]], false, 'fragment_not_found', null],
            'ambiguous fragment' => ['Váy 裙 và quần 裙.', ['status' => 'resolved', 'replacements' => [['fragment' => '裙', 'replacement' => 'váy']]], false, 'fragment_ambiguous', null],
            'fragment without foreign token' => ['Màu 대비 nhẹ.', ['status' => 'resolved', 'replacements' => [['fragment' => 'nhẹ', 'replacement' => 'đậm'], ['fragment' => '대비', 'replacement' => 'tương phản']]], false, 'fragment_without_foreign_token', null],
            'overlapping fragments' => ['Màu 대비 nhẹ nhàng.', ['status' => 'resolved', 'replacements' => [['fragment' => 'Màu 대비', 'replacement' => 'Màu tương phản'], ['fragment' => '대비 nhẹ', 'replacement' => 'tương phản nhẹ']]], false, 'fragments_overlap', null],
            'fragment widened beyond window' => ['Một hai ba bốn năm sáu 대비 bảy tám chín mười.', ['status' => 'resolved', 'replacements' => [['fragment' => 'hai ba bốn năm sáu 대비', 'replacement' => 'tương phản']]], false, 'edit_outside_repair_window', null],
            'invalid status' => ['Màu 대비 nhẹ.', ['status' => 'done'], false, 'invalid_status', null],
            'missing replacements' => ['Màu 대비 nhẹ.', ['status' => 'resolved', 'replacements' => []], false, 'replacements_missing', null],
        ];
    }

    /** @param array<string, mixed> $entry */
    #[\PHPUnit\Framework\Attributes\DataProvider('replacementCases')]
    public function test_replacement_contract_is_applied_by_code_then_validated(string $source, array $entry, bool $ok, ?string $code, ?string $expected): void
    {
        $result = (new LanguageRepairOutputValidator())->validateResult(
            ['issue_id' => 1, 'text' => $source, 'target_language' => 'vi', 'protected_terms' => []],
            $entry,
        );

        self::assertSame($ok, $result['ok'], (string) $result['code']);
        self::assertSame($code, $result['code']);
        self::assertSame($expected, $result['repaired_text']);
    }

    public function test_results_contract_response_level_rules(): void
    {
        $items = [
            ['issue_id' => 1, 'text' => 'Màu 대비 nhẹ.', 'target_language' => 'vi'],
            ['issue_id' => 2, 'text' => 'Đường may اليد đẹp.', 'target_language' => 'vi'],
            ['issue_id' => 3, 'text' => 'Dây đeo giúp tay 자유 thoải mái.', 'target_language' => 'vi'],
        ];
        $raw = json_encode(['results' => [
            ['issue_id' => 1, 'status' => 'resolved', 'replacements' => [['fragment' => '대비', 'replacement' => 'tương phản']]],
            ['issue_id' => 3, 'status' => 'unresolved', 'reason' => 'x'],
        ]], JSON_UNESCAPED_UNICODE);

        $validation = (new LanguageRepairOutputValidator())->validate($items, (string) $raw);

        self::assertTrue($validation['results'][1]['ok']);
        self::assertSame('Màu tương phản nhẹ.', $validation['results'][1]['repaired_text']);
        self::assertSame('missing_result', $validation['results'][2]['code']);
        self::assertSame('unresolved', $validation['results'][3]['code']);
    }

    public function test_hook_manifest_is_valid_and_prompt_is_compiled_from_it(): void
    {
        $loader = new PromptHookDefinitionLoader(
            PromptHookDefinitionLoader::defaultV01Directory(),
            PromptHookDefinitionLoader::defaultPhase1Directory(),
        );
        $indexed = $loader->indexed();
        self::assertSame('0.2.0', LanguageRepairPromptBuilder::HOOK_VERSION);
        self::assertArrayHasKey(LanguageRepairPromptBuilder::HOOK_KEY.'@0.2.0', $indexed, 'v01 spec validator accepts the new hook');
        self::assertArrayHasKey(LanguageRepairPromptBuilder::HOOK_KEY.'@0.1.0', $indexed, 'previous version kept for history');

        $prompt = (new LanguageRepairPromptBuilder())->compile('vi', [[
            'issue_id' => 29,
            'text' => 'Đường may اليد hiện rõ.',
            'foreign_tokens' => ['اليد'],
            'section_heading' => 'Đặc điểm',
            'article_title' => 'Phối đồ vintage',
        ]]);
        self::assertStringContainsString('You are a localized language correction tool.', $prompt);
        self::assertStringContainsString('Target language: Vietnamese.', $prompt);
        self::assertStringContainsString('"issue_id":29', $prompt);
        self::assertStringContainsString('Đường may اليد hiện rõ.', $prompt);
        self::assertStringNotContainsString('{{', $prompt);
    }
}
