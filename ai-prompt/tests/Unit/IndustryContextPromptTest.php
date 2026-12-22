<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\IndustryContext\IndustryContextSchema;
use InvalidArgumentException;
use Mockery;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookDefinitionLoader;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\DefaultIndustryContextPromptInstaller;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextAuxiliaryPromptGuidance;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextGenerationService;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextPromptCompiler;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Tests\TestCase;
use UnexpectedValueException;

final class IndustryContextPromptTest extends TestCase
{
    public function test_definition_is_structured_and_loads(): void
    {
        $loader = new PromptHookDefinitionLoader(PromptHookDefinitionLoader::defaultV01Directory(), PromptHookDefinitionLoader::defaultPhase1Directory());
        $definitions = $loader->indexed();
        foreach (['industry.context.generate', 'industry.discovery.generate', 'industry.breakout.generate'] as $hook) {
            $definition = $definitions[$hook.'@0.1.0'];
            self::assertSame('json', $definition->outputSchema->type);
            self::assertTrue($definition->model->structuredOutput);
        }
    }

    public function test_editable_prompt_is_one_sentence_and_runtime_appends_schema(): void
    {
        $prompt = DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown();
        self::assertSame(1, preg_match_all('/[.!?](?:\s|$)/', $prompt));
        self::assertLessThan(500, strlen($prompt));
        self::assertStringNotContainsString('content_universe', $prompt);
        $compiled = IndustryContextPromptCompiler::compile($prompt);
        self::assertStringContainsString($prompt, $compiled);
        self::assertStringContainsString(IndustryContextSchema::json(), $compiled);
    }

    public function test_installer_contract_is_idempotent_and_preserves_operator_edits_by_default(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/src/Services/PromptOwnership/DefaultIndustryContextPromptInstaller.php');
        self::assertStringContainsString("where('hook_key', \$config['hook'])", (string) $source);
        self::assertStringContainsString('elseif ($restoreCanonical)', (string) $source);
        self::assertStringContainsString("if (! isset(\$bindings[\$config['hook']]))", (string) $source);
    }

    public function test_compile_prompt_uses_current_stored_prompt_without_executing_provider(): void
    {
        $runner = new class implements PromptHookBindingRunner
        {
            public bool $called = false;

            public function execute(SeoPrompt $prompt, array $variables = [], array $contextExtras = [], array $previousOutputs = []): array
            {
                $this->called = true;

                return [];
            }
        };
        $storedPrompt = new SeoPrompt;
        $storedPrompt->forceFill([
            'name' => DefaultIndustryContextPromptInstaller::PROMPT_NAME,
            'hook_key' => DefaultIndustryContextPromptInstaller::HOOK_KEY,
            'markdown_content' => 'OPERATOR EDITED {{context_name}} / {{language}} / {{market}}',
        ]);
        $promptRunner = Mockery::mock(PromptRunnerService::class);
        $promptRunner->shouldReceive('compilePrompt')
            ->once()
            ->with($storedPrompt, Mockery::on(fn (array $variables): bool => $variables === [
                'context_name' => 'Balo & túi xách',
                'language' => 'vi',
                'market' => 'VN',
                'notes' => 'Focus on retail.',
            ]))
            ->andReturn('OPERATOR EDITED Balo & túi xách / vi / VN');

        $service = new IndustryContextGenerationService($runner, $promptRunner, fn (): SeoPrompt => $storedPrompt);
        $compiled = $service->compilePrompt(' Balo & túi xách ', ' vi ', ' VN ', ' Focus on retail. ');

        self::assertFalse($runner->called);
        self::assertStringContainsString('OPERATOR EDITED Balo & túi xách / vi / VN', $compiled);
        self::assertStringNotContainsString(DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown(), $compiled);
        self::assertStringContainsString("Temporary generation notes:\nFocus on retail.", $compiled);
        self::assertStringContainsString(IndustryContextSchema::json(), $compiled);
        self::assertStringNotContainsString('CURRENT_CONTEXT_SENTINEL', $compiled);
        self::assertStringNotContainsString('{{market}}', $compiled);
        self::assertStringNotContainsString('undefined', $compiled);
        self::assertStringContainsString('human-readable values must primarily be Vietnamese', $compiled);
        self::assertStringContainsString('MOQ (số lượng đặt hàng tối thiểu)', $compiled);
        self::assertStringContainsString('OEM/ODM (sản xuất theo thiết kế hoặc thương hiệu đặt hàng)', $compiled);
        self::assertStringContainsString('EDC (các vật dụng thường mang theo hằng ngày)', $compiled);
        self::assertStringContainsString('Do not write complete names, descriptions, sentences, or headings in English', $compiled);
        self::assertStringContainsString('Other languages retain normal locale-aware behavior', $compiled);
        self::assertStringContainsString('Normally target 1-4 words and strongly prefer 5 words or fewer', $compiled);
        self::assertStringContainsString('Query patterns may be longer than concise industry keywords', $compiled);
        self::assertStringContainsString('Full natural-language questions are allowed', $compiled);
        self::assertStringContainsString('Generate a comprehensive Core profile', $compiled);
        self::assertStringNotContainsString('"topic_mix"', $compiled);
        self::assertStringNotContainsString('"discovery_attention_topics"', $compiled);
        self::assertStringNotContainsString('"breakout_topics"', $compiled);
        self::assertStringNotContainsString('"tier_rules"', $compiled);
    }

