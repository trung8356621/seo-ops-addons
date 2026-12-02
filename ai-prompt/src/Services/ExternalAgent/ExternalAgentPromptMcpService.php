<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentPromptMcpProvider;
use App\Api\ExternalAgent\ExternalAgentContext;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Contracts\PromptOutputContractCatalog;
use Omnichannel\Addons\AiPrompt\PromptHooks\Contracts\PromptOutputContractResolver;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookEditorCatalog;
use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\PromptBindingResolver;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\Content\Services\ArticleWritingExecutionService;
use Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator;

/**
 * Single Source of Truth resolver for External Agent Prompt MCP (`prompt.get`).
 *
 * Reads live prompts from Settings hook bindings (PromptBindingResolver -> SeoPrompt),
 * hook specs from PromptHookEditorCatalog, output contracts from PromptOutputContractResolver,
 * and length/density/tone rules from SeoPromptSettingsService + ArticleGenerationLengthValidator.
 * Never hardcodes prompt copies or invents a parallel prompt registry.
 */
final class ExternalAgentPromptMcpService implements ExternalAgentPromptMcpProvider
{
    public const OUTLINE_HOOK = ArticleOutlineVocabularySplitExecutor::OUTLINE_STRUCTURE_HOOK;

    public const VOCABULARY_HOOK = ArticleOutlineVocabularySplitExecutor::VOCABULARY_HOOK;

    public const WRITING_HOOK = ArticleWritingExecutionService::HOOK_KEY;

    public function __construct(
        private readonly PromptBindingResolver $promptBindingResolver,
        private readonly PromptHookEditorCatalog $hookCatalog,
        private readonly SeoPromptSettingsService $promptSettings,
        private readonly ArticleGenerationLengthValidator $lengthValidator,
        private ?PromptOutputContractResolver $contractResolver = null,
    ) {}

