<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreePromptIsolationGuard;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\AiPrompt\Services\WritingSectionPromptCompiler;
use Omnichannel\Addons\AiPrompt\Support\PromptMarkdownParser;
use Omnichannel\Addons\AiPrompt\Support\WritingMultiplePassPromptIsolationGuard;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Shared Markdown Parser: only known `# <Role>` headings start a Prompt Part. Free-form titles,
 * H1s inside output examples and fenced code are preserved verbatim (audit 2026-12-01, Issue 1).
 */
final class PromptMarkdownParserHeadingPreservationTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/';

    // ---------------------------------------------------------------- production prompts

    public function test_production_outline_prompt_keeps_title_and_example_h1(): void
    {
        $prompt = $this->fixturePrompt('outline-prompt-candidate-b3-en.md', 'article.outline.structure.generate');

        $parts = PromptMarkdownParser::parse((string) $prompt->markdown_content);
        self::assertCount(1, $parts);
        self::assertSame('context', $parts[0]['role']);

        $flat = $this->runner()->compileInstructions($prompt, ['input' => 'INPUT_X', 'article_length' => '2000', 'language' => 'vi'])->toFlatString();

        self::assertSame(1, substr_count($flat, '## Bối cảnh'), 'only the single role wrapper heading');
        self::assertStringContainsString("# PLAN AN OUTLINE AROUND SEARCH INTENT\n", $flat);
        self::assertStringContainsString("# Tiêu đề bài viết\n\n[MỞ BÀI — KHÔNG HEADING]", $flat);
        // Example H1 stays inside the example section, after its intro sentence.
        self::assertGreaterThan(strpos($flat, '## Output structure example'), strpos($flat, '# Tiêu đề bài viết'));
        // Example word allocations are template content, never stripped for the Outline hook.
        self::assertStringContainsString('Số từ mục tiêu: 100', $flat);
        self::assertStringContainsString('`INPUT_X`', $flat);
        self::assertStringNotContainsString('{{input}}', $flat);
    }

    public function test_production_writing_prompt_keeps_title_and_paid_single_still_strips_word_allocation(): void
    {
        $prompt = $this->fixturePrompt('writing-prompt-candidate-a2-en.md', 'article.content.generate');
        $outline = "# Bài mẫu\n\n[MỞ BÀI — KHÔNG HEADING]\nSố từ mục tiêu: 120\nGợi ý triển khai: Mở bài.\n\n## Cấu tạo\nSố từ mục tiêu: 150\nGợi ý triển khai: phân tích vật liệu.";
        $input = "Nội dung đầu vào:\n[START_TASK_1_OUTLINE]\n{$outline}\n[END_TASK_1_OUTLINE]";

        $flat = $this->runner()->compileInstructions($prompt, [
            'input' => $input,
            'article_length' => '2000',
            'language' => 'vi',
            'tone' => 'tone',
            'site_short_description' => 'site',
        ])->toFlatString();

        self::assertSame(1, substr_count($flat, '## Bối cảnh'));
        self::assertStringContainsString("# WRITE ARTICLE CONTENT FROM THE OUTLINE\n", $flat);
        // Business rule kept: Paid Single strips per-heading allocations from the outline input only.
        self::assertStringNotContainsString('Số từ mục tiêu', $flat);
        self::assertStringContainsString('Gợi ý triển khai: phân tích vật liệu.', $flat);
        self::assertStringContainsString('# Bài mẫu', $flat);
        self::assertStringContainsString('Reference length for the body: `2000` words.', $flat);
    }

    // ---------------------------------------------------------------- role headings

    public function test_known_role_headings_still_split_with_names_and_meta(): void
    {
        $md = <<<'MD'
# Vai trò
Chuyên gia SEO.

# Nhiệm vụ: Viết bài
Viết theo {{input}}.
Quy tắc:
- Không bịa số liệu.

# Nhiệm vụ phụ thuộc: Kiểm tra
Rà soát.
Ràng buộc riêng (sub-prompt): Chỉ sửa lỗi chính tả.

# Ràng buộc tổng (Global)
Tiếng Việt.

# Định dạng đầu ra
Markdown.
MD;
        $parts = PromptMarkdownParser::parse($md);

        self::assertSame(['role', 'task', 'sub_task', 'global_constraints', 'formatting'], array_column($parts, 'role'));
        self::assertSame('Viết bài', $parts[1]['name']);
        self::assertSame('Viết theo {{input}}.', $parts[1]['content']);
        self::assertSame('- Không bịa số liệu.', $parts[1]['meta']['rules']);
        self::assertSame('Kiểm tra', $parts[2]['name']);
        self::assertSame('Chỉ sửa lỗi chính tả.', $parts[2]['meta']['specific_constraints']);
        self::assertSame([0, 1, 2, 3, 4], array_column($parts, 'position'));
    }

    public function test_english_role_labels_are_case_insensitive(): void
    {
        $parts = PromptMarkdownParser::parse("# ROLE\nExpert.\n\n# Task: Write\nDo it.\n\n# CONSTRAINTS\nNo lies.");

        self::assertSame(['role', 'task', 'constraints'], array_column($parts, 'role'));
        self::assertSame('Write', $parts[1]['name']);
    }

    public function test_unknown_h1_after_role_heading_stays_in_that_part_in_order(): void
    {
        $md = "# Input\n{{input}}\n\n# Task\nTranslate.\n\n# Rules\n* Markdown only.";
        $parts = PromptMarkdownParser::parse($md);

        self::assertSame(['context', 'task'], array_column($parts, 'role'));
        self::assertSame("# Input\n{{input}}", $parts[0]['content']);
        self::assertSame("Translate.\n\n# Rules\n* Markdown only.", $parts[1]['content']);
    }

    public function test_text_before_first_role_heading_is_kept_as_context(): void
    {
        $parts = PromptMarkdownParser::parse("Lời dẫn quan trọng.\n\n# Nhiệm vụ\nViết.");

        self::assertSame(['context', 'task'], array_column($parts, 'role'));
        self::assertSame('Lời dẫn quan trọng.', $parts[0]['content']);
    }

    public function test_prompt_without_any_heading_keeps_single_task_fallback(): void
    {
        $parts = PromptMarkdownParser::parse("Viết 1 thẻ mô tả.\n\n{{input}}\n\nRules:\n- ngắn gọn");

        self::assertCount(1, $parts);
        self::assertSame('task', $parts[0]['role']);
        self::assertSame([], $parts[0]['meta']);
        self::assertStringContainsString("Rules:\n- ngắn gọn", $parts[0]['content']);
    }

    public function test_empty_markdown_returns_no_parts(): void
    {
        self::assertSame([], PromptMarkdownParser::parse("  \n "));
    }

    // ---------------------------------------------------------------- code fences

    public function test_headings_inside_code_fence_are_content_not_parts(): void
    {
        $md = "# Nhiệm vụ\nTrả về đúng mẫu:\n```markdown\n# Bối cảnh\n## Mục 1\nQuy tắc: không tách ở đây\n```\nHết.\n\n~~~\n# Vai trò\n~~~";
        $parts = PromptMarkdownParser::parse($md);

        self::assertCount(1, $parts);
        self::assertSame('task', $parts[0]['role']);
        self::assertSame([], $parts[0]['meta']);
        self::assertStringContainsString("```markdown\n# Bối cảnh\n## Mục 1\nQuy tắc: không tách ở đây\n```", $parts[0]['content']);
        self::assertStringContainsString("~~~\n# Vai trò\n~~~", $parts[0]['content']);
    }

    public function test_prompt_whose_only_h1_is_fenced_uses_task_fallback(): void
    {
        $md = "Mẫu:\n```\n# Tiêu đề\n```";
        $parts = PromptMarkdownParser::parse($md);

        self::assertSame('task', $parts[0]['role']);
        self::assertSame($md, $parts[0]['content']);
    }

    // ---------------------------------------------------------------- extractMeta

    public function test_rules_marker_requires_colon_or_own_line(): void
    {
        $md = "# Nhiệm vụ\nViết bài.\nQuy tắc viết tiêu đề: ngắn gọn.\nRules of thumb apply.\n\nQuy tắc\n- Không bịa.";
        $parts = PromptMarkdownParser::parse($md);

        self::assertSame("Viết bài.\nQuy tắc viết tiêu đề: ngắn gọn.\nRules of thumb apply.", $parts[0]['content']);
        self::assertSame('- Không bịa.', $parts[0]['meta']['rules']);
    }

    public function test_rules_marker_with_same_line_text_is_kept(): void
    {
        $parts = PromptMarkdownParser::parse("# Task\nDo it.\nRules: keep it short.\n- no lies");

        self::assertSame('Do it.', $parts[0]['content']);
        self::assertSame("keep it short.\n- no lies", $parts[0]['meta']['rules']);
    }

    public function test_rules_compiled_back_under_role_block(): void
    {
        $prompt = new SeoPrompt(['id' => 1, 'hook_key' => 'x.y', 'markdown_content' => "# Nhiệm vụ\nViết.\nQuy tắc:\n- A"]);
        $flat = (new SeoPromptPartsCompiler)->compile($prompt, [])->toFlatString();

        self::assertSame("## Nhiệm vụ\nViết.\n\nQuy tắc:\n- A", $flat);
    }

    // ---------------------------------------------------------------- Free Split regression (Isolation Guard)

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function freeSplitCases(): iterable
    {
        foreach (['writing-prompt-candidate-a2-en.md', 'writing-prompt-definition-5-r4.md'] as $fixture) {
            yield $fixture.' create' => [$fixture, 'create'];
            yield $fixture.' rewrite' => [$fixture, 'rewrite'];
        }
    }

    #[DataProvider('freeSplitCases')]
    public function test_free_split_section_prompt_passes_isolation_guard_with_preserved_headings(string $fixture, string $mode): void
    {
        $prompt = $this->fixturePrompt($fixture, 'article.content.generate');
        $outline = $this->freeSplitOutline();
        $plan = (new WritingMultiplePassStepPlanner)->planFromRows((new OutlineStructuredRowsNormalizer)->normalize($outline));
        self::assertGreaterThanOrEqual(2, count($plan->units));

        $base = [
            'title' => 'Balo siêu nhẹ cho bé 3-5 tuổi',
            'focus_keyword' => 'balo siêu nhẹ cho bé',
            'site_short_description' => 'Xưởng may balo.',
            'tone' => 'Thuần Việt',
            'article_outline' => $outline,
            'outline' => $outline,
            'input' => $outline,
            'article_vocabulary' => "- quai đeo\n- chiều dài lưng",
            'article_length' => '2000',
            'language' => 'vi',
        ];
        if ($mode === 'rewrite') {
            $base['article_writing_source_type'] = 'existing_article';
            $base['existing_body'] = "## Heading bài cũ\nĐoạn bài cũ.\n\n## Chọn quai đeo vừa vai\nBài cũ.";
            $base['rewrite_mode'] = 'keyword';
        }

        $compiler = new WritingSectionPromptCompiler($this->runner());
        $guard = new WritingMultiplePassPromptIsolationGuard;
        $providerGuard = new SectionedFreePromptIsolationGuard;
        $promptTitle = $this->firstH1((string) $prompt->markdown_content);

        foreach ($plan->units as $unit) {
            $compiled = $compiler->compile($prompt, $base, $unit);

            $guard->assertCompiledSectionPrompt($compiled, $unit, $outline);
            $providerGuard->assertSectionPromptIsIsolated($compiled, ['section_id' => $unit->sectionId]);
            self::assertStringContainsString('=== CURRENT OUTLINE SLICE ===', $compiled);
            // Preserved prompt title is an H1, never a writable "## " heading for the guard.
            self::assertStringContainsString('# '.$promptTitle, $compiled);
            self::assertStringNotContainsString('## '.$promptTitle, $compiled);
            // Foreign H2s of the article outline must not leak outside the current slice.
            $outside = (string) preg_replace('/=== CURRENT OUTLINE SLICE ===.*?=== END CURRENT OUTLINE SLICE ===/su', '', $compiled);
            foreach (['Đo lưng và vai của bé tại nhà', 'Chọn quai đeo vừa vai', 'Dung tích và trọng lượng'] as $h2) {
                if ($unit->parentH2 !== $h2 && ! str_contains($unit->scopeMarkdown(), '## '.$h2)) {
                    self::assertDoesNotMatchRegularExpression('/^##\s+'.preg_quote($h2, '/').'\s*$/mu', $outside, $unit->sectionId);
                }
            }
            if ($unit->role !== SectionedFreeSectionUnit::ROLE_INTRO) {
                self::assertStringNotContainsString('Số từ mục tiêu', $compiled, $unit->sectionId);
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    private function runner(): PromptRunnerService
    {
        $ref = new ReflectionClass(PromptRunnerService::class);
        $runner = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('partsCompiler');
        $prop->setAccessible(true);
        $prop->setValue($runner, new SeoPromptPartsCompiler);

        return $runner;
    }

    private function fixturePrompt(string $file, string $hookKey): SeoPrompt
    {
        $markdown = file_get_contents(self::FIXTURES.$file);
        self::assertIsString($markdown);

        return new SeoPrompt(['id' => 990, 'hook_key' => $hookKey, 'markdown_content' => $markdown]);
    }

    private function firstH1(string $markdown): string
    {
        self::assertSame(1, preg_match('/^#\s+(.+?)\s*$/mu', $markdown, $m));

        return $m[1];
    }

    private function freeSplitOutline(): string
    {
        return <<<'MD'
# Balo siêu nhẹ cho bé 3-5 tuổi size chuẩn

[MỞ BÀI — KHÔNG HEADING]
Số từ mục tiêu: 120
Gợi ý triển khai: Nêu nhu cầu chọn size balo vừa lưng bé, định hướng đo thay vì nhìn tuổi.

## Đo lưng và vai của bé tại nhà
Số từ mục tiêu: 60
Gợi ý triển khai: Dẫn vào các mục con, giải thích vì sao số đo quan trọng hơn nhãn tuổi trên balo.

### Đo chiều dài lưng
Số từ mục tiêu: 250
Gợi ý triển khai: Cách đo từ đốt sống cổ đến hông bằng thước dây, đo hai lần và lấy số lặp lại.

### Đo bề ngang vai
Số từ mục tiêu: 200
Gợi ý triển khai: Đo giữa hai đầu xương vai, so với bề ngang balo và khoảng cách chân quai.

## Chọn quai đeo vừa vai
Số từ mục tiêu: 300
Gợi ý triển khai: Tiêu chí quai chỉnh được, bản quai đủ rộng, đường may chân quai chịu lực, đai ngực khi cần.

## Dung tích và trọng lượng
Số từ mục tiêu: 300
Gợi ý triển khai: Liệt kê đồ mang tới lớp, chọn dung tích vừa đủ, cân balo khi đã xếp đồ.

## Kết luận
Số từ mục tiêu: 80
Gợi ý triển khai: Chốt bốn bước kiểm tra trước khi mua.
MD;
    }
}
