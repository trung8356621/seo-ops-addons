<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptLanguageVariableService;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\PromptBindingResolver;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\TaskTestInputResolver;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\InternalVocabularyAssembler;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySufficiencyGate;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementMerger;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlan;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlanner;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementResult;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleWritingAssembler;
use Omnichannel\Addons\Content\Services\ArticleWritingExecutionService;
use Omnichannel\Addons\Content\Support\ArticleGenerationSourceResult;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ArticleGenerationInputResolver;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGenerationKeyword;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use Omnichannel\Addons\ContentProjects\Support\SpecializedWorkflow\FaqOutlineRequestInstruction;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;

/**
 * Prepares prompt inputs for the External Agent with the SAME builders the internal Generator uses,
 * so the same Task + step + intermediate data yields the same placeholder values. Only the place
 * where the AI runs differs.
 *
 *  - Base / Outline:  TaskTestInputResolver::resolveForProjectTask(cleanRestart) → rewrite keyword
 *                     target (side-effect free) → ContentProjectTaskCanonicalInputBuilder::stamp
 *                     (= SeoProjectWorkflowRunService first run).
 *  - Vocabulary:      ArticleOutlineVocabularySplitExecutor::bindVocabularyVariables; internal
 *                     vocabulary via InternalVocabularyAssembler / VocabularySufficiencyGate.
 *  - Final vocabulary: Task 1B.2 VocabularySupplementPlanner (one Internal assembly per turn, carried
 *                     between MCP calls as ExternalAgentVocabularySnapshot) + VocabularySupplementMerger.
 *  - Paid Writing:    assemblePorts(outline, final vocabulary) → ArticleWritingAssembler::assembleForPrompt
 *                     (OutlineArticleWritingSourceProvider + ArticleWritingInputFormatter).
 *  - Dry compile:     PromptRunnerService::compilePrompt (no provider call).
 *
 * Read-only: resolver repairs (post_type recheck, article link reconcile) run inside a rolled-back
 * SEO-DB transaction; the WordPress keyword push of ContentProjectRewriteKeywordCanonicalizer is NOT
 * executed (only its keyword selection is mirrored).
 */
final class ExternalAgentGenerationInputService
{
    public const STEP_OUTLINE = 'outline';

    public const STEP_VOCABULARY = 'vocabulary';

    public const STEP_PAID_WRITING = 'paid_writing';

    public const HOOKS = [
        self::STEP_OUTLINE => ArticleOutlineVocabularySplitExecutor::OUTLINE_STRUCTURE_HOOK,
        self::STEP_VOCABULARY => ArticleOutlineVocabularySplitExecutor::VOCABULARY_HOOK,
        self::STEP_PAID_WRITING => ArticleWritingExecutionService::HOOK_KEY,
    ];

    /** @var array<string, ?SeoPrompt> */
    private array $prompts = [];

    public function __construct(
        private readonly TaskTestInputResolver $inputResolver,
    ) {}

    /**
     * Base variables (Outline step) for a project task.
     *
     * @param  list<int>  $siteIds
     * @return array{variables: array<string, mixed>, article: ?SeoArticle, site_id: int, task_type: string, error: ?string}
     */
    public function forTask(SeoProjectTask $task, array $siteIds): array
    {
        $scope = static function (Builder $query) use ($siteIds): void {
            $query->whereIn('site_id', $siteIds);
        };
        $type = SeoProjectTask::normalizeType((string) ($task->type ?? ''));
        $siteId = (int) ($task->site_id ?? 0);

        try {
            $context = $this->withoutPersisting(
                fn () => $this->inputResolver->resolveForProjectTask($task, $scope, cleanRestart: true),
            );
        } catch (\Throwable $e) {
            return ['variables' => [], 'article' => null, 'site_id' => $siteId, 'task_type' => $type, 'error' => $e->getMessage()];
        }

        $article = $context->article instanceof SeoArticle ? $context->article : null;
        $variables = $context->variables;
        $variables = $this->withRewriteKeyword($task, $article, $variables, $type);
        $variables = ContentProjectTaskCanonicalInputBuilder::stamp($variables, $type, $task);
        // Same Outline/Vocabulary {{input}} FAQ slot instruction as CreateArticlesFromTaskService
        // (withFaqOutlineRequestInstruction) when the Publish workflow requests article.faq.generate.
        $variables = $this->withFaqOutlineRequest($variables);
        // Same Meta Description owner as the internal Generator (ArticleWritingExecutionService): the
        // shared compiler tells Paid Writing not to output the meta line when specialized Meta owns it.
        $variables = $this->withWritingMetaOwnership($variables, $task, $article);

        return ['variables' => $variables, 'article' => $article, 'site_id' => $siteId, 'task_type' => $type, 'error' => null];
    }

