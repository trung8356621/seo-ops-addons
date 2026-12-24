<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Models\Site;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoTask;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBinding;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExplicitBindingExecutor;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookRuntimeEngine;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaAutomationService;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaTextGenerator;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;
use Omnichannel\Addons\Content\Services\ArticleFeaturedSnippetGeneratorService;
use Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleFaqWorkflowIntegration;
use Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleFeaturedSnippetWorkflowIntegration;
use Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleMetadataWorkflowIntegration;
use Omnichannel\Addons\Content\Services\SpecializedWorkflow\SpecializedWorkflowFeatureFlags;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionSnapshotBuilder;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use RuntimeException;

/**
 * External Agent ↔ specialized workflow steps (Featured Snippet, FAQ, Meta Description).
 *
 * SEO-OPS keeps owning configuration, prompts, context, validation and persistence; the External Agent
 * only replaces the AI inference. Everything here reuses the internal Generator's pieces:
 *  - activation: Publish workflow (SeoCreateArticleSettingsService::getPublishArticleTaskId) →
 *    WorkflowExecutionSnapshotBuilder::specializedFeatureRequests() + SpecializedWorkflowFeatureFlags
 *    + the integrations' own decisions (ArticleFaqWorkflowIntegration::decide …) — the same gates
 *    ArticleWritingExecutionService applies after a successful body persist;
 *  - context: a TRANSIENT SeoArticle built from the not-yet-persisted body (PromptTestPublishService::
 *    previewPublishedArticle — side-effect free) fed to the generators' own variable builders;
 *  - compile: PromptRunnerService::compileForExecution (FS, FAQ — legacy runtime on production) and
 *    PromptHookExplicitBindingExecutor::previewCompiled (Meta — explicit hook binding);
 *  - output: ArticleFeaturedSnippetGeneratorService::convertOutputToEditorHtml, ArticleFaqResultNormalizer,
 *    the meta hook's own output pipeline;
 *  - persistence: ArticleFeaturedSnippetWorkflowIntegration::applySnippetHtml,
 *    ArticleFaqWorkflowIntegration::applyExternalResult / applyWithoutGeneration,
 *    ArticleMetadataWorkflowIntegration::persistMetaDescription.
 * Never calls a Model API.
 */
final class ExternalAgentSpecializedFeatureService
{
    public const FEATURED_SNIPPET = 'featured_snippet';

    public const FAQ = 'faq';

    public const META_DESCRIPTION = 'meta_description';

    /** Internal Generator order (ArticleWritingExecutionService: FS → FAQ → Meta). */
    public const ORDER = [self::FEATURED_SNIPPET, self::FAQ, self::META_DESCRIPTION];

    /** CTA Automation (terminal step after Meta, like ArticleWritingExecutionService::attachGeneratedCtas). */
    public const CTA = 'cta';

    public const HOOKS = [
        self::FEATURED_SNIPPET => 'article.featured_snippet.generate',
        self::FAQ => 'article.faq.generate',
        self::META_DESCRIPTION => 'article.meta_description_suggestion',
        self::CTA => 'article.cta.generate',
    ];

    /** CTA outcome when the backend confirmed there is nothing to insert (no placement / already applied). */
    public const STATUS_NOT_APPLICABLE = 'not_applicable';

    /** prompt.step_input steps owned by this service. */
    public const STEP_FEATURED_SNIPPET = 'featured_snippet';

    public const STEP_POST_SNIPPET = 'post_snippet';

    /** Feature decision when the step does not need the agent (mirrors the internal outcome). */
    public const DECISION_GENERATE = 'generate';

    public const DECISION_NOT_REQUESTED = 'not_requested';

    public const DECISION_MATERIALIZE_EXISTING = 'materialize_existing';

    public const DECISION_LEGACY = 'legacy';

    public const DECISION_PROMPT_NOT_BOUND = 'prompt_not_bound';

    /** Meta Description already exists: protected, the specialized Meta step is not run. */
    public const DECISION_PROTECTED_EXISTING = MetaDescriptionOwnership::DECISION_PROTECTED_EXISTING;