    public function test_every_branch_gets_relation_and_claim_guidance(): void
    {
        foreach (['core', 'discovery', 'breakout', 'match'] as $type) {
            $compiled = IndustryContextPromptCompiler::compileForType('Prompt.', $type);
            self::assertSame(1, substr_count($compiled, IndustryContextAuxiliaryPromptGuidance::RELATION_HEADING));
            self::assertStringContainsString('An opportunity is not a business capability', $compiled);
        }
    }

    public function test_compile_prompt_requires_name_and_never_calls_runner(): void
    {
        $runner = new class implements PromptHookBindingRunner
        {
            public bool $called = false;

            public function execute(SeoPrompt $prompt, array $variables = [], array $contextExtras = [], array $previousOutputs = []): array
            {
                $this->called = true;

                return [];
            }
        };
        $service = new IndustryContextGenerationService($runner);

        try {
            $service->compilePrompt('   ');
            self::fail('Blank name should be rejected.');
        } catch (InvalidArgumentException) {
            self::assertFalse($runner->called);
        }
    }

    public function test_compile_prompt_resolves_known_legacy_tokens_and_undefined_fallback(): void
    {
        $runner = Mockery::mock(PromptHookBindingRunner::class);
        $promptRunner = Mockery::mock(PromptRunnerService::class);
        $promptRunner->shouldReceive('compilePrompt')->once()->andReturn('{{context_name}} / {{language}} / {{market}} / undefined');
        $prompt = new SeoPrompt;
        $service = new IndustryContextGenerationService($runner, $promptRunner, fn (): SeoPrompt => $prompt);

        $compiled = $service->compilePrompt('Balo', 'vi');

        self::assertStringContainsString('Balo / vi / unspecified / no explicit target market / unspecified', $compiled);
        self::assertStringNotContainsString('{{market}}', $compiled);
        self::assertStringNotContainsString('undefined', $compiled);
    }

