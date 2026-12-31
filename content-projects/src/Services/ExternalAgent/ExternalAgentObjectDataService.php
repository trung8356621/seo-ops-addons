<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentObjectDataProvider;
use App\Api\ExternalAgent\ExternalAgentContext;
use App\Core\Sites\SiteAccess;
use App\Models\ExternalAgentCheckpoint;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\PromptLanguageVariableService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ProductContextResolver;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectLifecycle;
use RuntimeException;

/**
 * Read-only Object Data MCP provider for External Agents (`project:read`).
 *
 * Implements:
 * - project.object_info
 * - project.object_item
 * - article.single
 *
 * Reuses TaskTestInputResolver, ContentProjectLifecycle, and SiteAccess.
 * Never mutates business data, never creates Jobs/Runs, and never leaks credentials.
 */
final class ExternalAgentObjectDataService implements ExternalAgentObjectDataProvider
{
    public const SEEK_NEXT_ELIGIBLE = 'next_eligible';

    public const SEEK_DEFAULT_SCAN = 200;

    /** Server-side cap of one seek call; the caller continues with scan.next_seek_index. */
    public const SEEK_MAX_SCAN = 500;

    private const SEEK_CHUNK = 100;

    private const SEEK_PASSED_LIST_LIMIT = 50;

    public function __construct(
        private readonly SiteAccess $siteAccess,
        private readonly ContentProjectLifecycle $lifecycle,
        private readonly ExternalAgentGenerationInputService $generationInput,
    ) {}