    /** Article meta: specialized steps a request already persisted (partial-write recovery). */
    public const STEPS_META = 'external_agent_last_request_steps';

    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly WorkflowExecutionSnapshotBuilder $snapshotBuilder,
        private readonly SeoCreateArticleSettingsService $settings,
    ) {}

    // Heavy collaborators (AI-capable generators / hook runtime) are resolved lazily: a read whose
    // features are all disabled never builds them, and nothing here ever calls their AI methods.
    private function publishService(): PromptTestPublishService
    {
        return app(PromptTestPublishService::class);
    }

    private function promptRunner(): PromptRunnerService
    {
        return app(PromptRunnerService::class);
    }

    private function contentFaq(): ArticleContentFaqService
    {
        return app(ArticleContentFaqService::class);
    }

    private function fsGenerator(): ArticleFeaturedSnippetGeneratorService
    {
        return app(ArticleFeaturedSnippetGeneratorService::class);
    }

    private function faqGenerator(): ArticleFaqGeneratorService
    {
        return app(ArticleFaqGeneratorService::class);
    }

    private function fsIntegration(): ArticleFeaturedSnippetWorkflowIntegration
    {
        return app(ArticleFeaturedSnippetWorkflowIntegration::class);
    }

    private function faqIntegration(): ArticleFaqWorkflowIntegration
    {
        return app(ArticleFaqWorkflowIntegration::class);
    }

    private function metaIntegration(): ArticleMetadataWorkflowIntegration
    {
        return app(ArticleMetadataWorkflowIntegration::class);
    }

    // ---------------------------------------------------------------------------------------------
    // Activation
    // ---------------------------------------------------------------------------------------------

    /**
     * Workflow-level request map + config identity (no item context). Used by prompt.get.
     *
     * @return array{source: string, workflow_id: ?int, flow_data_hash: ?string, requests: array<string, mixed>, flags: array<string, bool>}
     */
    public function workflowContext(): array
    {
        $flags = [
            'requests_enabled' => $this->flags->requestsEnabled(),
            'faq_enabled' => $this->flags->faqEnabled(),
            'featured_snippet_enabled' => $this->flags->featuredSnippetEnabled(),
            'metadata_enabled' => $this->flags->metadataEnabled(),
        ];
        $workflow = null;
        try {
            $workflowId = $this->settings->getPublishArticleTaskId();
            $workflow = $workflowId !== null && $workflowId > 0 ? SeoTask::query()->find($workflowId) : null;
        } catch (\Throwable) {
            $workflow = null;
        }
        if (! $workflow instanceof SeoTask) {
            return ['source' => 'no_publish_workflow', 'workflow_id' => null, 'flow_data_hash' => null, 'requests' => [], 'flags' => $flags];
        }
        $snapshot = $this->snapshotBuilder->fromTask($workflow);
        // CreateArticlesFromTaskService stamps specialized_features only when requests are enabled.
        $requests = $flags['requests_enabled'] ? $snapshot->specializedFeatureRequests() : [];

        return [
            'source' => 'workflow_graph',
            'workflow_id' => (int) $workflow->getKey(),
            'flow_data_hash' => $snapshot->flowDataHash,
            'requests' => $requests,
            'flags' => $flags,
        ];
    }

    /**
     * specialized_features for one item. $task = the Content Project Task (Bulk item, or the Task that
     * owns the Article for Single Regenerate). Without a Task the internal path is the Editor
     * regenerate, which runs no specialized step.
     *
     * @return array<string, mixed>
     */
    public function resolve(?SeoProjectTask $task, ?SeoArticle $article): array
    {
        $workflow = $this->workflowContext();
        $source = $task instanceof SeoProjectTask ? $workflow['source'] : 'no_content_project_task';
        $requests = $task instanceof SeoProjectTask ? $workflow['requests'] : [];

        $order = $this->order();
        $features = [];
        foreach ($order as $feature) {
            $features[$feature] = $this->resolveFeature($feature, $requests, $article);
        }

        $descriptor = [
            'source' => $source,
            'workflow_id' => $workflow['workflow_id'],
            'flow_data_hash' => $workflow['flow_data_hash'],
            'order' => $order,
            'requests' => $requests,
            'features' => $features,
            'any_required' => in_array(true, array_column($features, 'required'), true),
        ];
        $descriptor['fingerprint'] = $this->fingerprint($descriptor, $workflow['flags']);

        return $descriptor;
    }

    /**
     * Public view (project.object_item / article.single): no internal request map.
     *
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>
     */
    public function publicView(array $descriptor): array
    {
        $view = [
            'source' => $descriptor['source'],
            'workflow_id' => $descriptor['workflow_id'],
            'flow_data_hash' => $descriptor['flow_data_hash'],
            'fingerprint' => $descriptor['fingerprint'],
            'any_required' => $descriptor['any_required'],
            'order' => $descriptor['order'],
        ];
        $order = (array) $descriptor['order'];
        foreach ($order as $feature) {
            $view[$feature] = $descriptor['features'][$feature];
        }
        $withCta = in_array(self::CTA, $order, true);
        $view['instructions'] = $descriptor['any_required']
            ? ($withCta
                ? 'After paid_writing: call prompt.step_input(step=featured_snippet) when featured_snippet.required, then prompt.step_input(step=post_snippet) when faq.required, meta_description.required or cta.required; run each compiled prompt and submit every required result in article.result_write.specialized (status completed + output, or status failed + error). CTA: follow prompts.cta.plan_decision — "generate": run prompts.cta.compiled_prompt and submit {status: completed, output, plan_sha256}; "no_placement" / "already_applied": submit {status: not_applicable} without calling a model; "semantic_unavailable": submit {status: failed, error}. Do not generate steps that are not required.'
                : 'After paid_writing: call prompt.step_input(step=featured_snippet) when featured_snippet.required, then prompt.step_input(step=post_snippet) when faq.required or meta_description.required; run each compiled prompt and submit every required result in article.result_write.specialized (status completed + output, or status failed + error). Do not generate steps that are not required.')
            : 'No specialized step is required for this item: do not generate FAQ, Featured Snippet or Meta Description; omit article.result_write.specialized.';

        return $view;
    }

    /**
     * @param  array<string, mixed>  $requests
     * @return array<string, mixed>
     */
    private function resolveFeature(string $feature, array $requests, ?SeoArticle $article): array
    {
        $hook = self::HOOKS[$feature];
        $entry = ['required' => false, 'decision' => self::DECISION_NOT_REQUESTED, 'hook_key' => $hook, 'prompt_id' => null, 'prompt_content_sha256' => null, 'reason' => null];

        if ($feature === self::CTA) {
            // Same activation as the internal CTA terminal (semantic service on; not a Workflow node).
            if (config('semantic.enabled') !== true) {
                $entry['reason'] = 'Semantic service is disabled: the internal CTA terminal is skipped too.';

                return $entry;
            }
            $entry['required'] = true;
            $entry['decision'] = self::DECISION_GENERATE;
            $entry['prompt_id'] = $this->ctaHistoryPromptId();
            $entry['prompt_content_sha256'] = app(CtaTextGenerator::class)->templateSha256();
            $entry['reason'] = 'SEO-OPS plans CTA placements on the final body in prompt.step_input(step=post_snippet); the agent only writes the CTA sentences.';

            return $entry;
        }

        if ($feature === self::FEATURED_SNIPPET) {
            if (! $this->flags->featuredSnippetEnabled() || ! $this->fsIntegration()->isRequested($requests)) {
                return $entry;
            }
            $prompt = $this->safePrompt(fn () => $this->fsGenerator()->resolvePromptForCompile());

            return $this->requiredOrUnbound($entry, $prompt, 'featured_snippet prompt is not configured (internal step would fail).');
        }

        if ($feature === self::FAQ) {
            $decision = $this->flags->faqEnabled()
                ? $this->faqIntegration()->decide($article ?? new SeoArticle, $requests)
                : ArticleFaqWorkflowIntegration::DECISION_LEGACY;
            if ($decision !== ArticleFaqWorkflowIntegration::DECISION_GENERATE) {
                $entry['decision'] = $decision;
                if ($decision === ArticleFaqWorkflowIntegration::DECISION_MATERIALIZE_EXISTING) {
                    $entry['reason'] = 'Article already holds FAQ data: SEO-OPS only materializes the FAQ slot (no AI step).';
                }

                return $entry;
            }
            $prompt = $this->safePrompt(fn () => $this->faqGenerator()->resolvePromptForCompile());

            return $this->requiredOrUnbound($entry, $prompt, 'No prompt is bound to article.faq.generate. (The internal Generator would auto-install the default FAQ prompt on its first run; SEO-OPS read tools never write, so bind the FAQ prompt in Settings.)');
        }

        if (! $this->flags->metadataEnabled() || ! $this->metaIntegration()->isMetaDescriptionRequested($requests)) {
            return $entry;
        }
        // Same decision as the internal Generator (ArticleMetadataWorkflowIntegration::applyMetaDescription):
        // an existing Meta Description is protected, so the step is not required (no inference).
        if ($this->metaIntegration()->decideMetaDescription($article, $requests) === self::DECISION_PROTECTED_EXISTING) {
            $entry['decision'] = self::DECISION_PROTECTED_EXISTING;
            $entry['reason'] = 'Article already has a Meta Description: it stays protected, so SEO-OPS does not run the Meta Description step.';

            return $entry;
        }
        $prompt = $this->metaIntegration()->resolveMetaDescriptionPrompt();
        if ($prompt instanceof SeoPrompt) {
            try {
                $binding = PromptHookBinding::tryFromPrompt($prompt);
            } catch (\Throwable) {
                $binding = null;
            }
            if ($binding === null) {
                // Internal hook runner throws on a broken binding -> the step ends "failed".
                $entry = $this->requiredOrUnbound($entry, null, 'Meta description prompt has no valid hook binding (internal step fails).');
                $entry['auto_outcome'] = 'failed';

                return $entry;
            }
        }

        return $this->requiredOrUnbound($entry, $prompt, 'Meta description prompt is not bound to article.meta_description_suggestion (internal step is a no-op).');
    }

    /** @param array<string, mixed> $entry @return array<string, mixed> */
    private function requiredOrUnbound(array $entry, ?SeoPrompt $prompt, string $reason): array
    {
        if (! $prompt instanceof SeoPrompt) {
            $entry['decision'] = self::DECISION_PROMPT_NOT_BOUND;
            $entry['reason'] = $reason;

            return $entry;
        }
        $entry['required'] = true;
        $entry['decision'] = self::DECISION_GENERATE;
        $entry['prompt_id'] = (int) $prompt->id;
        $entry['prompt_content_sha256'] = hash('sha256', (string) ($prompt->markdown_content ?? ''));

        return $entry;
    }

    /**
     * Feature order of new descriptors: ORDER, plus "cta" last when the External Agent CTA flag is on
     * (internal order: FS → FAQ → Meta → CTA terminal).
     *
     * @return list<string>
     */
    public function order(): array
    {
        return $this->flags->externalAgentCtaEnabled() ? [...self::ORDER, self::CTA] : self::ORDER;
    }

    /** CTA AI History parent (Prompt "CTA Automation", hook article.cta.generate). Read-only lookup. */
    private function ctaHistoryPromptId(): ?int
    {
        $id = SeoPrompt::query()->where('hook_key', CtaTextGenerator::HOOK_KEY)->orderBy('id')->value('id');

        return $id !== null && (int) $id > 0 ? (int) $id : null;
    }

    private function ctaService(): CtaAutomationService
    {
        return app(CtaAutomationService::class);
    }

    private function safePrompt(callable $resolve): ?SeoPrompt
    {
        try {
            $prompt = $resolve();
        } catch (\Throwable) {
            return null;
        }

        return $prompt instanceof SeoPrompt ? $prompt : null;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     * @param  array<string, bool>  $flags
     */
    private function fingerprint(array $descriptor, array $flags): string
    {
        // Iterates the descriptor's own order: with the CTA flag off it is exactly ORDER, so the
        // fingerprint stays byte-identical to the pre-CTA contract.
        $features = [];
        foreach ((array) ($descriptor['order'] ?? self::ORDER) as $feature) {
            $f = $descriptor['features'][$feature];
            $features[$feature] = [$f['required'], $f['decision'], $f['prompt_id'], $f['prompt_content_sha256']];
        }

        return hash('sha256', (string) json_encode([
            $descriptor['source'],
            $descriptor['workflow_id'],
            $descriptor['flow_data_hash'],
            $flags,
            $features,
        ]));
    }

    // ---------------------------------------------------------------------------------------------
    // Compile (prompt.step_input) — read-only
    // ---------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $base  ExternalAgentGenerationInputService::forTask()/forArticle()
     * @param  array<string, mixed>  $descriptor  resolve()
     * @param  array<string, mixed>  $args  step_input arguments (article_body, featured_snippet)
     * @return array<string, mixed>
     */
    public function stepInput(string $step, array $base, ?SeoProjectTask $task, ?SeoArticle $article, array $descriptor, array $args): array
    {
        $features = $descriptor['features'];
        $articleBody = isset($args['article_body']) && is_string($args['article_body']) ? trim($args['article_body']) : '';
        if ($articleBody === '') {
            throw new InvalidArgumentException("step={$step} requires article_body (the raw Paid Writing markdown from step 3).");
        }
        $transient = $this->transientArticle($base, $task, $article, $articleBody, $descriptor);

        if ($step === self::STEP_FEATURED_SNIPPET) {
            if (! $features[self::FEATURED_SNIPPET]['required']) {
                throw new InvalidArgumentException('featured_snippet is not required for this item (specialized_features.featured_snippet.required=false); do not generate it.');
            }

            return ['step' => $step, 'mutated' => false, 'prompts' => [
                self::FEATURED_SNIPPET => $this->compileFeaturedSnippet($transient, $args),
            ]];
        }

        $ctaRequired = (bool) ($features[self::CTA]['required'] ?? false);
        if (! $features[self::FAQ]['required'] && ! $features[self::META_DESCRIPTION]['required'] && ! $ctaRequired) {
            throw new InvalidArgumentException('Neither faq nor meta_description is required for this item; do not call step=post_snippet.');
        }
        $withSnippet = $this->bodyWithSnippet($transient, $features, $args);
        $prompts = [];
        if ($features[self::FAQ]['required']) {
            $prompts[self::FAQ] = $this->compileFaq($withSnippet, $args, $base);
        }
        if ($features[self::META_DESCRIPTION]['required']) {
            $metaArticle = (clone $withSnippet)->forceFill([
                'body' => $this->bodyAfterFaqDecision((string) $withSnippet->body, $features[self::FAQ]),
            ]);
            $prompts[self::META_DESCRIPTION] = $this->compileMeta($metaArticle, $base, $args);
        }
        if ($ctaRequired) {
            $prompts[self::CTA] = $this->compileCta($this->ctaPlanningArticle($withSnippet, $features), $args);
        }

        return ['step' => $step, 'mutated' => false, 'prompts' => $prompts];
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function compileFeaturedSnippet(SeoArticle $transient, array $args): array
    {
        $prompt = $this->fsGenerator()->resolvePromptForCompile();
        try {
            $vars = $this->fsGenerator()->buildPromptVariables($transient);
        } catch (InvalidArgumentException $e) {
            // Internal generate() throws here too → the step ends "failed" with the Article kept.
            return $this->promptPayload(self::FEATURED_SNIPPET, $prompt, null, $args, [
                'compile_error' => 'no_focus_keyword',
                'compile_error_message' => $e->getMessage(),
                'submit_as' => ['status' => 'failed', 'error' => 'no_focus_keyword'],
            ]);
        }

        return $this->promptPayload(self::FEATURED_SNIPPET, $prompt, $this->promptRunner()->compileForExecution($prompt, $vars), $args, [
            'output_contract' => 'Featured Snippet as Markdown or HTML (SEO-OPS converts it with the internal editor converter). No code fences.',
        ]);
    }

    /**
     * FAQ compile from the transient body after the Featured Snippet (never persisted first), with the
     * item's tone / keyword taken from the same Writing variables rule as the internal Generator.
     *
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $base  ExternalAgentGenerationInputService::forTask()/forArticle()
     * @return array<string, mixed>
     */
    private function compileFaq(SeoArticle $transient, array $args, array $base = []): array
    {
        $prompt = $this->faqGenerator()->resolvePromptForCompile();
        if (! $prompt instanceof SeoPrompt) {
            throw new RuntimeException('FAQ prompt is not bound (article.faq.generate).', 424);
        }
        $vars = $this->faqGenerator()->buildPromptVariables(
            $transient,
            ArticleFaqWorkflowIntegration::promptContextFromVariables(is_array($base['variables'] ?? null) ? $base['variables'] : []),
        );

        return $this->promptPayload(self::FAQ, $prompt, $this->promptRunner()->compileForExecution($prompt, $vars), $args, [
            'output_contract' => 'FAQ_JSON_OUTPUT_CONTRACT_V1: {"faqs":[{"question":"...","answer":"..."}]} — JSON only.',
        ]);
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $args @return array<string, mixed> */
    private function compileMeta(SeoArticle $transient, array $base, array $args): array
    {
        $prompt = $this->metaIntegration()->resolveMetaDescriptionPrompt();
        if (! $prompt instanceof SeoPrompt) {
            throw new RuntimeException('Meta description prompt is not bound.', 424);
        }
        $vars = $this->metaIntegration()->metaDescriptionVariables($transient, $this->scalarVariables($base['variables'] ?? []));
        $preview = app(PromptHookExplicitBindingExecutor::class)->previewCompiled($prompt, $vars, array_filter([
            'article_id' => $transient->getKey() !== null ? (int) $transient->getKey() : null,
            'site_id' => (int) ($transient->site_id ?? 0) ?: null,
        ]));

        return $this->promptPayload(self::META_DESCRIPTION, $prompt, $preview['compiled_prompt'], $args, [
            'hook_version' => $preview['hook_version'],
            'output_contract' => 'One plain-text meta description line (validated by the hook output pipeline: 50–320 characters).',
        ]);
    }

    public const CTA_OUTPUT_CONTRACT = '{"ctas":[{"placement_id":"…","section_id":"…","text":"…"}]} — JSON only, exactly one entry per planned placement, ids unchanged. Each text: 1–2 sentences (12–420 characters) in the article language, at most one shortcode and only the placement\'s allowed one written as [alias] (none when alias is null), no URL / email / phone number.';

    /**
     * CTA body = body after the Featured Snippet and after the FAQ decision (the body the internal CTA
     * terminal reads; Meta never changes the body). The FAQ marker is excluded from CTA sections, so the
     * plan is identical whatever the FAQ outcome turns out to be.
     *
     * @param  array<string, mixed>  $features
     */
    private function ctaPlanningArticle(SeoArticle $withSnippet, array $features): SeoArticle
    {
        return (clone $withSnippet)->forceFill([
            'body' => $this->bodyAfterFaqDecision((string) $withSnippet->body, $features[self::FAQ]),
        ]);
    }

    /** @param array<string, mixed> $args @return array<string, mixed> */
    private function compileCta(SeoArticle $planning, array $args): array
    {
        $plan = $this->ctaService()->planForExternal($planning, (string) ($planning->body ?? ''));
        $include = ! array_key_exists('include_compiled_prompt', $args) || (bool) $args['include_compiled_prompt'];
        $compiled = is_string($plan['compiled_prompt'] ?? null) ? $plan['compiled_prompt'] : null;

        return [
            'feature' => self::CTA,
            'hook_key' => self::HOOKS[self::CTA],
            'prompt_id' => $this->ctaHistoryPromptId(),
            'prompt_content_sha256' => (string) $plan['template_sha256'],
            'plan_decision' => (string) $plan['decision'],
            'compiled_prompt' => $include ? $compiled : null,
            'compiled_prompt_sha256' => $compiled !== null ? hash('sha256', $compiled) : null,
            'cta_plan' => array_map(static fn (array $p): array => [
                'placement_id' => $p['placement_id'], 'section_id' => $p['section_id'], 'intent' => $p['intent'], 'alias' => $p['alias'], 'heading' => $p['heading'],
            ], (array) $plan['placements']),
            'cta_plan_sha256' => (string) $plan['cta_plan_sha256'],
            'output_contract' => self::CTA_OUTPUT_CONTRACT,
            'submit_as' => match ((string) $plan['decision']) {
                'generate' => ['status' => 'completed', 'output' => '<raw JSON {"ctas":[…]}>', 'plan_sha256' => (string) $plan['cta_plan_sha256']],
                'no_placement', 'already_applied' => ['status' => self::STATUS_NOT_APPLICABLE],
                default => ['status' => 'failed', 'error' => 'semantic_unavailable'],
            },
        ];
    }

    /**
     * Resolve the submitted CTA entry against the CTA plan BEFORE any write: the plan is re-built on the
     * predicted body (same transient pipeline as post_snippet) — or taken from a partial write of this
     * request — and compared with plan_sha256; output is validated with the internal validator; a
     * "not_applicable" claim is only accepted when the backend confirms no_placement / already_applied.
     *
     * 409 CTA_PLAN_CHANGED (stale plan) / 422 SPECIALIZED_OUTPUT_INVALID | SPECIALIZED_FEATURE_INVALID.
     *
     * @param  array<string, array<string, mixed>>  $plan  validatePayload()
     * @param  array<string, mixed>  $descriptor
     * @param  array<string, mixed>  $base  ExternalAgentGenerationInputService::forTask()/forArticle()
     * @param  array<string, mixed>|null  $stored  CTA plan committed with the body by this request
     * @return array<string, array<string, mixed>>
     */
    public function verifyCtaPlan(array $plan, array $descriptor, array $base, ?SeoProjectTask $task, ?SeoArticle $article, string $articleBody, string $requestId, ?array $stored = null): array
    {
        $entry = $plan[self::CTA] ?? null;
        if (! is_array($entry) || ! in_array($entry['outcome'] ?? '', ['pending_plan', self::STATUS_NOT_APPLICABLE, 'failed'], true)) {
            return $plan;
        }
        $entry['request_id'] = $requestId;

        if (is_array($stored) && isset($stored['cta_plan_sha256'])) {
            $ctaPlan = $stored;
        } else {
            $transient = $this->transientArticle($base, $task, $article, $articleBody, $descriptor);
            $fs = $plan[self::FEATURED_SNIPPET] ?? [];
            $fsRaw = ($fs['outcome'] ?? '') === 'applied' ? (string) ($fs['raw'] ?? '') : '';
            $withSnippet = $this->bodyWithSnippet($transient, $descriptor['features'], ['featured_snippet' => $fsRaw]);
            $planning = $this->ctaPlanningArticle($withSnippet, $descriptor['features']);
            $ctaPlan = $this->ctaService()->planForExternal($planning, (string) ($planning->body ?? ''));
        }
        $entry['cta_plan'] = [
            'decision' => $ctaPlan['decision'],
            'placements' => $ctaPlan['placements'],
            'sections' => $ctaPlan['sections'],
            'language' => $ctaPlan['language'],
            'cta_plan_sha256' => $ctaPlan['cta_plan_sha256'],
        ];

        if ($entry['outcome'] === 'failed') {
            $plan[self::CTA] = $entry;

            return $plan;
        }
        if ($entry['outcome'] === self::STATUS_NOT_APPLICABLE) {
            if (! in_array($ctaPlan['decision'], ['no_placement', 'already_applied'], true)) {
                throw new InvalidArgumentException('SPECIALIZED_FEATURE_INVALID: specialized.cta status=not_applicable is only accepted when SEO-OPS plan_decision is no_placement or already_applied (current: '.$ctaPlan['decision'].'). Run prompts.cta.compiled_prompt from prompt.step_input(step=post_snippet).');
            }
            $entry['outcome'] = $ctaPlan['decision'] === 'no_placement' ? 'empty' : 'already_applied';
            $plan[self::CTA] = $entry;

            return $plan;
        }

        // completed
        if ($ctaPlan['decision'] !== 'generate' || ! hash_equals((string) $ctaPlan['cta_plan_sha256'], (string) ($entry['plan_sha256'] ?? ''))) {
            throw new RuntimeException('CTA_PLAN_CHANGED: the CTA plan for this body no longer matches plan_sha256 (body, snippet, site CTA settings or template changed). Call prompt.step_input(step=post_snippet) again and regenerate the CTA.', 409);
        }
        $validated = $this->ctaService()->validateExternalOutput($ctaPlan, (array) $entry['ctas_raw']);
        if (! $validated['ok']) {
            $codes = array_map(static fn (array $e): string => trim(($e['placement_id'] !== '' ? $e['placement_id'].':' : '').$e['code']), $validated['errors']);
            throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.cta.output — '.implode(', ', array_unique($codes)));
        }
        $entry['ctas'] = $validated['ctas'];
        $entry['outcome'] = 'applied';
        unset($entry['ctas_raw']);
        $plan[self::CTA] = $entry;

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function promptPayload(string $feature, SeoPrompt $prompt, ?string $compiled, array $args, array $extra = []): array
    {
        $include = ! array_key_exists('include_compiled_prompt', $args) || (bool) $args['include_compiled_prompt'];

        return array_merge([
            'feature' => $feature,
            'hook_key' => self::HOOKS[$feature],
            'prompt_id' => (int) $prompt->id,
            'prompt_content_sha256' => hash('sha256', (string) ($prompt->markdown_content ?? '')),
            'compiled_prompt' => $include ? $compiled : null,
            'compiled_prompt_sha256' => is_string($compiled) ? hash('sha256', $compiled) : null,
        ], $extra);
    }

    /**
     * Transient Article = what publishArticle() would persist for this body (side-effect free).
     *
     * @param  array<string, mixed>  $base
     */
    public function transientArticle(array $base, ?SeoProjectTask $task, ?SeoArticle $article, string $articleBody, array $descriptor = []): SeoArticle
    {
        $siteId = (int) ($article?->site_id ?? $task?->site_id ?? $base['site_id'] ?? 0);
        // Same Meta Description owner as result_write: Writing's meta line is not part of the context.
        $publishVars = self::publishVariablesForDescriptor($task, $article ?? new SeoArticle, $descriptor);

        if ($article instanceof SeoArticle) {
            $model = $article->replicate();
            $model->forceFill(['id' => (int) $article->id]);
            $metas = $article->articleMetas()->get();
            $faqs = $article->faqs()->get();
        } else {
            $postType = SeoProjectTask::normalizePostType((string) ($task?->post_type ?? SeoProjectTask::POST_TYPE_POST));
            $classification = ArticleContentClassification::fromTaskPostType($postType);
            $model = (new SeoArticle)->forceFill([
                'site_id' => $siteId,
                'title' => trim((string) ($task?->title ?: $task?->keyword ?: 'Untitled')),
                'status' => 'draft',
                'language' => 'vi',
                'parent_id' => $classification['parent_id'],
            ]);
            $metas = new EloquentCollection([
                new ArticleMeta(['meta_key' => ArticleContentClassification::META_CONTENT_TYPE, 'meta_value' => $classification['content_type']->value]),
                new ArticleMeta(['meta_key' => ArticleContentClassification::META_WP_IS_TERM, 'meta_value' => $classification['wp_is_term'] ? '1' : '0']),
            ]);
            if (($classification['wp_post_type'] ?? null) !== null) {
                $metas->push(new ArticleMeta(['meta_key' => ArticleContentClassification::META_WP_POST_TYPE, 'meta_value' => (string) $classification['wp_post_type']]));
            }
            $faqs = new EloquentCollection;
        }

        try {
            $preview = $this->publishService()->previewPublishedArticle($model, $articleBody, $publishVars);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('Article body rejected by content pipeline: '.$e->getMessage());
        }
        $model->forceFill(['body' => $preview['html'], 'title' => $preview['title']]);

        $metas = $this->overlayMeta($metas, 'seo_focus_keyword', $preview['focus_keyword'], overwrite: true);
        $currentMeta = '';
        foreach (['seo_meta_description', 'meta_description'] as $key) {
            $value = trim((string) ($metas->firstWhere('meta_key', $key)?->meta_value ?? ''));
            if ($value !== '') {
                $currentMeta = $value;
                break;
            }
        }
        if ($currentMeta === '' && is_string($preview['meta_description']) && $preview['meta_description'] !== '') {
            $metas = $this->overlayMeta($metas, 'seo_meta_description', $preview['meta_description'], overwrite: true);
            $metas = $this->overlayMeta($metas, 'meta_description', $preview['meta_description'], overwrite: true);
        }

        $model->setRelation('articleMetas', $metas);
        $model->setRelation('faqs', $faqs);
        $model->setRelation('site', $siteId > 0 ? Site::query()->find($siteId) : null);

        return $model;
    }

    /**
     * @param  EloquentCollection<int, ArticleMeta>  $metas
     * @return EloquentCollection<int, ArticleMeta>
     */
    private function overlayMeta(EloquentCollection $metas, string $key, string $value, bool $overwrite): EloquentCollection
    {
        $value = trim($value);
        if ($value === '') {
            return $metas;
        }
        $kept = $metas->reject(static fn ($m): bool => $overwrite && (string) $m->meta_key === $key)->values();
        if ($overwrite || ! $kept->contains(static fn ($m): bool => (string) $m->meta_key === $key)) {
            $kept->push(new ArticleMeta(['meta_key' => $key, 'meta_value' => $value]));
        }

        return new EloquentCollection($kept->all());
    }

    /**
     * Body FAQ/Meta see = body after the Featured Snippet step (internal order FS → FAQ → Meta).
     *
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>  $args
     */
    private function bodyWithSnippet(SeoArticle $transient, array $features, array $args): SeoArticle
    {
        if (! $features[self::FEATURED_SNIPPET]['required']) {
            return $transient;
        }
        if (! array_key_exists('featured_snippet', $args) || ! is_string($args['featured_snippet'])) {
            throw new InvalidArgumentException('step=post_snippet requires featured_snippet (the raw Featured Snippet output; pass an empty string when that step failed or returned nothing), because FAQ and Meta read the body after the Featured Snippet step.');
        }
        $raw = trim($args['featured_snippet']);
        if ($raw === '') {
            return $transient;
        }
        try {
            $html = $this->fsGenerator()->convertOutputToEditorHtml($raw);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('featured_snippet output is not convertible: '.$e->getMessage());
        }

        return (clone $transient)->forceFill([
            'body' => ArticleFeaturedSnippetWorkflowIntegration::insertIntoBody((string) $transient->body, $html),
        ]);
    }

    /**
     * Pure FAQ-step body transform (assumes a successful FAQ step when FAQ is generated).
     *
     * @param  array<string, mixed>  $faq
     */
    private function bodyAfterFaqDecision(string $body, array $faq): string
    {
        return match ($faq['decision']) {
            self::DECISION_GENERATE, self::DECISION_MATERIALIZE_EXISTING => $this->contentFaq()->materializePlannedFaqSlot($body),
            self::DECISION_LEGACY => $body,
            default => $this->contentFaq()->removePlannedFaqSlot($body),
        };
    }

    // ---------------------------------------------------------------------------------------------
    // Validation (article.result_write) — read-only, BEFORE any write
    // ---------------------------------------------------------------------------------------------

    /**
     * Validate + normalize the `specialized` payload against the item's descriptor. Throws
     * InvalidArgumentException (422) on missing / not requested / invalid results. Returns one
     * normalized plan entry per feature (in internal order).
     *
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, mixed>  $descriptor
     * @return array<string, array<string, mixed>>
     */
    public function validatePayload(?array $payload, array $descriptor): array
    {
        $payload ??= [];
        $order = (array) ($descriptor['order'] ?? self::ORDER);
        foreach (array_keys($payload) as $key) {
            if (! in_array($key, $order, true)) {
                throw new InvalidArgumentException("SPECIALIZED_UNKNOWN_FEATURE: specialized.{$key} is not a specialized feature (allowed: ".implode(', ', $order).').');
            }
        }

        $plan = [];
        foreach ($order as $feature) {
            $spec = $descriptor['features'][$feature];
            $entry = $payload[$feature] ?? null;

            if (! $spec['required']) {
                if ($entry !== null) {
                    throw new InvalidArgumentException("SPECIALIZED_FEATURE_NOT_REQUESTED: specialized.{$feature} was submitted but the workflow does not require it for this item (decision={$spec['decision']}). Remove it; SEO-OPS never stores features outside the configuration.");
                }
                $plan[$feature] = ['feature' => $feature, 'executed' => false, 'decision' => $spec['decision'], 'outcome' => (string) ($spec['auto_outcome'] ?? $this->autoOutcome($feature, $spec['decision']))];

                continue;
            }

            if ($entry === null) {
                throw new InvalidArgumentException("SPECIALIZED_FEATURE_MISSING: specialized.{$feature} is required by the workflow for this item. Run the step (prompt.step_input) and submit {status: completed, output} or {status: failed, error}.");
            }
            if (! is_array($entry)) {
                throw new InvalidArgumentException("SPECIALIZED_FEATURE_INVALID: specialized.{$feature} must be an object {status, output|error}.");
            }
            $status = strtolower(trim((string) ($entry['status'] ?? '')));
            if ($status === 'failed') {
                $error = trim((string) ($entry['error'] ?? ''));
                if ($error === '') {
                    throw new InvalidArgumentException("SPECIALIZED_FEATURE_INVALID: specialized.{$feature} with status=failed requires a non-empty error.");
                }
                $plan[$feature] = ['feature' => $feature, 'executed' => true, 'decision' => $spec['decision'], 'outcome' => 'failed', 'error' => mb_substr($error, 0, 2000), 'raw' => null, 'prompt_id' => $spec['prompt_id']];

                continue;
            }
            if ($feature === self::CTA && $status === self::STATUS_NOT_APPLICABLE) {
                // Claim only: verifyCtaPlan() accepts it when SEO-OPS confirms no_placement / already_applied.
                $plan[$feature] = ['feature' => $feature, 'executed' => false, 'decision' => $spec['decision'], 'outcome' => self::STATUS_NOT_APPLICABLE, 'prompt_id' => $spec['prompt_id']];

                continue;
            }
            if ($status !== 'completed') {
                throw new InvalidArgumentException("SPECIALIZED_FEATURE_INVALID: specialized.{$feature}.status must be 'completed' or 'failed'".($feature === self::CTA ? " (or 'not_applicable')." : '.'));
            }
            if (! array_key_exists('output', $entry)) {
                throw new InvalidArgumentException("SPECIALIZED_FEATURE_INVALID: specialized.{$feature} with status=completed requires output.");
            }
            if ($feature === self::CTA) {
                $planSha = trim((string) ($entry['plan_sha256'] ?? ''));
                if ($planSha === '') {
                    throw new InvalidArgumentException('SPECIALIZED_FEATURE_INVALID: specialized.cta with status=completed requires plan_sha256 (prompts.cta.cta_plan_sha256 from prompt.step_input(step=post_snippet)).');
                }
                $plan[$feature] = array_merge(
                    ['feature' => $feature, 'executed' => true, 'decision' => $spec['decision'], 'prompt_id' => $spec['prompt_id'], 'plan_sha256' => $planSha],
                    $this->normalizeCtaOutput($entry['output']),
                );

                continue;
            }

            $plan[$feature] = array_merge(
                ['feature' => $feature, 'executed' => true, 'decision' => $spec['decision'], 'prompt_id' => $spec['prompt_id']],
                $this->normalizeOutput($feature, $entry['output']),
            );
        }

        return $plan;
    }

    /**
     * CTA output → list of {placement_id, section_id, text} (JSON string or object, code fences allowed
     * like the internal decoder). Plan-dependent validation happens in verifyCtaPlan().
     *
     * @return array<string, mixed>
     */
    private function normalizeCtaOutput(mixed $output): array
    {
        $raw = is_string($output) ? trim($output) : (string) json_encode($output, JSON_UNESCAPED_UNICODE);
        $text = (string) (preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw) ?? $raw);
        $decoded = is_array($output) ? $output : json_decode(trim($text), true);
        if (! is_array($decoded) || ! is_array($decoded['ctas'] ?? null)) {
            throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.cta.output must be the JSON object {"ctas":[{"placement_id","section_id","text"}]}.');
        }

        return ['outcome' => 'pending_plan', 'raw' => $raw, 'ctas_raw' => array_values($decoded['ctas'])];
    }

    private function autoOutcome(string $feature, string $decision): string
    {
        if ($decision === self::DECISION_PROTECTED_EXISTING) {
            return MetaDescriptionOwnership::STATUS_PROTECTED;
        }
        if ($decision === self::DECISION_PROMPT_NOT_BOUND) {
            // Internal: FS / FAQ generator throws (failed); Meta execute() returns null (empty).
            return $feature === self::META_DESCRIPTION ? 'empty' : 'failed';
        }

        return $decision;
    }

    /** @return array<string, mixed> */
    private function normalizeOutput(string $feature, mixed $output): array
    {
        if ($feature === self::FAQ) {
            $raw = is_string($output) ? $output : (string) json_encode($output, JSON_UNESCAPED_UNICODE);
            if (trim($raw) === '') {
                throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.faq.output is empty; submit the model output, or status=failed.');
            }
            try {
                $faqs = $this->faqGenerator()->normalizeExternalOutput($output);
            } catch (InvalidArgumentException $e) {
                if (str_starts_with($e->getMessage(), 'FAQ_EMPTY_RESULT')) {
                    return ['outcome' => 'empty', 'raw' => $raw, 'faqs' => [], 'faq_result_status' => 'empty'];
                }
                throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.faq.output — '.$e->getMessage());
            }

            return ['outcome' => 'generated', 'raw' => $raw, 'faqs' => $faqs, 'faq_result_status' => 'valid'];
        }

        if (! is_string($output)) {
            throw new InvalidArgumentException("SPECIALIZED_OUTPUT_INVALID: specialized.{$feature}.output must be a string.");
        }
        $raw = trim($output);

        if ($feature === self::FEATURED_SNIPPET) {
            if ($raw === '') {
                return ['outcome' => 'empty', 'raw' => '', 'html' => ''];
            }
            try {
                $html = $this->fsGenerator()->convertOutputToEditorHtml($raw);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.featured_snippet.output — '.$e->getMessage());
            }

            return ['outcome' => 'applied', 'raw' => $raw, 'html' => $html];
        }

        // Meta description: the hook's own output pipeline (normalize + validation).
        if ($raw === '') {
            return ['outcome' => 'empty', 'raw' => '', 'value' => ''];
        }
        $prompt = $this->metaIntegration()->resolveMetaDescriptionPrompt();
        try {
            $binding = $prompt instanceof SeoPrompt ? PromptHookBinding::tryFromPrompt($prompt) : null;
        } catch (\Throwable) {
            $binding = null;
        }
        if ($binding === null) {
            throw new RuntimeException('Meta description prompt is not bound.', 424);
        }
        try {
            $normalized = app(PromptHookRuntimeEngine::class)->normalizeExternalOutput($binding->hookKey, $binding->hookVersion, $raw);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('SPECIALIZED_OUTPUT_INVALID: specialized.meta_description.output — '.$e->getMessage());
        }
        $value = $normalized['value'] ?? $normalized['raw'] ?? '';
        $value = trim(is_string($value) ? $value : (string) ($normalized['raw'] ?? ''));

        return $value === ''
            ? ['outcome' => 'empty', 'raw' => $raw, 'value' => '']
            : ['outcome' => 'applied', 'raw' => $raw, 'value' => $value];
    }

    /**
     * Canonical form of the submitted specialized payload for the request payload hash.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public static function canonicalPayload(?array $payload): ?array
    {
        if ($payload === null || $payload === []) {
            return null;
        }
        $out = [];
        foreach (self::ORDER as $feature) {
            if (! array_key_exists($feature, $payload)) {
                continue;
            }
            $entry = $payload[$feature];
            if (is_array($entry)) {
                ksort($entry);
            }
            $out[$feature] = $entry;
        }
        foreach ($payload as $key => $entry) {
            if (! in_array($key, self::ORDER, true)) {
                $out[(string) $key] = $entry;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------------
    // Persistence (article.result_write) — after the body commit, internal order, recoverable
    // ---------------------------------------------------------------------------------------------

    /**
     * Apply one planned feature with the internal persistence. Returns the outcome payload. Body
     * writes happen inside the caller's transaction (see ExternalAgentResultWriteService).
     *
     * @param  array<string, mixed>  $entry  validatePayload() entry
     * @param  array<string, mixed>  $publishVariables
     * @return array<string, mixed>
     */
    public function applyFeature(SeoArticle $article, array $entry, array $publishVariables): array
    {
        $feature = (string) $entry['feature'];
        $decision = (string) $entry['decision'];

        if ($feature === self::FEATURED_SNIPPET) {
            if (! $entry['executed']) {
                return ['status' => $entry['outcome']];
            }
            if ($entry['outcome'] === 'applied') {
                return $this->fsIntegration()->applySnippetHtml($article, (string) $entry['html']);
            }

            return array_filter(['status' => $entry['outcome'], 'message' => $entry['error'] ?? null]);
        }

        if ($feature === self::FAQ) {
            if (! $entry['executed']) {
                if ($decision === self::DECISION_LEGACY) {
                    // Phase 2 FAQ disabled: the internal integration does nothing either.
                    return ['status' => 'legacy'];
                }
                if ($decision === self::DECISION_PROMPT_NOT_BOUND) {
                    // Internal generate() throws → slot removed, status failed.
                    return $this->faqIntegration()->applyExternalResult($article, [], 'FAQ prompt is not configured.');
                }

                return $this->faqIntegration()->applyWithoutGeneration($article, $decision);
            }

            return $this->faqIntegration()->applyExternalResult(
                $article,
                $entry['outcome'] === 'generated' ? (array) $entry['faqs'] : [],
                $entry['outcome'] === 'failed' ? (string) ($entry['error'] ?? 'failed') : null,
            );
        }

        if ($feature === self::CTA) {
            return $this->applyCta($article, $entry);
        }

        if (! $entry['executed'] || $entry['outcome'] !== 'applied') {
            return array_filter(['status' => $entry['outcome'], 'message' => $entry['error'] ?? null]);
        }
        $fresh = $article->fresh() ?? $article;

        return $this->metaIntegration()->persistMetaDescription(
            $fresh,
            (string) $entry['value'],
            $this->metaIntegration()->metaDescriptionVariables($fresh, $publishVariables),
        );
    }

    /**
     * True when applying the entry cannot touch the Article (nothing to persist, no marker needed).
     *
     * @param  array<string, mixed>  $entry
     */
    public function isNoop(array $entry): bool
    {
        if ((bool) ($entry['executed'] ?? false)) {
            return false;
        }

        return match ((string) $entry['feature']) {
            self::FAQ => (string) $entry['decision'] === self::DECISION_LEGACY,
            default => true,
        };
    }

    /**
     * CTA terminal step of an External Agent request (after FS → FAQ → Meta): the internal CTA run /
     * renderer / confirm / LanguageRepair path. Business failures → status failed (Article kept);
     * persistence exceptions propagate (partial write recovery).
     *
     * @param  array<string, mixed>  $entry  verifyCtaPlan() entry
     * @return array<string, mixed>
     */
    private function applyCta(SeoArticle $article, array $entry): array
    {
        $outcome = (string) ($entry['outcome'] ?? '');
        if (in_array($outcome, ['pending_plan', self::STATUS_NOT_APPLICABLE], true)) {
            throw new RuntimeException('specialized.cta was not verified against the CTA plan (verifyCtaPlan) before apply.');
        }
        if (! in_array($outcome, ['applied', 'failed'], true)) {
            return ['status' => $outcome];
        }
        $key = CtaAutomationService::externalIdempotencyKey((int) $article->getKey(), (string) ($entry['request_id'] ?? ''));
        $fresh = $article->fresh() ?? $article;
        $plan = is_array($entry['cta_plan'] ?? null) ? $entry['cta_plan'] : [];
        if ($outcome === 'failed') {
            $code = str_contains(strtolower((string) ($entry['error'] ?? '')), 'semantic') || ($plan['decision'] ?? '') === 'semantic_unavailable'
                ? 'semantic_unavailable'
                : 'inference_failed';

            return $this->ctaService()->recordExternalFailure($fresh, $key, $code, $plan) + array_filter(['message' => $entry['error'] ?? null]);
        }

        return $this->ctaService()->applyExternal($fresh, $plan, (array) ($entry['ctas'] ?? []), $key);
    }

    /**
     * Publish variables the External Agent body write uses (title from the Task, else the Article; keyword
     * from the Task, else the one the Article already targets: without it the write would store the title
     * as focus keyword). Shared by result_write and the transient compile context.
     *
     * @return array<string, string>
     */
    public static function publishVariables(?SeoProjectTask $task, SeoArticle $article): array
    {
        $vars = [];
        $title = trim((string) ($task?->title ?: $article->title ?: ''));
        $keyword = trim((string) ($task?->keyword ?? ''));
        if ($keyword === '' && $article->exists) {
            $keyword = trim((string) $article->articleMetas()->where('meta_key', 'seo_focus_keyword')->value('meta_value'));
        }

        if ($title !== '') {
            $vars['title'] = $title;
            $vars['post_title'] = $title;
        }
        if ($keyword !== '') {
            $vars['keyword'] = $keyword;
            $vars['focus_keyword'] = $keyword;
        }

        return $vars;
    }

    /**
     * publishVariables() + the Meta Description owner of this item's descriptor: when the specialized
     * Meta step is required (decision generate), Writing's "Meta description:" line is never persisted.
     *
     * @param  array<string, mixed>  $descriptor  resolve() (or the descriptor stored with the body)
     * @return array<string, string>
     */
    public static function publishVariablesForDescriptor(?SeoProjectTask $task, SeoArticle $article, array $descriptor): array
    {
        return self::withMetaOwnership(self::publishVariables($task, $article), $descriptor);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $descriptor
     * @return array<string, mixed>
     */
    public static function withMetaOwnership(array $variables, array $descriptor): array
    {
        $meta = is_array($descriptor['features'][self::META_DESCRIPTION] ?? null) ? $descriptor['features'][self::META_DESCRIPTION] : [];
        $decision = (bool) ($meta['required'] ?? false) ? (string) ($meta['decision'] ?? '') : '';

        return MetaDescriptionOwnership::stamp($variables, $decision);
    }

    /**
     * Writing compile variables (prompt.step_input paid_writing) stamped with this item's Meta owner.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function withWritingMetaOwnership(array $variables, ?SeoProjectTask $task, ?SeoArticle $article): array
    {
        return self::withMetaOwnership($variables, $this->resolve($task, $article));
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    private function scalarVariables(array $vars): array
    {
        return array_filter($vars, static fn (mixed $v): bool => is_scalar($v) || $v === null);
    }
}
