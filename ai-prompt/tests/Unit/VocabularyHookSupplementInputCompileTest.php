<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Provider\FakePromptProviderAdapter;
use Omnichannel\Addons\AiPrompt\PromptHooks\Provider\PromptProviderAdapter;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\InMemoryPromptHookBudgetGuard;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBudgetGuard;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExplicitBindingExecutor;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookRuntimeRegistry;
use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\DefaultSplitOutlinePromptsInstaller;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlan;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlanner;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use ReflectionClass;
use Tests\TestCase;

/**
 * Final hotfix (2026-12-03): the Task 1B.2 supplement inputs must survive the article.vocabulary.generate
 * hook input whitelist and reach the model compiled — through the REAL hook definition, input mapping and
 * PromptRunner compile (PromptHookExplicitBindingExecutor::previewCompiled shares buildHookEnvelope with
 * execute()). Production Prompt #23 v72 received raw {{vocabulary_gaps}} because the schema did not declare them.
 */
final class VocabularyHookSupplementInputCompileTest extends TestCase
{
    private const HOOK = ArticleOutlineVocabularySplitExecutor::VOCABULARY_HOOK;

    private const SUPPLEMENT = ['internal_vocabulary', 'vocabulary_gaps', 'vocabulary_existing', 'vocabulary_business_evidence'];

    private const OUTLINE = "# Balo chống nước đi mưa\n## Vải phủ PU và TPU\n## Đường may dán seam\n## Cách chọn balo";

    private const VARIABLES = [
        'input' => 'balo chống nước đi mưa',
        'focus_keyword' => 'balo chống nước đi mưa',
        'post_title' => 'Balo chống nước đi mưa có thật sự tốt không',
        'language' => 'Tiếng Việt',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // previewCompiled never calls the provider; the adapter is only a constructor dependency of the engine.
        // Hook definition, input mapping/whitelist, envelope validation and PromptRunner compile stay real.
        $this->app->instance(PromptProviderAdapter::class, new FakePromptProviderAdapter(['text' => 'unused']));
        $this->app->instance(PromptHookBudgetGuard::class, new InMemoryPromptHookBudgetGuard(maxRequests: 10, maxTokens: 10_000));
    }

    public function test_hook_schema_declares_the_three_supplement_inputs(): void
    {
        $definition = app(PromptHookRuntimeRegistry::class)->get(self::HOOK, '0.1.0');
        $raw = json_decode((string) file_get_contents(
            dirname(__DIR__, 2).'/resources/prompt-hooks/v01/article.vocabulary.generate@0.1.0.json',
        ), true, flags: JSON_THROW_ON_ERROR);
        $presented = array_column($raw['presentation']['variables'], 'key');

        foreach (self::SUPPLEMENT as $field) {
            $schema = $definition->inputSchema->fields[$field] ?? null;
            self::assertIsArray($schema, "input_schema declares {$field}");
            self::assertSame('string', $schema['type'] ?? null);
            self::assertFalse((bool) ($schema['required'] ?? true), "{$field} stays optional (old prompts / no plan)");
            self::assertContains($field, $presented);
        }
        // Existing fields untouched.
        foreach (['input', 'post_title', 'outline', 'keyword', 'focus_keyword', 'topic', 'site_description', 'tone', 'language'] as $field) {
            self::assertArrayHasKey($field, $definition->inputSchema->fields);
        }
        self::assertTrue((bool) $definition->inputSchema->fields['post_title']['required']);
        self::assertTrue((bool) $definition->inputSchema->fields['outline']['required']);
    }

    public function test_generator_keeps_supplement_inputs_after_whitelist_and_compiles_them(): void
    {
        $plan = $this->partialPlan();
        $bound = $this->executor()->bindVocabularyVariables(self::VARIABLES, [], self::OUTLINE, $plan);

        $preview = $this->generatorPreview($this->draftPrompt(), $bound);

        // Kept after the whitelist (mapInput over input_schema).
        foreach ($plan->promptVariables() as $field => $value) {
            self::assertSame($value, $preview['pipeline_input'][$field] ?? null, "{$field} kept after whitelist");
        }
        $compiled = $preview['compiled_prompt'];
        // Substituted in the compiled prompt actually sent to the provider.
        self::assertStringContainsString($plan->gapsText(), $compiled);
        self::assertStringContainsString($plan->existingText(), $compiled);
        self::assertStringContainsString('balo không thấm nước', $compiled);
        self::assertStringContainsString('Synonyms: 4', $plan->gapsText());
        // No raw placeholder reaches the model.
        self::assertNoRawPlaceholders($compiled);
    }

    public function test_internal_empty_plan_compiles_without_raw_placeholders(): void
    {
        $plan = app(VocabularySupplementPlanner::class)->fromGroups([]);
        $bound = $this->executor()->bindVocabularyVariables(self::VARIABLES, [], self::OUTLINE, $plan);

        $compiled = $this->generatorPreview($this->draftPrompt(), $bound)['compiled_prompt'];

        self::assertStringContainsString($plan->gapsText(), $compiled);
        self::assertStringContainsString(VocabularySupplementPlan::EMPTY_TEXT, $compiled);
        self::assertNoRawPlaceholders($compiled);
    }

