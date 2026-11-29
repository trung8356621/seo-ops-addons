<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeRunState;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\AiPrompt\Services\WritingSectionPromptCompiler;
use Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract;
use Omnichannel\Addons\AiPrompt\Support\WritingSectionScopeInstructions;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use Omnichannel\Addons\ContentProjects\Support\ContentProjectRunSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

final class ArticleWritingBodyOnlyContractTest extends TestCase
{
    private const OUTLINE = "[MỞ BÀI]\nMở bài.\n\n## Nội dung chính\nGợi ý triển khai: giải thích rõ.";

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->nullable();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
        });
    }

    public function test_paid_opt_in_removes_r4_specialized_tasks_at_provider_boundary(): void
    {
        $compiled = $this->compileProviderBoundary([
            'input' => self::OUTLINE,
            'article_outline' => self::OUTLINE,
            'title' => 'Tiêu đề nghiệp vụ',
            ArticleWritingContract::VARIABLE => ArticleWritingContract::BODY_ONLY_V1,
        ]);

        self::assertStringContainsString('WRITING RESPONSIBILITY — BODY ONLY V1', $compiled);
        self::assertStringContainsString('Nội dung chính', $compiled);
        self::assertStringNotContainsString('Meta description:', $compiled);
        self::assertStringNotContainsString('SEO title:', $compiled);
        self::assertStringNotContainsString('CTA Context', $compiled);
        self::assertStringNotContainsString('Generate FAQ answers', $compiled);
    }

    public function test_paid_legacy_is_not_implicitly_opted_in(): void
    {
        $compiled = $this->compileProviderBoundary([
            'input' => self::OUTLINE,
            'article_outline' => self::OUTLINE,
            'title' => 'Tiêu đề nghiệp vụ',
        ]);

        self::assertStringNotContainsString('WRITING RESPONSIBILITY — BODY ONLY V1', $compiled);
        self::assertStringContainsString('Meta description:', $compiled);
        self::assertStringContainsString('SEO title:', $compiled);
        self::assertStringContainsString('CTA Context', $compiled);
    }

    public function test_free_split_compiled_prompt_is_body_only_without_changing_plan(): void
    {
        $rows = (new OutlineStructuredRowsNormalizer())->normalize(self::OUTLINE);
        $planner = new WritingMultiplePassStepPlanner();
        $before = $planner->planFromRows($rows, 800);
        $unit = $before->units[0];
        self::assertInstanceOf(SectionedFreeSectionUnit::class, $unit);

        $capturedContract = null;
        $runner = $this->createMock(PromptRunnerService::class);
        $runner->method('compilePrompt')->willReturnCallback(
            function (SeoPrompt $prompt, array $variables) use (&$capturedContract, $unit): string {
                $capturedContract = $variables[ArticleWritingContract::VARIABLE] ?? null;

                return ArticleWritingContract::applyToCompiledPrompt(
                    WritingSectionScopeInstructions::wrapSlice($unit->scopeMarkdown(), 'intro', true),
                );
            },
        );
        $compiled = (new WritingSectionPromptCompiler($runner))->compile(
            $this->prompt(),
            ['input' => self::OUTLINE, 'article_outline' => self::OUTLINE, 'title' => 'Tiêu đề nghiệp vụ'],
            $unit,
        );
        $after = $planner->planFromRows($rows, 800);

        self::assertStringContainsString('WRITING RESPONSIBILITY — BODY ONLY V1', $compiled);
        self::assertSame(ArticleWritingContract::BODY_ONLY_V1, $capturedContract);
        self::assertStringContainsString('OUTPUT FORMAT — CURRENT SECTION ONLY', $compiled);
        self::assertStringNotContainsString('Meta description:', $compiled);
        self::assertSame($before->plannedUnitCount(), $after->plannedUnitCount());
        self::assertSame(
            array_map(static fn (SectionedFreeSectionUnit $row): string => $row->sectionId, $before->units),
            array_map(static fn (SectionedFreeSectionUnit $row): string => $row->sectionId, $after->units),
        );
    }

    public function test_contract_survives_run_settings_and_section_checkpoint_state(): void
    {
        $settings = ContentProjectRunSettings::snapshotForRun([
            ArticleWritingContract::VARIABLE => ArticleWritingContract::BODY_ONLY_V1,
        ]);
        self::assertSame(ArticleWritingContract::BODY_ONLY_V1, $settings[ArticleWritingContract::VARIABLE] ?? null);

        $state = new SectionedFreeRunState();
        $state->setWritingContract(ArticleWritingContract::BODY_ONLY_V1);
        $resumed = SectionedFreeRunState::fromArray($state->toArray())->toArray();
        self::assertSame(ArticleWritingContract::BODY_ONLY_V1, $resumed[ArticleWritingContract::VARIABLE] ?? null);
    }

    public function test_production_definition_five_keeps_one_contract_after_free_split_legacy_strip(): void
    {
        $prompt = new SeoPrompt([
            'id' => 5,
            'hook_key' => 'article.content.generate',
            'markdown_content' => (string) file_get_contents(__DIR__.'/../Fixtures/writing-prompt-definition-5-r4.md'),
        ]);
        $rows = (new OutlineStructuredRowsNormalizer())->normalize(self::OUTLINE);
        $unit = (new WritingMultiplePassStepPlanner())->planFromRows($rows, 800)->units[0];
        $runner = $this->runner();

        $free = (new WritingSectionPromptCompiler($runner))->compile(
            $prompt,
            ['input' => self::OUTLINE, 'article_outline' => self::OUTLINE, 'title' => 'Tiêu đề nghiệp vụ'],
            $unit,
        );
        $paidOptIn = $runner->compilePrompt($prompt, [
            'input' => self::OUTLINE,
            'article_outline' => self::OUTLINE,
            'title' => 'Tiêu đề nghiệp vụ',
            ArticleWritingContract::VARIABLE => ArticleWritingContract::BODY_ONLY_V1,
        ]);
        $paidLegacy = $runner->compilePrompt($prompt, [
            'input' => self::OUTLINE,
            'article_outline' => self::OUTLINE,
            'title' => 'Tiêu đề nghiệp vụ',
        ]);

        self::assertSame(1, substr_count($free, ArticleWritingContract::BODY_ONLY_PROMPT));
        self::assertStringContainsString('=== WRITING SCOPE: SECTION ===', $free);
        self::assertStringContainsString('=== CURRENT OUTLINE SLICE ===', $free);
        self::assertStringNotContainsString('## STRICT LENGTH REQUIREMENT', $free);
        self::assertStringNotContainsString('Chỉ áp dụng cho yêu cầu viết TOÀN BÀI', $free);
        self::assertSame(1, substr_count($paidOptIn, ArticleWritingContract::BODY_ONLY_PROMPT));
        self::assertStringNotContainsString(ArticleWritingContract::BODY_ONLY_PROMPT, $paidLegacy);
        self::assertStringContainsString('## OUTPUT FORMAT', $paidLegacy);
    }

    private function prompt(): SeoPrompt
    {
        return new SeoPrompt([
            'id' => 901,
            'hook_key' => 'article.content.generate',
            'markdown_content' => <<<'MD'
## ROLE & GOAL
Write a useful article using {{article_outline}}.

## FAQ
Generate FAQ answers from the outline.

## CONCLUSION & ISOLATED CTA FORMAT
Write a strong conclusion.
CTA Context: {{site_cta}}

## OUTPUT FORMAT
Meta description: [120-150 characters]
SEO title: [Catchy title]
[Complete Article Body]
MD,
        ]);
    }

    private function runner(): PromptRunnerService
    {
        $reflection = new ReflectionClass(PromptRunnerService::class);
        /** @var PromptRunnerService $runner */
        $runner = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('partsCompiler');
        $property->setAccessible(true);
        $property->setValue($runner, new SeoPromptPartsCompiler());

        return $runner;
    }

    /** @param array<string, mixed> $variables */
    private function compileProviderBoundary(array $variables): string
    {
        $compiled = $this->runner()->compileInstructions(
            $this->prompt(),
            array_map(static fn (mixed $value): string => (string) $value, $variables),
        )->toFlatString();

        if (ArticleWritingContract::isBodyOnly($variables)) {
            $compiled = ArticleWritingContract::applyToCompiledPrompt($compiled);
        }

        $runnerSource = (string) file_get_contents(
            (string) (new ReflectionClass(PromptRunnerService::class))->getFileName(),
        );
        self::assertStringContainsString('ArticleWritingContract::applyToCompiledPrompt($assembled)', $runnerSource);

        return $compiled;
    }
}
