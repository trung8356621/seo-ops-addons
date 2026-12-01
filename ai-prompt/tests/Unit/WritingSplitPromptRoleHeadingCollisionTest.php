<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoPromptPart;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeArticleGenerator;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreePlan;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\AiPrompt\Services\WritingSectionPromptCompiler;
use Omnichannel\Addons\AiPrompt\Support\WritingMultiplePassPromptIsolationGuard;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * Regression: Free Split Rewrite Run #1015 / Task #110510 / Article #3088.
 *
 * The Rewrite Outline (#5683) placed the intro under `## Bối cảnh`. The Prompt Parts
 * compiler renders the `context` part heading as `## Bối cảnh` at the top of every
 * compiled Writing prompt. For every non-intro unit the guard saw the outline H2
 * "Bối cảnh" as a foreign heading outside CURRENT OUTLINE SLICE and rejected a
 * correctly sliced prompt ("MULTIPLE_PASS compiled prompt appears to contain full Outline.").
 *
 * Create Free Split outlines start with `# H1` + intro marker, so the collision never happened there.
 */
final class WritingSplitPromptRoleHeadingCollisionTest extends TestCase
{
    private const WRITING_TEMPLATE = <<<'TXT'
# WRITE ARTICLE CONTENT FROM THE OUTLINE

## Inputs

- Outline, article context, and instructions: `{{input}}`
- Website context: `{{site_short_description}}`
- Tone: `{{tone}}`
- Language: `{{language}}`

## Content quality

- Answer what the reader needs to know or decide.

## Evidence

- Use evidence that matches the entity, version, and conditions at issue.

## OUTPUT FORMAT

For the legacy full-article workflow only. Reference length for the body: `{{article_length}}` words.
TXT;

    public function test_rewrite_outline_every_unit_compiles_and_passes_guard(): void
    {
        $outline = $this->rewriteOutline();
        $plan = $this->plan($outline);
        self::assertGreaterThan(2, count($plan->units));

        $guarded = 0;
        foreach ($plan->units as $unit) {
            if ($unit->role === SectionedFreeSectionUnit::ROLE_FAQ) {
                continue;
            }
            $compiled = $this->compile($unit, $outline);
            // Production shape: prompt starts with the context-part heading.
            self::assertStringStartsWith('## Bối cảnh', $compiled);
            (new WritingMultiplePassPromptIsolationGuard)->assertCompiledSectionPrompt($compiled, $unit, $outline);
            $guarded++;
        }
        self::assertSame(count($plan->units), $guarded);
    }

    public function test_create_outline_every_unit_compiles_and_passes_guard(): void
    {
        $outline = $this->createOutline();
        $plan = $this->plan($outline);
        self::assertGreaterThan(2, count($plan->units));

        foreach ($plan->units as $unit) {
            $compiled = $this->compile($unit, $outline);
            (new WritingMultiplePassPromptIsolationGuard)->assertCompiledSectionPrompt($compiled, $unit, $outline);
        }
        $this->addToAssertionCount(1);
    }

    public function test_rewrite_injected_full_outline_is_still_rejected(): void
    {
        $outline = $this->rewriteOutline();
        $unit = $this->plan($outline)->units[1];
        $compiled = $this->compile($unit, $outline)."\n\n".$outline;

        $this->assertLeak($compiled, $unit, $outline);
    }

    public function test_reserved_heading_leak_with_its_outline_body_is_still_rejected(): void
    {
        // Only the "Bối cảnh" section (heading + guidance) is injected outside the slice.
        $outline = $this->rewriteOutline();
        $unit = $this->plan($outline)->units[1];
        $leakedSection = implode("\n", array_slice(explode("\n", $outline), 0, 4));
        self::assertStringContainsString('Gợi ý triển khai: Nêu bối cảnh', $leakedSection);
        $compiled = $this->compile($unit, $outline)."\n\n".$leakedSection."\n";

        $this->assertLeak($compiled, $unit, $outline);
    }

    public function test_rewrite_free_split_generator_runs_all_units_without_ai(): void
    {
        $this->runGenerator($this->rewriteOutline());
    }

    public function test_create_free_split_generator_runs_all_units_without_ai(): void
    {
        $this->runGenerator($this->createOutline());
    }

    private function runGenerator(string $outline): void
    {
        $rows = (new OutlineStructuredRowsNormalizer)->normalize($outline);
        $plan = (new WritingMultiplePassStepPlanner)->planFromRows($rows, 2000);
        $compiler = $this->compiler();
        $prompt = $this->prompt();
        $baseVars = $this->baseVariables($outline);

        $executed = [];
        $body = trim(str_repeat('nội dung phần viết rõ ràng cho người đọc ', 30));
        $executor = function (SectionedFreeSectionUnit $unit, string $sectionPrompt) use (&$executed, $body): array {
            $executed[] = $unit->sectionId;
            $output = $body;
            if ($unit->managedRowMarkers() !== []) {
                $output = '';
                foreach (array_keys($unit->managedRowMarkers()) as $marker) {
                    $output .= $marker."\n".$body."\n\n";
                }
            }

            return ['output' => trim($output), 'model' => 'test:free', 'attempt_count' => 1, 'fallback_count' => 0];
        };

        $result = (new SectionedFreeArticleGenerator)->run([
            'title' => 'Quy trình đặt may balo theo yêu cầu tại xưởng Hợp Phát',
            'primary_keyword' => 'đặt may balo theo yêu cầu',
            'language' => 'vi',
            'outline' => $outline,
            'article_outline' => $outline,
            'article_length' => 2000,
            'writing_split_enabled' => true,
            'pass_mode' => 'multiple_pass',
            'structured_outline_rows' => $rows,
            'writing_multiple_pass_plan' => $plan,
            '_generation_context_fingerprint' => 'test',
            'section_prompt_factory' => static fn (SectionedFreeSectionUnit $unit): string => $compiler->compile($prompt, $baseVars, $unit),
        ], $executor, null, null, 'test_run');

        $aiUnits = array_values(array_filter(
            $plan->units,
            static fn (SectionedFreeSectionUnit $u): bool => $u->role !== SectionedFreeSectionUnit::ROLE_FAQ,
        ));
        self::assertCount(count($aiUnits), $executed);
        self::assertNotSame('', trim($result['assembled']));
    }

    private function assertLeak(string $compiled, SectionedFreeSectionUnit $unit, string $outline): void
    {
        try {
            (new WritingMultiplePassPromptIsolationGuard)->assertCompiledSectionPrompt($compiled, $unit, $outline);
            self::fail('Expected WRITING_SPLIT_FULL_OUTLINE_LEAK');
        } catch (PromptRunException $e) {
            self::assertSame('WRITING_SPLIT_FULL_OUTLINE_LEAK', $e->context['failure_code'] ?? null);
        }
    }

    private function rewriteOutline(): string
    {
        $path = dirname(__DIR__).'/Fixtures/sectioned-free/rewrite-outline-run-1015-task-110510.md';
        $outline = str_replace("\r\n", "\n", (string) file_get_contents($path));
        self::assertStringStartsWith("## Bối cảnh\n[MỞ BÀI — KHÔNG HEADING]", $outline);

        return trim($outline);
    }

    /** Same outline in Create shape: `# H1` + intro marker (no `## Bối cảnh`). */
    private function createOutline(): string
    {
        return (string) preg_replace(
            '/^## Bối cảnh\n/u',
            "# Quy trình đặt may balo theo yêu cầu tại xưởng Hợp Phát\n\n",
            $this->rewriteOutline(),
        );
    }

    private function plan(string $outline): SectionedFreePlan
    {
        $rows = (new OutlineStructuredRowsNormalizer)->normalize($outline);

        return (new WritingMultiplePassStepPlanner)->planFromRows($rows, 2000);
    }

    private function compile(SectionedFreeSectionUnit $unit, string $outline): string
    {
        return $this->compiler()->compile($this->prompt(), $this->baseVariables($outline), $unit);
    }

    /** Real Prompt Parts rendering (`context` part → `## Bối cảnh`), no DB / no AI. */
    private function compiler(): WritingSectionPromptCompiler
    {
        $runner = $this->createMock(PromptRunnerService::class);
        $runner->method('compilePrompt')->willReturnCallback(
            static function (SeoPrompt $prompt, array $vars): string {
                $part = new SeoPromptPart;
                $part->role = 'context';
                $part->content = self::WRITING_TEMPLATE;

                return (new SeoPromptPartsCompiler)->formatPartBlock($part, $vars);
            },
        );

        return new WritingSectionPromptCompiler($runner);
    }

    private function prompt(): SeoPrompt
    {
        $prompt = new SeoPrompt;
        $prompt->id = 5;
        $prompt->hook_key = 'article.content.generate';
        $prompt->prompt_template = self::WRITING_TEMPLATE;

        return $prompt;
    }

    /** @return array<string, mixed> */
    private function baseVariables(string $outline): array
    {
        return [
            'article_outline' => $outline,
            'outline' => $outline,
            'input' => $outline,
            'article_vocabulary' => "- sản xuất balo theo đơn\n- quy trình duyệt mẫu balo",
            'article_length' => '2000',
            'post_title' => 'Quy trình đặt may balo theo yêu cầu tại xưởng Hợp Phát',
            'keyword' => 'đặt may balo theo yêu cầu',
            'language' => 'vi',
            'tone' => 'Thân thiện, gần gũi',
            'site_short_description' => 'Xưởng may balo túi xách.',
        ];
    }
}