    public function test_old_prompt_version_compiles_unchanged_with_or_without_plan(): void
    {
        $old = $this->prompt(DefaultSplitOutlinePromptsInstaller::VOCABULARY_MARKDOWN);
        self::assertStringNotContainsString('{{vocabulary_gaps}}', DefaultSplitOutlinePromptsInstaller::VOCABULARY_MARKDOWN);

        $legacyBound = $this->executor()->bindVocabularyVariables(self::VARIABLES, [], self::OUTLINE);
        $planBound = $this->executor()->bindVocabularyVariables(self::VARIABLES, [], self::OUTLINE, $this->partialPlan());

        $legacy = $this->generatorPreview($old, $legacyBound);
        $withPlan = $this->generatorPreview($old, $planBound);

        self::assertNull($legacy['pipeline_input']['internal_vocabulary'] ?? null, 'no plan -> no supplement value');
        self::assertSame($legacy['compiled_prompt'], $withPlan['compiled_prompt']);
        self::assertStringContainsString("## Đầu vào\nbalo chống nước đi mưa", $legacy['compiled_prompt']);
        self::assertNoRawPlaceholders($legacy['compiled_prompt']);
    }

    public function test_generator_and_native_compile_the_same_vocabulary_prompt(): void
    {
        $plan = $this->partialPlan();
        $prompt = $this->draftPrompt();

        // Native (prompt.step_input step=vocabulary): real stepVariables + the Generator's compiler, as
        // ExternalAgentGenerationInputService::compile() does after loading the step prompt.
        $native = (new ReflectionClass(ExternalAgentGenerationInputService::class))->newInstanceWithoutConstructor();
        $nativeVars = $native->stepVariables(
            ['variables' => self::VARIABLES, 'article' => null, 'site_id' => null, 'task_type' => null, 'error' => null],
            ExternalAgentGenerationInputService::STEP_VOCABULARY,
            self::OUTLINE,
            '',
            $plan,
        );
        $nativeCompiled = app(PromptRunnerService::class)->compilePrompt($prompt, array_map(
            static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
            array_filter($nativeVars, static fn (mixed $v): bool => is_scalar($v) || $v === null),
        ));

        // Generator: same bound variables through the hook whitelist.
        $generatorCompiled = $this->generatorPreview($prompt, $nativeVars)['compiled_prompt'];

        self::assertNoRawPlaceholders($nativeCompiled);
        self::assertSame($nativeCompiled, $generatorCompiled);
        self::assertStringContainsString($plan->gapsText(), $generatorCompiled);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array{hook_key: string, hook_version: string, compiled_prompt: string, pipeline_input: array<string, mixed>}
     */
    private function generatorPreview(SeoPrompt $prompt, array $variables): array
    {
        return app(PromptHookExplicitBindingExecutor::class)->previewCompiled(
            $prompt,
            $variables,
            ['outline_subtask' => 'vocabulary'],
        );
    }

    private function partialPlan(): VocabularySupplementPlan
    {
        return app(VocabularySupplementPlanner::class)->fromGroups([
            'Synonyms' => ['balo không thấm nước'],
            'Long-tail keywords' => ['balo chống nước đi xe máy', 'balo chống nước cho shipper'],
            'Semantic keywords' => ['lớp phủ chống thấm', 'đường may dán seam', 'khóa kéo chống nước'],
            'Relevant entities' => ['vải phủ PU'],
            'Related topics' => ['bảo quản balo sau khi đi mưa'],
        ], 8);
    }

    private function draftPrompt(): SeoPrompt
    {
        return $this->prompt((string) file_get_contents(__DIR__.'/../Fixtures/Prompts/vocabulary-supplement-1b2-v2-draft.md'));
    }

    public function test_v72_draft_without_evidence_placeholder_still_compiles_clean(): void
    {
        $plan = $this->partialPlan();
        $bound = $this->executor()->bindVocabularyVariables(self::VARIABLES, [], self::OUTLINE, $plan);
        $v72 = $this->prompt((string) file_get_contents(__DIR__.'/../Fixtures/Prompts/vocabulary-supplement-1b2-draft.md'));

        $compiled = $this->generatorPreview($v72, $bound)['compiled_prompt'];

        self::assertStringContainsString($plan->gapsText(), $compiled);
        self::assertNoRawPlaceholders($compiled);
    }

    private function prompt(string $markdown): SeoPrompt
    {
        $prompt = new SeoPrompt;
        $prompt->forceFill(['id' => 23, 'hook_key' => self::HOOK, 'hook_version' => '0.1.0', 'name' => 'Vocabulary', 'markdown_content' => $markdown]);

        return $prompt;
    }

    private function executor(): ArticleOutlineVocabularySplitExecutor
    {
        $settings = (new ReflectionClass(SeoCreateArticleSettingsService::class))->newInstanceWithoutConstructor();

        return new ArticleOutlineVocabularySplitExecutor(app(\Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner::class), $settings);
    }

    private static function assertNoRawPlaceholders(string $compiled): void
    {
        self::assertSame(0, preg_match('/\{\{\s*[a-zA-Z0-9_.-]+\s*\}\}/', $compiled, $m), 'raw placeholder sent to model: '.($m[0] ?? ''));
    }
}
