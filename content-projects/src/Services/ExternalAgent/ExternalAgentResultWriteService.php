<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentResultWriteProvider;
use App\Api\ExternalAgent\ExternalAgentContext;
use App\Core\Sites\SiteAccess;
use App\Models\ExternalAgentCheckpoint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ArticleGenerationInputResolver;
use RuntimeException;

/**
 * External Agent Result Write & Bulk Checkpoint service (`article:result:write`).
 *
 * Reuses PromptTestPublishService (parse, normalize, FAQ/CTA, guarded body write),
 * ArticleGenerationLengthValidator, and PromptResult (AI History).
 * Never calls Model APIs, never invents a parallel Article persistence pipeline.
 */
final class ExternalAgentResultWriteService implements ExternalAgentResultWriteProvider
{
    public const CANONICAL_PROMPT_KEY = 'external_agent.article.generate';

    /** Article meta holding the request_id whose body write was last committed (partial-failure recovery). */
    public const REQUEST_MARKER_META = 'external_agent_last_request_id';

    public function __construct(
        private readonly SiteAccess $siteAccess,
        private readonly PromptTestPublishService $publishService,
        private readonly ArticleGenerationLengthValidator $lengthValidator,
        private readonly SeoPromptSettingsService $promptSettings,
        private readonly ExternalAgentGenerationInputService $generationInput,
    ) {}