    private function contracts(): PromptOutputContractResolver
    {
        return $this->contractResolver ??= new PromptOutputContractResolver(
            new PromptOutputContractCatalog(PromptOutputContractCatalog::defaultDirectory()),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getPromptBundle(ExternalAgentContext $context, ?string $contentType = null): array
    {
        $outlinePrompt = $this->promptBindingResolver->resolveSettingsHook(self::OUTLINE_HOOK);
        $vocabularyPrompt = $this->promptBindingResolver->resolveSettingsHook(self::VOCABULARY_HOOK);
        $writingPrompt = $this->promptBindingResolver->resolveSettingsHook(self::WRITING_HOOK);

        $outlineStep = $this->buildStepPayload('outline', 1, self::OUTLINE_HOOK, $outlinePrompt);
        $vocabularyStep = $this->buildStepPayload('vocabulary', 2, self::VOCABULARY_HOOK, $vocabularyPrompt);
        $writingStep = $this->buildStepPayload('paid_writing', 3, self::WRITING_HOOK, $writingPrompt);

        $articleContract = $this->contracts()->resolve('markdown.article');
        $defaultVars = $this->promptSettings->promptVariables('article');
        $productVars = $this->promptSettings->promptVariables('product');

        $defaultLength = $this->promptSettings->resolveArticleLengthTarget('article');
        $productLength = $this->promptSettings->resolveArticleLengthTarget('product');

        $normalizedContentType = $contentType !== null ? strtolower(trim($contentType)) : null;

        $specialized = $this->specializedBundle();

        $bundleHashes = [
            $outlineStep['version']['content_sha256'],
            $vocabularyStep['version']['content_sha256'],
            $writingStep['version']['content_sha256'],
            hash('sha256', (string) $articleContract['text']),
        ];
        // Specialized prompts + the configuration that activates them are part of the bundle identity,
        // so an agent never mixes prompt / workflow versions inside one generation.
        if ($specialized !== null) {
            $bundleHashes[] = (string) $specialized['config_sha256'];
        }

        $steps = [
            'outline' => $outlineStep,
            'vocabulary' => $vocabularyStep,
            'paid_writing' => $writingStep,
        ];
        $pipelineOrder = ['outline', 'vocabulary', 'paid_writing'];
        foreach ($specialized['steps'] ?? [] as $feature => $step) {
            if (($step['required_by_workflow'] ?? false) === true) {
                $steps[$feature] = $step;
                $pipelineOrder[] = $feature;
            }
        }

        return [
            'schema_version' => '1.0',
            'execution_mode' => 'paid_single',
            'scope' => [
                'account_owner_id' => $context->accountOwnerId(),
                'site_id' => $context->effectiveSiteId(),
                'requested_content_type' => $normalizedContentType,
            ],
            'pipeline_order' => $pipelineOrder,
            'steps' => $steps,
            'specialized' => $specialized,
            'variable_rules' => [
                'placeholder_syntax' => '{{variable_name}}',
                'substitution_owner' => 'seo_ops',
                'note' => 'Raw prompts keep their {{...}} placeholders. Do not substitute by hand: prompt.step_input returns the exact placeholder values and the compiled prompt for each step, prepared with the same builders as the internal Generator. project.object_item / article.single show the item-level values in variables.<step>.resolved.',
                'global_defaults' => [
                    'language' => $this->promptSettings->getDefaultPromptLanguageSlug(),
                    'tone' => $defaultVars['tone'],
                ],
            ],
            'intermediate_handoff' => $this->intermediateHandoff($vocabularyStep['placeholders'], $writingStep['placeholders']),
            'vocabulary_rules' => [
                'internal_vocabulary_source' => 'SEO-OPS assembles internal vocabulary from site and article business data once per item turn (Task 1B.2). prompt.step_input step=vocabulary (with your outline) returns it in vocabulary.internal_markdown with vocabulary.ai_step_required and vocabulary.gaps; project.object_item / article.single internal_vocabulary is a preview built without Semantic retrieval (one retrieval per Native Generate, at step=vocabulary).',
                'internal_vocabulary_in_prompt' => in_array('internal_vocabulary', $vocabularyStep['placeholders'], true),
                'when_sufficient' => 'vocabulary.ai_step_required=false from prompt.step_input step=vocabulary: the internal Generator skips the AI Vocabulary step. Use vocabulary.internal_markdown as the vocabulary; do not run the Vocabulary prompt.',
                'when_not_sufficient' => 'Run the compiled Vocabulary prompt. Your output only fills the free slots of the assigned groups (vocabulary.gaps); SEO-OPS merges it with the internal vocabulary exactly like the Generator (prompt.step_input step=paid_writing returns vocabulary.final_markdown and supplement_stats; article.result_write applies the same merge).',
                'turn_snapshot' => 'Echo vocabulary.internal_vocabulary_snapshot from step=vocabulary unchanged to step=paid_writing and article.result_write of the same item so the same internal set is reused. Optional; never reuse it for another item or turn.',
            ],
            'placeholder_consistency' => $this->placeholderConsistency([
                'outline' => $outlineStep['placeholders'],
                'vocabulary' => $vocabularyStep['placeholders'],
                'paid_writing' => $writingStep['placeholders'],
            ]),
            'content_type_rules' => [
                'default' => [
                    'applies_to' => ['post', 'article', 'page', 'other_non_product'],
                    'target_words' => $defaultLength,
                    'hard_floor_words' => $this->lengthValidator->hardFloorForTarget($defaultLength),
                    'keyword_density' => $defaultVars['keyword_density'],
                ],
                'product' => [
                    'applies_to' => ['product'],
                    'target_words' => $productLength,
                    'hard_floor_words' => $this->lengthValidator->hardFloorForTarget($productLength),
                    'keyword_density' => $productVars['keyword_density'],
                ],
            ],
            'business_rules' => [
                'free_split_allowed' => false,
                'paid_single_pass' => true,
                'length_validation' => [
                    'unit' => 'words',
                    'minimum_acceptable_ratio' => ArticleGenerationLengthValidator::DEFAULT_MINIMUM_ACCEPTABLE_RATIO,
                    'absolute_minimum_words' => ArticleGenerationLengthValidator::DEFAULT_ABSOLUTE_MINIMUM_WORDS,
                    'warning_code' => ArticleGenerationLengthValidator::WARNING_BELOW_TARGET,
                    'hard_failure_code' => ArticleGenerationLengthValidator::HARD_FAILURE_BELOW_FLOOR,
                ],
                'markers' => [
                    'start_end_task_markers' => 'forbidden_in_direct_outputs',
                    'markdown_code_fence' => 'forbidden',
                    'html_output' => 'forbidden_in_markdown_article_contract',
                    'outline_intro_marker' => '[MỞ BÀI — KHÔNG HEADING]',
                ],
                'heading_and_structure' => [
                    'article_body_h1' => 'forbidden_title_stored_separately',
                    'source_of_structure' => 'steps.outline.raw_prompt defines the outline format; Paid Writing keeps the outline heading text, levels and order (steps.paid_writing.raw_prompt, output_contracts).',
                ],
                'faq' => 'Follow the active prompts: the Outline plans no FAQ questions or answers (only an FAQ slot heading when the input requests one; SEO-OPS adds that request to {{input}} when the workflow requires FAQ). Paid Writing writes no FAQ questions or answers and outputs [omi_faq] only at an assigned FAQ position. FAQ questions/answers are a separate specialized step (article.faq.generate), run only when the item specialized_features.faq.required=true.',
                'specialized_features' => 'Featured Snippet, FAQ and Meta Description are separate AI steps after Paid Writing, required per item by the SEO-OPS workflow (project.object_item / article.single specialized_features). Compile them with prompt.step_input (featured_snippet, then post_snippet) and submit them in article.result_write.specialized. Never generate a step that is not required.',
                'metadata' => 'When the Paid Writing prompt asks for "Meta description:" / "SEO title:" lines before the body, keep them at the top of article_body; SEO-OPS parses them into separate fields.',
                ...((bool) config('specialized-workflow.external_agent_cta_enabled', false) ? [
                    'cta' => 'CTA Automation is the terminal specialized step (after Meta). SEO-OPS plans the placements, sections and allowed shortcodes on the final body and returns them with the compiled prompt in prompt.step_input(step=post_snippet).prompts.cta; you only write the CTA sentences. Never write CTAs into article_body and never choose placements. Submit specialized.cta with plan_sha256; not_applicable only when plan_decision is no_placement or already_applied.',
                ] : []),
            ],
            'output_contracts' => [
                'markdown_article' => [
                    'contracts' => $articleContract['contracts'],
                    'text' => $articleContract['text'],
                ],
            ],
            'result_submission_rules' => [
                'required_artifacts' => ['outline', 'vocabulary', 'article_body'],
                'specialized_artifacts' => 'specialized.{featured_snippet|faq|meta_description} = {status: "completed", output} or {status: "failed", error}; exactly the features with specialized_features.<feature>.required=true. Pass specialized_features_fingerprint from the item read.',
                'artifact_sources' => [
                    'outline' => 'Raw Outline markdown returned by step 1.',
                    'vocabulary' => 'Your Vocabulary output, or internal_vocabulary.markdown when the AI step was not required. SEO-OPS re-applies the internal vocabulary merge on write.',
                    'article_body' => 'Raw Paid Writing markdown returned by step 3.',
                ],
                'normalization' => ['trim', 'strip_markdown_fence', 'no_provider_preamble'],
                'title_handling' => 'Do not include H1 (#) inside article body; keep title separate.',
                'persistence_rule' => 'Final results must be submitted through SEO-OPS validation and persistence pipeline (not direct DB writes).',
            ],
            'versioning' => [
                'bundle_sha256' => hash('sha256', implode(':', $bundleHashes)),
                'steps' => array_merge([
                    'outline' => $outlineStep['version'],
                    'vocabulary' => $vocabularyStep['version'],
                    'paid_writing' => $writingStep['version'],
                ], array_map(static fn (array $step): array => $step['version'], $specialized['steps'] ?? [])),
                'specialized_config_sha256' => $specialized['config_sha256'] ?? null,
            ],
        ];
    }

    /**
     * Specialized steps (Featured Snippet / FAQ / Meta Description): the same prompt resolvers as the
     * internal Generator, plus the workflow configuration that activates them. Null when the Content
     * Project addon is not installed.
     *
     * @return array<string, mixed>|null
     */
    private function specializedBundle(): ?array
    {
        $serviceClass = \Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentSpecializedFeatureService::class;
        if (! class_exists($serviceClass)) {
            return null;
        }
        try {
            $workflow = app($serviceClass)->workflowContext();
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'steps' => [], 'config_sha256' => hash('sha256', 'error')];
        }

        $settings = app(\Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService::class);
        $flags = $workflow['flags'];
        $requests = $workflow['requests'];
        $defs = [
            'featured_snippet' => [
                'hook' => 'article.featured_snippet.generate',
                'prompt_id' => static fn (): ?int => $settings->getFeaturedSnippetPromptId(),
                'enabled' => $flags['featured_snippet_enabled'] ?? false,
                'runtime' => 'prompt_runner',
                'compile_step' => 'featured_snippet',
                'output_contract' => 'Featured Snippet as Markdown or HTML (no code fences).',
            ],
            'faq' => [
                'hook' => 'article.faq.generate',
                // Bound prompt only: getRenewFaqPromptId() may auto-install the default prompt (a write).
                'prompt_id' => static fn (): ?int => $settings->getBoundPromptId('article.faq.generate'),
                'enabled' => $flags['faq_enabled'] ?? false,
                'runtime' => 'prompt_runner',
                'compile_step' => 'post_snippet',
                'output_contract' => 'FAQ_JSON_OUTPUT_CONTRACT_V1: {"faqs":[{"question":"...","answer":"..."}]}, JSON only (SEO-OPS appends this contract to the compiled prompt when the prompt has no schema).',
            ],
            'meta_description' => [
                'hook' => 'article.meta_description_suggestion',
                'prompt_id' => static fn (): ?int => $settings->getArticleMetaDescriptionSuggestionPromptId(),
                'enabled' => $flags['metadata_enabled'] ?? false,
                'runtime' => 'explicit_hook_binding',
                'compile_step' => 'post_snippet',
                'output_contract' => 'One plain-text meta description line, validated by the hook output pipeline (50-320 characters).',
            ],
        ];

        $steps = [];
        $order = 4;
        foreach ($defs as $feature => $def) {
            $promptId = null;
            try {
                $promptId = ($def['prompt_id'])();
            } catch (\Throwable) {
            }
            $prompt = $promptId !== null && $promptId > 0 ? SeoPrompt::query()->find($promptId) : null;
            if ($feature === 'meta_description' && $prompt instanceof SeoPrompt
                && (trim((string) $prompt->hook_key) !== $def['hook']
                    || \Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBinding::tryFromPrompt($prompt) === null)) {
                $prompt = null;
            }
            $raw = $prompt instanceof SeoPrompt ? (string) ($prompt->markdown_content ?? '') : '';
            $requested = (bool) ($requests[$feature]['requested'] ?? false);
            $steps[$feature] = [
                'step' => $feature,
                'order' => $order++,
                'hook_key' => $def['hook'],
                'prompt_id' => $prompt instanceof SeoPrompt ? (int) $prompt->id : null,
                'prompt_name' => $prompt instanceof SeoPrompt ? (string) $prompt->name : null,
                'raw_prompt' => $raw,
                'placeholders' => $this->extractPlaceholders($raw),
                'runtime' => $def['runtime'],
                'compile_with' => 'prompt.step_input(step='.$def['compile_step'].') returns the exact compiled prompt; never substitute by hand.',
                'output_contract' => $def['output_contract'],
                'feature_flag_enabled' => (bool) $def['enabled'],
                'requested_by_workflow' => $requested,
                'required_by_workflow' => (bool) $def['enabled'] && $requested && $prompt instanceof SeoPrompt,
                'per_item_rule' => 'Final decision is per item: project.object_item / article.single specialized_features.'.$feature.'.required.',
                'version' => [
                    'prompt_id' => $prompt instanceof SeoPrompt ? (int) $prompt->id : null,
                    'hook_version' => $prompt instanceof SeoPrompt && $prompt->hook_version !== null ? (string) $prompt->hook_version : null,
                    'content_sha256' => hash('sha256', $raw),
                    'updated_at' => $prompt instanceof SeoPrompt ? $prompt->updated_at?->toIso8601String() : null,
                ],
            ];
        }

        // CTA Automation (External Agent flag; off = bundle / config identity unchanged).
        $specializedOrder = ['featured_snippet', 'faq', 'meta_description'];
        $ctaGeneratorClass = \Omnichannel\Addons\Content\Services\CtaAutomation\CtaTextGenerator::class;
        if ((bool) config('specialized-workflow.external_agent_cta_enabled', false) && class_exists($ctaGeneratorClass)) {
            $ctaGenerator = app($ctaGeneratorClass);
            $ctaPromptId = SeoPrompt::query()->where('hook_key', $ctaGeneratorClass::HOOK_KEY)->orderBy('id')->value('id');
            $ctaActive = config('semantic.enabled') === true;
            $ctaRaw = $ctaGenerator->rawTemplate();
            $steps['cta'] = [
                'step' => 'cta',
                'order' => $order++,
                'hook_key' => $ctaGeneratorClass::HOOK_KEY,
                'prompt_id' => $ctaPromptId !== null ? (int) $ctaPromptId : null,
                'prompt_name' => 'CTA Automation',
                'raw_prompt' => $ctaRaw,
                'placeholders' => ['language', 'tone', 'business_context', 'cta_plan', 'section_contexts'],
                'runtime' => 'versioned_hook_template',
                'compile_with' => 'prompt.step_input(step=post_snippet) returns prompts.cta: the CTA plan SEO-OPS computed on the final body (placements, sections, allowed shortcodes), plan_decision, cta_plan_sha256 and the exact compiled prompt. Never plan or compile by hand.',
                'output_contract' => '{"ctas":[{"placement_id":"…","section_id":"…","text":"…"}]} — JSON only, one entry per planned placement; submit with plan_sha256.',
                'feature_flag_enabled' => true,
                'requested_by_workflow' => $ctaActive,
                'required_by_workflow' => $ctaActive,
                'per_item_rule' => 'Final decision is per item: project.object_item / article.single specialized_features.cta.required; placements per item from prompt.step_input(step=post_snippet).',
                'version' => [
                    'prompt_id' => $ctaPromptId !== null ? (int) $ctaPromptId : null,
                    'hook_version' => '0.1.0',
                    'content_sha256' => $ctaGenerator->templateSha256(),
                    'updated_at' => null,
                ],
            ];
            $specializedOrder[] = 'cta';
        }

        $config = [
            'source' => $workflow['source'],
            'workflow_id' => $workflow['workflow_id'],
            'flow_data_hash' => $workflow['flow_data_hash'],
            'flags' => $flags,
            'steps' => array_map(static fn (array $s): array => [$s['prompt_id'], $s['version']['content_sha256'], $s['version']['hook_version'], $s['required_by_workflow']], $steps),
        ];

        return [
            'workflow' => [
                'source' => $workflow['source'],
                'workflow_id' => $workflow['workflow_id'],
                'flow_data_hash' => $workflow['flow_data_hash'],
                'flags' => $flags,
            ],
            'order' => $specializedOrder,
            'steps' => $steps,
            'config_sha256' => hash('sha256', (string) json_encode($config)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStepPayload(string $stepKey, int $order, string $hookKey, SeoPrompt $prompt): array
    {
        $rawMarkdown = (string) ($prompt->markdown_content ?? '');
        $placeholders = $this->extractPlaceholders($rawMarkdown);

        $hookSpec = $this->resolveHookSpec($hookKey);

        return [
            'step' => $stepKey,
            'order' => $order,
            'hook_key' => $hookKey,
            'prompt_name' => (string) $prompt->name,
            'raw_prompt' => $rawMarkdown,
            'placeholders' => $placeholders,
            'declared_variables' => is_array($prompt->variables) ? $prompt->variables : [],
            'input_schema' => $hookSpec['input_schema'],
            'output_schema' => $hookSpec['output_schema'],
            'output_format' => $hookSpec['output_format'],
            'source_type_rules' => $hookSpec['source_type_rules'],
            'version' => [
                'prompt_id' => (int) $prompt->id,
                'hook_version' => $hookSpec['version'],
                'content_sha256' => hash('sha256', $rawMarkdown),
                'updated_at' => $prompt->updated_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * Handoff derived from the ACTIVE raw prompts (never references a placeholder the prompt lacks).
     *
     * @param  list<string>  $vocabularyPlaceholders
     * @param  list<string>  $writingPlaceholders
     * @return array<string, array<string, mixed>>
     */
    private function intermediateHandoff(array $vocabularyPlaceholders, array $writingPlaceholders): array
    {
        $outlineInVocabulary = in_array('outline', $vocabularyPlaceholders, true);

        return [
            'outline_to_vocabulary' => [
                'source_step' => 'outline',
                'target_step' => 'vocabulary',
                'target_variable' => $outlineInVocabulary ? 'outline' : null,
                'outline_referenced_by_prompt' => $outlineInVocabulary,
                'rule' => $outlineInVocabulary
                    ? 'Pass the raw Outline markdown from step 1 into {{outline}}; prompt.step_input(step=vocabulary, outline) returns the exact values.'
                    : 'The active Vocabulary prompt does not reference the outline. Its {{input}} is the same canonical item input as the Outline step (identical to the internal Generator). Use prompt.step_input(step=vocabulary, outline) for the exact values.',
            ],
            'outline_and_vocabulary_to_paid_writing' => [
                'source_steps' => ['outline', 'vocabulary'],
                'target_step' => 'paid_writing',
                'target_variable' => in_array('input', $writingPlaceholders, true) ? 'input' : null,
                'rule' => '{{input}} is the writing source formatted by SEO-OPS (ArticleWritingInputFormatter): Loại đầu vào, Quy tắc nguồn, Tiêu đề, Từ khóa chính, Mô tả bổ sung (only if present) and Nội dung đầu vào = the Outline and the FINAL vocabulary inside START/END task markers. Do not assemble it yourself: call prompt.step_input(step=paid_writing, outline, vocabulary) and use variables.input or compiled_prompt.',
            ],
        ];
    }

    /**
     * @param  array<string, list<string>>  $placeholders
     * @return array<string, mixed>
     */
    private function placeholderConsistency(array $placeholders): array
    {
        $issues = [];
        if (! in_array('input', $placeholders['paid_writing'] ?? [], true)) {
            $issues[] = 'paid_writing raw prompt has no {{input}} to receive the outline/vocabulary source.';
        }

        return [
            'placeholders' => $placeholders,
            'item_resolved' => [
                'outline' => array_values($placeholders['outline'] ?? []),
                'vocabulary' => array_values(array_diff($placeholders['vocabulary'] ?? [], ['outline'])),
                'paid_writing' => array_values(array_diff($placeholders['paid_writing'] ?? [], ['input'])),
            ],
            'from_intermediate' => [
                'vocabulary' => array_values(array_intersect(['outline'], $placeholders['vocabulary'] ?? [])),
                'paid_writing' => array_values(array_intersect(['input'], $placeholders['paid_writing'] ?? [])),
            ],
            'ok' => $issues === [],
            'issues' => $issues,
        ];
    }

    /**
     * @return list<string>
     */
    private function extractPlaceholders(string $markdown): array
    {
        if (preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', $markdown, $matches) < 1) {
            return [];
        }

        $vars = array_values(array_unique(array_map(
            static fn (string $v): string => trim($v),
            $matches[1],
        )));
        sort($vars);

        return $vars;
    }

    /**
     * @return array{
     *   version: ?string,
     *   input_schema: array<string, mixed>,
     *   output_schema: array<string, mixed>,
     *   output_format: list<string>,
     *   source_type_rules: array<string, mixed>
     * }
     */
    private function resolveHookSpec(string $hookKey): array
    {
        try {
            $definition = $this->hookCatalog->latestPinnedOrFail($hookKey);
            $fields = [];
            foreach ($definition->inputSchema->fields as $fieldKey => $field) {
                $fields[$fieldKey] = [
                    'type' => $field->type,
                    'required' => $field->required,
                    'nullable' => $field->nullable,
                ];
            }

            return [
                'version' => $definition->version,
                'input_schema' => $fields,
                'output_schema' => [
                    'type' => $definition->outputSchema->type,
                    'normalize' => $definition->outputSchema->normalize,
                    'validation' => $definition->outputSchema->validation,
                ],
                'output_format' => $definition->presentation->outputFormat ?? [],
                'source_type_rules' => is_array($definition->metadata['source_type_rules'] ?? null)
                    ? $definition->metadata['source_type_rules']
                    : [],
            ];
        } catch (\Throwable) {
            return [
                'version' => null,
                'input_schema' => [],
                'output_schema' => [],
                'output_format' => [],
                'source_type_rules' => [],
            ];
        }
    }
}
