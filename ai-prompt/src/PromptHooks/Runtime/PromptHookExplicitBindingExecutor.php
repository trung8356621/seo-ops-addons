<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\PromptHooks\Runtime;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\InvalidInput;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\PromptHookFailure;
use Omnichannel\Addons\AiPrompt\PromptHooks\Support\PromptHookRequireAnyOf;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeHookOrchestrator;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingOwnerResolver;
use Omnichannel\Addons\AiPrompt\Services\ArticleGenerationExecutionPlanner;
use Omnichannel\Addons\AiPrompt\Services\PromptExecutionProfileResolver;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Support\AiCostPolicyScope;
use Omnichannel\Addons\AiPrompt\Support\ArticleContentGenerationHooks;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategy;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategyResolver;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\Media\Support\ImageToolType;

/**
 * Editor/workflow execution when SeoPrompt has explicit versioned hook binding.
 * Does not use global migration mode. Never falls back to legacy after provider call.
 */
final class PromptHookExplicitBindingExecutor implements PromptHookBindingRunner
{
    public function __construct(
        private readonly PromptHookRuntimeEngine $engine,
        private readonly PromptHookRuntimeRegistry $registry,
        private readonly PromptHookMigrationFlags $flags,
        private readonly PromptRunnerService $promptRunner,
        private readonly ?SectionedFreeHookOrchestrator $sectionedFreeOrchestrator = null,
        private readonly ArticleGenerationStrategyResolver $strategyResolver = new ArticleGenerationStrategyResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $variables  Workflow / test variables (scalars)
     * @param  array<string, mixed>  $contextExtras  site_id, locale, node_id, task_id, …
     * @param  array<string, mixed>  $previousOutputs
     * @return array{
     *   output: string,
     *   raw: string,
     *   value: mixed,
     *   sections?: array<string, string>,
     *   ports?: array<string, string>,
     *   correlation_id: string,
     *   prompt_result_id: ?int,
     *   provider: ?string,
     *   model: ?string,
     *   usage: array<string, mixed>,
     *   duration_ms: int,
     *   execution_source: string,
     *   hook_key: string,
     *   hook_version: string,
     *   audit_fingerprint: ?string
     * }
     */
    public function execute(
        SeoPrompt $prompt,
        array $variables = [],
        array $contextExtras = [],
        array $previousOutputs = [],
    ): array {
        $started = (int) round(microtime(true) * 1000);
        $binding = PromptHookBinding::tryFromPrompt($prompt);
        if ($binding === null) {
            throw new InvalidArgumentException('Prompt has no explicit hook binding.');
        }

        $effectiveHookKey = $binding->hookKey;
        $effectiveVersion = $binding->hookVersion;

        // Writing hooks always enter System AI boundary when SystemAiClient is bound.
        // Mode (legacy|shadow|remote) is selected inside DefaultSystemAiClient.
        // via_system_ai prevents recursion when the capability handler re-enters this executor.
        if ($this->shouldExecuteViaSystemAi($effectiveHookKey, $contextExtras)) {
            return $this->executeWritingViaSystemAi(
                $prompt,
                $variables,
                $contextExtras,
                $previousOutputs,
                $effectiveHookKey,
                $effectiveVersion,
            );
        }

        $definition = $this->registry->get($effectiveHookKey, $effectiveVersion);
        $this->registry->assertExecutable(
            $definition,
            true, // explicit editor selection allows experimental
            $this->flags->experimentalAllowlist(),
        );

        // Featured Snippet namespace — never flatten into site_cta / CTA Context.
        if ($effectiveHookKey === 'article.featured_snippet.generate') {
            $variables = array_merge(
                $variables,
                app(\Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService::class)
                    ->featuredSnippetVariables(),
            );
        }

        // CRITICAL: resolve primary + shape BEFORE whole-article compile / provider call.
        // Do not re-inject legacy strategy / writing_split flags from contextExtras —
        // GenerationShapeResolver (route_cost_auto) is the only shape authority.
        $mergedVars = array_merge(
            $variables,
            array_filter([
                'generation_shape' => $contextExtras['generation_shape'] ?? null,
                'generation_shape_source' => $contextExtras['generation_shape_source'] ?? null,
                'shape_decision_cost_class' => $contextExtras['shape_decision_cost_class'] ?? null,
                'article_id' => $contextExtras['article_id'] ?? $variables['article_id'] ?? null,
            ], static fn (mixed $v): bool => $v !== null && $v !== ''),
        );

        if (ArticleContentGenerationHooks::matches($effectiveHookKey)) {
            $toolType = ImageToolType::fromMixed($prompt->tools ?? 'default')->value;
            $profile = app(PromptExecutionProfileResolver::class)->resolve($prompt, $effectiveHookKey, $toolType);
            $effectivePolicy = (new \Omnichannel\Addons\AiPrompt\Services\EffectiveAiCostPolicyResolver)->resolve(
                contextPolicy: AiCostPolicyScope::current(),
                explicitFreeOnlyFlag: false,
                hookKey: $effectiveHookKey,
                variables: $mergedVars,
            );
            $routingContext = new AiRoutingContext(
                userId: app(AiRoutingOwnerResolver::class)->resolve(
                    explicitUserId: null,
                    prompt: $prompt,
                    connection: $prompt->aiConnection,
                ),
                legacyConnection: $prompt->aiConnection,
                allowLegacyFallback: true,
                usageModeOverride: null,
                allowedFamilyKeys: null,
                costPolicy: $effectivePolicy,
                preferredModelId: isset($mergedVars['_item_model_override_id'])
                    ? (int) $mergedVars['_item_model_override_id']
                    : null,
                requirePreferredModel: strtolower(trim((string) ($mergedVars['_item_model_override_mode'] ?? ''))) === 'required',
                itemGenerationMode: isset($mergedVars['_item_generation_mode'])
                    ? (string) $mergedVars['_item_generation_mode']
                    : ($this->isContentProjectPaidMode($mergedVars) ? 'paid_preferred' : null),
                hookKey: $effectiveHookKey,
                // Shape ≠ FreeOnly: do not force freeOnly from sectioned branch.
                // Effective FreeOnly is carried by costPolicy (generation mode / task policy).
                freeOnly: false,
            );

            [$primary, $shapeSnapshot, $mergedVars] = app(ArticleGenerationExecutionPlanner::class)
                ->plan($profile->value, $routingContext, $mergedVars);
            unset($primary);
            $variables = $mergedVars;

            if ($shapeSnapshot->generationShape->isSectioned()) {
                $variables[\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE]
                    = \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::BODY_ONLY_V1;
                $variables = $this->strategyResolver->stamp(
                    $variables,
                    ArticleGenerationStrategy::Sectioned,
                );
                Log::info('article.generation.strategy.branch', [
                    'strategy' => ArticleGenerationStrategy::Sectioned->value,
                    'generation_shape' => $shapeSnapshot->generationShape->value,
                    'generation_shape_source' => $shapeSnapshot->generationShapeSource,
                    'primary_model' => $shapeSnapshot->primaryModel,
                    'primary_is_free' => $shapeSnapshot->primaryIsFree,
                    'hook_key' => $effectiveHookKey,
                    'prompt_id' => (int) $prompt->id,
                    'article_id' => $contextExtras['article_id'] ?? null,
                    'task_id' => $contextExtras['project_task_id'] ?? $contextExtras['task_id'] ?? null,
                    'branch' => SectionedFreeHookOrchestrator::class.'::execute',
                ]);
                $orchestrator = $this->sectionedFreeOrchestrator
                    ?? app(SectionedFreeHookOrchestrator::class);

                return $orchestrator->execute(
                    $prompt,
                    $variables,
                    $contextExtras,
                    $effectiveHookKey,
                    $effectiveVersion,
                );
            }

            $variables = $this->strategyResolver->stamp(
                $variables,
                ArticleGenerationStrategy::SinglePass,
            );
            $variables['pass_mode'] = $variables['pass_mode'] ?? 'single_pass';
            $variables['writing_scope'] = $variables['writing_scope']
                ?? \Omnichannel\Addons\AiPrompt\Support\WritingSectionScopeInstructions::SCOPE_ARTICLE;
            // Derived mirror only — generation_shape / route_cost_auto is authority.
            $variables['writing_split_enabled'] = (bool) ($variables['writing_split_enabled'] ?? false);
        }

        // Writing pass-mode only. Outline / Vocabulary are normal single prompt executions.
        $isWritingHook = ArticleContentGenerationHooks::matches($effectiveHookKey);
        if (! $isWritingHook) {
            foreach ([
                'generation_shape',
                'generation_shape_source',
                'generation_strategy',
                '_item_generation_strategy',
                'resolved_generation_strategy',
                'generation_strategy_override',
                'strategy_resolved',
                'strategy_source',
                'strategy_override',
                'pass_mode',
                'writing_scope',
                'writing_split_enabled',
                'writing_scope_instructions',
            ] as $writingPassKey) {
                unset($variables[$writingPassKey]);
            }
        }
        $strategy = $isWritingHook ? $this->strategyResolver->resolve($variables) : null;

        Log::info('article.generation.strategy.branch', [
            'strategy' => $strategy?->value,
            'generation_shape' => $isWritingHook
                ? ($variables['generation_shape'] ?? $strategy?->value)
                : null,
            'hook_key' => $effectiveHookKey,
            'prompt_id' => (int) $prompt->id,
            'article_id' => $contextExtras['article_id'] ?? null,
            'task_id' => $contextExtras['project_task_id'] ?? $contextExtras['task_id'] ?? null,
            'branch' => 'normal_prompt_hook_compile',
        ]);

        [$envelope, $correlationId] = $this->buildHookEnvelope(
            $prompt,
            $definition,
            $effectiveHookKey,
            $variables,
            $contextExtras,
            $previousOutputs,
            $strategy,
        );

        try {
            $result = $this->engine->execute(
                $effectiveHookKey,
                $effectiveVersion,
                $envelope,
                $correlationId,
            );
        } catch (PromptHookFailure $exception) {
            $promptResultId = $exception->promptResultId();
            if ($promptResultId !== null && $promptResultId > 0) {
                PromptResult::query()->whereKey($promptResultId)->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($exception->getMessage(), 0, 2000),
                    'finished_at' => now(),
                ]);
            }

            Log::warning('prompt_hook.explicit_binding_failed', [
                'hook_key' => $binding->hookKey,
                'hook_version' => $binding->hookVersion,
                'execution_source' => PromptHookExecutionIntent::ExplicitBinding->value,
                'prompt_id' => (int) $prompt->id,
                'prompt_result_id' => $promptResultId,
                'node_id' => $contextExtras['node_id'] ?? null,
                'site_id' => $contextExtras['site_id'] ?? null,
                'article_id' => $contextExtras['article_id'] ?? null,
                'correlation_id' => $correlationId,
                'failure_category' => $exception->failureCode->value,
                'message' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        $durationMs = max(0, (int) round(microtime(true) * 1000) - $started);
        $ports = is_array($result->output['ports'] ?? null) ? $result->output['ports'] : null;
        $sections = is_array($result->output['sections'] ?? null) ? $result->output['sections'] : null;
        $outputText = $this->normalizeWorkflowText($result->output, $ports);

        Log::info('prompt_hook.explicit_binding_executed', [
            'hook_key' => $effectiveHookKey,
            'hook_version' => $effectiveVersion,
            'legacy_hook_key' => $effectiveHookKey !== $binding->hookKey ? $binding->hookKey : null,
            'execution_source' => PromptHookExecutionIntent::ExplicitBinding->value,
            'prompt_id' => (int) $prompt->id,
            'node_id' => $contextExtras['node_id'] ?? null,
            'workflow_id' => $contextExtras['task_id'] ?? $contextExtras['workflow_id'] ?? null,
            'site_id' => $contextExtras['site_id'] ?? null,
            'correlation_id' => $correlationId,
            'provider' => $result->meta['provider'] ?? null,
            'model' => $result->meta['model'] ?? null,
            'duration_ms' => $durationMs,
            'usage' => [
                'source' => $result->meta['usage_source'] ?? null,
            ],
            'validation_status' => 'ok',
            'request_fingerprint' => $result->auditFingerprint,
        ]);

        $payload = [
            'output' => $outputText,
            'raw' => (string) ($result->output['raw'] ?? $outputText),
            'value' => $result->output['value'] ?? $outputText,
            'correlation_id' => $correlationId,
            'prompt_result_id' => isset($result->meta['prompt_result_id'])
                ? (int) $result->meta['prompt_result_id']
                : null,
            'provider' => isset($result->meta['provider']) ? (string) $result->meta['provider'] : null,
            'model' => isset($result->meta['model']) ? (string) $result->meta['model'] : null,
            'usage' => [
                'source' => $result->meta['usage_source'] ?? null,
            ],
            'duration_ms' => $durationMs,
            'execution_source' => PromptHookExecutionIntent::ExplicitBinding->value,
            'hook_key' => $effectiveHookKey,
            'hook_version' => $effectiveVersion,
            'audit_fingerprint' => $result->auditFingerprint,
        ];
        if ($effectiveHookKey !== $binding->hookKey) {
            $payload['legacy_hook_key'] = $binding->hookKey;
        }
        if ($sections !== null) {
            $payload['sections'] = $sections;
        }
        if ($ports !== null) {
            $payload['ports'] = $ports;
        }

        $lengthValidation = is_array($result->output['length_validation'] ?? null)
            ? $result->output['length_validation']
            : null;
        if ($lengthValidation !== null) {
            $payload['length_validation'] = $lengthValidation;
            $payload['actual_word_count'] = $lengthValidation['actual_word_count'] ?? null;
            $payload['actual_words'] = $lengthValidation['actual_words'] ?? $lengthValidation['actual_word_count'] ?? null;
            $payload['minimum_acceptable_words'] = $lengthValidation['minimum_acceptable_words'] ?? null;
            $payload['hard_floor_words'] = $lengthValidation['hard_floor_words'] ?? $lengthValidation['minimum_acceptable_words'] ?? null;
            $payload['target_article_length'] = $lengthValidation['target_article_length'] ?? null;
            $payload['target_words'] = $lengthValidation['target_words'] ?? $lengthValidation['target_article_length'] ?? null;
            $payload['length_validation_result'] = $lengthValidation['length_validation_result'] ?? null;
            $payload['outcome'] = $lengthValidation['outcome'] ?? null;
            $payload['warning_code'] = $lengthValidation['warning_code'] ?? null;
            $payload['warning_message'] = $lengthValidation['warning_message'] ?? null;
            $this->persistLengthValidationToPromptResult(
                isset($payload['prompt_result_id']) ? (int) $payload['prompt_result_id'] : 0,
                $lengthValidation,
            );
        }

        $this->linkPromptResultToArticleIfPossible(
            promptResultId: isset($payload['prompt_result_id']) ? (int) $payload['prompt_result_id'] : 0,
            contextExtras: $contextExtras,
            hookKey: $effectiveHookKey,
            nodeTitle: (string) ($contextExtras['node_title'] ?? ''),
        );

        return $payload;
    }

    /**
     * Read-only compile preview for an explicitly bound NON-writing hook (e.g. article.meta_description_suggestion):
     * the same input mapping, envelope and deterministic template render as {@see execute()}, compiled with
     * the same compiler the PromptRunner provider adapter uses — but no provider call, no budget record,
     * no audit and no PromptResult. Used by External Agent prompt.step_input.
     *
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $contextExtras
     * @param  array<string, mixed>  $previousOutputs
     * @return array{hook_key: string, hook_version: string, compiled_prompt: string, pipeline_input: array<string, mixed>}
     */
    public function previewCompiled(
        SeoPrompt $prompt,
        array $variables = [],
        array $contextExtras = [],
        array $previousOutputs = [],
    ): array {
        $binding = PromptHookBinding::tryFromPrompt($prompt);
        if ($binding === null) {
            throw new InvalidArgumentException('Prompt has no explicit hook binding.');
        }
        if (ArticleContentGenerationHooks::matches($binding->hookKey)) {
            throw new InvalidArgumentException('previewCompiled does not support article writing hooks.');
        }
        $definition = $this->registry->get($binding->hookKey, $binding->hookVersion);
        $this->registry->assertExecutable($definition, true, $this->flags->experimentalAllowlist());

        if ($binding->hookKey === 'article.featured_snippet.generate') {
            $variables = array_merge(
                $variables,
                app(\Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService::class)
                    ->featuredSnippetVariables(),
            );
        }

        // Same writing pass-mode key strip as execute() applies to non-writing hooks.
        foreach (['generation_shape', 'generation_shape_source', 'generation_strategy', '_item_generation_strategy', 'resolved_generation_strategy', 'generation_strategy_override', 'strategy_resolved', 'strategy_source', 'strategy_override', 'pass_mode', 'writing_scope', 'writing_split_enabled', 'writing_scope_instructions'] as $writingPassKey) {
            unset($variables[$writingPassKey]);
        }

        [$envelope] = $this->buildHookEnvelope(
            $prompt,
            $definition,
            $binding->hookKey,
            $variables,
            $contextExtras,
            $previousOutputs,
            null,
        );
        $preview = $this->engine->renderPreview($binding->hookKey, $binding->hookVersion, $envelope, true);
        $compiled = (new PromptHookRenderedPromptCompiler)->compile($preview['request'], $preview['strategy']);

        return [
            'hook_key' => $binding->hookKey,
            'hook_version' => $binding->hookVersion,
            'compiled_prompt' => $compiled,
            'pipeline_input' => $preview['pipeline_input'],
        ];
    }

    /**
     * Envelope build shared by execute() and previewCompiled().
     *
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $contextExtras
     * @param  array<string, mixed>  $previousOutputs
     * @return array{0: PromptHookExecutionInput, 1: string}
     */
    private function buildHookEnvelope(
        SeoPrompt $prompt,
        \Omnichannel\Addons\AiPrompt\PromptHooks\Canonical\PromptHookDefinition $definition,
        string $effectiveHookKey,
        array $variables,
        array $contextExtras,
        array $previousOutputs,
        ?ArticleGenerationStrategy $strategy,
    ): array {
        $correlationId = (string) ($contextExtras['correlation_id'] ?? Str::uuid()->toString());
        $input = $this->mapInput($definition->inputSchema->fields, $variables, $previousOutputs);
        // Schema-safe generation title seed when post_title empty but subject known.
        $input = $this->seedEmptyPostTitleFromSubject($input, $definition->inputSchema->fields);
        // Only inject topic when the hook schema declares it (e.g. outline) —
        // never leak into comment/content hooks → Unknown input key [topic].
        $input = $this->enrichTopicInput($input, $definition->inputSchema->fields);
        PromptHookRequireAnyOf::assertSatisfied($input, $definition->metadata);
        $settings = is_array($prompt->hook_settings) ? $prompt->hook_settings : [];

        $context = [
            'prompt_id' => (int) $prompt->id,
            'correlation_id' => $correlationId,
            'site_id' => isset($contextExtras['site_id']) ? (int) $contextExtras['site_id'] : null,
            'locale' => isset($contextExtras['locale']) ? (string) $contextExtras['locale'] : ($variables['language'] ?? null),
            'language' => $variables['language'] ?? ($contextExtras['locale'] ?? null),
        ];
        // Observability for Writing length pipeline only — not Outline/Vocabulary.
        if ($strategy !== null) {
            $context['generation_strategy'] = $strategy->value;
            $context['resolved_generation_strategy'] = $strategy->value;
        }
        foreach (['team_id', 'connection_id', 'article_id', 'actor_id', 'run_id', 'project_run_id', 'run_item_id', 'attempt', 'project_task_id', 'project_item_id', 'task_id', 'project_id', 'content_project_id', 'outline_subtask', 'node_id', 'stage', '_seo_project_task_id', 'ai_generation_mode', 'ai_cost_policy', '_item_generation_mode', 'explicit_connection_id', '_explicit_connection_id', 'writing_contract'] as $key) {
            if (array_key_exists($key, $contextExtras) && $contextExtras[$key] !== null) {
                $context[$key] = $contextExtras[$key];
            } elseif (array_key_exists($key, $variables) && $variables[$key] !== null) {
                $context[$key] = $variables[$key];
            }
        }
        // Persistence SSOT uses project_item_id; CP runtime often only has project_task_id.
        if (! isset($context['project_item_id']) && isset($context['project_task_id'])) {
            $context['project_item_id'] = (int) $context['project_task_id'];
        }
        if (! isset($context['content_project_id']) && isset($context['project_id'])) {
            $context['content_project_id'] = (int) $context['project_id'];
        }
        if (! isset($variables['project_item_id']) && isset($context['project_item_id'])) {
            $variables['project_item_id'] = (int) $context['project_item_id'];
        }

        if (($definition->template['source'] ?? '') === 'legacy_prompt_content') {
            // Schema-whitelist only — never merge full shared workflow payload (topic leak).
            // Alias mirrors (focus_keyword/title/…) are derived from mapped input for compile only.
            $compileVars = $this->expandCompileAliasMirrors($input);
            // Not an input of the hook: the compiler puts the confirmed facts of the company in front of the prompt.
            if (is_string($variables['business_facts'] ?? null)) {
                $compileVars['business_facts'] = $variables['business_facts'];
            }
            if (\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::isBodyOnly($variables)) {
                $compileVars[\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE]
                    = \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::BODY_ONLY_V1;
                $compileVars['hook_key'] = $effectiveHookKey;
                $context[\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE]
                    = \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::BODY_ONLY_V1;
            }
            $compiledPrompt = $this->promptRunner->compilePrompt($prompt, $compileVars);
            $industryContextType = match ($definition->key->value) {
                'industry.context.generate' => 'core',
                'industry.discovery.generate' => 'discovery',
                'industry.breakout.generate' => 'breakout',
                'industry.match.generate' => 'match',
                default => null,
            };
            if ($industryContextType !== null) {
                $compiledPrompt = \Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextPromptCompiler::compileForType(
                    $compiledPrompt,
                    $industryContextType,
                    isset($input['notes']) ? (string) $input['notes'] : null,
                );
            }
            $context['legacy_compiled_prompt'] = $compiledPrompt;
        }

        $envelope = new PromptHookExecutionInput(
            context: array_filter(
                $context,
                static fn (mixed $v): bool => $v !== null && $v !== '',
            ),
            input: $input,
            previousOutputs: $this->scalarPreviousOutputs($previousOutputs),
            settings: $settings,
        );

        return [$envelope, $correlationId];
    }

    /** @param array<string, mixed> $variables */
    private function isContentProjectPaidMode(array $variables): bool
    {
        $hasTask = (int) ($variables['project_task_id'] ?? $variables['_seo_project_task_id'] ?? 0) > 0;
        if (! $hasTask) {
            return false;
        }

        $mode = strtolower(trim((string) ($variables['ai_generation_mode'] ?? $variables['_item_generation_mode'] ?? '')));
        if (in_array($mode, ['normal', 'paid', 'paid_preferred', 'best_quality', 'quality'], true)) {
            return true;
        }

        $costPolicy = strtolower(trim((string) ($variables['ai_cost_policy'] ?? '')));

        return in_array($costPolicy, ['default', 'normal', 'paid', 'paid_preferred'], true) && $costPolicy !== 'free_only';
    }

    /**
     * @param  array<string, mixed>  $contextExtras
     */
    private function linkPromptResultToArticleIfPossible(
        int $promptResultId,
        array $contextExtras,
        string $hookKey,
        string $nodeTitle = '',
    ): void {
        $articleId = (int) ($contextExtras['article_id'] ?? 0);
        if ($promptResultId <= 0 || $articleId <= 0) {
            return;
        }

        try {
            app(\Omnichannel\Addons\AiPrompt\Services\PromptResultLinkService::class)->linkPromptResult(
                promptResultId: $promptResultId,
                articleId: $articleId,
                source: 'prompt_hook_explicit_binding',
                runId: isset($contextExtras['project_run_id'])
                    ? (int) $contextExtras['project_run_id']
                    : (isset($contextExtras['run_id']) ? (int) $contextExtras['run_id'] : null),
                taskId: isset($contextExtras['project_task_id'])
                    ? (int) $contextExtras['project_task_id']
                    : (isset($contextExtras['project_item_id']) ? (int) $contextExtras['project_item_id'] : null),
                workflowNodeId: isset($contextExtras['node_id']) ? (string) $contextExtras['node_id'] : null,
                workflowStepTitle: $nodeTitle !== '' ? $nodeTitle : null,
                meta: [
                    'hook_key' => $hookKey,
                    'stage' => (string) ($contextExtras['stage'] ?? 'writing'),
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('prompt_hook.explicit_binding_link_failed', [
                'prompt_result_id' => $promptResultId,
                'article_id' => $articleId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array{
     *     actual_word_count: int,
     *     minimum_acceptable_words: int,
     *     target_article_length: int,
     *     length_validation_result: string
     * }  $lengthValidation
     */
    private function persistLengthValidationToPromptResult(int $promptResultId, array $lengthValidation): void
    {
        if ($promptResultId <= 0) {
            return;
        }

        $result = PromptResult::query()->find($promptResultId);
        if ($result === null) {
            return;
        }

        $snapshot = is_array($result->input_snapshot) ? $result->input_snapshot : [];
        $variables = is_array($snapshot['variables'] ?? null) ? $snapshot['variables'] : [];
        foreach ($lengthValidation as $key => $value) {
            $variables[$key] = $value;
            $snapshot[$key] = $value;
        }
        $snapshot['variables'] = $variables;
        $result->input_snapshot = $snapshot;
        $result->save();
    }

    /**
     * When schema declares post_title and it is empty, seed from effectiveSubject
     * (topic/keyword already mapped). Does not invent keyword from title.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function seedEmptyPostTitleFromSubject(array $input, array $fields): array
    {
        if (! array_key_exists('post_title', $fields)) {
            return $input;
        }

        $existing = isset($input['post_title']) ? ContentProjectItemIdentity::normalize((string) $input['post_title']) : '';
        if ($existing !== '') {
            return $input;
        }

        $fromTopic = isset($input['topic'])
            ? ContentProjectItemIdentity::normalize((string) $input['topic'])
            : '';
        $seed = $fromTopic !== ''
            ? $fromTopic
            : ContentProjectItemIdentity::effectiveSubject(
                null,
                isset($input['keyword']) ? (string) $input['keyword'] : (
                    isset($input['focus_keyword']) ? (string) $input['focus_keyword'] : null
                ),
            );
        if ($seed !== '') {
            $input['post_title'] = $seed;
        }

        return $input;
    }

    /**
     * Runtime topic for prompts that declare it — never invents keyword from title.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function enrichTopicInput(array $input, array $fields): array
    {
        if (! array_key_exists('topic', $fields)) {
            unset($input['topic']);

            return $input;
        }

        $existing = isset($input['topic']) ? trim((string) $input['topic']) : '';
        if ($existing !== '') {
            return $input;
        }

        $topic = ContentProjectItemIdentity::effectiveSubject(
            isset($input['post_title']) ? (string) $input['post_title'] : null,
            isset($input['keyword']) ? (string) $input['keyword'] : (
                isset($input['focus_keyword']) ? (string) $input['focus_keyword'] : null
            ),
        );
        if ($topic !== '') {
            $input['topic'] = $topic;
        }

        return $input;
    }

    /**
     * Derive legacy template synonym mirrors from mapped schema input only.
     * Used for compilePrompt — must not be merged into envelope input (unknown-key guard).
     *
     * Pairs: keyword↔focus_keyword, post_title↔title, site_description↔site_short_description.
     * Fill counterpart only when missing/empty; never override explicit non-empty.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function expandCompileAliasMirrors(array $input): array
    {
        $out = $input;

        $keyword = ContentProjectItemIdentity::normalize(
            isset($out['keyword']) ? (string) $out['keyword'] : null,
        );
        if ($keyword === '') {
            $keyword = ContentProjectItemIdentity::normalize(
                isset($out['focus_keyword']) ? (string) $out['focus_keyword'] : null,
            );
        }
        if ($keyword !== '') {
            if (ContentProjectItemIdentity::normalize(isset($out['keyword']) ? (string) $out['keyword'] : null) === '') {
                $out['keyword'] = $keyword;
            }
            if (ContentProjectItemIdentity::normalize(isset($out['focus_keyword']) ? (string) $out['focus_keyword'] : null) === '') {
                $out['focus_keyword'] = $keyword;
            }
        }

        $title = ContentProjectItemIdentity::normalize(
            isset($out['post_title']) ? (string) $out['post_title'] : null,
        );
        if ($title === '') {
            $title = ContentProjectItemIdentity::normalize(
                isset($out['title']) ? (string) $out['title'] : null,
            );
        }
        if ($title !== '') {
            if (ContentProjectItemIdentity::normalize(isset($out['post_title']) ? (string) $out['post_title'] : null) === '') {
                $out['post_title'] = $title;
            }
            if (ContentProjectItemIdentity::normalize(isset($out['title']) ? (string) $out['title'] : null) === '') {
                $out['title'] = $title;
            }
        }

        // Canonical {{input}} for split Outline/Vocabulary prompts.
        $canonicalInput = ContentProjectItemIdentity::normalize(
            isset($out['input']) ? (string) $out['input'] : null,
        );
        if ($canonicalInput === '') {
            $canonicalInput = $keyword !== '' ? $keyword : $title;
        }
        if ($canonicalInput !== '') {
            $out['input'] = $canonicalInput;
        }

        $site = ContentProjectItemIdentity::normalize(
            isset($out['site_description']) ? (string) $out['site_description'] : null,
        );
        if ($site === '') {
            $site = ContentProjectItemIdentity::normalize(
                isset($out['site_short_description']) ? (string) $out['site_short_description'] : null,
            );
        }
        if ($site !== '') {
            if (ContentProjectItemIdentity::normalize(isset($out['site_description']) ? (string) $out['site_description'] : null) === '') {
                $out['site_description'] = $site;
            }
            if (ContentProjectItemIdentity::normalize(isset($out['site_short_description']) ? (string) $out['site_short_description'] : null) === '') {
                $out['site_short_description'] = $site;
            }
        }

        // Outline density guidance: mirror article_length ↔ target_words for {{…}} compile only.
        $lengthRaw = trim((string) ($out['article_length'] ?? $out['target_words'] ?? ''));
        if ($lengthRaw !== '') {
            if (trim((string) ($out['article_length'] ?? '')) === '') {
                $out['article_length'] = $lengthRaw;
            }
            if (trim((string) ($out['target_words'] ?? '')) === '') {
                $out['target_words'] = $lengthRaw;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $previousOutputs
     * @return array<string, mixed>
     */
    private function mapInput(array $fields, array $variables, array $previousOutputs): array
    {
        $aliases = [
            'input' => ['input', 'post_content', 'existing_body', 'article_content', 'content'],
            'keyword' => ['keyword', 'focus_keyword', 'focusKeyword'],
            'focus_keyword' => ['focus_keyword', 'keyword', 'focusKeyword'],
            'post_title' => ['post_title', 'title', 'article_title'],
            'title' => ['title', 'post_title', 'article_title'],
            'topic' => ['topic', 'subject'],
            'site_short_description' => ['site_short_description', 'site_description', 'short_description'],
            'site_description' => ['site_description', 'site_short_description', 'short_description'],
            'site_cta' => ['site_cta', 'cta'],
            'rewrite_instruction' => ['rewrite_instruction', 'rewrite_notes', 'instruction'],
            'heading_context' => ['heading_context', 'input', 'context', 'outline_context'],
            'language' => ['language', 'locale', 'lang'],
            'search_intent' => ['search_intent', 'intent'],
            'article_length' => [
                'article_length',
                'target_words',
                'target_article_length',
                'resolved_article_length',
                '_item_content_length_target_words',
                'article_length_default',
                'article_length_product',
            ],
            'keyword_density' => ['keyword_density', 'keyword_density_default', 'keyword_density_product'],
        ];

        $input = [];
        foreach ($fields as $field => $schema) {
            if (! is_array($schema)) {
                continue;
            }
            $field = (string) $field;
            $value = $variables[$field] ?? null;
            // article_length: item/runtime target first, then settings aliases — never invent a hard cap.
            if ($field === 'article_length') {
                if ($value === null || $value === '') {
                    foreach ([
                        'target_words',
                        'target_article_length',
                        'resolved_article_length',
                        '_item_content_length_target_words',
                        'article_length_default',
                        'article_length_product',
                    ] as $alias) {
                        if (isset($variables[$alias]) && $variables[$alias] !== '' && $variables[$alias] !== null) {
                            $value = $variables[$alias];
                            break;
                        }
                    }
                }
            } elseif (($value === null || $value === '') && isset($aliases[$field])) {
                foreach ($aliases[$field] as $alias) {
                    if ($alias === $field) {
                        continue;
                    }
                    if (isset($variables[$alias]) && $variables[$alias] !== '' && $variables[$alias] !== null) {
                        $value = $variables[$alias];
                        break;
                    }
                }
            }
            if (($value === null || $value === '') && isset($previousOutputs[$field])) {
                $value = $previousOutputs[$field];
            }
            if ($field === 'article_length') {
                if (($value === null || $value === '')) {
                    foreach ([
                        'target_words',
                        'target_article_length',
                        'resolved_article_length',
                        '_item_content_length_target_words',
                        'article_length_default',
                        'article_length_product',
                    ] as $alias) {
                        if (isset($previousOutputs[$alias]) && $previousOutputs[$alias] !== '' && $previousOutputs[$alias] !== null) {
                            $value = $previousOutputs[$alias];
                            break;
                        }
                    }
                }
            } elseif (($value === null || $value === '') && isset($aliases[$field])) {
                foreach ($aliases[$field] as $alias) {
                    if ($alias === $field) {
                        continue;
                    }
                    if (isset($previousOutputs[$alias]) && $previousOutputs[$alias] !== '' && $previousOutputs[$alias] !== null) {
                        $value = $previousOutputs[$alias];
                        break;
                    }
                }
            }

            if ($value instanceof \Illuminate\Database\Eloquent\Model) {
                throw new InvalidInput("Hook input [{$field}] must not be an Eloquent model.");
            }

            if (is_array($value) || (is_object($value) && ! $value instanceof \UnitEnum)) {
                throw new InvalidInput("Hook input [{$field}] must be a scalar.");
            }

            $type = (string) ($schema['type'] ?? 'string');
            if ($value !== null && $value !== '') {
                $value = $this->coerceScalarInput($field, $type, $value, $schema);
            }

            if (($schema['required'] ?? false) === true && ($value === null || $value === '')) {
                throw new InvalidInput("Missing required hook input [{$field}].");
            }

            if ($value !== null && $value !== '') {
                $input[$field] = $value;
            } elseif (($schema['nullable'] ?? false) === true) {
                $input[$field] = null;
            } elseif (array_key_exists('default', $schema)) {
                $input[$field] = $schema['default'];
            }
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function coerceScalarInput(string $field, string $type, mixed $value, array $schema): mixed
    {
        if (in_array($type, ['boolean', 'bool'], true)) {
            if (is_bool($value)) {
                return $value;
            }
            $normalized = strtolower(trim((string) $value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            throw new InvalidInput("Hook input [{$field}] must be boolean.");
        }

        if (in_array($type, ['integer', 'int'], true)) {
            if (is_int($value)) {
                $int = $value;
            } elseif (is_numeric($value)) {
                $int = (int) $value;
            } elseif (is_string($value) && preg_match('/(\d+)/', $value, $matches) === 1) {
                $int = (int) $matches[1];
            } else {
                throw new InvalidInput("Hook input [{$field}] must be integer.");
            }
            if (isset($schema['minimum']) && $int < (int) $schema['minimum']) {
                throw new InvalidInput("Hook input [{$field}] below minimum.");
            }
            if (isset($schema['maximum']) && $int > (int) $schema['maximum']) {
                throw new InvalidInput("Hook input [{$field}] above maximum.");
            }

            return $int;
        }

        return is_string($value) ? $value : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $previousOutputs
     * @return array<string, mixed>
     */
    private function scalarPreviousOutputs(array $previousOutputs): array
    {
        $out = [];
        foreach ($previousOutputs as $key => $value) {
            if ($value instanceof \Illuminate\Database\Eloquent\Model) {
                throw new InvalidInput('previous_outputs must not contain Eloquent models.');
            }
            if (is_scalar($value) || $value === null) {
                $out[(string) $key] = $value;
            } elseif (is_string($value) || is_numeric($value)) {
                $out[(string) $key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * @param  array{type?: string, raw?: string, value?: mixed, warnings?: list<string>, ports?: array<string, string>}  $output
     * @param  array<string, string>|null  $ports
     */
    private function normalizeWorkflowText(array $output, ?array $ports): string
    {
        if (is_array($ports) && isset($ports['total']) && is_string($ports['total'])) {
            return $ports['total'];
        }

        $raw = (string) ($output['raw'] ?? '');
        if (($output['type'] ?? '') === 'markdown_sections' && $raw !== '') {
            return $raw;
        }

        $value = $output['value'] ?? $raw;
        if (is_string($value)) {
            $text = trim($value);
        } elseif (is_scalar($value)) {
            $text = trim((string) $value);
        } else {
            $text = $raw !== '' ? $raw : trim((string) json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        // Compatibility: strip legacy transport markers if model leaked them (single-output hooks only).
        $text = (string) preg_replace('/^\s*\[START[^\]]*\]\s*/imu', '', $text);
        $text = (string) preg_replace('/\s*\[END[^\]]*\]\s*$/imu', '', $text);

        return trim($text);
    }

    /**
     * Writing hooks always enter SystemAiClient when bound.
     * Mode (legacy|shadow|remote) is owned by DefaultSystemAiClient — not here.
     * via_system_ai short-circuits re-entry from ArticleContentGenerateCapabilityHandler.
     *
     * @param  array<string, mixed>  $contextExtras
     */
    private function shouldExecuteViaSystemAi(string $hookKey, array $contextExtras): bool
    {
        if (! empty($contextExtras['via_system_ai'])) {
            return false;
        }

        if (! ArticleContentGenerationHooks::matches($hookKey)) {
            return false;
        }

        if (! interface_exists(\App\System\Ai\Contracts\SystemAiClient::class)) {
            return false;
        }

        if (! function_exists('app') || ! app()->bound(\App\System\Ai\Contracts\SystemAiClient::class)) {
            // Boot / isolated unit fixtures without System package — stay local.
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $contextExtras
     * @param  array<string, mixed>  $previousOutputs
     * @return array<string, mixed>
     */
    private function executeWritingViaSystemAi(
        SeoPrompt $prompt,
        array $variables,
        array $contextExtras,
        array $previousOutputs,
        string $effectiveHookKey,
        string $effectiveVersion,
    ): array {
        $capability = \Omnichannel\Addons\AiPrompt\System\ArticleContentGenerateCapabilityHandler::KEY;
        $idempotency = isset($contextExtras['idempotency_key'])
            ? trim((string) $contextExtras['idempotency_key'])
            : null;
        if ($idempotency === '') {
            $idempotency = null;
        }

        $request = new \App\System\Ai\Dto\AiExecutionRequest(
            capability: $capability,
            input: [
                'prompt_id' => (int) $prompt->id,
                'variables' => $variables,
                'context_extras' => $contextExtras,
                'previous_outputs' => $previousOutputs,
                'hook_key' => $effectiveHookKey,
                'hook_version' => $effectiveVersion,
            ],
            context: [
                'allow_domain_side_effects' => true,
                'stage' => 'writing',
                'correlation' => [
                    'content_project_id' => isset($contextExtras['project_id']) ? (int) $contextExtras['project_id'] : null,
                    'project_item_id' => isset($contextExtras['project_task_id'])
                        ? (int) $contextExtras['project_task_id']
                        : (isset($contextExtras['task_id']) ? (int) $contextExtras['task_id'] : null),
                    'article_id' => isset($contextExtras['article_id']) ? (int) $contextExtras['article_id'] : null,
                    'run_id' => isset($contextExtras['project_run_id'])
                        ? (int) $contextExtras['project_run_id']
                        : (isset($contextExtras['run_id']) ? (int) $contextExtras['run_id'] : null),
                    'stage' => 'writing',
                    'node_id' => $contextExtras['node_id'] ?? null,
                    'canonical_prompt_key' => $effectiveHookKey,
                    'retry_attempt' => isset($contextExtras['attempt']) ? (int) $contextExtras['attempt'] : null,
                    'correlation_id' => $contextExtras['correlation_id'] ?? null,
                ],
            ],
            requirements: [
                'structured_output' => false,
            ],
            correlation: [
                'content_project_id' => isset($contextExtras['project_id']) ? (int) $contextExtras['project_id'] : null,
                'project_item_id' => isset($contextExtras['project_task_id'])
                    ? (int) $contextExtras['project_task_id']
                    : (isset($contextExtras['task_id']) ? (int) $contextExtras['task_id'] : null),
                'article_id' => isset($contextExtras['article_id']) ? (int) $contextExtras['article_id'] : null,
                'run_id' => isset($contextExtras['project_run_id'])
                    ? (int) $contextExtras['project_run_id']
                    : (isset($contextExtras['run_id']) ? (int) $contextExtras['run_id'] : null),
                'stage' => 'writing',
                'node_id' => $contextExtras['node_id'] ?? null,
                'canonical_prompt_key' => $effectiveHookKey,
                'retry_attempt' => isset($contextExtras['attempt']) ? (int) $contextExtras['attempt'] : null,
                'correlation_id' => $contextExtras['correlation_id'] ?? null,
            ],
            idempotencyKey: $idempotency,
        );

        $result = app(\App\System\Ai\Contracts\SystemAiClient::class)->execute($request);
        if ($result->status === 'failed') {
            throw new \Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException(
                'Writing generation failed: '.trim((string) ($result->errorMessage ?? 'System AI execution failed')),
            );
        }

        $output = $result->output;
        if (! is_array($output) || $output === []) {
            throw new \Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException(
                'Writing generation failed: empty System AI output.',
            );
        }

        $output['execution_source'] = (string) ($output['execution_source'] ?? 'system_ai');
        $output['system_ai_execution_id'] = $result->id;
        $output['system_ai_capability'] = $capability;

        return $output;
    }
}