    public function test_discovery_and_breakout_compile_current_prompt_with_core_context_without_provider_execution(): void
    {
        $runner = new class implements PromptHookBindingRunner
        {
            public bool $called = false;

            public function execute(SeoPrompt $prompt, array $variables = [], array $contextExtras = [], array $previousOutputs = []): array
            {
                $this->called = true;

                return [];
            }
        };
        $prompt = new SeoPrompt;
        $prompt->forceFill(['markdown_content' => 'EDITED AUX {{context_name}} {{language}} {{core_context}}']);
        $core = array_fill_keys(IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $core['schema_version'] = '1.0';
        foreach (array_diff(IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $key) {
            $core[$key] = ['fixture' => null];
        }
        $promptRunner = Mockery::mock(PromptRunnerService::class);
        $promptRunner->shouldReceive('compilePrompt')->twice()->andReturnUsing(
            fn (SeoPrompt $resolved, array $variables): string => 'EDITED AUX '.$variables['context_name'].' '.$variables['language'].' '.$variables['market'].' '.$variables['core_context'],
        );
        $service = new IndustryContextGenerationService($runner, $promptRunner, fn (): SeoPrompt => $prompt);

        $discovery = $service->compilePromptForType('discovery', 'Balo', 'vi', 'US', $core, 'ghi chú');
        $breakout = $service->compilePromptForType('breakout', 'Balo', 'vi', null, $core);

        self::assertFalse($runner->called);
        self::assertStringContainsString('EDITED AUX Balo vi', $discovery);
        self::assertStringContainsString('EDITED AUX Balo vi US', $discovery);
        self::assertStringContainsString('Canonical Industry Discovery & Attention JSON Schema', $discovery);
        self::assertStringContainsString('normally 1-4 words and strongly prefer 5 words or fewer', $discovery);
        self::assertStringContainsString("Temporary generation notes:\nghi chú", $discovery);
        self::assertStringContainsString('Canonical Industry Breakout JSON Schema', $breakout);
        self::assertStringContainsString('unspecified / no explicit target market', $breakout);
        self::assertStringContainsString('normally 1-4 words and strongly prefer 5 words or fewer', $breakout);
        self::assertStringNotContainsString('{{market}}', $discovery.$breakout);
        self::assertStringNotContainsString('undefined', $discovery.$breakout);
    }

    public function test_auxiliary_prompt_requires_valid_core_context(): void
    {
        $runner = Mockery::mock(PromptHookBindingRunner::class);
        $runner->shouldNotReceive('execute');
        $service = new IndustryContextGenerationService($runner);

        $this->expectException(UnexpectedValueException::class);
        $service->compilePromptForType('discovery', 'Balo', 'vi', null, []);
    }

    public function test_generation_output_validation_accepts_valid_json_and_rejects_invalid_json(): void
    {
        $runner = new class implements PromptHookBindingRunner
        {
            public function execute(SeoPrompt $prompt, array $variables = [], array $contextExtras = [], array $previousOutputs = []): array
            {
                return [];
            }
        };
        $service = new IndustryContextGenerationService($runner);
        $context = array_fill_keys(IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $key) {
            $context[$key] = ['fixture' => null];
        }
        self::assertSame($context, $service->validatedOutput(json_encode($context, JSON_THROW_ON_ERROR)));

        $this->expectException(UnexpectedValueException::class);
        $service->validatedOutput('{"schema_version":"2.0"}');
    }

    public function test_auxiliary_guidance_helper_contains_canonical_topic_semantic(): void
    {
        $guidance = IndustryContextAuxiliaryPromptGuidance::guidance();

        self::assertSame($guidance, \App\IndustryContext\IndustryContextAuxiliaryPromptGuidance::guidance());
        self::assertTrue(IndustryContextAuxiliaryPromptGuidance::appliesTo('discovery'));
        self::assertTrue(IndustryContextAuxiliaryPromptGuidance::appliesTo('industry.discovery.generate'));
        self::assertTrue(IndustryContextAuxiliaryPromptGuidance::appliesTo('breakout'));
        self::assertTrue(IndustryContextAuxiliaryPromptGuidance::appliesTo('industry.breakout.generate'));
        self::assertFalse(IndustryContextAuxiliaryPromptGuidance::appliesTo('core'));
        self::assertFalse(IndustryContextAuxiliaryPromptGuidance::appliesTo('match'));

        self::assertStringContainsString('`topic` is NOT:', $guidance);
        self::assertStringContainsString('article title', $guidance);
        self::assertStringContainsString('headline', $guidance);
        self::assertStringContainsString('content idea', $guidance);
        self::assertStringContainsString('proposed blog post title', $guidance);
        self::assertStringContainsString('publish-ready angle', $guidance);

        self::assertStringContainsString('`topic` IS:', $guidance);
        self::assertStringContainsString('stable canonical label for a reusable subject/concept area', $guidance);
        self::assertStringContainsString('concise noun phrase', $guidance);
        self::assertStringContainsString('reusable across many future articles and queries', $guidance);
        self::assertStringContainsString('Normally keep `topic` concise, preferably about 2–8 words', $guidance);

        self::assertStringContainsString('Knowledge & Search:', $guidance);
        self::assertStringContainsString('Denier và mật độ sợi', $guidance);
        self::assertStringContainsString('Chống thấm PU/PVC', $guidance);
        self::assertStringContainsString('Mút EVA và chống sốc', $guidance);
        self::assertStringContainsString('Khóa kéo và phụ liệu chịu lực', $guidance);

        self::assertStringContainsString('Lifestyle & Usage:', $guidance);
        self::assertStringContainsString('EDC hằng ngày', $guidance);
        self::assertStringContainsString('Balo trong phong cách streetwear', $guidance);
        self::assertStringContainsString('Balo đi làm', $guidance);
        self::assertStringContainsString('Balo du lịch cuối tuần', $guidance);
        self::assertStringContainsString('Phối balo với trang phục công sở', $guidance);

        self::assertStringContainsString('Avoid publish-ready framing such as:', $guidance);
        self::assertStringContainsString('Cách...', $guidance);
        self::assertStringContainsString('Hướng dẫn...', $guidance);
        self::assertStringContainsString('Chiến lược...', $guidance);
        self::assertStringContainsString('Top...', $guidance);
        self::assertStringContainsString('Tại sao...', $guidance);
        self::assertStringContainsString('Nên...', $guidance);
        self::assertStringContainsString('Xây dựng...', $guidance);
        self::assertStringContainsString('numbered/listicle framing', $guidance);
        self::assertStringContainsString('Do NOT ban those words mechanically if they are legitimately part of a concept.', $guidance);
        self::assertStringContainsString('The rule is semantic: do not produce article-title style topics.', $guidance);

        self::assertStringContainsString('`query_examples` is where natural search queries belong.', $guidance);
        self::assertStringContainsString('`keywords` is where keyword phrases belong.', $guidance);
    }

    public function test_both_hooks_receive_same_shared_guidance_while_keeping_branch_specific_scope(): void
    {
        $discoveryPrompt = DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown('discovery');
        $breakoutPrompt = DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown('breakout');

        $compiledDiscovery = IndustryContextPromptCompiler::compileForType($discoveryPrompt, 'discovery');
        $compiledBreakout = IndustryContextPromptCompiler::compileForType($breakoutPrompt, 'breakout');

        $sharedGuidance = IndustryContextAuxiliaryPromptGuidance::guidance();

        self::assertStringContainsString($sharedGuidance, $compiledDiscovery);
        self::assertStringContainsString($sharedGuidance, $compiledBreakout);

        self::assertStringContainsString('reasonable machine-readable bridge to Core', $compiledDiscovery);
        self::assertStringContainsString('Discovery & Attention topic and keyword territories', $compiledDiscovery);
        self::assertStringContainsString('Canonical Industry Discovery & Attention JSON Schema', $compiledDiscovery);
        self::assertStringNotContainsString('explore far beyond normal Core SEO thinking', $compiledDiscovery);
        self::assertStringNotContainsString('Breakout territory pool', $compiledDiscovery);

        self::assertStringContainsString('explore far beyond normal Core SEO thinking', $compiledBreakout);
        self::assertStringContainsString('Breakout territory pool', $compiledBreakout);
        self::assertStringContainsString('Canonical Industry Breakout JSON Schema', $compiledBreakout);
        self::assertStringNotContainsString('reasonable machine-readable bridge to Core', $compiledBreakout);
        self::assertStringNotContainsString('Canonical Industry Discovery & Attention JSON Schema', $compiledBreakout);

        self::assertLessThan(
            strpos($compiledDiscovery, 'Canonical Industry Discovery & Attention JSON Schema'),
            strpos($compiledDiscovery, IndustryContextAuxiliaryPromptGuidance::HEADING)
        );
        self::assertLessThan(
            strpos($compiledBreakout, 'Canonical Industry Breakout JSON Schema'),
            strpos($compiledBreakout, IndustryContextAuxiliaryPromptGuidance::HEADING)
        );
    }

    public function test_raw_default_markdowns_do_not_duplicate_shared_guidance_text(): void
    {
        $discoveryRaw = DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown('discovery');
        $breakoutRaw = DefaultIndustryContextPromptInstaller::canonicalDefaultMarkdown('breakout');

        self::assertStringNotContainsString('Denier và mật độ sợi', $discoveryRaw);
        self::assertStringNotContainsString('Denier và mật độ sợi', $breakoutRaw);
        self::assertStringNotContainsString('EDC hằng ngày', $discoveryRaw);
        self::assertStringNotContainsString('EDC hằng ngày', $breakoutRaw);
        self::assertStringNotContainsString(IndustryContextAuxiliaryPromptGuidance::HEADING, $discoveryRaw);
        self::assertStringNotContainsString(IndustryContextAuxiliaryPromptGuidance::HEADING, $breakoutRaw);
    }

    public function test_core_and_match_prompts_do_not_contain_auxiliary_topic_guidance(): void
    {
        $coreCompiled = IndustryContextPromptCompiler::compileForType('Core prompt content', 'core');
        $matchCompiled = IndustryContextPromptCompiler::compileForType('Match prompt content', 'match');

        self::assertStringNotContainsString(IndustryContextAuxiliaryPromptGuidance::HEADING, $coreCompiled);
        self::assertStringNotContainsString(IndustryContextAuxiliaryPromptGuidance::HEADING, $matchCompiled);
        self::assertStringNotContainsString('Denier và mật độ sợi', $coreCompiled);
        self::assertStringNotContainsString('Denier và mật độ sợi', $matchCompiled);
    }
}
