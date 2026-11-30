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

        $bundleHashes = [
            $outlineStep['version']['content_sha256'],
            $vocabularyStep['version']['content_sha256'],
            $writingStep['version']['content_sha256'],
            hash('sha256', (string) $articleContract['text']),
        ];

        return [
            'schema_version' => '1.0',
            'execution_mode' => 'paid_single',
            'scope' => [
                'account_owner_id' => $context->accountOwnerId(),
                'site_id' => $context->effectiveSiteId(),
                'requested_content_type' => $normalizedContentType,
            ],
            'pipeline_order' => ['outline', 'vocabulary', 'paid_writing'],
            'steps' => [
                'outline' => $outlineStep,
                'vocabulary' => $vocabularyStep,
                'paid_writing' => $writingStep,
            ],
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
                'internal_vocabulary_source' => 'SEO-OPS assembles internal vocabulary from site and article business data; it is returned as project.object_item / article.single internal_vocabulary.',
                'internal_vocabulary_in_prompt' => false,
                'when_sufficient' => 'internal_vocabulary.sufficient=true: the internal Generator skips the AI Vocabulary step. Use internal_vocabulary.markdown as the vocabulary; do not run the Vocabulary prompt.',
                'when_not_sufficient' => 'Run the Vocabulary prompt (prompt.step_input step=vocabulary). SEO-OPS merges your Discovery output with the internal vocabulary exactly like the Generator (prompt.step_input step=paid_writing returns vocabulary.final_markdown; article.result_write applies the same merge).',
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
                'faq' => 'Follow the active prompts: the Outline plans no FAQ questions or answers (only an FAQ slot heading when the input requests one); Paid Writing writes no FAQ questions or answers and outputs [omi_faq] only at an assigned FAQ position. FAQ content is managed by SEO-OPS.',
                'metadata' => 'When the Paid Writing prompt asks for "Meta description:" / "SEO title:" lines before the body, keep them at the top of article_body; SEO-OPS parses them into separate fields.',
            ],
            'output_contracts' => [
                'markdown_article' => [
                    'contracts' => $articleContract['contracts'],
                    'text' => $articleContract['text'],
                ],
            ],
            'result_submission_rules' => [
                'required_artifacts' => ['outline', 'vocabulary', 'article_body'],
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
                'steps' => [
                    'outline' => $outlineStep['version'],
                    'vocabulary' => $vocabularyStep['version'],
                    'paid_writing' => $writingStep['version'],
                ],
            ],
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