    public function getObjectInfo(ExternalAgentContext $context, string $objectType, string $objectId): array
    {
        $resolved = $this->resolveObjectScope($context, $objectType, $objectId);
        $projects = $resolved['projects'];
        $orderedTaskIds = $this->orderedTaskIds($projects, $resolved['site_ids']);
        $total = count($orderedTaskIds);
        $fingerprint = $this->computeFingerprint($orderedTaskIds);

        return [
            'object_type' => $resolved['object_type'],
            'object_id' => $resolved['object_id'],
            'scope' => [
                'account_owner_id' => $context->accountOwnerId(),
                'site_ids' => $resolved['site_ids'],
                'project_count' => $projects->count(),
            ],
            'projects' => $projects->map(static fn (SeoProject $p): array => [
                'project_id' => (int) $p->id,
                'name' => (string) $p->name,
                'site_id' => $p->site_id !== null ? (int) $p->site_id : null,
                'month' => $p->month?->format('Y-m'),
            ])->values()->all(),
            'last_generation_info' => $this->resolveCheckpointInfo($context, $resolved['object_type'], $resolved['object_id'], $total, $fingerprint),
            'items' => [
                'total' => $total,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveCheckpointInfo(
        ExternalAgentContext $context,
        string $objectType,
        string $objectId,
        int $total,
        string $fingerprint,
    ): array {
        $ownerId = (int) ($context->accountOwnerId() ?? 0);
        $siteScopeKey = $context->scopedSiteId() !== null && $context->scopedSiteId() > 0
            ? 'site:'.(int) $context->scopedSiteId()
            : 'all';

        try {
            $conn = (new ExternalAgentCheckpoint)->getConnectionName() ?? config('database.core_connection', 'mysql');
            if ($ownerId > 0 && Schema::connection($conn)->hasTable('external_agent_checkpoints')) {
                $ckpt = ExternalAgentCheckpoint::query()
                    ->where('account_owner_id', $ownerId)
                    ->where('site_scope_key', $siteScopeKey)
                    ->where('object_type', $objectType)
                    ->where('object_id', $objectId)
                    ->first();

                if ($ckpt instanceof ExternalAgentCheckpoint) {
                    return [
                        'last_processed_index' => $ckpt->last_processed_index,
                        'next_index' => (int) $ckpt->next_index,
                        'total_items' => $total,
                        'items_fingerprint' => $fingerprint,
                        'stored_fingerprint' => $ckpt->items_fingerprint,
                        'fingerprint_matched' => $ckpt->items_fingerprint === null || $ckpt->items_fingerprint === $fingerprint,
                        'last_action' => $ckpt->last_action,
                        'updated_at' => $ckpt->updated_at?->toIso8601String(),
                        'checkpoint_source' => 'external_agent_checkpoints',
                    ];
                }
            }
        } catch (\Throwable) {
        }

        return [
            'last_processed_index' => null,
            'next_index' => 0,
            'total_items' => $total,
            'items_fingerprint' => $fingerprint,
            'checkpoint_source' => 'none',
        ];
    }

    /**
     * @param  array{seek?: string|null, regenerate_existing?: bool, max_scan?: int|null}  $options
     */
    public function getObjectItem(ExternalAgentContext $context, string $objectType, string $objectId, int $index, array $options = []): array
    {
        if ($index < 0) {
            throw new InvalidArgumentException('index must be a non-negative integer (0-based).');
        }
        $seek = strtolower(trim((string) ($options['seek'] ?? '')));
        if ($seek !== '' && $seek !== self::SEEK_NEXT_ELIGIBLE) {
            throw new InvalidArgumentException("Unsupported seek '{$seek}'. Allowed: next_eligible.");
        }
        $regenerate = ($options['regenerate_existing'] ?? false) === true;

        $resolved = $this->resolveObjectScope($context, $objectType, $objectId);
        $projects = $resolved['projects'];
        $orderedTaskIds = $this->orderedTaskIds($projects, $resolved['site_ids']);
        $total = count($orderedTaskIds);

        if ($seek !== '') {
            return $this->seekNextEligible($resolved, $orderedTaskIds, $index, $regenerate, $options['max_scan'] ?? null);
        }

        if ($index >= $total) {
            throw new RuntimeException("Index {$index} is out of bounds (total_items={$total}).", 404);
        }

        $task = $this->loadItemTask($orderedTaskIds[$index]);
        $base = $this->generationInput->forTask($task, $resolved['site_ids']);

        // Backward compatible: without seek the full item is returned as before, plus its eligibility.
        return $this->buildItemView($resolved, $orderedTaskIds, $index, $task, $base) + [
            'eligibility' => ExternalAgentItemEligibility::classify((int) $task->id, $regenerate),
        ];
    }

    /**
     * Read-only scan from $fromIndex: passes consecutive generated items and stops at the first item that is
     * not generated. Full generation context only for an eligible item with complete variables.
     * Never touches the checkpoint; the caller advances it with bulk.pass_from_index on its next write/skip.
     *
     * @param  array{object_type: string, object_id: string, site_ids: list<int>, projects: Collection<int, SeoProject>}  $resolved
     * @param  list<int>  $orderedTaskIds
     * @return array<string, mixed>
     */
    private function seekNextEligible(array $resolved, array $orderedTaskIds, int $fromIndex, bool $regenerate, mixed $maxScanRaw): array
    {
        $total = count($orderedTaskIds);
        if ($fromIndex > $total) {
            throw new RuntimeException("Index {$fromIndex} is out of bounds (total_items={$total}).", 404);
        }
        $maxScan = is_numeric($maxScanRaw) ? (int) $maxScanRaw : self::SEEK_DEFAULT_SCAN;
        $maxScan = max(1, min(self::SEEK_MAX_SCAN, $maxScan));

        $cursor = $fromIndex;
        $scanned = 0;
        $passed = [];
        $stop = null;
        while ($stop === null && $cursor < $total && $scanned < $maxScan) {
            $chunk = array_slice($orderedTaskIds, $cursor, min(self::SEEK_CHUNK, $maxScan - $scanned));
            $classified = ExternalAgentItemEligibility::classifyMany($chunk, $regenerate);
            foreach ($chunk as $taskId) {
                $scanned++;
                $eligibility = $classified[$taskId];
                if ($eligibility['state'] !== ExternalAgentItemEligibility::GENERATED) {
                    $stop = ['index' => $cursor, 'task_id' => $taskId, 'eligibility' => $eligibility];
                    break;
                }
                $passed[] = ['index' => $cursor, 'task_id' => $taskId, 'reason' => $eligibility['reason']];
                $cursor++;
            }
        }

        $scan = [
            'mode' => self::SEEK_NEXT_ELIGIBLE,
            'from_index' => $fromIndex,
            'stop_index' => $stop['index'] ?? null,
            'next_seek_index' => $stop === null ? $cursor : null,
            'scanned' => $scanned,
            'max_scan' => $maxScan,
            'passed_count' => count($passed),
            'passed' => array_slice($passed, 0, self::SEEK_PASSED_LIST_LIMIT),
            'passed_truncated' => count($passed) > self::SEEK_PASSED_LIST_LIMIT,
            // Send as bulk.pass_from_index with the write/skip of the stop item (or of the last passed item).
            'pass_from_index' => $passed !== [] ? $fromIndex : null,
            'regenerate_existing' => $regenerate,
        ];
        $head = [
            'object_type' => $resolved['object_type'],
            'object_id' => $resolved['object_id'],
            'total_items' => $total,
            'items_fingerprint' => $this->computeFingerprint($orderedTaskIds),
        ];

        if ($stop === null) {
            $scan['stop_reason'] = $cursor >= $total ? 'end' : 'scan_limit';
            $last = $passed !== [] ? $passed[count($passed) - 1] : null;
            $scan['last_passed'] = $last;

            return $head + ['index' => null, 'generation_context_included' => false, 'eligibility' => null, 'scan' => $scan];
        }

        $task = $this->loadItemTask($stop['task_id']);
        $article = $task->article instanceof SeoArticle ? $task->article : null;
        $eligibility = $stop['eligibility'];
        $base = null;
        if ($eligibility['state'] === ExternalAgentItemEligibility::ELIGIBLE) {
            $base = $this->generationInput->forTask($task, $resolved['site_ids']);
            $variablesStatus = $this->generationInput->status($base);
            if (($variablesStatus['complete'] ?? false) !== true) {
                $eligibility = ['state' => ExternalAgentItemEligibility::VARIABLES_INCOMPLETE, 'reason' => 'variables_incomplete', 'eligible_reason' => $eligibility['reason']] + $eligibility;
                $scan['stop_reason'] = ExternalAgentItemEligibility::VARIABLES_INCOMPLETE;

                return $head + [
                    'index' => $stop['index'],
                    'generation_context_included' => false,
                    'eligibility' => $eligibility,
                    'identity' => $this->buildIdentity($task, $article),
                    'status' => $this->buildStatusSummary($task, $article),
                    'variables_status' => $variablesStatus,
                    'result_target' => $this->buildResultTarget($task, $article),
                    'scan' => $scan,
                ];
            }
            $scan['stop_reason'] = ExternalAgentItemEligibility::ELIGIBLE;

            return $this->buildItemView($resolved, $orderedTaskIds, $stop['index'], $task, $base) + [
                'generation_context_included' => true,
                'eligibility' => $eligibility,
                'scan' => $scan,
            ];
        }

        $scan['stop_reason'] = $eligibility['state'];

        return $head + [
            'index' => $stop['index'],
            'generation_context_included' => false,
            'eligibility' => $eligibility,
            'identity' => $this->buildIdentity($task, $article),
            'status' => $this->buildStatusSummary($task, $article),
            'result_target' => $this->buildResultTarget($task, $article),
            'scan' => $scan,
        ];
    }

    private function loadItemTask(int $taskId): SeoProjectTask
    {
        $task = SeoProjectTask::query()->with(['article', 'project', 'site'])->find($taskId);
        if (! $task instanceof SeoProjectTask) {
            throw new RuntimeException("Task {$taskId} was not found.", 404);
        }

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildResultTarget(SeoProjectTask $task, ?SeoArticle $article): array
    {
        return [
            'task_id' => (int) $task->id,
            'project_id' => (int) $task->project_id,
            'site_id' => (int) $task->site_id,
            'article_id' => $article !== null ? (int) $article->id : ($task->article_id !== null && $task->article_id > 0 ? (int) $task->article_id : null),
            'article_exists' => $article !== null,
            // Pass back as article.result_write.expected_document_version when updating an existing Article.
            'document_version' => $article !== null ? (int) ($article->document_version ?? 0) : null,
        ];
    }

    /**
     * Full generation context of one item (unchanged project.object_item shape).
     *
     * @param  array{object_type: string, object_id: string, site_ids: list<int>, projects: Collection<int, SeoProject>}  $resolved
     * @param  list<int>  $orderedTaskIds
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function buildItemView(array $resolved, array $orderedTaskIds, int $index, SeoProjectTask $task, array $base): array
    {
        $total = count($orderedTaskIds);
        $article = $task->article instanceof SeoArticle ? $task->article : null;
        $vars = $this->displayVariables($base['variables']);

        return [
            'object_type' => $resolved['object_type'],
            'object_id' => $resolved['object_id'],
            'index' => $index,
            'total_items' => $total,
            'items_fingerprint' => $this->computeFingerprint($orderedTaskIds),
            'identity' => $this->buildIdentity($task, $article),
            'json_idea' => $this->buildJsonIdea($task),
            'content_type' => SeoProjectTask::normalizePostType($task->post_type),
            'variables' => $this->stepView($base),
            'variables_status' => $this->generationInput->status($base),
            'internal_vocabulary' => $this->generationInput->internalVocabularyPreview($base),
            'specialized_features' => $this->specializedView($task, $article),
            'site_context' => $this->buildSiteContext($task->site instanceof Site ? $task->site : null, $vars),
            'status' => $this->buildStatusSummary($task, $article),
            'last_successful_generation' => $this->buildLastGenerationSummary($task, $article),
            'result_target' => $this->buildResultTarget($task, $article),
        ];
    }

    public function getSingleArticle(ExternalAgentContext $context, int $articleId): array
    {
        $siteIds = $this->accessibleSiteIds($context);
        if ($siteIds === []) {
            throw new RuntimeException('No accessible sites in connection scope.', 403);
        }

        $article = SeoArticle::query()->with(['site', 'articleMetas'])->find($articleId);
        if (! $article instanceof SeoArticle) {
            throw new RuntimeException("Article {$articleId} was not found.", 404);
        }

        $articleSiteId = (int) ($article->site_id ?? 0);
        if (! in_array($articleSiteId, $siteIds, true)) {
            throw new RuntimeException("Article {$articleId} is outside connection site/account scope.", 403);
        }

        $task = SeoProjectTask::query()
            ->active()
            ->where('article_id', $articleId)
            ->orderByDesc('id')
            ->first();

        $base = $task instanceof SeoProjectTask
            ? $this->generationInput->forTask($task, $siteIds)
            : $this->generationInput->forArticle($article, $siteIds);
        $vars = $this->displayVariables($base['variables']);

        $site = $article->site instanceof Site ? $article->site : Site::query()->find($articleSiteId);
        $postType = $task instanceof SeoProjectTask
            ? SeoProjectTask::normalizePostType($task->post_type)
            : SeoProjectTask::normalizePostType((string) ($article->post_type ?? SeoProjectTask::POST_TYPE_POST));

        return [
            'mode' => 'single_article',
            'affects_bulk_checkpoint' => false,
            'identity' => $task instanceof SeoProjectTask
                ? $this->buildIdentity($task, $article)
                : [
                    'task_id' => null,
                    'item_ref' => null,
                    'project_id' => null,
                    'site_id' => $articleSiteId,
                    'article_id' => (int) $article->id,
                    'article_ref' => 'article:'.(int) $article->id,
                    'article_id_pending' => false,
                ],
            'json_idea' => $task instanceof SeoProjectTask ? $this->buildJsonIdea($task) : [
                'type' => SeoProjectTask::TYPE_REWRITE,
                'post_type' => $postType,
                'title' => (string) ($article->title ?? ''),
                'keyword' => (string) ($vars['focus_keyword'] ?? $vars['keyword'] ?? ''),
            ],
            'content_type' => $postType,
            'variables' => $this->stepView($base),
            'variables_status' => $this->generationInput->status($base),
            'internal_vocabulary' => $this->generationInput->internalVocabularyPreview($base),
            'specialized_features' => $this->specializedView($task instanceof SeoProjectTask ? $task : null, $article),
            'site_context' => $this->buildSiteContext($site instanceof Site ? $site : null, $vars),
            'current_content' => [
                'article_id' => (int) $article->id,
                'title' => (string) ($article->title ?? ''),
                'slug' => (string) ($article->slug ?? ''),
                'status' => (string) ($article->status ?? ''),
                'review_status' => $article->review_status,
                'language' => $article->language,
                // articles.body is the canonical stored HTML body (content is a legacy column).
                'content' => (string) (($article->body ?? '') !== '' ? $article->body : ($article->content ?? '')),
                'content_format' => 'html',
                'document_version' => (int) ($article->document_version ?? 0),
            ],
            'status' => $task instanceof SeoProjectTask
                ? $this->buildStatusSummary($task, $article)
                : [
                    'task_status' => null,
                    'article_status' => (string) ($article->status ?? ''),
                    'review_status' => $article->review_status,
                ],
            'last_successful_generation' => $this->buildLastGenerationSummary($task, $article),
        ];
    }

    /**
     * @return array{
     *   object_type: string,
     *   object_id: string,
     *   site_ids: list<int>,
     *   projects: Collection<int, SeoProject>
     * }
     */
    private function resolveObjectScope(ExternalAgentContext $context, string $objectType, string $objectId): array
    {
        $objectType = strtolower(trim($objectType));
        $objectId = trim($objectId);
        $siteIds = $this->accessibleSiteIds($context);

        if ($siteIds === []) {
            throw new RuntimeException('No accessible sites in connection scope.', 403);
        }

        $projects = ExternalAgentObjectScope::resolveProjects($objectType, $objectId, $siteIds);

        return [
            'object_type' => $objectType,
            'object_id' => $objectType === 'project' ? (string) (int) $objectId : $objectId,
            'site_ids' => $siteIds,
            'projects' => $projects,
        ];
    }

    /**
     * @return list<int>
     */
    private function accessibleSiteIds(ExternalAgentContext $context): array
    {
        $ownerId = (int) ($context->accountOwnerId() ?? 0);
        if ($ownerId <= 0) {
            return [];
        }

        $scopedSiteId = $context->effectiveSiteId();
        if ($scopedSiteId !== null && $scopedSiteId > 0) {
            if (! $context->connection->allowsSite($scopedSiteId)) {
                throw new RuntimeException('Requested site is outside connection scope.', 403);
            }
            if (! $this->siteAccess->canAccessSite($scopedSiteId, fallbackOwnerId: $ownerId)) {
                throw new RuntimeException('Requested site is outside account scope.', 403);
            }

            return [$scopedSiteId];
        }

        if (method_exists($context, 'effectiveSiteIds')) {
            // Exclude-mode connections: account sites minus excluded ones (never wider than the account).
            return $context->effectiveSiteIds();
        }

        return $this->siteAccess->accessibleSiteIds(fallbackOwnerId: $ownerId);
    }

    /**
     * Deterministic, stable item ordering:
     * projects ordered (site_id ASC, id ASC), tasks within each project ordered (id ASC).
     *
     * @param  Collection<int, SeoProject>  $projects
     * @return list<int>
     */
    private function orderedTaskIds(Collection $projects, array $siteIds): array
    {
        return ExternalAgentObjectScope::orderedTaskIds($projects, $siteIds);
    }

    /**
     * @param  list<int>  $orderedTaskIds
     */
    private function computeFingerprint(array $orderedTaskIds): string
    {
        return ExternalAgentObjectScope::fingerprint($orderedTaskIds);
    }

    /**
     * Display copy (site_context): {{language}} resolved exactly as PromptRunnerService::compilePrompt does.
     *
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    private function displayVariables(array $vars): array
    {
        try {
            return app(PromptLanguageVariableService::class)->mergeInto($vars);
        } catch (\Throwable) {
            return $vars;
        }
    }

    /**
     * Per step: the ACTIVE raw prompt placeholders, values SEO-OPS resolves from item data, and the
     * placeholders that must come from intermediate outputs (via prompt.step_input).
     *
     * @param  array<string, mixed>  $base
     * @return array<string, array<string, mixed>>
     */
    private function stepView(array $base): array
    {
        $describe = [
            'outline' => 'Raw Outline markdown from step 1.',
            'input' => 'Call prompt.step_input (step=paid_writing, outline, vocabulary) and use its variables.input; it is built by the same formatter as the internal Generator (ArticleWritingInputFormatter).',
        ];
        $out = [];
        foreach (array_keys(ExternalAgentGenerationInputService::HOOKS) as $step) {
            $intermediate = $this->generationInput->intermediatePlaceholders($step);
            $values = $this->generationInput->placeholderValues($step, $this->generationInput->itemStepVariables($base, $step));
            foreach ($intermediate as $name) {
                unset($values[$name]);
            }
            $required = [];
            foreach ($intermediate as $name) {
                $required[$name] = $describe[$name] ?? 'Produced from an earlier step.';
            }
            $out[$step] = [
                'placeholders' => $this->generationInput->placeholders($step),
                'resolved' => $values === [] ? new \stdClass : $values,
                'intermediate_required' => $required === [] ? new \stdClass : $required,
            ];
        }

        return $out;
    }

    /**
     * prompt.step_input — canonical placeholder values (+ dry-compiled prompt) for one step, built with
     * the internal Generator's builders. Read-only.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function getStepInput(ExternalAgentContext $context, array $args): array
    {
        $step = strtolower(trim((string) ($args['step'] ?? '')));
        $specializedStep = in_array($step, [ExternalAgentSpecializedFeatureService::STEP_FEATURED_SNIPPET, ExternalAgentSpecializedFeatureService::STEP_POST_SNIPPET], true);
        if (! $specializedStep && ! array_key_exists($step, ExternalAgentGenerationInputService::HOOKS)) {
            throw new InvalidArgumentException('step must be one of: outline, vocabulary, paid_writing, featured_snippet, post_snippet.');
        }
        $siteIds = $this->accessibleSiteIds($context);
        if ($siteIds === []) {
            throw new RuntimeException('No accessible sites in connection scope.', 403);
        }

        $taskId = isset($args['task_id']) && is_numeric($args['task_id']) ? (int) $args['task_id'] : 0;
        $articleId = isset($args['article_id']) && is_numeric($args['article_id']) ? (int) $args['article_id'] : 0;
        $task = null;
        if ($taskId > 0) {
            $task = SeoProjectTask::query()->with(['article', 'site'])->find($taskId);
            if (! $task instanceof SeoProjectTask || $task->archived_at !== null) {
                throw new RuntimeException("Task {$taskId} was not found.", 404);
            }
            if (! in_array((int) $task->site_id, $siteIds, true)) {
                throw new RuntimeException("Task {$taskId} is outside connection site/account scope.", 403);
            }
            $base = $this->generationInput->forTask($task, $siteIds);
        } elseif ($articleId > 0) {
            $article = SeoArticle::query()->with(['site'])->find($articleId);
            if (! $article instanceof SeoArticle) {
                throw new RuntimeException("Article {$articleId} was not found.", 404);
            }
            if (! in_array((int) $article->site_id, $siteIds, true)) {
                throw new RuntimeException("Article {$articleId} is outside connection site/account scope.", 403);
            }
            $task = SeoProjectTask::query()->active()->where('article_id', $articleId)->orderByDesc('id')->first();
            $base = $task instanceof SeoProjectTask
                ? $this->generationInput->forTask($task, $siteIds)
                : $this->generationInput->forArticle($article, $siteIds);
        } else {
            throw new InvalidArgumentException('task_id or article_id is required.');
        }
        // Eligibility is re-checked BEFORE any prompt is compiled (read-only refusal, nothing is written).
        if ($task instanceof SeoProjectTask) {
            ExternalAgentItemEligibility::assertGenerationAllowed(
                (int) $task->id,
                bulk: $taskId > 0,
                regenerateExisting: ($args['regenerate_existing'] ?? false) === true,
            );
        }
        if (($base['error'] ?? null) !== null) {
            throw new RuntimeException('Variables could not be resolved for this target: '.$base['error'], 422);
        }

        if ($specializedStep) {
            $targetArticle = $base['article'] ?? null;
            $targetArticle = $targetArticle instanceof SeoArticle ? $targetArticle : null;
            $specialized = app(ExternalAgentSpecializedFeatureService::class);
            $descriptor = $specialized->resolve($task instanceof SeoProjectTask ? $task : null, $targetArticle);
            $result = $specialized->stepInput($step, $base, $task instanceof SeoProjectTask ? $task : null, $targetArticle, $descriptor, $args);

            return array_merge($result, [
                'target' => [
                    'task_id' => $task?->id !== null ? (int) $task->id : null,
                    'article_id' => $targetArticle instanceof SeoArticle ? (int) $targetArticle->id : null,
                    'site_id' => (int) ($base['site_id'] ?? 0),
                    'task_type' => $base['task_type'] ?? null,
                ],
                'specialized_features_fingerprint' => $descriptor['fingerprint'],
            ]);
        }

        $outline = isset($args['outline']) && is_string($args['outline']) ? trim($args['outline']) : '';
        $vocabulary = isset($args['vocabulary']) && is_string($args['vocabulary']) ? trim($args['vocabulary']) : '';
        if ($step === ExternalAgentGenerationInputService::STEP_VOCABULARY && $outline === '') {
            throw new InvalidArgumentException('step=vocabulary requires outline (raw Outline markdown from step 1).');
        }
        if ($step === ExternalAgentGenerationInputService::STEP_PAID_WRITING && ($outline === '' || $vocabulary === '')) {
            throw new InvalidArgumentException('step=paid_writing requires outline and vocabulary.');
        }

        // Task 1B.2: one Internal Vocabulary assembly per turn. The outline step has no outline yet, so
        // nothing is assembled there; vocabulary/paid_writing reuse the echoed snapshot when still valid.
        $supplement = null;
        if ($step !== ExternalAgentGenerationInputService::STEP_OUTLINE) {
            $supplement = $this->generationInput->supplementPlan(
                $base,
                $outline,
                isset($args['internal_vocabulary_snapshot']) && is_string($args['internal_vocabulary_snapshot'])
                    ? $args['internal_vocabulary_snapshot'] : null,
            );
        }
        $vars = $this->generationInput->stepVariables($base, $step, $outline, $vocabulary, $supplement['plan'] ?? null);
        $values = $this->generationInput->placeholderValues($step, $vars);
        $unresolved = array_keys(array_filter($values, static fn (string $v): bool => $v === ''));
        $compiled = null;
        $compileError = null;
        try {
            $compiled = $this->generationInput->compile($step, $vars);
        } catch (\Throwable $e) {
            $compileError = $e->getMessage();
        }
        $leftover = [];
        if (is_string($compiled) && preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', $compiled, $m) > 0) {
            $leftover = array_values(array_unique($m[1]));
        }
        $prompt = $this->generationInput->prompt($step);
        $internal = $supplement !== null ? $this->generationInput->internalVocabulary($base, $outline, $supplement['plan']) : null;
        $final = $supplement !== null && $step === ExternalAgentGenerationInputService::STEP_PAID_WRITING
            ? $this->generationInput->finalVocabularyResult($base, $vocabulary, $outline, $supplement['plan'])
            : null;
        $article = $base['article'] ?? null;
        $include = ! array_key_exists('include_compiled_prompt', $args) || (bool) $args['include_compiled_prompt'];

        return [
            'step' => $step,
            'hook_key' => ExternalAgentGenerationInputService::HOOKS[$step],
            'prompt_id' => $prompt?->id !== null ? (int) $prompt->id : null,
            'prompt_content_sha256' => $prompt !== null ? hash('sha256', (string) ($prompt->markdown_content ?? '')) : null,
            'business_facts' => $base['variables']['business_facts_ref'] ?? null, // which confirmed facts this prompt carries
            'target' => [
                'task_id' => $task?->id !== null ? (int) $task->id : null,
                'article_id' => $article instanceof SeoArticle ? (int) $article->id : null,
                'site_id' => (int) ($base['site_id'] ?? 0),
                'task_type' => $base['task_type'] ?? null,
            ],
            'placeholders' => $this->generationInput->placeholders($step),
            'variables' => $values === [] ? new \stdClass : $values,
            'unresolved_placeholders' => $unresolved,
            'vocabulary' => [
                'internal_markdown' => $internal['markdown'] ?? null,
                'internal_sufficient' => $internal['sufficient'] ?? null,
                'ai_step_required' => $internal['ai_step_required'] ?? null,
                'gaps' => $internal !== null ? ($internal['gaps'] === [] ? new \stdClass : $internal['gaps']) : null,
                'final_markdown' => $final?->markdown,
                'supplement_stats' => $final?->stats,
                'internal_vocabulary_snapshot' => $supplement['snapshot'] ?? null,
                'snapshot_reused' => $supplement['snapshot_reused'] ?? null,
                'snapshot_status' => $supplement['snapshot_status'] ?? null,
            ],
            'compiled_prompt' => $include ? $compiled : null,
            'compiled_prompt_sha256' => is_string($compiled) ? hash('sha256', $compiled) : null,
            'compiled_unresolved_placeholders' => $leftover,
            'compile_error' => $compileError,
            'mutated' => false,
        ];
    }

    /**
     * specialized_features (FAQ / Featured Snippet / Meta Description) resolved with the internal
     * Generator's workflow configuration. Never fails the read: a resolution error is reported inline.
     *
     * @return array<string, mixed>
     */
    private function specializedView(?SeoProjectTask $task, ?SeoArticle $article): array
    {
        try {
            $specialized = app(ExternalAgentSpecializedFeatureService::class);

            return $specialized->publicView($specialized->resolve($task, $article));
        } catch (\Throwable $e) {
            return ['source' => 'error', 'error' => $e->getMessage(), 'any_required' => null];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildIdentity(SeoProjectTask $task, ?SeoArticle $article): array
    {
        $articleId = $article !== null
            ? (int) $article->id
            : ($task->article_id !== null && $task->article_id > 0 ? (int) $task->article_id : null);

        return [
            'task_id' => (int) $task->id,
            'item_ref' => 'item:'.(int) $task->id,
            'project_id' => (int) $task->project_id,
            'site_id' => (int) $task->site_id,
            'article_id' => $articleId,
            'article_ref' => $articleId !== null ? 'article:'.$articleId : null,
            'article_id_pending' => $articleId === null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildJsonIdea(SeoProjectTask $task): array
    {
        $origin = null;
        try {
            $origin = $task->itemOrigin;
        } catch (\Throwable) {
            $origin = null;
        }

        return [
            'type' => SeoProjectTask::normalizeType($task->type),
            'post_type' => SeoProjectTask::normalizePostType($task->post_type),
            'keyword' => $task->keyword !== null ? (string) $task->keyword : null,
            'title' => $task->title !== null ? (string) $task->title : null,
            'secondary_description' => $task->secondary_description !== null ? (string) $task->secondary_description : null,
            // On a rewrite this column holds the reason of the audit, which describes no product.
            'gallery_description' => $task->description !== null && ProductContextResolver::describesProduct($task) ? (string) $task->description : null,
            'loai_san_pham' => $task->loai_san_pham !== null ? (string) $task->loai_san_pham : null,
            // The two fields above are as stored, for existing clients; this one tells the brief and the settled design apart.
            'product' => SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT
                ? app(ProductContextResolver::class)->forTask($task) : null,
            'source_content' => $task->source_content !== null ? (string) $task->source_content : null,
            'rewrite_mode' => $task->rewrite_mode !== null ? (string) $task->rewrite_mode : null,
            'target_date' => $task->target_date?->toDateString(),
            'origin_source' => $origin instanceof SeoContentProjectItemOrigin ? $origin->source_type : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    private function buildSiteContext(?Site $site, array $vars): array
    {
        return [
            'site_id' => $site !== null ? (int) $site->id : ($vars['site_id'] ?? null),
            'domain' => $site !== null ? (string) $site->domain : null,
            'language' => $vars['language'] ?? null,
            'tone' => $vars['tone'] ?? null,
            'site_short_description' => $vars['site_short_description'] ?? null,
            'site_cta' => $vars['site_cta'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStatusSummary(SeoProjectTask $task, ?SeoArticle $article): array
    {
        $lifecycleState = null;
        try {
            $lifecycleState = $this->lifecycle->resolveState($task, $article)->lifecycleState->value;
        } catch (\Throwable) {
            $lifecycleState = (string) $task->status;
        }

        return [
            'task_status' => (string) $task->status,
            'lifecycle' => $lifecycleState,
            'is_generated' => $article !== null && (string) $task->status === SeoProjectTask::STATUS_COMPLETED,
            'article_status' => $article !== null ? (string) ($article->status ?? '') : null,
            'review_status' => $article?->review_status,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildLastGenerationSummary(?SeoProjectTask $task, ?SeoArticle $article): ?array
    {
        $generatedAt = $article?->last_ai_content_at?->toIso8601String()
            ?? $task?->completed_at?->toIso8601String();

        if ($generatedAt === null) {
            return null;
        }

        return [
            'generated_at' => $generatedAt,
            'source' => $article?->last_ai_content_at !== null ? 'article.last_ai_content_at' : 'task.completed_at',
        ];
    }
}
