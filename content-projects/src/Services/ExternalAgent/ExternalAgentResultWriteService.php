<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentResultWriteProvider;
use App\Api\ExternalAgent\ExternalAgentContext;
use App\Core\Sites\SiteAccess;
use App\Models\ExternalAgentCheckpoint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\PromptBindingResolver;
use Omnichannel\Addons\AiPrompt\Services\PromptResultLinkService;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ArticleGenerationInputResolver;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContext;
use Omnichannel\Addons\ContentProjects\Services\ProductArticleMetaWriter;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\ArticleVocabularyFinalizeService;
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

    /** Article meta holding the document_version that request committed (detects edits after a partial write). */
    public const REQUEST_VERSION_META = 'external_agent_last_request_version';

    /** Article meta holding sha256 of that request's submitted outline/vocabulary/article_body. */
    public const REQUEST_PAYLOAD_META = 'external_agent_last_request_payload_sha256';

    /** AI History parent prompt: the bound Paid Writing hook (the step that produced the stored body). */
    public const HISTORY_PROMPT_HOOK = 'article.content.generate';

    public function __construct(
        private readonly SiteAccess $siteAccess,
        private readonly PromptTestPublishService $publishService,
        private readonly ArticleGenerationLengthValidator $lengthValidator,
        private readonly SeoPromptSettingsService $promptSettings,
        private readonly ExternalAgentGenerationInputService $generationInput,
        private readonly PromptBindingResolver $promptBindings,
        private readonly PromptResultLinkService $resultLinks,
        private readonly ExternalAgentSpecializedFeatureService $specialized,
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
        if (array_key_exists('specialized', $payload) && $payload['specialized'] !== null && ! is_array($payload['specialized'])) {
            throw new InvalidArgumentException('SPECIALIZED_FEATURE_INVALID: specialized must be an object keyed by feature (featured_snippet, faq, meta_description).');
        }
        $specializedPayload = is_array($payload['specialized'] ?? null) ? $payload['specialized'] : null;
        $specializedFingerprint = isset($payload['specialized_features_fingerprint']) && is_string($payload['specialized_features_fingerprint'])
            ? trim($payload['specialized_features_fingerprint'])
            : '';

        if ($outline === '' || $vocabulary === '' || $articleBody === '') {
            throw new InvalidArgumentException('outline, vocabulary, and article_body are required and must be non-empty.');
        }
        // Identity of the submitted content (before the internal vocabulary merge), for request_id reuse checks.
        // Specialized results are part of the submission; without them the hash stays byte-identical to the
        // accepted pre-specialized contract (old receipts / partial-write markers keep matching).
        $canonicalSpecialized = ExternalAgentSpecializedFeatureService::canonicalPayload($specializedPayload);
        $payloadHash = $canonicalSpecialized === null
            ? hash('sha256', (string) json_encode([$outline, $vocabulary, $articleBody]))
            : hash('sha256', (string) json_encode([$outline, $vocabulary, $articleBody, $canonicalSpecialized], JSON_UNESCAPED_UNICODE));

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
            $storedPayload = $snapshot['payload_sha256'] ?? null;
            if (is_string($storedPayload) && $storedPayload !== '' && ! hash_equals($storedPayload, $payloadHash)) {
                throw new RuntimeException("request_id '{$requestId}' was already used for a different submission (content differs); use a new request_id for new content.", 409);
            }
            $existingArticle = $existingArticleId > 0 ? SeoArticle::query()->find($existingArticleId) : null;
            // Idempotent: a receipt written before the link existed becomes visible on replay.
            if ($existingArticle instanceof SeoArticle) {
                $this->linkHistoryToArticle($existingHistory, $existingArticle, $existingTaskId);
            }
            // The receipt is written only after every required step persisted; re-assert the Task state.
            if ($existingTaskId !== null && $existingTaskId > 0 && $existingArticle instanceof SeoArticle
                && (int) (SeoProjectTask::query()->whereKey($existingTaskId)->value('article_id') ?? 0) === (int) $existingArticle->id) {
                $this->markTaskCompleted($existingTaskId, (int) $existingArticle->id);
            }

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
                    $bulkScope['pass_from_index'],
                    failOnBlockedPass: false,
                );
            }

            return [
                'status' => 'already_saved',
                'article_id' => $existingArticleId,
                'task_id' => $existingTaskId,
                'ai_history_id' => (int) $existingHistory->id,
                'document_version' => $existingArticle instanceof SeoArticle ? (int) ($existingArticle->document_version ?? 0) : null,
                'specialized' => is_array($snapshot['specialized'] ?? null) ? $snapshot['specialized'] : null,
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
            // version bump) but a later step failed. Do not re-publish / re-bump, just finish the rest —
            // unless the Article changed after that partial write (user edit / other write): never overwrite.
            $recovering = $this->articleRequestMarker($article) === $requestId;
            if ($recovering) {
                $this->assertRecoverable($article, $expectedDocVersion, $payloadHash);
            }
            if (! $recovering && $expectedDocVersion !== null && (int) ($article->document_version ?? 0) !== $expectedDocVersion) {
                throw new RuntimeException(
                    "Document version conflict: expected {$expectedDocVersion}, current ".(int) ($article->document_version ?? 0).'.',
                    409,
                );
            }
        } elseif (! $task instanceof SeoProjectTask) {
            throw new InvalidArgumentException('Either result_target.task_id or result_target.article_id is required.');
        }

        // Single regenerate by article_id: attribute AI History to the Content Project Task that owns the
        // Article (read-only link — the Task row/status and Bulk checkpoint are not touched).
        $historyTask = $task ?? ($article instanceof SeoArticle ? $this->taskOwningArticle($article, $siteIds) : null);

        $ownerSiteId = (int) ($task?->site_id ?? $article?->site_id ?? 0);
        if (isset($target['site_id']) && (int) $target['site_id'] > 0 && (int) $target['site_id'] !== $ownerSiteId) {
            throw new InvalidArgumentException('result_target.site_id does not match the target task/article site.');
        }

        // 2b. Eligibility re-checked here (never trusted from an earlier seek / item read). A replayed receipt
        //     returned above is never blocked. A partial write of THIS request already committed the body
        //     (the item now looks generated): only the in_progress protection applies to its recovery.
        $guardTask = $task ?? $historyTask;
        if ($guardTask instanceof SeoProjectTask) {
            ExternalAgentItemEligibility::assertGenerationAllowed(
                (int) $guardTask->id,
                bulk: $bulk !== null && $task instanceof SeoProjectTask && ! $recovering,
                regenerateExisting: ($payload['regenerate_existing'] ?? false) === true,
            );
        }

        // 3. Validate bulk scope, fingerprint & sequential order BEFORE creating/updating any Article
        $bulkScope = null;
        if ($bulk !== null) {
            $bulkScope = $this->validateBulkScope($context, $bulk, $task?->id !== null ? (int) $task->id : null);
            $this->assertCheckpointOrder($context, $bulkScope['object_type'], $bulkScope['object_id'], $bulkScope['index'], $bulkScope['pass_from_index'], $bulkScope['ordered_task_ids']);
        }

        // 3b. Specialized steps (FAQ / Featured Snippet / Meta Description): resolved with the internal
        //     Generator's workflow configuration and validated BEFORE any write. A partial write of this
        //     request keeps the plan it committed with (FAQ data it already stored must not flip the
        //     FAQ decision to "materialize_existing").
        $featureTask = $task ?? ($article instanceof SeoArticle ? $this->activeTaskForArticle($article) : null);
        $storedSteps = $recovering && $article instanceof SeoArticle ? $this->readSteps($article, $requestId) : null;
        $descriptor = is_array($storedSteps['descriptor'] ?? null)
            ? $storedSteps['descriptor']
            : $this->specialized->resolve($featureTask, $article);
        if ($specializedFingerprint !== '' && ! hash_equals((string) $descriptor['fingerprint'], $specializedFingerprint)) {
            throw new RuntimeException(
                'SPECIALIZED_FEATURES_CHANGED: the workflow / specialized configuration changed since this item was read (fingerprint mismatch). Re-read the item and regenerate the specialized steps.',
                409,
            );
        }
        $specializedPlan = $this->specialized->validatePayload($specializedPayload, $descriptor);

        // 3a. AI History parent prompt (prompt_results.prompt_id is NOT NULL + FK in production). Resolved
        //     BEFORE any write so a missing binding can never leave a saved body without its AI History.
        $historyPromptId = $this->resolveHistoryPromptId();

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

        // 4a. Final Task 2 vocabulary exactly as the internal Generator keeps it (Task 1B.2): the turn's
        //     Internal Vocabulary (echoed snapshot when still valid, else one fresh assembly) wins; the
        //     agent's External output only fills free slots of the assigned groups. Agents never guess.
        $vocabularySource = 'agent';
        $vocabularyStats = null;
        $vocabularySnapshot = ['snapshot_reused' => null, 'snapshot_status' => null];
        $siteIdsForInput = $this->accessibleSiteIds($context);
        $inputBase = $task instanceof SeoProjectTask
            ? $this->generationInput->forTask($task, $siteIdsForInput)
            : ($article instanceof SeoArticle ? $this->generationInput->forArticle($article, $siteIdsForInput) : null);
        if (is_array($inputBase) && ($inputBase['error'] ?? null) === null) {
            try {
                $supplement = $this->generationInput->supplementPlan(
                    $inputBase,
                    $outline,
                    isset($payload['internal_vocabulary_snapshot']) && is_string($payload['internal_vocabulary_snapshot'])
                        ? $payload['internal_vocabulary_snapshot'] : null,
                );
                $vocabularySnapshot = ['snapshot_reused' => $supplement['snapshot_reused'], 'snapshot_status' => $supplement['snapshot_status']];
                $finalResult = $this->generationInput->finalVocabularyResult($inputBase, $vocabulary, $outline, $supplement['plan']);
                $finalVocabulary = trim($finalResult->markdown);
                $vocabularyStats = $finalResult->stats;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('external_agent.result_write.vocabulary_merge_skipped', ['error' => $e->getMessage()]);
                $finalVocabulary = '';
            }
            if ($finalVocabulary !== '' && $finalVocabulary !== $vocabulary) {
                $vocabularySource = 'merged_internal';
                $vocabulary = $finalVocabulary;
            }
        }

        // 4b. Dry-run the canonical markdown → HTML pipeline (pure, no writes — previewArticleContent never
        //     registers blank CTA types on the Site) so parser/normalizer/content-loss failures are rejected
        //     before any Article is created or touched.
        try {
            $this->publishService->previewArticleContent(
                $article instanceof SeoArticle ? $article : (new SeoArticle)->forceFill(['site_id' => (int) $task->site_id]),
                $articleBody,
            );
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgumentException('Article body rejected by content pipeline: '.$e->getMessage());
        }

        // 4c. CTA (when required): plan re-built on the predicted body — or the plan this request already
        //     committed with its body (partial write) — compared with plan_sha256 (409 CTA_PLAN_CHANGED),
        //     output validated with the internal validator (422), not_applicable only when confirmed.
        if (isset($specializedPlan[ExternalAgentSpecializedFeatureService::CTA])) {
            $specializedPlan = $this->specialized->verifyCtaPlan(
                $specializedPlan,
                $descriptor,
                is_array($inputBase) ? $inputBase : [],
                $task,
                $article,
                $articleBody,
                $requestId,
                is_array($storedSteps['cta_plan'] ?? null) ? $storedSteps['cta_plan'] : null,
            );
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
                $article, $task, $outline, $vocabulary, $articleBody, $requestId, $recovering, $payloadHash, $descriptor,
                is_array($specializedPlan[ExternalAgentSpecializedFeatureService::CTA]['cta_plan'] ?? null)
                    ? $specializedPlan[ExternalAgentSpecializedFeatureService::CTA]['cta_plan']
                    : null,
                ($payload['replace_generated_meta'] ?? false) === true,
            );
        } catch (\Throwable $e) {
            if ($isNewArticle) {
                SeoProjectTask::query()->whereKey((int) $task->id)->where('article_id', (int) $article->id)
                    ->update(['article_id' => null]);
                $this->discardNewArticle($article);
            }
            throw $e;
        }

        // 7b. Specialized steps in the internal order (FS → FAQ → Meta), each committed atomically with the
        //     request progress marker so a retry of the same request_id resumes exactly where it stopped.
        //     Then their AI History (one PromptResult per executed step, idempotent by correlation id).
        $historyTaskId = $historyTask?->id !== null ? (int) $historyTask->id : null;
        $specializedOutcomes = $this->applySpecialized(
            $freshArticle,
            $specializedPlan,
            $requestId,
            self::publishVariablesFor($task, $freshArticle),
        );
        $freshArticle = $freshArticle->fresh() ?? $freshArticle;
        $newVersion = (int) ($freshArticle->document_version ?? $newVersion);
        $this->recordSpecializedHistory($context, $freshArticle, $specializedPlan, $specializedOutcomes, $requestId, $historyTask);

        // 7c. Task completed ONLY after the body, skeleton and every required specialized step persisted.
        if ($task instanceof SeoProjectTask) {
            $this->keepStaffAsOwner($task, $freshArticle);
            $this->markTaskCompleted((int) $task->id, (int) $freshArticle->id);
        }

        // 7d. The release goes before the receipt: a retry without a receipt comes through here again, and the same
        //     content makes no second release.
        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($freshArticle, \Omnichannel\Addons\Content\Models\SeoArticleRelease::AI_WRITE, null, array_filter([
            'channel' => 'native', 'request_id' => $requestId, 'payload_sha256' => $payloadHash, 'connection_id' => $context->connectionId(),
            'prompt_bundle_sha256' => $promptBundleHash, 'prompt_bundle_version' => $promptBundleVersion, 'vocabulary_source' => $vocabularySource,
        ], static fn (mixed $v): bool => $v !== null) + \Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::origin($payload) + self::prepareOf($task), [
            'outline' => $payload['outline'], 'vocabulary' => $payload['vocabulary'], 'article_body' => $articleBody, 'specialized' => $specializedPayload,
        ] + array_filter(['prompt' => \Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::promptText($payload['source_prompt'] ?? null)]));

        // 8. Record AI History (PromptResult) identifying External Agent. Shaped like the internal Paid
        //    Writing result (hook_key / generation_shape / output_text) so Article AI History, the Editor
        //    generation badge and "apply from history" read it like any content generation. The agent's
        //    model and cost are unknown to SEO-OPS, so no cost class is claimed. This receipt is written
        //    last: its existence means the whole submission (body + specialized + Task) is persisted.
        $history = PromptResult::query()->create([
            'prompt_id' => $historyPromptId,
            'canonical_prompt_key' => self::CANONICAL_PROMPT_KEY,
            'stage' => 'external_agent',
            'status' => 'completed',
            'site_id' => (int) $freshArticle->site_id,
            'user_id' => (int) ($context->accountOwnerId() ?? $context->connection->user_id ?? 0),
            'content_project_id' => $historyTask?->project_id !== null ? (int) $historyTask->project_id : null,
            'project_item_id' => $historyTaskId,
            'correlation_id' => $requestId,
            'output_text' => $articleBody,
            'input_snapshot' => [
                'source' => 'external_agent',
                'hook_key' => self::HISTORY_PROMPT_HOOK,
                'generation_shape' => 'single_pass',
                'generation_shape_source' => 'external_agent',
                'display_name' => 'External Agent — '.($context->connectionName() ?: 'Result Write'),
                'external_agent_connection_id' => $context->connectionId(),
                'external_agent_connection_name' => $context->connectionName(),
                'article_id' => (int) $freshArticle->id,
                'task_id' => $historyTaskId,
                'project_id' => $historyTask?->project_id !== null ? (int) $historyTask->project_id : null,
                'prompt_bundle_sha256' => $promptBundleHash,
                'prompt_bundle_version' => $promptBundleVersion,
                'mode' => $bulkScope !== null ? 'bulk' : 'single',
                'bulk_object' => $bulkScope !== null
                    ? ['object_type' => $bulkScope['object_type'], 'object_id' => $bulkScope['object_id'], 'index' => $bulkScope['index']]
                    : null,
                'is_new_article' => $isNewArticle,
                'recovered_partial_write' => $recovering,
                'payload_sha256' => $payloadHash,
                'document_version' => $newVersion,
                'vocabulary_source' => $vocabularySource,
                'vocabulary_supplement' => $vocabularyStats,
                'word_count' => $lengthEval['actual_words'],
                'length_outcome' => $lengthEval['outcome'],
                'specialized_features_fingerprint' => $descriptor['fingerprint'] ?? null,
                'specialized' => $specializedOutcomes,
            ],
            'token_usage' => null,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        $this->linkHistoryToArticle($history, $freshArticle, $historyTaskId);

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
                $bulkScope['pass_from_index'],
                failOnBlockedPass: false,
            );
        }

        return [
            'status' => 'saved',
            'is_new_article' => $isNewArticle,
            'article_id' => (int) $freshArticle->id,
            'task_id' => $historyTaskId,
            'ai_history_id' => (int) $history->id,
            'document_version' => $newVersion,
            'length_validation' => [
                'actual_words' => $lengthEval['actual_words'],
                'target_words' => $lengthEval['target_words'],
                'outcome' => $lengthEval['outcome'],
                'warning_code' => $lengthEval['warning_code'],
            ],
            'specialized' => $specializedOutcomes,
            'specialized_features_fingerprint' => $descriptor['fingerprint'] ?? null,
            'vocabulary' => [
                'source' => $vocabularySource,
                'supplement_stats' => $vocabularyStats,
                'snapshot_reused' => $vocabularySnapshot['snapshot_reused'],
                'snapshot_status' => $vocabularySnapshot['snapshot_status'],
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
            'pass_from_index' => $payload['pass_from_index'] ?? null,
        ], $taskId);

        // An item the SEO-OPS Generator is processing is never skipped automatically: the agent stops and a
        // later Continue re-checks it. Only an explicit user decision may skip it, and that is logged.
        $eligibility = ExternalAgentItemEligibility::classify($taskId);
        $userConfirmed = ($payload['confirm_user_decision'] ?? false) === true;
        if ($eligibility['state'] === ExternalAgentItemEligibility::IN_PROGRESS && ! $userConfirmed) {
            throw new RuntimeException(
                "ITEM_IN_PROGRESS: task {$taskId} is being processed by the SEO-OPS Generator ({$eligibility['reason']}). Do not skip it: stop this scope and continue later, or skip only after the user explicitly decides (confirm_user_decision: true).",
                409,
            );
        }

        $this->assertCheckpointOrder($context, $bulkScope['object_type'], $bulkScope['object_id'], $bulkScope['index'], $bulkScope['pass_from_index'], $bulkScope['ordered_task_ids']);

        $checkpoint = $this->advanceCheckpoint(
            $context,
            $bulkScope['object_type'],
            $bulkScope['object_id'],
            $bulkScope['index'],
            $bulkScope['total_items'],
            $bulkScope['items_fingerprint'],
            $taskId,
            'skip',
            $bulkScope['pass_from_index'],
        );

        $reason = isset($payload['reason']) && is_string($payload['reason']) ? trim($payload['reason']) : null;
        if ($eligibility['state'] === ExternalAgentItemEligibility::IN_PROGRESS) {
            \App\Support\RuntimeLogger::warning('external_agent.item_skip.in_progress_user_confirmed', [
                'connection_id' => $context->connectionId(),
                'object_type' => $bulkScope['object_type'],
                'object_id' => $bulkScope['object_id'],
                'index' => $bulkScope['index'],
                'task_id' => $taskId,
                'eligibility_reason' => $eligibility['reason'],
                'reason' => $reason,
            ]);
        }

        return [
            'status' => 'skipped',
            'task_id' => $taskId,
            'reason' => $reason,
            'mutated_article' => false,
            'eligibility' => $eligibility,
            'user_confirmed' => $userConfirmed,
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
        string $payloadHash,
        array $descriptor = [],
        ?array $ctaPlan = null,
        bool $replaceMeta = false,
    ): array {
        // Meta Description owner from the item's descriptor (same rule as the internal Generator).
        $variables = ExternalAgentSpecializedFeatureService::publishVariablesForDescriptor($task, $article, $descriptor);
        if ($replaceMeta) {
            $variables[PromptTestPublishService::VAR_ALLOW_METADATA_UPDATE] = '1';
        }

        if ($recovering) {
            $newVersion = (int) ($article->document_version ?? 0);
        } else {
            $previousDocVersion = (int) ($article->document_version ?? 0);
            $this->keepBodyBeforeOverwrite($article);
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
            $newVersion = $article->getConnection()->transaction(function () use ($article, $previousDocVersion, $requestId, $payloadHash, $descriptor, $ctaPlan): int {
                $fresh = $article->fresh() ?? $article;
                $current = (int) ($fresh->document_version ?? 0);
                $version = $current > $previousDocVersion ? $current : ($previousDocVersion + 1);
                $fresh->forceFill(['document_version' => $version, 'last_ai_content_at' => now()])->saveQuietly();
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => self::REQUEST_MARKER_META],
                    ['meta_value' => $requestId],
                );
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => self::REQUEST_VERSION_META],
                    ['meta_value' => (string) $version],
                );
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => self::REQUEST_PAYLOAD_META],
                    ['meta_value' => $payloadHash],
                );
                // Specialized plan committed with the body: recovery validates against THIS plan.
                $article->articleMetas()->updateOrCreate(
                    ['meta_key' => ExternalAgentSpecializedFeatureService::STEPS_META],
                    ['meta_value' => (string) json_encode(array_filter([
                        'request_id' => $requestId,
                        'descriptor' => $descriptor,
                        // CTA plan verified before the write: a retry applies exactly this plan.
                        'cta_plan' => $ctaPlan,
                        'done' => new \stdClass,
                    ], static fn (mixed $v): bool => $v !== null), JSON_UNESCAPED_UNICODE)],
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

        // Same Vocabulary Persistence lifecycle as internal Generator (reuse finalize; no parallel pipeline).
        $this->finalizeVocabularyPersistenceAfterArticleSuccess($freshArticle, $vocabulary, $task);

        // Link SeoProjectTask -> SeoArticle (status "completed" is set only after the specialized steps).
        if ($task instanceof SeoProjectTask && (int) ($task->article_id ?? 0) !== (int) $freshArticle->id) {
            $task->forceFill(['article_id' => (int) $freshArticle->id])->save();
        }

        return [$freshArticle, $newVersion];
    }

    /**
     * A rewrite replaces the whole body: keep the current one in Version History first, with the same baseline the
     * Editor takes before applying an AI result (deduplicated by content). Without it the old text is only on WordPress
     * until the next sync. If the baseline cannot be stored, nothing is overwritten.
     */
    private function keepBodyBeforeOverwrite(SeoArticle $article): void
    {
        $current = $article->fresh() ?? $article;
        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($current, 'external_agent.result_write');
        app(SeoArticleRevisionService::class)->ensureBaselineBeforeAiApply(
            $current,
            (string) ($current->body ?? ''),
            (string) ($current->title ?? ''),
            ['origin' => 'external_agent.result_write'],
        );
    }

    /**
     * Persist Vocabulary → Keyword + System Tag; cleanup seo_article_keywords only on success.
     * Failures keep intermediate meta for idempotent retry and never fail the article write.
     */
    private function finalizeVocabularyPersistenceAfterArticleSuccess(
        SeoArticle $article,
        string $vocabularyMarkdown,
        ?SeoProjectTask $task,
    ): void {
        if (! app()->bound(ArticleVocabularyFinalizeService::class)) {
            return;
        }

        $groups = (new VocabularyMarkdownCodec)->parse($vocabularyMarkdown);
        if ($groups === []) {
            return;
        }

        try {
            $result = app(ArticleVocabularyFinalizeService::class)->persistGroupsAndCleanupMeta(
                $article,
                $groups,
                array_filter([
                    'project_id' => $task !== null ? (int) ($task->project_id ?? 0) ?: null : null,
                    'project_task_id' => $task !== null ? (int) ($task->id ?? 0) ?: null : null,
                    'origin' => 'external_agent.result_write',
                ], static fn (mixed $v): bool => $v !== null && $v !== 0),
                ensureMetaWritten: true,
            );

            if (($result['ok'] ?? false) !== true) {
                \Illuminate\Support\Facades\Log::warning('external_agent.vocabulary_finalize_deferred', [
                    'article_id' => (int) $article->id,
                    'reason' => (string) ($result['reason'] ?? 'unknown'),
                ]);
            }
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('external_agent.vocabulary_finalize_failed', [
                'article_id' => (int) $article->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function articleRequestMarker(SeoArticle $article): ?string
    {
        $value = $article->articleMetas()->where('meta_key', self::REQUEST_MARKER_META)->value('meta_value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A partial write may only be completed while the Article still holds exactly what that request
     * committed. Version committed by the request = REQUEST_VERSION_META, or (markers written before
     * that meta existed) expected_document_version + 1.
     */
    private function assertRecoverable(SeoArticle $article, ?int $expectedDocVersion, string $payloadHash): void
    {
        $storedPayload = $article->articleMetas()->where('meta_key', self::REQUEST_PAYLOAD_META)->value('meta_value');
        if (is_string($storedPayload) && $storedPayload !== '' && ! hash_equals($storedPayload, $payloadHash)) {
            throw new RuntimeException(
                "request_id was already used for a different submission on Article {$article->id} (content differs); resend the original content or use a new request_id.",
                409,
            );
        }

        $current = (int) ($article->document_version ?? 0);
        $stored = $article->articleMetas()->where('meta_key', self::REQUEST_VERSION_META)->value('meta_value');
        $committed = is_numeric($stored) ? (int) $stored : ($expectedDocVersion !== null ? $expectedDocVersion + 1 : null);

        if ($committed === null) {
            throw new RuntimeException(
                "Article {$article->id} holds a partial write of this request_id; resend the same submission with expected_document_version so it can be completed safely.",
                409,
            );
        }
        if ($current !== $committed && ! is_numeric($stored)) {
            throw new RuntimeException(
                "Article {$article->id} holds a partial write of this request_id (current version {$current}). Resend the ORIGINAL submission unchanged, including its original expected_document_version (the version read before generating, not the current one). If that still conflicts, the Article changed after the partial write: re-read with article.single and ask the user.",
                409,
            );
        }
        if ($current !== $committed) {
            throw new RuntimeException(
                "Article {$article->id} changed after this request's partial write (saved version {$committed}, current {$current}). Nothing was overwritten and AI History was not recorded; re-read with article.single and ask the user before regenerating.",
                409,
            );
        }
    }

    /**
     * Article ↔ AI History link (seo_prompt_result_links), as internal writers record it: the Editor
     * AI History list and generation badge resolve article results through these links first.
     * Not part of the payload commit: a failure is logged and repaired by the next idempotent replay.
     */
    private function linkHistoryToArticle(PromptResult $history, SeoArticle $article, ?int $taskId): void
    {
        try {
            $this->resultLinks->linkPromptResult(
                promptResultId: (int) $history->id,
                articleId: (int) $article->id,
                source: 'external_agent_result_write',
                runId: null,
                taskId: $taskId !== null && $taskId > 0 ? $taskId : null,
                workflowStepTitle: 'External Agent — Result Write',
                meta: ['hook_key' => self::HISTORY_PROMPT_HOOK, 'stage' => 'writing', 'source' => 'external_agent'],
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('external_agent.result_write.history_link_failed', [
                'prompt_result_id' => (int) $history->id,
                'article_id' => (int) $article->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The single Content Project Task that owns this Article within connection scope, if any.
     *
     * @param  list<int>  $siteIds
     */
    private function taskOwningArticle(SeoArticle $article, array $siteIds): ?SeoProjectTask
    {
        try {
            $tasks = SeoProjectTask::query()
                ->where('article_id', (int) $article->id)
                ->whereNull('archived_at')
                ->whereIn('site_id', $siteIds)
                ->limit(2)
                ->get();
        } catch (\Throwable) {
            return null;
        }

        return $tasks->count() === 1 ? $tasks->first() : null;
    }

    /** Bound Paid Writing prompt id, verified to exist where AI History references it. */
    private function resolveHistoryPromptId(): int
    {
        $id = null;
        try {
            $id = $this->promptBindings->resolveSettingsHookId(self::HISTORY_PROMPT_HOOK);
        } catch (\Throwable) {
        }

        $exists = false;
        if ($id !== null && $id > 0) {
            try {
                $conn = (new PromptResult)->getConnectionName() ?? config('database.core_connection', 'mysql');
                $exists = ! Schema::connection($conn)->hasTable('prompts')
                    || \Illuminate\Support\Facades\DB::connection($conn)->table('prompts')->where('id', $id)->exists();
            } catch (\Throwable) {
                $exists = false;
            }
        }

        if (! $exists) {
            throw new RuntimeException(
                'SEO-OPS has no valid Paid Writing prompt binding ('.self::HISTORY_PROMPT_HOOK.') to record AI History; nothing was written. Ask the SEO-OPS administrator to configure it.',
                424,
            );
        }

        return (int) $id;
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

    /** Staff member in charge of the task, or null when its Content Project has no real writer. */
    private static function staffOf(SeoProjectTask $task): ?int
    {
        return $task->project !== null && ContentProjectWriterAssignment::hasRealWriter($task->project) ? (int) $task->project->user_id : null;
    }

    /** Saving the body makes the connection's account the owner of a new article: give it back to the staff member. */
    private function keepStaffAsOwner(SeoProjectTask $task, SeoArticle $article): void
    {
        $staff = self::staffOf($task);
        if ($staff !== null && SeoProjectTask::isNewArticleType((string) $task->type) && (int) $article->user_id !== $staff) {
            $article->forceFill(['user_id' => $staff])->saveQuietly();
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
            // The article belongs to the staff member of its Content Project, as with articles written on the Web.
            'user_id' => self::staffOf($task),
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

        // At creation, so the first release already holds what the page is about. Older pages are not filled in.
        if (config('seo-content-ai.native_product_meta', false)) {
            app(ProductArticleMetaWriter::class)->store($article, $task);
        }

        return $article;
    }

    /**
     * @return array<string, string>
     */
    private static function publishVariablesFor(?SeoProjectTask $task, SeoArticle $article): array
    {
        return ExternalAgentSpecializedFeatureService::publishVariables($task, $article);
    }

    /**
     * Which approved Prepare the Idea of this item came from, read from the item itself and never from the Agent.
     * The article is already stored here, so a failed read only leaves this out.
     *
     * @return array<string, mixed>
     */
    private static function prepareOf(?SeoProjectTask $task): array
    {
        try {
            $prepare = $task === null ? null : app(PlanItemContext::class)->forTasks([(int) $task->id])[(int) $task->id]['prepare'];
        } catch (\Throwable $e) {
            Log::warning('external_agent.prepare_origin_failed', ['task_id' => (int) $task->id, 'error' => $e->getMessage()]);
            $prepare = null;
        }

        return $prepare === null ? [] : ['prepare' => array_filter([
            'state' => $prepare['state'], 'basis_ref' => $prepare['basis_ref'], 'refs' => $prepare['refs'],
            'topic_ref' => $prepare['topic']['ref'] ?? null, 'sources' => array_column($prepare['sources'], 'ref'),
        ])];
    }

    /** Completed stays inside planned(), so the Bulk item list / index / fingerprint do not shift. */
    private function markTaskCompleted(int $taskId, int $articleId): void
    {
        $task = SeoProjectTask::query()->find($taskId);
        if (! $task instanceof SeoProjectTask) {
            return;
        }
        if ((string) $task->status === SeoProjectTask::STATUS_COMPLETED && (int) $task->article_id === $articleId) {
            return;
        }
        $task->forceFill([
            'article_id' => $articleId,
            'status' => SeoProjectTask::STATUS_COMPLETED,
            'completed_at' => $task->completed_at ?? now(),
        ])->save();
    }

    /** The active Content Project Task linked to an Article (same lookup as article.single / step_input). */
    private function activeTaskForArticle(SeoArticle $article): ?SeoProjectTask
    {
        try {
            $task = SeoProjectTask::query()->active()->where('article_id', (int) $article->id)->orderByDesc('id')->first();
        } catch (\Throwable) {
            return null;
        }

        return $task instanceof SeoProjectTask ? $task : null;
    }

    /**
     * Progress marker of this request's specialized steps, or null when another request wrote last.
     *
     * @return array<string, mixed>|null
     */
    private function readSteps(SeoArticle $article, string $requestId): ?array
    {
        $raw = $article->articleMetas()->where('meta_key', ExternalAgentSpecializedFeatureService::STEPS_META)->value('meta_value');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (! is_array($decoded) || ($decoded['request_id'] ?? null) !== $requestId) {
            return null;
        }
        $decoded['done'] = is_array($decoded['done'] ?? null) ? $decoded['done'] : [];

        return $decoded;
    }

    /**
     * Apply the validated specialized plan in internal order. Each step + its progress marker + the
     * request version marker commit in ONE SEO-DB transaction; already committed steps are skipped.
     *
     * @param  array<string, array<string, mixed>>  $plan
     * @param  array<string, string>  $publishVariables
     * @return array<string, array<string, mixed>>
     */
    private function applySpecialized(SeoArticle $article, array $plan, string $requestId, array $publishVariables): array
    {
        $outcomes = [];
        // Plan order = descriptor order (FS → FAQ → Meta, then CTA when the External Agent CTA flag is on).
        foreach (array_keys($plan) as $feature) {
            $entry = $plan[$feature] ?? null;
            if (! is_array($entry)) {
                continue;
            }
            if ($this->specialized->isNoop($entry)) {
                $outcomes[$feature] = ['status' => (string) $entry['outcome'], 'executed' => false, 'decision' => (string) $entry['decision']];

                continue;
            }
            $steps = $this->readSteps($article, $requestId);
            if (is_array($steps['done'][$feature] ?? null)) {
                $outcomes[$feature] = $steps['done'][$feature] + ['replayed' => true];

                continue;
            }

            try {
                $outcomes[$feature] = $article->getConnection()->transaction(function () use ($article, $entry, $feature, $requestId, $publishVariables): array {
                    $fresh = $article->fresh() ?? $article;
                    $result = $this->specialized->applyFeature($fresh, $entry, $publishVariables);
                    $outcome = array_filter([
                        'status' => (string) ($result['status'] ?? $entry['outcome']),
                        'executed' => (bool) $entry['executed'],
                        'decision' => (string) $entry['decision'],
                        'faq_count' => $result['faq_count'] ?? null,
                        'run_id' => $result['run_id'] ?? null,
                        'placements' => $result['placements'] ?? null,
                        'message' => $result['message'] ?? null,
                    ], static fn (mixed $v): bool => $v !== null);

                    $after = $article->fresh() ?? $article;
                    $steps = $this->readSteps($after, $requestId) ?? ['request_id' => $requestId, 'descriptor' => null, 'done' => []];
                    $steps['done'][$feature] = $outcome;
                    $after->articleMetas()->updateOrCreate(
                        ['meta_key' => ExternalAgentSpecializedFeatureService::STEPS_META],
                        ['meta_value' => (string) json_encode($steps, JSON_UNESCAPED_UNICODE)],
                    );
                    // Our own body writes bump document_version: keep the recovery version in step.
                    $after->articleMetas()->updateOrCreate(
                        ['meta_key' => self::REQUEST_VERSION_META],
                        ['meta_value' => (string) (int) ($after->document_version ?? 0)],
                    );

                    return $outcome;
                });
            } catch (\Throwable $e) {
                throw new RuntimeException(
                    "Specialized step {$feature} could not be persisted ({$e->getMessage()}). The article body is saved, the Task is not completed and the checkpoint did not move; retry article.result_write with the SAME request_id and payload to finish.",
                    409,
                    $e,
                );
            }
        }

        return $outcomes;
    }

    /**
     * One AI History record per specialized step the agent executed (completed or failed), shaped like
     * the internal step results and linked to the Article with the internal link sources.
     * Idempotent: correlation_id = "{request_id}:{feature}".
     *
     * @param  array<string, array<string, mixed>>  $plan
     * @param  array<string, array<string, mixed>>  $outcomes
     */
    private function recordSpecializedHistory(
        ExternalAgentContext $context,
        SeoArticle $article,
        array $plan,
        array $outcomes,
        string $requestId,
        ?SeoProjectTask $historyTask,
    ): void {
        $links = [
            ExternalAgentSpecializedFeatureService::FEATURED_SNIPPET => ['article_featured_snippet_generate', 'Generate Featured Snippet (AI)'],
            ExternalAgentSpecializedFeatureService::FAQ => ['article_faq_generate', 'Generate FAQ (AI)'],
            ExternalAgentSpecializedFeatureService::META_DESCRIPTION => ['prompt_hook', null],
            ExternalAgentSpecializedFeatureService::CTA => ['article_cta_generate', 'Generate CTA (AI)'],
        ];
        $taskId = $historyTask?->id !== null ? (int) $historyTask->id : null;
        $userId = (int) ($context->accountOwnerId() ?? $context->connection->user_id ?? 0);

        foreach (array_keys($plan) as $feature) {
            $entry = $plan[$feature] ?? null;
            if (! is_array($entry) || ! $entry['executed'] || (int) ($entry['prompt_id'] ?? 0) <= 0) {
                continue;
            }
            $hook = ExternalAgentSpecializedFeatureService::HOOKS[$feature];
            $correlation = $requestId.':'.$feature;
            $failed = $entry['outcome'] === 'failed';
            $history = PromptResult::query()
                ->where('canonical_prompt_key', $hook)
                ->where('correlation_id', $correlation)
                ->where('user_id', $userId)
                ->first();
            if (! $history instanceof PromptResult) {
                $history = PromptResult::query()->create([
                    'prompt_id' => (int) $entry['prompt_id'],
                    'canonical_prompt_key' => $hook,
                    'stage' => $hook,
                    'status' => $failed ? 'failed' : 'completed',
                    'error_message' => $failed ? (string) ($entry['error'] ?? '') : null,
                    'site_id' => (int) $article->site_id,
                    'user_id' => $userId,
                    'content_project_id' => $historyTask?->project_id !== null ? (int) $historyTask->project_id : null,
                    'project_item_id' => $taskId,
                    'correlation_id' => $correlation,
                    'output_text' => $failed ? null : (string) ($entry['raw'] ?? ''),
                    'input_snapshot' => array_filter([
                        'source' => 'external_agent',
                        'hook_key' => $hook,
                        'validation_contract' => $hook,
                        'specialized_feature' => $feature,
                        'request_id' => $requestId,
                        'article_id' => (int) $article->id,
                        'task_id' => $taskId,
                        'external_agent_connection_id' => $context->connectionId(),
                        'external_agent_connection_name' => $context->connectionName(),
                        'display_name' => 'External Agent — '.$hook,
                        'outcome' => $entry['outcome'],
                        'persist_status' => $outcomes[$feature]['status'] ?? null,
                        'faq_result_status' => $feature === ExternalAgentSpecializedFeatureService::FAQ
                            ? ($failed ? 'failed' : ($entry['faq_result_status'] ?? null))
                            : null,
                        'faq_count' => $feature === ExternalAgentSpecializedFeatureService::FAQ ? count((array) ($entry['faqs'] ?? [])) : null,
                        'cta_run_id' => $feature === ExternalAgentSpecializedFeatureService::CTA ? ($outcomes[$feature]['run_id'] ?? null) : null,
                        'cta_plan_sha256' => $feature === ExternalAgentSpecializedFeatureService::CTA ? ($entry['cta_plan']['cta_plan_sha256'] ?? null) : null,
                        'cta_placements' => $feature === ExternalAgentSpecializedFeatureService::CTA ? count((array) ($entry['cta_plan']['placements'] ?? [])) : null,
                        'prompt_version' => $feature === ExternalAgentSpecializedFeatureService::CTA ? '0.1.0' : null,
                    ], static fn (mixed $v): bool => $v !== null),
                    'token_usage' => null,
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);
            }

            [$source, $stepTitle] = $links[$feature];
            if ($stepTitle === null) {
                $stepTitle = (string) (\Omnichannel\Addons\AiPrompt\Models\SeoPrompt::query()->whereKey((int) $entry['prompt_id'])->value('name') ?? $hook);
            }
            try {
                $this->resultLinks->linkPromptResult(
                    promptResultId: (int) $history->id,
                    articleId: (int) $article->id,
                    source: $source,
                    runId: null,
                    taskId: $taskId,
                    workflowStepTitle: $stepTitle,
                    meta: ['hook_key' => $hook, 'prompt_id' => (int) $entry['prompt_id'], 'status' => (string) $history->status, 'source' => 'external_agent'],
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('external_agent.result_write.specialized_history_link_failed', [
                    'prompt_result_id' => (int) $history->id,
                    'feature' => $feature,
                    'error' => $e->getMessage(),
                ]);
            }
            // CTA run → its AI History (internal runs store prompt_result_id the same way).
            $runId = (string) ($outcomes[$feature]['run_id'] ?? '');
            if ($feature === ExternalAgentSpecializedFeatureService::CTA && $runId !== '') {
                try {
                    app(\Omnichannel\Addons\Content\Services\CtaAutomation\CtaAutomationService::class)
                        ->linkRunHistory($article, $runId, (int) $history->id);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('external_agent.result_write.cta_run_history_link_failed', ['run_id' => $runId, 'error' => $e->getMessage()]);
                }
            }
        }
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

        // pass_from_index: the agent's seek passed [pass_from_index, index) as already generated.
        $passFrom = null;
        $passRaw = $bulk['pass_from_index'] ?? null;
        if ($passRaw !== null && $passRaw !== '') {
            if (! is_numeric($passRaw) || (int) $passRaw < 0 || (int) $passRaw > $index) {
                throw new InvalidArgumentException('bulk.pass_from_index must be an integer between 0 and index.');
            }
            if ($providedFingerprint === '') {
                throw new InvalidArgumentException('bulk.pass_from_index requires items_fingerprint.');
            }
            $passFrom = (int) $passRaw < $index ? (int) $passRaw : null;
        }

        return [
            'object_type' => $objectType,
            'object_id' => $objectId,
            'index' => $index,
            'total_items' => $total,
            'items_fingerprint' => $fingerprint,
            'pass_from_index' => $passFrom,
            'ordered_task_ids' => $orderedTaskIds,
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
        ?int $passFromIndex = null,
        bool $failOnBlockedPass = true,
    ): array {
        $ownerId = (int) ($context->accountOwnerId() ?? 0);
        $siteScopeKey = $this->siteScopeKey($context);
        $nextIndex = min($totalItems, $index + 1);

        // Core DB transaction + row lock: concurrent agents on the same scope cannot double-advance.
        return ExternalAgentCheckpoint::query()->getConnection()->transaction(function () use (
            $context, $objectType, $objectId, $index, $totalItems, $fingerprint, $taskId, $action, $ownerId, $siteScopeKey, $nextIndex, $passFromIndex, $failOnBlockedPass
        ): array {
            // Never move checkpoint backward (retry / regenerate of an already processed item).
            $existing = $this->findCheckpoint($context, $objectType, $objectId, lock: true);
            $currentNext = $existing instanceof ExternalAgentCheckpoint ? (int) $existing->next_index : 0;
            if ($index > $currentNext) {
                // Ahead of the checkpoint only through a pass range, re-verified under the row lock right
                // before moving: every passed item must STILL be generated (never skip an unfinished item).
                $blocked = $passFromIndex === null || $passFromIndex > $currentNext
                    ? ['index' => $currentNext, 'reason' => 'no_pass_range']
                    : $this->firstUnpassableIndex($context, $objectType, $objectId, $currentNext, $index, $fingerprint);
                if ($blocked !== null) {
                    if ($failOnBlockedPass) {
                        throw new RuntimeException($this->aheadMessage($index, $currentNext, $blocked), 409);
                    }

                    // The item itself is fully saved; the checkpoint stays (a later seek passes the item).
                    return $this->checkpointView($existing, $currentNext, $totalItems, $fingerprint) + [
                        'advanced' => false,
                        'pass_blocked' => $blocked,
                    ];
                }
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
    /**
     * @param  list<int>|null  $orderedTaskIds
     */
    private function assertCheckpointOrder(ExternalAgentContext $context, string $objectType, string $objectId, int $index, ?int $passFromIndex = null, ?array $orderedTaskIds = null): void
    {
        $existing = $this->findCheckpoint($context, $objectType, $objectId);
        $next = $existing instanceof ExternalAgentCheckpoint ? (int) $existing->next_index : 0;

        if ($index <= $next) {
            return;
        }
        $blocked = $passFromIndex === null || $passFromIndex > $next || $orderedTaskIds === null
            ? ['index' => $next, 'reason' => 'no_pass_range']
            : $this->firstUnpassable($orderedTaskIds, $next, $index);
        if ($blocked !== null) {
            throw new RuntimeException($this->aheadMessage($index, $next, $blocked), 409);
        }
    }

    /**
     * @param  array{index: int, reason: string, task_id?: int, state?: string}  $blocked
     */
    private function aheadMessage(int $index, int $next, array $blocked): string
    {
        if (($blocked['reason'] ?? '') === 'no_pass_range') {
            return "Index {$index} is ahead of checkpoint next_index {$next}; process items sequentially (or send bulk.pass_from_index from a seek).";
        }
        if (($blocked['reason'] ?? '') === 'fingerprint_changed') {
            return 'Object items_fingerprint mismatch; re-read project.object_info before continuing.';
        }

        return "PASS_RANGE_CHANGED: item at index {$blocked['index']} (task ".($blocked['task_id'] ?? '?').") is no longer generated ({$blocked['state']}: {$blocked['reason']}); "
            ."checkpoint next_index {$next} cannot pass it. Seek again from next_index.";
    }

    /**
     * @param  list<int>  $orderedTaskIds
     * @return array{index: int, task_id: int, state: string, reason: string}|null
     */
    private function firstUnpassable(array $orderedTaskIds, int $from, int $to): ?array
    {
        $range = array_slice($orderedTaskIds, $from, $to - $from);
        $classified = ExternalAgentItemEligibility::classifyMany($range);
        foreach ($range as $offset => $taskId) {
            $c = $classified[$taskId];
            if ($c['state'] !== ExternalAgentItemEligibility::GENERATED) {
                return ['index' => $from + $offset, 'task_id' => $taskId, 'state' => $c['state'], 'reason' => $c['reason']];
            }
        }

        return null;
    }

    /**
     * Fresh re-read of the scope (inside the checkpoint lock): fingerprint must still match, then the range.
     *
     * @return array{index: int, reason: string, task_id?: int, state?: string}|null
     */
    private function firstUnpassableIndex(ExternalAgentContext $context, string $objectType, string $objectId, int $from, int $to, string $fingerprint): ?array
    {
        $siteIds = $this->accessibleSiteIds($context);
        $orderedTaskIds = ExternalAgentObjectScope::orderedTaskIds(ExternalAgentObjectScope::resolveProjects($objectType, $objectId, $siteIds), $siteIds);
        if (! hash_equals($fingerprint, ExternalAgentObjectScope::fingerprint($orderedTaskIds))) {
            return ['index' => $from, 'reason' => 'fingerprint_changed'];
        }

        return $this->firstUnpassable($orderedTaskIds, $from, $to);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkpointView(?ExternalAgentCheckpoint $existing, int $next, int $totalItems, string $fingerprint): array
    {
        return [
            'last_processed_index' => $existing?->last_processed_index,
            'next_index' => $next,
            'total_items' => $existing instanceof ExternalAgentCheckpoint ? (int) $existing->total_items : $totalItems,
            'items_fingerprint' => $existing instanceof ExternalAgentCheckpoint ? (string) $existing->items_fingerprint : $fingerprint,
            'last_action' => $existing instanceof ExternalAgentCheckpoint ? (string) $existing->last_action : null,
            'updated_at' => $existing?->updated_at?->toIso8601String(),
        ];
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

        if (method_exists($context, 'effectiveSiteIds')) {
            // Exclude-mode connections: account sites minus excluded ones (never wider than the account).
            return $context->effectiveSiteIds();
        }

        return $this->siteAccess->accessibleSiteIds(fallbackOwnerId: $ownerId);
    }
}