    public function writeResult(ExternalAgentContext $context, array $payload): array
    {
        $requestId = isset($payload['request_id']) && is_string($payload['request_id']) ? trim($payload['request_id']) : '';
        if ($requestId === '' || mb_strlen($requestId) > 120) {
            throw new InvalidArgumentException('request_id is required (max 120 chars).');
        }

        $target = is_array($payload['result_target'] ?? null) ? $payload['result_target'] : [];
        $outline = isset($payload['outline']) && is_string($payload['outline']) ? trim($payload['outline']) : '';
        $vocabulary = isset($payload['vocabulary']) && is_string($payload['vocabulary']) ? trim($payload['vocabulary']) : '';
        $articleBody = isset($payload['article_body']) && is_string($payload['article_body']) ? trim($payload['article_body']) : '';
        $promptBundleHash = isset($payload['prompt_bundle_sha256']) && is_string($payload['prompt_bundle_sha256'])
            ? trim($payload['prompt_bundle_sha256'])
            : null;
        $promptBundleVersion = is_array($payload['prompt_bundle_version'] ?? null) || is_string($payload['prompt_bundle_version'] ?? null)
            ? $payload['prompt_bundle_version']
            : null;
        $expectedDocVersion = array_key_exists('expected_document_version', $payload) && $payload['expected_document_version'] !== null
            ? (int) $payload['expected_document_version']
            : null;
        $bulk = is_array($payload['bulk'] ?? null) ? $payload['bulk'] : null;

        if ($outline === '' || $vocabulary === '' || $articleBody === '') {
            throw new InvalidArgumentException('outline, vocabulary, and article_body are required and must be non-empty.');
        }

        // 1. Idempotency check BEFORE any mutation
        $existingHistory = $this->findExistingReceipt($requestId, $context);
        if ($existingHistory instanceof PromptResult) {
            $snapshot = is_array($existingHistory->input_snapshot) ? $existingHistory->input_snapshot : [];
            $existingArticleId = (int) ($snapshot['article_id'] ?? 0);
            $existingTaskId = isset($snapshot['task_id']) ? (int) $snapshot['task_id'] : null;

            // A request_id is a retry key for ONE target; reusing it for another target is a client bug.
            $reqTaskId = isset($target['task_id']) && is_numeric($target['task_id']) ? (int) $target['task_id'] : 0;
            $reqArticleId = isset($target['article_id']) && is_numeric($target['article_id']) ? (int) $target['article_id'] : 0;
            if (($reqTaskId > 0 && $reqTaskId !== (int) $existingTaskId)
                || ($reqArticleId > 0 && $reqArticleId !== $existingArticleId)) {
                throw new RuntimeException("request_id '{$requestId}' was already used for a different result_target.", 409);
            }
            $existingArticle = $existingArticleId > 0 ? SeoArticle::query()->find($existingArticleId) : null;

            $checkpoint = null;
            if ($bulk !== null) {
                $bulkScope = $this->validateBulkScope($context, $bulk, $existingTaskId);
                $checkpoint = $this->advanceCheckpoint(
                    $context,
                    $bulkScope['object_type'],
                    $bulkScope['object_id'],
                    $bulkScope['index'],
                    $bulkScope['total_items'],
                    $bulkScope['items_fingerprint'],
                    $existingTaskId,
                    'result_write',
                );
            }

            return [
                'status' => 'already_saved',
                'article_id' => $existingArticleId,
                'task_id' => $existingTaskId,
                'ai_history_id' => (int) $existingHistory->id,
                'document_version' => $existingArticle instanceof SeoArticle ? (int) ($existingArticle->document_version ?? 0) : null,
                'checkpoint' => $checkpoint,
            ];
        }

        // 2. Resolve & authorize target (task + article + site/account scope)
        $siteIds = $this->accessibleSiteIds($context);
        if ($siteIds === []) {
            throw new RuntimeException('No accessible sites in connection scope.', 403);
        }

        $taskId = isset($target['task_id']) && is_numeric($target['task_id']) ? (int) $target['task_id'] : null;
        $articleId = isset($target['article_id']) && is_numeric($target['article_id']) ? (int) $target['article_id'] : null;

        $task = null;
        if ($taskId !== null && $taskId > 0) {
            $task = SeoProjectTask::query()->find($taskId);
            if (! $task instanceof SeoProjectTask || $task->archived_at !== null) {
                throw new RuntimeException("Task {$taskId} was not found.", 404);
            }
            if (! in_array((int) $task->site_id, $siteIds, true)) {
                throw new RuntimeException("Task {$taskId} is outside connection site/account scope.", 403);
            }
            if (isset($target['project_id']) && (int) $target['project_id'] > 0 && (int) $target['project_id'] !== (int) $task->project_id) {
                throw new InvalidArgumentException('result_target.project_id does not match task.project_id.');
            }
            if ($articleId === null && $task->article_id !== null && (int) $task->article_id > 0) {
                $articleId = (int) $task->article_id;
            }
        }

        $article = null;
        $recovering = false;
        if ($articleId !== null && $articleId > 0) {
            $article = SeoArticle::query()->find($articleId);
            if (! $article instanceof SeoArticle) {
                throw new RuntimeException("Article {$articleId} was not found.", 404);
            }
            if (! in_array((int) $article->site_id, $siteIds, true)) {
                throw new RuntimeException("Article {$articleId} is outside connection site/account scope.", 403);
            }
            if ($task instanceof SeoProjectTask && (int) $task->article_id > 0 && (int) $task->article_id !== $articleId) {
                throw new InvalidArgumentException('result_target.article_id does not match the Article linked to task_id.');
            }
            // Recovery: this request_id already committed the body (marker written atomically with the
            // version bump) but a later step failed. Do not re-publish / re-bump, just finish the rest.
            $recovering = $this->articleRequestMarker($article) === $requestId;
            if (! $recovering && $expectedDocVersion !== null && (int) ($article->document_version ?? 0) !== $expectedDocVersion) {
                throw new RuntimeException(
                    "Document version conflict: expected {$expectedDocVersion}, current ".(int) ($article->document_version ?? 0).'.',
                    409,
                );
            }
        } elseif (! $task instanceof SeoProjectTask) {
            throw new InvalidArgumentException('Either result_target.task_id or result_target.article_id is required.');
        }

        $ownerSiteId = (int) ($task?->site_id ?? $article?->site_id ?? 0);
        if (isset($target['site_id']) && (int) $target['site_id'] > 0 && (int) $target['site_id'] !== $ownerSiteId) {
            throw new InvalidArgumentException('result_target.site_id does not match the target task/article site.');
        }

        // 3. Validate bulk scope, fingerprint & sequential order BEFORE creating/updating any Article
        $bulkScope = null;
        if ($bulk !== null) {
            $bulkScope = $this->validateBulkScope($context, $bulk, $task?->id !== null ? (int) $task->id : null);
            $this->assertCheckpointOrder($context, $bulkScope['object_type'], $bulkScope['object_id'], $bulkScope['index']);
        }

        // 4. Validate Paid Writing length contract BEFORE creating/updating any Article
        $postType = $task instanceof SeoProjectTask
            ? SeoProjectTask::normalizePostType($task->post_type)
            : SeoProjectTask::normalizePostType((string) ($article?->post_type ?? SeoProjectTask::POST_TYPE_POST));
        $targetWords = $this->promptSettings->resolveArticleLengthTarget($postType);
        $lengthEval = $this->lengthValidator->evaluate($articleBody, $targetWords);
        if ($lengthEval['outcome'] === ArticleGenerationLengthValidator::OUTCOME_FAILED) {
            throw new InvalidArgumentException(
                "Article body below hard minimum length ({$lengthEval['actual_words']} < {$lengthEval['hard_floor_words']} words)."
            );
        }

        // 4a. Final Task 2 vocabulary exactly as the internal Generator keeps it: internal vocabulary
        //     (site/article business data) wins when sufficient, otherwise it is merged with the agent's
        //     Discovery output (VocabularyFinalMerger). Agents never have to guess existing vocabulary.
        $vocabularySource = 'agent';
        $siteIdsForInput = $this->accessibleSiteIds($context);
        $inputBase = $task instanceof SeoProjectTask
            ? $this->generationInput->forTask($task, $siteIdsForInput)
            : ($article instanceof SeoArticle ? $this->generationInput->forArticle($article, $siteIdsForInput) : null);
        if (is_array($inputBase) && ($inputBase['error'] ?? null) === null) {
            try {
                $finalVocabulary = trim($this->generationInput->finalVocabulary($inputBase, $vocabulary));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('external_agent.result_write.vocabulary_merge_skipped', ['error' => $e->getMessage()]);
                $finalVocabulary = '';
            }
            if ($finalVocabulary !== '' && $finalVocabulary !== $vocabulary) {
                $vocabularySource = 'merged_internal';
                $vocabulary = $finalVocabulary;
            }
        }

        // 4b. Dry-run the canonical markdown → HTML pipeline (pure, no writes) so parser/normalizer/
        //     content-loss failures are rejected before any Article is created or touched.
        try {
            $this->publishService->prepareArticleContent(
                $article instanceof SeoArticle ? $article : (new SeoArticle)->forceFill(['site_id' => (int) $task->site_id]),
                $articleBody,
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgumentException('Article body rejected by content pipeline: '.$e->getMessage());
        }

        // 5. Create new SeoArticle only after all validations pass
        $isNewArticle = false;
        if (! $article instanceof SeoArticle) {
            $isNewArticle = true;
            $article = $this->createArticleForTask($task, $postType);

            // Atomic claim (compare-and-set on task.article_id): of two concurrent writes for the same
            // new Task only one may attach its Article; the loser discards its Article and gets 409.
            $claimed = SeoProjectTask::query()->whereKey((int) $task->id)->whereNull('article_id')
                ->update(['article_id' => (int) $article->id]);
            if ($claimed !== 1) {
                $this->discardNewArticle($article);
                throw new RuntimeException(
                    "Task {$task->id} already received an Article from another concurrent write; re-read the item before deciding to regenerate.",
                    409,
                );
            }
        }

        // 6–7. Persist body + skeleton + task link. A newly created Article is removed again (and the
        //      task claim released) if any step fails, so a retry never leaves an orphan / duplicate.
        try {
            [$freshArticle, $newVersion] = $this->persistArticleAndLinkTask(
                $article, $task, $outline, $vocabulary, $articleBody, $requestId, $recovering,
            );
        } catch (\Throwable $e) {
            if ($isNewArticle) {
                SeoProjectTask::query()->whereKey((int) $task->id)->where('article_id', (int) $article->id)
                    ->update(['article_id' => null]);
                $this->discardNewArticle($article);
            }
            throw $e;
        }

        // 8. Record AI History (PromptResult) identifying External Agent
        $history = PromptResult::query()->create([
            'canonical_prompt_key' => self::CANONICAL_PROMPT_KEY,
            'stage' => 'external_agent',
            'status' => 'completed',
            'site_id' => (int) $freshArticle->site_id,
            'user_id' => $context->accountOwnerId(),
            'content_project_id' => $task?->project_id !== null ? (int) $task->project_id : null,
            'project_item_id' => $task?->id !== null ? (int) $task->id : null,
            'correlation_id' => $requestId,
            'input_snapshot' => [
                'source' => 'external_agent',
                'external_agent_connection_id' => $context->connectionId(),
                'external_agent_connection_name' => $context->connectionName(),
                'article_id' => (int) $freshArticle->id,
                'task_id' => $task?->id !== null ? (int) $task->id : null,
                'prompt_bundle_sha256' => $promptBundleHash,
                'prompt_bundle_version' => $promptBundleVersion,
                'mode' => $bulkScope !== null ? 'bulk' : 'single',
                'bulk_object' => $bulkScope !== null
                    ? ['object_type' => $bulkScope['object_type'], 'object_id' => $bulkScope['object_id'], 'index' => $bulkScope['index']]
                    : null,
                'is_new_article' => $isNewArticle,
                'recovered_partial_write' => $recovering,
                'document_version' => $newVersion,
                'vocabulary_source' => $vocabularySource,
                'word_count' => $lengthEval['actual_words'],
                'length_outcome' => $lengthEval['outcome'],
            ],
            'token_usage' => null,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        // 9. Advance Bulk checkpoint ONLY after Article + Task + AI History succeed
        $checkpoint = null;
        if ($bulkScope !== null) {
            $checkpoint = $this->advanceCheckpoint(
                $context,
                $bulkScope['object_type'],
                $bulkScope['object_id'],
                $bulkScope['index'],
                $bulkScope['total_items'],
                $bulkScope['items_fingerprint'],
                $task?->id !== null ? (int) $task->id : null,
                'result_write',
            );
        }

        return [
            'status' => 'saved',
            'is_new_article' => $isNewArticle,
            'article_id' => (int) $freshArticle->id,
            'task_id' => $task?->id !== null ? (int) $task->id : null,
            'ai_history_id' => (int) $history->id,
            'document_version' => $newVersion,
            'length_validation' => [
                'actual_words' => $lengthEval['actual_words'],
                'target_words' => $lengthEval['target_words'],
                'outcome' => $lengthEval['outcome'],
                'warning_code' => $lengthEval['warning_code'],
            ],
            'checkpoint' => $checkpoint,
        ];
    }

    public function skipItem(ExternalAgentContext $context, array $payload): array
    {
        $objectType = isset($payload['object_type']) && is_string($payload['object_type']) ? trim($payload['object_type']) : '';
        $objectId = isset($payload['object_id']) ? trim((string) $payload['object_id']) : '';
        $indexRaw = $payload['index'] ?? null;
        $taskIdRaw = $payload['task_id'] ?? null;

        if ($objectType === '' || $objectId === '' || ! is_numeric($indexRaw) || ! is_numeric($taskIdRaw)) {
            throw new InvalidArgumentException('object_type, object_id, index, and task_id are required.');
        }

        $taskId = (int) $taskIdRaw;
        $bulkScope = $this->validateBulkScope($context, [
            'object_type' => $objectType,
            'object_id' => $objectId,
            'index' => (int) $indexRaw,
            'items_fingerprint' => $payload['items_fingerprint'] ?? null,
        ], $taskId);

        $this->assertCheckpointOrder($context, $bulkScope['object_type'], $bulkScope['object_id'], $bulkScope['index']);

        $checkpoint = $this->advanceCheckpoint(
            $context,
            $bulkScope['object_type'],
            $bulkScope['object_id'],
            $bulkScope['index'],
            $bulkScope['total_items'],
            $bulkScope['items_fingerprint'],
            $taskId,
            'skip',
        );

        return [
            'status' => 'skipped',
            'task_id' => $taskId,
            'reason' => isset($payload['reason']) && is_string($payload['reason']) ? trim($payload['reason']) : null,
            'mutated_article' => false,
            'checkpoint' => $checkpoint,
        ];
    }

    private function findExistingReceipt(string $requestId, ExternalAgentContext $context): ?PromptResult
    {
        try {
            $conn = (new PromptResult)->getConnectionName() ?? config('database.core_connection', 'mysql');
            if (! Schema::connection($conn)->hasTable('prompt_results')) {
                return null;
            }

            return PromptResult::query()
                ->where('canonical_prompt_key', self::CANONICAL_PROMPT_KEY)
                ->where('correlation_id', $requestId)
                ->where('user_id', $context->accountOwnerId())
                ->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Body first (the only step that can realistically fail: conflict / guarded write), then
     * Outline + Vocabulary skeleton, so a failed body write leaves the existing Article untouched.
     *
     * @return array{0: SeoArticle, 1: int}
     */
    private function persistArticleAndLinkTask(
        SeoArticle $article,
        ?SeoProjectTask $task,
        string $outline,
        string $vocabulary,
        string $articleBody,
        string $requestId,
        bool $recovering,
    ): array {
        $variables = $this->buildPublishVariables($task, $article);

        if ($recovering) {
            $newVersion = (int) ($article->document_version ?? 0);
        } else {
            $previousDocVersion = (int) ($article->document_version ?? 0);
            $publishResult = $this->publishService->publishArticle($article, $articleBody, $variables);
            if (! ($publishResult['success'] ?? false)) {
                $isConflict = (bool) ($publishResult['conflict'] ?? false);
                throw new RuntimeException(
                    (string) ($publishResult['message'] ?? 'Failed to persist article content.'),
                    $isConflict ? 409 : 422,
                );
            }

            // Version bump + request marker in ONE SEO-DB transaction: a retry of the same request_id
            // after a later failure recognises the committed body instead of bumping the version again.
            $newVersion = $article->getConnection()->transaction(function () use ($article, $previousDocVersion, $requestId): int {
                $fresh = $article->fresh() ?? $article;
                $current = (int) ($fresh->document_version ?? 0);
                $version = $current > $previousDocVersion ? $current : ($previousDocVersion + 1);
                $fresh->forceFill(['document_version' => $version, 'last_ai_content_at' => now()])->saveQuietly();
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => self::REQUEST_MARKER_META],
                    ['meta_value' => $requestId],
                );

                return $version;
            });
        }

        $combinedSkeleton = ArticleGenerationInputResolver::OUTLINE_START."\n".$outline."\n".ArticleGenerationInputResolver::OUTLINE_END
            ."\n\n"
            .ArticleGenerationInputResolver::VOCABULARY_START."\n".$vocabulary."\n".ArticleGenerationInputResolver::VOCABULARY_END;
        $skeletonResult = $this->publishService->publishSkeleton($article, $combinedSkeleton, $variables);
        if (! ($skeletonResult['success'] ?? false)) {
            throw new RuntimeException((string) ($skeletonResult['message'] ?? 'Failed to persist outline/vocabulary.'), 422);
        }

        $freshArticle = $article->fresh() ?? $article;

        // Link SeoProjectTask -> SeoArticle & mark completed. completed stays inside planned(),
        // so the Bulk item list / index / fingerprint do not shift.
        if ($task instanceof SeoProjectTask) {
            $task->forceFill([
                'article_id' => (int) $freshArticle->id,
                'status' => SeoProjectTask::STATUS_COMPLETED,
                'completed_at' => now(),
            ])->save();
        }

        return [$freshArticle, $newVersion];
    }

    private function articleRequestMarker(SeoArticle $article): ?string
    {
        $value = $article->articleMetas()->where('meta_key', self::REQUEST_MARKER_META)->value('meta_value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function discardNewArticle(SeoArticle $article): void
    {
        try {
            $article->articleMetas()->delete();
            $article->forceDelete();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('external_agent.result_write.discard_failed', [
                'article_id' => (int) $article->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function createArticleForTask(SeoProjectTask $task, string $postType): SeoArticle
    {
        $title = trim((string) ($task->title ?: $task->keyword ?: 'Untitled'));
        $keyword = trim((string) ($task->keyword ?? ''));
        $slug = Str::slug($keyword !== '' ? $keyword : $title);
        $classification = ArticleContentClassification::fromTaskPostType($postType);

        $article = SeoArticle::query()->create([
            'site_id' => (int) $task->site_id,
            'user_id' => $task->user_id,
            'title' => $title,
            'slug' => $slug !== '' ? $slug : null,
            'status' => 'draft',
            'body' => '',
            'language' => 'vi',
            'parent_id' => $classification['parent_id'],
            'document_version' => 0,
        ]);

        try {
            ArticleContentClassification::persist($article, $classification);
        } catch (\Throwable) {
        }

        if ($keyword !== '') {
            try {
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => 'seo_focus_keyword'],
                    ['meta_value' => $keyword],
                );
            } catch (\Throwable) {
            }
        }

        return $article;
    }

    /**
     * @return array<string, string>
     */
    private function buildPublishVariables(?SeoProjectTask $task, SeoArticle $article): array
    {
        $vars = [];
        $title = trim((string) ($task?->title ?: $article->title ?: ''));
        $keyword = trim((string) ($task?->keyword ?? ''));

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
     * @param  array<string, mixed>  $bulk
     * @return array{object_type: string, object_id: string, index: int, total_items: int, items_fingerprint: string}
     */
    private function validateBulkScope(ExternalAgentContext $context, array $bulk, ?int $taskId): array
    {
        $objectType = strtolower(trim((string) ($bulk['object_type'] ?? '')));
        $objectId = trim((string) ($bulk['object_id'] ?? ''));
        $index = isset($bulk['index']) && is_numeric($bulk['index']) ? (int) $bulk['index'] : -1;
        $providedFingerprint = isset($bulk['items_fingerprint']) && is_string($bulk['items_fingerprint'])
            ? trim($bulk['items_fingerprint'])
            : '';

        if ($index < 0 || $objectType === '' || $objectId === '') {
            throw new InvalidArgumentException('bulk requires object_type, object_id, and non-negative index.');
        }

        $siteIds = $this->accessibleSiteIds($context);
        $projects = ExternalAgentObjectScope::resolveProjects($objectType, $objectId, $siteIds);
        $orderedTaskIds = ExternalAgentObjectScope::orderedTaskIds($projects, $siteIds);
        $total = count($orderedTaskIds);
        $fingerprint = ExternalAgentObjectScope::fingerprint($orderedTaskIds);

        if ($providedFingerprint !== '' && ! hash_equals($fingerprint, $providedFingerprint)) {
            throw new RuntimeException('Object items_fingerprint mismatch; re-read project.object_info before continuing.', 409);
        }

        if ($index >= $total) {
            throw new RuntimeException("Bulk index {$index} is out of bounds (total_items={$total}).", 404);
        }

        if ($taskId !== null && $orderedTaskIds[$index] !== $taskId) {
            throw new InvalidArgumentException(
                "Task {$taskId} does not match item at index {$index} (expected task {$orderedTaskIds[$index]})."
            );
        }

        return [
            'object_type' => $objectType,
            'object_id' => $objectId,
            'index' => $index,
            'total_items' => $total,
            'items_fingerprint' => $fingerprint,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function advanceCheckpoint(
        ExternalAgentContext $context,
        string $objectType,
        string $objectId,
        int $index,
        int $totalItems,
        string $fingerprint,
        ?int $taskId,
        string $action,
    ): array {
        $ownerId = (int) ($context->accountOwnerId() ?? 0);
        $siteScopeKey = $this->siteScopeKey($context);
        $nextIndex = min($totalItems, $index + 1);

        // Core DB transaction + row lock: concurrent agents on the same scope cannot double-advance.
        return ExternalAgentCheckpoint::query()->getConnection()->transaction(function () use (
            $context, $objectType, $objectId, $index, $totalItems, $fingerprint, $taskId, $action, $ownerId, $siteScopeKey, $nextIndex
        ): array {
            // Never move checkpoint backward (retry / regenerate of an already processed item).
            $existing = $this->findCheckpoint($context, $objectType, $objectId, lock: true);
            if ($existing instanceof ExternalAgentCheckpoint && $index > (int) $existing->next_index) {
                throw new RuntimeException(
                    "Index {$index} is ahead of checkpoint next_index {$existing->next_index}; process items sequentially.",
                    409,
                );
            }
            if ($existing instanceof ExternalAgentCheckpoint && $index < (int) $existing->next_index) {
                return [
                    'last_processed_index' => $existing->last_processed_index,
                    'next_index' => (int) $existing->next_index,
                    'total_items' => (int) $existing->total_items,
                    'items_fingerprint' => (string) $existing->items_fingerprint,
                    'last_action' => (string) $existing->last_action,
                    'updated_at' => $existing->updated_at?->toIso8601String(),
                    'advanced' => false,
                ];
            }

            $ckpt = ExternalAgentCheckpoint::query()->updateOrCreate(
                [
                    'account_owner_id' => $ownerId,
                    'site_scope_key' => $siteScopeKey,
                    'object_type' => $objectType,
                    'object_id' => $objectId,
                ],
                [
                    'last_processed_index' => $index,
                    'next_index' => $nextIndex,
                    'total_items' => $totalItems,
                    'items_fingerprint' => $fingerprint,
                    'last_task_id' => $taskId,
                    'last_action' => $action,
                    'updated_by_connection_id' => $context->connectionId(),
                ],
            );

            return [
                'last_processed_index' => (int) $ckpt->last_processed_index,
                'next_index' => (int) $ckpt->next_index,
                'total_items' => (int) $ckpt->total_items,
                'items_fingerprint' => (string) $ckpt->items_fingerprint,
                'last_action' => (string) $ckpt->last_action,
                'updated_at' => $ckpt->updated_at?->toIso8601String(),
                'advanced' => true,
            ];
        });
    }

    /**
     * Sequential processing guard: an item may only be processed/skipped at or before checkpoint.next_index.
     */
    private function assertCheckpointOrder(ExternalAgentContext $context, string $objectType, string $objectId, int $index): void
    {
        $existing = $this->findCheckpoint($context, $objectType, $objectId);
        $next = $existing instanceof ExternalAgentCheckpoint ? (int) $existing->next_index : 0;

        if ($index > $next) {
            throw new RuntimeException(
                "Index {$index} is ahead of checkpoint next_index {$next}; process items sequentially.",
                409,
            );
        }
    }

    private function findCheckpoint(ExternalAgentContext $context, string $objectType, string $objectId, bool $lock = false): ?ExternalAgentCheckpoint
    {
        return ExternalAgentCheckpoint::query()
            ->where('account_owner_id', (int) ($context->accountOwnerId() ?? 0))
            ->where('site_scope_key', $this->siteScopeKey($context))
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    private function siteScopeKey(ExternalAgentContext $context): string
    {
        return $context->scopedSiteId() !== null && $context->scopedSiteId() > 0
            ? 'site:'.(int) $context->scopedSiteId()
            : 'all';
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
            if (! $context->connection->allowsSite($scopedSiteId)
                || ! $this->siteAccess->canAccessSite($scopedSiteId, fallbackOwnerId: $ownerId)) {
                throw new RuntimeException('Requested site is outside connection/account scope.', 403);
            }

            return [$scopedSiteId];
        }

        return $this->siteAccess->accessibleSiteIds(fallbackOwnerId: $ownerId);
    }
}