    /**
     * Base variables for an Article without a Content Project task (editor-style regenerate).
     *
     * @param  list<int>  $siteIds
     * @return array{variables: array<string, mixed>, article: ?SeoArticle, site_id: int, task_type: ?string, error: ?string}
     */
    public function forArticle(SeoArticle $article, array $siteIds): array
    {
        $scope = static function (Builder $query) use ($siteIds): void {
            $query->whereIn('site_id', $siteIds);
        };
        try {
            $variables = $this->withoutPersisting(fn () => $this->inputResolver->resolve(
                (int) $article->id,
                (string) ($article->title ?? ''),
                null,
                $scope,
            )->variables);
        } catch (\Throwable $e) {
            return ['variables' => [], 'article' => $article, 'site_id' => (int) $article->site_id, 'task_type' => null, 'error' => $e->getMessage()];
        }

        return ['variables' => $variables, 'article' => $article, 'site_id' => (int) $article->site_id, 'task_type' => null, 'error' => null];
    }

    /**
     * Task 1B.2: the turn's Supplement Plan. A valid snapshot (same generation input, same turn) is
     * reused without data access; otherwise Internal Vocabulary is assembled once (one Semantic call).
     *
     * @param  array<string, mixed>  $base
     * @return array{plan: VocabularySupplementPlan, snapshot: string, snapshot_reused: bool, snapshot_status: string}
     */
    public function supplementPlan(array $base, string $outline = '', ?string $snapshot = null): array
    {
        $fingerprint = ExternalAgentVocabularySnapshot::fingerprint($base, $outline);
        $decoded = ExternalAgentVocabularySnapshot::decode($snapshot, $fingerprint);
        $planner = new VocabularySupplementPlanner(app(InternalVocabularyAssembler::class), app(VocabularySufficiencyGate::class));

        if ($decoded['status'] === 'valid' && is_array($decoded['data'])) {
            $data = $decoded['data'];
            $plan = $planner->fromGroups(
                $data['groups'],
                (int) ($data['candidates'] ?? 0),
                is_array($data['sources'] ?? null) ? $data['sources'] : [],
                is_array($data['domain_links'] ?? null) ? $data['domain_links'] : ['total' => 0, 'kept' => 0],
            );
            $reused = true;
        } else {
            $plan = ($base['error'] ?? null) !== null
                ? $planner->fromGroups([])
                : $planner->plan($this->contextExtras($base), $base['variables'], $outline);
            $reused = false;
        }

        return [
            'plan' => $plan,
            'snapshot' => ExternalAgentVocabularySnapshot::encode($plan, $fingerprint),
            'snapshot_reused' => $reused,
            'snapshot_status' => $decoded['status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $base  result of forTask()/forArticle()
     * @return array{markdown: string, groups: int, sufficient: bool, ai_step_required: bool, gaps: array<string, int>, internal_candidates: int}
     */
    public function internalVocabulary(array $base, string $outline = '', ?VocabularySupplementPlan $plan = null): array
    {
        $plan ??= $this->supplementPlan($base, $outline)['plan'];
        $groups = $plan->internalGroups;

        return [
            'markdown' => $groups === [] ? '' : app(VocabularyMarkdownCodec::class)->render($groups),
            'groups' => count($groups),
            'sufficient' => $groups !== [] && $plan->sufficient,
            'ai_step_required' => $plan->externalRequired(),
            'gaps' => $plan->gaps,
            'internal_candidates' => $plan->candidates,
        ];
    }

    /**
     * Item-view preview (project.object_item / article.single): same Internal sources WITHOUT Semantic
     * retrieval, so a normal Native Generate calls Semantic only once, at step_input(step=vocabulary).
     * Retrieval only adds items, so ai_step_required=false here stays false at step_input; true may
     * become false once the outline and retrieval are known. Field shape kept for older agents.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public function internalVocabularyPreview(array $base): array
    {
        $planner = new VocabularySupplementPlanner(app(InternalVocabularyAssembler::class), app(VocabularySufficiencyGate::class));
        $plan = ($base['error'] ?? null) !== null
            ? $planner->fromGroups([])
            : $planner->plan(['vocabulary_retrieval' => false] + $this->contextExtras($base), $base['variables']);

        return $this->internalVocabulary($base, '', $plan) + [
            'preview' => true,
            'semantic_retrieval' => false,
            'decided_by' => 'prompt.step_input(step=vocabulary)',
        ];
    }

    /**
     * Final Task 2 vocabulary exactly as the Generator would keep it.
     *
     * @param  array<string, mixed>  $base
     */
    public function finalVocabulary(array $base, string $agentVocabulary, string $outline = '', ?VocabularySupplementPlan $plan = null): string
    {
        return $this->finalVocabularyResult($base, $agentVocabulary, $outline, $plan)->markdown;
    }

    /**
     * Final Vocabulary + Supplement statistics (same merger as the Generator split executor).
     *
     * @param  array<string, mixed>  $base
     */
    public function finalVocabularyResult(array $base, string $agentVocabulary, string $outline = '', ?VocabularySupplementPlan $plan = null): VocabularySupplementResult
    {
        $plan ??= $this->supplementPlan($base, $outline)['plan'];
        $merger = new VocabularySupplementMerger(app(VocabularyMarkdownCodec::class));
        if (! $plan->externalRequired()) {
            return $merger->internalOnly($plan);
        }

        return $merger->merge($plan, $this->splitExecutor()->normalizeDirectBody($agentVocabulary));
    }

    /**
     * Placeholder values for one step.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed> full variable map for that step
     */
    public function stepVariables(array $base, string $step, string $outline = '', string $vocabulary = '', ?VocabularySupplementPlan $plan = null): array
    {
        $variables = $base['variables'];
        $split = $this->splitExecutor();

        if ($step === self::STEP_VOCABULARY) {
            $plan ??= $this->supplementPlan($base, $outline)['plan'];
            $bound = $split->bindVocabularyVariables($variables, $this->contextExtras($base), $outline, $plan);
            if (isset($bound['__error'])) {
                throw new \InvalidArgumentException((string) $bound['__error']);
            }

            return $bound;
        }

        if ($step === self::STEP_PAID_WRITING) {
            $outline = $split->normalizeDirectBody($outline);
            if ($outline === '' || trim($vocabulary) === '') {
                throw new \InvalidArgumentException('paid_writing requires the outline and the final vocabulary.');
            }
            $ports = $split->assemblePorts($outline, $this->finalVocabulary($base, $vocabulary, $outline, $plan));
            $source = app(ArticleGenerationInputResolver::class)->tryResolveFromRawArtifact(
                $ports['total'],
                ArticleGenerationSourceResult::SOURCE_CANONICAL_OUTLINE_ARTIFACT,
                null,
                null,
                null,
            );
            if (! $source instanceof ArticleGenerationSourceResult) {
                throw new \InvalidArgumentException('Outline/vocabulary artifact is not a valid writing source.');
            }
            $article = $base['article'] ?? null;
            $writingVars = $variables;
            $writingVars['article_writing_source_type'] = ArticleWritingSourceType::Outline->value;
            if ($article instanceof SeoArticle) {
                $writingVars['article_id'] = (int) $article->id;
            }
            $assembled = app(ArticleWritingAssembler::class)->assembleForPrompt($writingVars, null, $source);
            if ($assembled === null) {
                throw new \InvalidArgumentException('Writing input could not be assembled from the outline/vocabulary artifact.');
            }

            return $assembled['variables'];
        }

        return $variables;
    }

    /**
     * Item-level variables a step will receive before intermediate outputs exist.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    public function itemStepVariables(array $base, string $step): array
    {
        if (($base['error'] ?? null) !== null) {
            return [];
        }
        if ($step === self::STEP_VOCABULARY) {
            // bindVocabularyVariables only needs a non-empty outline; {{outline}} itself is intermediate.
            $bound = $this->splitExecutor()->bindVocabularyVariables($base['variables'], $this->contextExtras($base), '(outline from step 1)');

            return isset($bound['__error']) ? $base['variables'] : $bound;
        }

        return $base['variables'];
    }

    public function prompt(string $step): ?SeoPrompt
    {
        if (! array_key_exists($step, $this->prompts)) {
            try {
                $this->prompts[$step] = app(PromptBindingResolver::class)->resolveSettingsHook(self::HOOKS[$step]);
            } catch (\Throwable) {
                $this->prompts[$step] = null;
            }
        }

        return $this->prompts[$step];
    }

    /**
     * @return list<string>
     */
    public function placeholders(string $step): array
    {
        $prompt = $this->prompt($step);
        if (! $prompt instanceof SeoPrompt) {
            return [];
        }
        if (preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', (string) ($prompt->markdown_content ?? ''), $m) < 1) {
            return [];
        }
        $out = array_values(array_unique($m[1]));
        sort($out);

        return $out;
    }

    /**
     * Placeholders a step needs from intermediate outputs (not from SEO-OPS item data).
     *
     * @return list<string>
     */
    public function intermediatePlaceholders(string $step): array
    {
        $present = $this->placeholders($step);

        return match ($step) {
            // Task 1B.2 supplement inputs are computed from the Outline at step time.
            self::STEP_VOCABULARY => array_values(array_intersect(['outline', 'internal_vocabulary', 'vocabulary_gaps', 'vocabulary_existing'], $present)),
            self::STEP_PAID_WRITING => array_values(array_intersect(['input'], $present)),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, string>
     */
    public function placeholderValues(string $step, array $variables): array
    {
        // PromptRunnerService::compilePrompt merges {{language}} the same way before rendering.
        try {
            $variables = app(PromptLanguageVariableService::class)->mergeInto($variables);
        } catch (\Throwable) {
        }
        $values = [];
        foreach ($this->placeholders($step) as $name) {
            $value = $variables[$name] ?? null;
            $values[$name] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $values;
    }

    /**
     * Dry compile with the Generator's compiler (no provider call).
     *
     * @param  array<string, mixed>  $variables
     */
    public function compile(string $step, array $variables): ?string
    {
        $prompt = $this->prompt($step);
        if (! $prompt instanceof SeoPrompt) {
            return null;
        }
        $vars = [];
        foreach ($variables as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $vars[(string) $k] = $v === null ? '' : (is_bool($v) ? ($v ? '1' : '0') : (string) $v);
            }
        }

        return app(PromptRunnerService::class)->compilePrompt($prompt, $vars);
    }

    /**
     * Readiness of item data for the three steps, validated against the ACTIVE raw prompts.
     *
     * @param  array<string, mixed>  $base
     * @return array{complete: bool, missing: array<string, list<string>>|\stdClass, resolution_error: ?string, handoff_errors: list<string>}
     */
    public function status(array $base): array
    {
        $error = isset($base['error']) && is_string($base['error']) ? $base['error'] : null;
        $missing = [];
        $handoffErrors = [];

        foreach (array_keys(self::HOOKS) as $step) {
            if (! $this->prompt($step) instanceof SeoPrompt) {
                $handoffErrors[] = "{$step}: no active prompt bound to ".self::HOOKS[$step];

                continue;
            }
            $intermediate = $this->intermediatePlaceholders($step);
            $values = $error === null ? $this->placeholderValues($step, $this->itemStepVariables($base, $step)) : [];
            $gap = [];
            foreach ($this->placeholders($step) as $name) {
                if (in_array($name, $intermediate, true)) {
                    continue;
                }
                if (trim((string) ($values[$name] ?? '')) === '') {
                    $gap[] = $name;
                }
            }
            if ($gap !== []) {
                $missing[$step] = $gap;
            }
        }
        if (! in_array('input', $this->placeholders(self::STEP_PAID_WRITING), true) && $this->prompt(self::STEP_PAID_WRITING) instanceof SeoPrompt) {
            $handoffErrors[] = 'paid_writing: raw prompt has no {{input}} to receive the outline/vocabulary artifact';
        }

        return [
            'complete' => $error === null && $missing === [] && $handoffErrors === [],
            'missing' => $missing === [] ? new \stdClass : $missing,
            'resolution_error' => $error,
            'handoff_errors' => $handoffErrors,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function contextExtras(array $base): array
    {
        $article = $base['article'] ?? null;

        return array_filter([
            'article_id' => $article instanceof SeoArticle ? (int) $article->id : null,
            'site_id' => (int) ($base['site_id'] ?? 0) ?: null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * The split executor's normalizeDirectBody / assemblePorts / bindVocabularyVariables are pure
     * (no AI provider use). When the provider stack is not bootable (e.g. minimal test container),
     * reuse those exact methods on an instance built without the constructor.
     */
    private function splitExecutor(): ArticleOutlineVocabularySplitExecutor
    {
        try {
            return app(ArticleOutlineVocabularySplitExecutor::class);
        } catch (\Throwable) {
            return (new \ReflectionClass(ArticleOutlineVocabularySplitExecutor::class))->newInstanceWithoutConstructor();
        }
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withFaqOutlineRequest(array $variables): array
    {
        if (! FaqOutlineRequestInstruction::enabled()) {
            return $variables;
        }
        try {
            $requests = app(ExternalAgentSpecializedFeatureService::class)->workflowContext()['requests'];
        } catch (\Throwable) {
            return $variables;
        }

        return FaqOutlineRequestInstruction::applyWhenRequested($variables, $requests);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withWritingMetaOwnership(array $variables, SeoProjectTask $task, ?SeoArticle $article): array
    {
        try {
            return app(ExternalAgentSpecializedFeatureService::class)->withWritingMetaOwnership($variables, $task, $article);
        } catch (\Throwable) {
            return $variables;
        }
    }

    /**
     * Mirrors ContentProjectRewriteKeywordCanonicalizer's keyword selection WITHOUT its WordPress push.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function withRewriteKeyword(SeoProjectTask $task, ?SeoArticle $article, array $variables, string $type): array
    {
        if ($type !== SeoProjectTask::TYPE_REWRITE || ! $article instanceof SeoArticle) {
            return $variables;
        }
        $projectKeyword = ContentProjectGenerationKeyword::effective($task);
        if ($projectKeyword !== '') {
            $target = Keyword::preparePhraseForStorage($projectKeyword);
        } else {
            try {
                $article->loadMissing(['articleMetas', 'site']);
                $target = ContentProjectItemIdentity::normalize(app(SeoAnalyzerService::class)->resolveFocusKeywordForArticle($article));
            } catch (\Throwable) {
                $target = '';
            }
            if ($target === '') {
                $target = ContentProjectItemIdentity::normalize($article->title !== null ? (string) $article->title : null);
            }
        }
        if ($target !== '') {
            $variables['focus_keyword'] = $target;
            $variables['keyword'] = $target;
        }

        return $variables;
    }

    /**
     * Run a resolver call and roll back any repair writes it performs (MCP reads never persist).
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function withoutPersisting(callable $fn): mixed
    {
        $connection = DB::connection((new SeoProjectTask)->getConnectionName());
        $connection->beginTransaction();
        try {
            return $fn();
        } finally {
            $connection->rollBack();
        }
    }
}
