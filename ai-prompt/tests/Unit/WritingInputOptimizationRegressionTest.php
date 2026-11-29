<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Illuminate\Support\Collection;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoPromptPart;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeArticleGenerator;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeHookOrchestrator;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeRunState;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\AiPrompt\Services\WritingSectionPromptCompiler;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\Content\Services\ArticleWriting\BriefArticleWritingSourceProvider;
use Omnichannel\Addons\Content\Services\ArticleWriting\ExistingArticleWritingSourceProvider;
use Omnichannel\Addons\Content\Services\ArticleWriting\OutlineArticleWritingSourceProvider;
use Omnichannel\Addons\Content\Services\ArticleWritingInputFormatter;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use Omnichannel\Addons\Content\Support\ArticleWritingInput;
use Omnichannel\Addons\ContentProjects\Services\ArticleGenerationInputResolver;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WritingInputOptimizationRegressionTest extends TestCase
{
    private function makeMultiPartWritingPrompt(): SeoPrompt
    {
        $markdown = <<<'MD'
## Bối cảnh
Tiêu đề: {{title}}
Từ khóa: {{focus_keyword}}
Intent: {{search_intent}}
Ngữ cảnh: {{site_short_description}}
{{writing_scope_instructions}}
Dàn ý:
{{article_outline}}
Từ vựng:
{{article_vocabulary}}
Không lặp thông số ngoài nguồn: {{outline}}

## Nhiệm vụ: Viết bài
Viết theo đầu vào:
{{input}}
Từ vựng bổ sung:
{{article_vocabulary}}
MD;

        $prompt = new SeoPrompt([
            'id' => 99,
            'hook_key' => 'article.content.generate',
            'markdown_content' => $markdown,
        ]);

        return $prompt;
    }

    private function makePromptRunner(): PromptRunnerService
    {
        $ref = new ReflectionClass(PromptRunnerService::class);
        $runner = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('partsCompiler');
        $prop->setAccessible(true);
        $prop->setValue($runner, new SeoPromptPartsCompiler());

        return $runner;
    }

    private function sampleOutline(): string
    {
        return <<<'MD'
[MỞ BÀI]
Giới thiệu tổng quan về sản phẩm và lợi ích cốt lõi.

## Cấu tạo và chất liệu chuẩn
Phân tích chi tiết chất liệu bền bỉ.

### Độ dày vải và đường may
Chi tiết kỹ thuật đường may.

## Quy trình sản xuất đạt chuẩn
Mô tả quy trình kiểm định từng bước.

## Kết luận
Tóm tắt giá trị cốt lõi.
MD;
    }

    private function sampleVocabulary(): string
    {
        return "- túi vải canvas\n- đường may hai kim\n- thân thiện môi trường\n- đặt may theo yêu cầu";
    }

    public function test_paid_single_renders_full_outline_and_vocabulary_only_once(): void
    {
        $outline = $this->sampleOutline();
        $vocab = $this->sampleVocabulary();
        $rawArtifact = "[START_TASK_1_OUTLINE]\n{$outline}\n[END_TASK_1_OUTLINE]\n\n[START_TASK_2_VOCABULARY]\n{$vocab}\n[END_TASK_2_VOCABULARY]";

        $writing = ArticleWritingInput::fromOutlineArtifact(
            rawArtifact: $rawArtifact,
            title: 'Hướng dẫn chọn túi vải canvas',
            keyword: 'túi vải canvas',
            description: 'Dữ liệu nghiệp vụ: xưởng may trực tiếp.',
        );
        $vars = (new ArticleWritingInputFormatter())->applyToVariables($writing, [
            'article_outline' => $outline,
            'outline' => $outline,
            'article_vocabulary' => $vocab,
            'search_intent' => 'Informational',
            'site_short_description' => 'Xưởng may túi vải uy tín.',
            'writing_scope_instructions' => '',
            'language' => 'vi',
        ]);

        $prompt = $this->makeMultiPartWritingPrompt();

        // Baseline (raw parts compiler without article.content.generate deduplication)
        $rawCompiled = (new SeoPromptPartsCompiler())->compile($prompt, array_map('strval', $vars))->toFlatString();

        // Optimized (PromptRunnerService::compileInstructions)
        $runner = $this->makePromptRunner();
        $optimized = $runner->compileInstructions($prompt, array_map('strval', $vars))->toFlatString();

        self::assertSame(1, substr_count($optimized, 'Cấu tạo và chất liệu chuẩn'));
        self::assertSame(1, substr_count($optimized, 'đường may hai kim'));
        self::assertStringContainsString('Hướng dẫn chọn túi vải canvas', $optimized);
        self::assertStringContainsString('túi vải canvas', $optimized);
        self::assertStringContainsString('Informational', $optimized);
        self::assertStringContainsString('Xưởng may túi vải uy tín.', $optimized);
        self::assertGreaterThan(1, substr_count($rawCompiled, 'Cấu tạo và chất liệu chuẩn'));
        self::assertLessThan(mb_strlen($rawCompiled), mb_strlen($optimized));
    }

    public function test_paid_single_strips_per_heading_allocation_metadata_only(): void
    {
        $outline = "## Cấu tạo\nSố từ mục tiêu: 150\nGợi ý triển khai: phân tích vật liệu.";
        $prompt = $this->makeMultiPartWritingPrompt();
        $compiled = $this->makePromptRunner()->compileInstructions($prompt, [
            'input' => $outline,
            'article_outline' => $outline,
            'outline' => $outline,
            'article_vocabulary' => '',
            'title' => 'Bài mẫu',
            'article_length' => '1200',
            'language' => 'vi',
        ])->toFlatString();

        self::assertStringNotContainsString('Số từ mục tiêu: 150', $compiled);
        self::assertStringContainsString('Gợi ý triển khai: phân tích vật liệu.', $compiled);

        $rewrite = $this->makePromptRunner()->compileInstructions($prompt, [
            'input' => "Nội dung bài cũ có câu: Số từ mục tiêu: 150",
            'title' => 'Rewrite',
            'language' => 'vi',
        ])->toFlatString();
        self::assertStringContainsString('Số từ mục tiêu: 150', $rewrite);
    }

    public function test_free_split_renders_current_slice_scope_and_vocabulary_only_once(): void
    {
        $outline = $this->sampleOutline();
        $vocab = $this->sampleVocabulary();
        $rows = (new OutlineStructuredRowsNormalizer())->normalize($outline);
        $plan = (new WritingMultiplePassStepPlanner())->planFromRows($rows);
        $bodyUnit = null;
        foreach ($plan->units as $u) {
            if ($u->role === SectionedFreeSectionUnit::ROLE_BODY) {
                $bodyUnit = $u;
                break;
            }
        }
        self::assertNotNull($bodyUnit);

        $prompt = $this->makeMultiPartWritingPrompt();
        $runner = $this->makePromptRunner();
        $compiler = new WritingSectionPromptCompiler($runner);

        $compiled = $compiler->compile($prompt, [
            'title' => 'Hướng dẫn chọn túi vải canvas',
            'focus_keyword' => 'túi vải canvas',
            'search_intent' => 'Commercial',
            'site_short_description' => 'Xưởng sản xuất trực tiếp.',
            'article_outline' => $outline,
            'outline' => $outline,
            'input' => $outline,
            'article_vocabulary' => $vocab,
            'language' => 'vi',
        ], $bodyUnit);

        self::assertSame(1, substr_count($compiled, '=== WRITING SCOPE: SECTION ==='));
        self::assertSame(1, substr_count($compiled, '=== CURRENT OUTLINE SLICE ==='));
        self::assertSame(1, substr_count($compiled, 'đường may hai kim'));
        self::assertStringContainsString('Hướng dẫn chọn túi vải canvas', $compiled);
        self::assertStringContainsString('Commercial', $compiled);
        self::assertStringContainsString('Xưởng sản xuất trực tiếp.', $compiled);
        // Must not leak other H2 sections outside current slice
        self::assertStringNotContainsString('## Quy trình sản xuất đạt chuẩn', $compiled);
    }

    public function test_source_providers_enforce_outline_existing_and_brief_boundaries(): void
    {
        $outline = $this->sampleOutline();
        $vocab = $this->sampleVocabulary();
        $rawArtifact = "[START_TASK_1_OUTLINE]\n{$outline}\n[END_TASK_1_OUTLINE]\n\n[START_TASK_2_VOCABULARY]\n{$vocab}\n[END_TASK_2_VOCABULARY]";

        $formatter = new ArticleWritingInputFormatter();

        // 1. Outline source must NOT include old post_content / existing_body
        $outlineVars = $formatter->applyToVariables(
            ArticleWritingInput::fromOutlineArtifact($rawArtifact, 'Title O', 'kw O'),
            ['post_content' => '<p>OLD_ARTICLE_BODY_SHOULD_BE_REMOVED</p>', 'existing_body' => 'OLD_BODY'],
        );
        self::assertArrayNotHasKey('post_content', $outlineVars);
        self::assertArrayNotHasKey('existing_body', $outlineVars);
        self::assertStringNotContainsString('OLD_ARTICLE_BODY_SHOULD_BE_REMOVED', $outlineVars['input']);

        // 2. ExistingArticle source receives old body for rewrite
        $existingProvider = new ExistingArticleWritingSourceProvider(
            (new ReflectionClass(\Omnichannel\Addons\WordPress\Services\WordPressArticleContentService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(\Omnichannel\Addons\AiPrompt\Services\WorkflowParserService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ArticleGenerationInputResolver::class))->newInstanceWithoutConstructor(),
        );
        $existingInput = $existingProvider->resolve([
            'post_title' => 'Rewrite Title',
            'focus_keyword' => 'rewrite kw',
            'existing_body' => "## Old Heading\n\nOld paragraph content.",
        ]);
        self::assertSame(ArticleWritingSourceType::ExistingArticle, $existingInput->sourceType);
        self::assertStringContainsString('Old paragraph content.', $existingInput->input);

        // 3. Brief source keeps Brief contract without outline/body mixing
        $briefInput = (new BriefArticleWritingSourceProvider())->resolve([
            'post_title' => 'Brief Title',
            'focus_keyword' => 'brief kw',
            'secondary_description' => 'Brief business note.',
        ]);
        self::assertSame(ArticleWritingSourceType::Brief, $briefInput->sourceType);
        self::assertSame('Brief Title', $briefInput->title);
        self::assertSame('Brief business note.', $briefInput->description);
    }

    public function test_resolve_structured_rows_rejects_stale_rows_when_outline_differs(): void
    {
        $orchestrator = (new ReflectionClass(SectionedFreeHookOrchestrator::class))->newInstanceWithoutConstructor();
        $matchMethod = (new ReflectionClass(SectionedFreeHookOrchestrator::class))->getMethod('structuredRowsMatchOutline');
        $matchMethod->setAccessible(true);

        $normalizer = new OutlineStructuredRowsNormalizer();
        $oldRows = $normalizer->normalize("## Dàn ý cũ\n### Mục cũ");
        $newRows = $normalizer->normalize("## Dàn ý mới\n### Mục mới");

        self::assertFalse($matchMethod->invoke($orchestrator, $oldRows, $newRows));
        self::assertTrue($matchMethod->invoke($orchestrator, $newRows, $newRows));

        // Same headings, different note (e.g. old note had unverified specs removed in new outline)
        $sameHeadingOldNote = $normalizer->normalize("## Cấu tạo chuẩn\nTốc độ 600 rpm, cồn 70%.\n### Chi tiết kỹ thuật\nThông số cũ.");
        $sameHeadingNewNote = $normalizer->normalize("## Cấu tạo chuẩn\nMô tả cấu tạo tổng quan.\n### Chi tiết kỹ thuật\nThông số cũ.");
        self::assertFalse($matchMethod->invoke($orchestrator, $sameHeadingOldNote, $sameHeadingNewNote));

        $sameContentOldAllocation = $normalizer->normalize("## Cấu tạo chuẩn\nSố từ mục tiêu: 100\nMô tả.");
        $sameContentNewAllocation = $normalizer->normalize("## Cấu tạo chuẩn\nSố từ mục tiêu: 200\nMô tả.");
        self::assertFalse($matchMethod->invoke($orchestrator, $sameContentOldAllocation, $sameContentNewAllocation));
    }

    public function test_section_compiler_throws_when_compiled_prompt_loses_current_slice(): void
    {
        $rows = (new OutlineStructuredRowsNormalizer())->normalize($this->sampleOutline());
        $plan = (new WritingMultiplePassStepPlanner())->planFromRows($rows);
        $unit = $plan->units[1];

        // Prompt only places {{input}} inside a stripped block (## ROLE & GOAL) or omits all outline aliases
        $prompt = new SeoPrompt([
            'id' => 100,
            'hook_key' => 'article.content.generate',
            'markdown_content' => "## Bối cảnh\nTiêu đề: {{title}}\n\n## ROLE & GOAL\n{{input}}\n\n## Nhiệm vụ\nViết đoạn văn.",
        ]);

        $compiler = new WritingSectionPromptCompiler($this->makePromptRunner());

        $this->expectException(\Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException::class);
        $compiler->compile($prompt, [
            'title' => 'T',
            'focus_keyword' => 'K',
            'language' => 'vi',
        ], $unit);
    }

    public function test_checkpoint_fingerprint_invalidates_on_prompt_or_input_change_and_resumes_same_execution(): void
    {
        $unit = new SectionedFreeSectionUnit(
            sectionId: 'sec_1',
            order: 1,
            label: 'Section 1',
            role: SectionedFreeSectionUnit::ROLE_BODY,
            outlineNodes: [['kind' => 'h2', 'heading' => 'Section 1', 'level' => 2, 'body' => 'Point 1', 'emit_heading' => true]],
            requiredPoints: ['Point 1'],
            targetMinWords: 200,
            targetMaxWords: 400,
            preferredTargetWords: 300,
            parentH2: 'Section 1',
            emitParentHeading: true,
            includedH3s: [],
            sourceRowIds: ['row_1'],
        );

        $fp1 = hash('sha256', 'prompt_v1|title_a|vocab_a');
        $fp2 = hash('sha256', 'prompt_v2|title_a|vocab_a');

        $state = new SectionedFreeRunState();
        $state->planSection($unit, $fp1);
        $state->markCompleted('sec_1', 'Generated content v1', 250, []);

        // Same execution / same fingerprint -> resumed (stays completed)
        $state->planSection($unit, $fp1);
        self::assertTrue($state->isCompleted('sec_1'));

        // Prompt or input changed -> invalidated (resets to pending)
        $state->planSection($unit, $fp2);
        self::assertFalse($state->isCompleted('sec_1'));
    }
}
