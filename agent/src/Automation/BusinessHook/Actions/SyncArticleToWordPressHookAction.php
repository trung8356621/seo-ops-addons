<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Agent\Automation\BusinessHook\Actions;

use Omnichannel\Addons\Agent\Automation\BusinessHook\Contracts\AutomationActionHandler;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Data\AutomationActionContext;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Data\AutomationActionResult;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Enums\BusinessEventName;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Enums\BusinessHookErrorCode;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Services\AutomationVersionService;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Support\BusinessHookEmitter;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressBusinessSequence;
use Omnichannel\Addons\WordPress\Services\SideEffect\AutomationWordPressContext;
use Omnichannel\Addons\WordPress\Services\SyncArticleToWordPressPipeline;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use Omnichannel\Addons\Content\Support\ArticlePostTypeResolver;
use Omnichannel\Addons\ContentProjects\Support\SeoQueueContext;
use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * wordpress.article.sync — article/product + media, then product-review create/sync via shared business sequence.
 * Publishing Queue delivery (article.publish_requested) reuses the same core as Article Editor manual sync reviews.
 */
final class SyncArticleToWordPressHookAction implements AutomationActionHandler
{
    public function __construct(
        private readonly SyncArticleToWordPressPipeline $pipeline,
        private readonly BusinessHookEmitter $emitter,
        private readonly ArticleWordPressBusinessSequence $businessSequence,
        private readonly ?ContentProjectPublishingQueueService $publishingQueue = null,
    ) {}

    public function handle(AutomationActionContext $context, array $input, array $settings): AutomationActionResult
    {
        if ($context->execution->id <= 0) {
            return AutomationActionResult::failure(
                BusinessHookErrorCode::ExecutionClaimFailed->value,
                'wordpress.article.sync requires automation_execution_id.',
            );
        }

        // Holds for every rule, however it was made: copied, imported, moved to this event, or an older version.
        if ($context->businessEvent?->event_name === BusinessEventName::ArticleCompleted->value) {
            return AutomationActionResult::failure(BusinessHookErrorCode::RuleInvalid->value, AutomationVersionService::COMPLETED_SENDS);
        }

        $articleId = (int) ($input['article_id'] ?? 0);
        if ($articleId <= 0) {
            return AutomationActionResult::failure('INVALID_ARTICLE_ID', 'article_id is required.');
        }

        if ($context->subject instanceof SeoArticle && (int) $context->subject->getKey() === $articleId) {
            $article = $context->subject;
        } else {
            $article = SeoArticle::query()->find($articleId);
        }

        if (! $article instanceof SeoArticle) {
            return AutomationActionResult::failure(
                BusinessHookErrorCode::SubjectNotFound->value,
                "Article [{$articleId}] not found.",
            );
        }

        $taskId = (int) ($input['task_id'] ?? $context->execution->context['task_id'] ?? 0);
        if ($taskId <= 0) {
            $taskId = (int) ($context->businessEvent?->payload['task_id'] ?? 0);
        }
        $attemptToken = $this->resolveAttemptToken($context, $input);
        $reconciledTokenMismatch = false;
        if ($taskId > 0) {
            $queue = $this->publishingQueue ?? app(ContentProjectPublishingQueueService::class);
            $task = SeoProjectTask::query()->find($taskId);
            if ($task instanceof SeoProjectTask) {
                $start = $queue->beginPublisherAttempt($task, $attemptToken !== '' ? $attemptToken : null);
                if ($start === 'superseded') {
                    // A newer attempt owns this item (recovery/retry re-dispatched it). Writing to
                    // WordPress here would race the newer attempt and its outcome could never be
                    // recorded on the item — no-op instead.
                    RuntimeLogger::info('publishing.wp_sync_superseded_noop', [
                        'task_id' => $taskId,
                        'article_id' => $articleId,
                        'execution_id' => (int) $context->execution->id,
                    ]);

                    return AutomationActionResult::success(
                        output: [
                            'article_id' => $articleId,
                            'task_id' => $taskId,
                            'sync_status' => 'superseded',
                            'wp_success' => null,
                        ],
                        message: 'Publish attempt superseded by a newer attempt — skipped.',
                    );
                }
                if ($start === 'already_active') {
                    // Another worker holds the live publisher lease for this item (duplicate job
                    // delivery). Never run two WordPress writes for one item concurrently; if that
                    // worker dies, lease expiry recovery reconciles WordPress before any retry.
                    RuntimeLogger::info('publishing.wp_sync_already_active_noop', [
                        'task_id' => $taskId,
                        'article_id' => $articleId,
                        'execution_id' => (int) $context->execution->id,
                    ]);

                    return AutomationActionResult::success(
                        output: [
                            'article_id' => $articleId,
                            'task_id' => $taskId,
                            'sync_status' => 'already_active',
                            'wp_success' => null,
                        ],
                        message: 'Publisher already active for this item — skipped duplicate.',
                    );
                }
            }
        }

        $idempotencyKey = hash(
            'sha256',
            ($context->execution->context['idempotency_key'] ?? $context->execution->idempotency_key)
            .'|wordpress.article.sync|'
            .$articleId
            .($attemptToken !== '' ? '|'.$attemptToken : ''),
        );

        $eventUuid = (string) ($context->businessEvent->event_uuid
            ?? $context->execution->context['event_uuid']
            ?? '');

        $sideEffect = new AutomationWordPressContext(
            automationExecutionId: (int) $context->execution->id,
            automationNodeExecutionId: $context->nodeExecutionId,
            businessEventUuid: $eventUuid !== '' ? $eventUuid : (string) Str::uuid(),
            idempotencyKey: $idempotencyKey,
            articleId: $articleId,
            siteId: (int) ($context->siteId ?? $article->site_id ?? 0),
            correlationId: (string) ($context->correlationId ?? $context->execution->execution_uuid ?? Str::uuid()),
        );

        $mode = (string) (
            $input['publish_mode']
            ?? $input['mode']
            ?? $context->execution->context['publish_mode']
            ?? $context->businessEvent?->payload['publish_mode']
            ?? $settings['mode']
            ?? 'sync'
        );
        /** @var array{seo_title?: string, meta_description?: string, focus_keyword?: string}|null $seoOverride */
        $seoOverride = is_array($settings['seo_override'] ?? null) ? $settings['seo_override'] : null;
        $slug = (string) ($settings['slug'] ?? $article->slug ?? '');

        $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncStarted, $article, [
            'article_id' => $articleId,
            'site_id' => (int) ($article->site_id ?? 0) ?: null,
            'status' => 'started',
        ]);

        try {
            $result = SeoQueueContext::runWpSyncFromQueue(function () use (
                $mode,
                $article,
                $sideEffect,
                $seoOverride,
                $slug,
            ): array {
                return $this->pipeline->run($article, $sideEffect, $mode, $seoOverride, $slug);
            });
        } catch (\Throwable $wordpressException) {
            $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncFailed, $article, [
                'article_id' => $articleId,
                'site_id' => (int) ($article->site_id ?? 0) ?: null,
                'error' => $wordpressException->getMessage(),
                'status' => 'failed',
            ]);
            $this->recordQueueFailure($taskId, 'WORDPRESS_SYNC_EXCEPTION', $wordpressException->getMessage(), $attemptToken);

            return AutomationActionResult::failure(
                'WORDPRESS_SYNC_EXCEPTION',
                $wordpressException->getMessage(),
                [
                    'article_id' => $articleId,
                    'idempotency_key' => $idempotencyKey,
                    'mode' => $mode,
                    'wp_success' => false,
                    'failed_stage' => 'wordpress.operation',
                ],
            );
        }

        // Publishing Queue must never finalize on fingerprint/content skip — force real update.
        if ($taskId > 0 && ($result['skipped'] ?? false) === true) {
            Log::info('[PUBLISH_TRACE]', [
                'article_id' => $articleId,
                'project_item_id' => $taskId,
                'site_id' => (int) ($article->site_id ?? 0) ?: null,
                'wp_post_id' => (int) ($article->wordpressLink?->wp_post_id ?? 0) ?: null,
                'phase' => 'wp_sync_skipped_forced_update',
                'mode' => $mode,
            ]);
            try {
                $result = SeoQueueContext::runWpSyncFromQueue(function () use ($article, $sideEffect, $seoOverride): array {
                    return app(WordPressArticleSyncService::class)
                        ->updatePublishedArticleOnly($article, $sideEffect, $seoOverride);
                });
            } catch (\Throwable $wordpressException) {
                $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncFailed, $article, [
                    'article_id' => $articleId,
                    'site_id' => (int) ($article->site_id ?? 0) ?: null,
                    'error' => $wordpressException->getMessage(),
                    'status' => 'failed',
                ]);
                $this->recordQueueFailure($taskId, 'WORDPRESS_SYNC_EXCEPTION', $wordpressException->getMessage(), $attemptToken);

                return AutomationActionResult::failure(
                    'WORDPRESS_SYNC_EXCEPTION',
                    $wordpressException->getMessage(),
                    [
                        'article_id' => $articleId,
                        'idempotency_key' => $idempotencyKey,
                        'mode' => 'update_existing',
                        'wp_success' => false,
                        'failed_stage' => 'wordpress.forced_update',
                    ],
                );
            }
        }

        if (! ($result['success'] ?? false)) {
            $errorCode = (string) ($result['error_code'] ?? 'WORDPRESS_SYNC_FAILED');
            $message = (string) ($result['message'] ?? 'WordPress sync failed.');

            $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncFailed, $article, [
                'article_id' => $articleId,
                'site_id' => (int) ($article->site_id ?? 0) ?: null,
                'error' => $message,
                'status' => 'failed',
                'error_code' => $errorCode,
            ]);

            Log::warning('[PUBLISH_TRACE]', [
                'article_id' => $articleId,
                'project_item_id' => $taskId > 0 ? $taskId : null,
                'site_id' => (int) ($article->site_id ?? 0) ?: null,
                'phase' => 'publish_failed',
                'message' => $message,
                'error_code' => $errorCode,
            ]);
            $this->recordQueueFailure(
                $taskId,
                $errorCode,
                $message,
                $attemptToken,
                isset($result['http_status']) ? (int) $result['http_status'] : null,
            );

            return AutomationActionResult::failure($errorCode, $message, [
                'article_id' => $articleId,
                'idempotency_key' => $idempotencyKey,
                'mode' => $mode,
                'wp_success' => false,
            ]);
        }

        $article = $article->fresh() ?? $article;
        $article->loadMissing('articleMetas');
        $wpPostId = (int) ($result['wp_post_id'] ?? $article->wordpressLink?->wp_post_id ?? 0);
        $siteId = (int) ($article->site_id ?? 0);
        $postType = ArticlePostTypeResolver::resolve($article);

        Log::info('[PUBLISH_TRACE]', [
            'article_id' => $articleId,
            'project_item_id' => $taskId > 0 ? $taskId : null,
            'site_id' => $siteId > 0 ? $siteId : null,
            'post_type' => $postType,
            'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
            'phase' => 'wp_sync_done',
            'mode' => $mode,
        ]);

        $productReviewCreate = null;
        $productReviewSync = null;
        if (in_array($mode, ['sync', 'publish', 'update_existing'], true)) {
            Log::info('[PUBLISH_TRACE]', [
                'article_id' => $articleId,
                'project_item_id' => $taskId > 0 ? $taskId : null,
                'site_id' => $siteId > 0 ? $siteId : null,
                'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
                'phase' => 'post_sync_start',
            ]);

            if ($siteId > 0) {
                try {
                    app(SeoDatabaseConnectionService::class)->bootstrapSeoDatabaseConnection($siteId);
                } catch (\Throwable $e) {
                    Log::warning('[PUBLISH_TRACE]', [
                        'article_id' => $articleId,
                        'site_id' => $siteId,
                        'phase' => 'review_bootstrap_failed',
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            $productReviewCreate = $this->businessSequence->runCreate($article);
            $productReviewSync = SeoQueueContext::runWpSyncFromQueue(
                fn (): array => $this->businessSequence->runSync($article->fresh() ?? $article, $sideEffect),
            );

            $createFailed = ($productReviewCreate['status'] ?? '') === 'failed';
            $syncFailed = ($productReviewSync['status'] ?? '') === 'failed'
                || (($productReviewSync['status'] ?? '') === 'partial'
                    && is_array($productReviewSync['failed'] ?? null)
                    && $productReviewSync['failed'] !== []);

            Log::info('[PUBLISH_TRACE]', [
                'article_id' => $articleId,
                'project_item_id' => $taskId > 0 ? $taskId : null,
                'site_id' => $siteId > 0 ? $siteId : null,
                'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
                'phase' => 'review_sync_done',
                'product_review_create' => $productReviewCreate,
                'product_review_sync' => $productReviewSync,
            ]);

            // Product reviews are part of publish completion — do not mark Published on critical failure.
            if ($postType === 'product' && ($createFailed || $syncFailed)) {
                $message = $createFailed
                    ? (string) ($productReviewCreate['message'] ?? $productReviewCreate['reason'] ?? 'Product review create failed.')
                    : 'Product review sync failed.';

                $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncFailed, $article, [
                    'article_id' => $articleId,
                    'site_id' => $siteId > 0 ? $siteId : null,
                    'error' => $message,
                    'status' => 'failed',
                    'error_code' => 'PRODUCT_REVIEW_POST_SYNC_FAILED',
                ]);

                Log::warning('[PUBLISH_TRACE]', [
                    'article_id' => $articleId,
                    'project_item_id' => $taskId > 0 ? $taskId : null,
                    'site_id' => $siteId > 0 ? $siteId : null,
                    'phase' => 'publish_failed',
                    'message' => $message,
                ]);
                $this->recordQueueFailure($taskId, 'PRODUCT_REVIEW_POST_SYNC_FAILED', $message, $attemptToken);

                return AutomationActionResult::failure(
                    'PRODUCT_REVIEW_POST_SYNC_FAILED',
                    $message,
                    [
                        'article_id' => $articleId,
                        'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
                        'product_review_create' => $productReviewCreate,
                        'product_review_sync' => $productReviewSync,
                        'wp_success' => true,
                        'failed_stage' => 'product_review.post_sync',
                    ],
                );
            }
        }

        // Publish Integrity: CP queue leaves waiting/queued_for_delivery only with WP evidence
        // (WordPress really `publish` + content delivered). No evidence → not Published.
        $publishConfirmation = app(WordPressArticleSyncService::class)
            ->confirmContentProjectPublishDelivery(
                $article,
                $taskId > 0 ? $taskId : null,
                $attemptToken !== '' ? $attemptToken : null,
                $reconciledTokenMismatch,
            );
        if (($publishConfirmation['rejected'] ?? 0) > 0) {
            $message = 'WordPress chưa xác nhận xuất bản: '
                .app(WordPressArticleSyncService::class)->describePublishRejection($publishConfirmation);
            $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSyncFailed, $article, [
                'article_id' => $articleId,
                'site_id' => $siteId > 0 ? $siteId : null,
                'error' => $message,
                'status' => 'failed',
                'error_code' => 'WP_PUBLISH_NOT_CONFIRMED',
            ]);
            Log::warning('[PUBLISH_TRACE]', [
                'article_id' => $articleId,
                'project_item_id' => $taskId > 0 ? $taskId : null,
                'site_id' => $siteId > 0 ? $siteId : null,
                'phase' => 'publish_not_confirmed',
                'confirmation' => $publishConfirmation,
            ]);

            return AutomationActionResult::failure(
                'WP_PUBLISH_NOT_CONFIRMED',
                $message,
                [
                    'article_id' => $articleId,
                    'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
                    'wp_status' => $publishConfirmation['wp_status'] ?? null,
                    'reason' => $publishConfirmation['reason'] ?? null,
                    'failed_stage' => 'publish.confirm',
                ],
            );
        }

        Log::info('[PUBLISH_TRACE]', [
            'article_id' => $articleId,
            'project_item_id' => $taskId > 0 ? $taskId : null,
            'site_id' => $siteId > 0 ? $siteId : null,
            'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
            'phase' => 'publish_finalize',
        ]);

        $this->emitter->emitOutcomeSafely(BusinessEventName::WordpressSynced, $article, [
            'article_id' => $articleId,
            'site_id' => $siteId > 0 ? $siteId : null,
            'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
            'status' => 'synced',
            'origin' => (string) ($context->execution->trigger_type ?? 'event'),
            'automation_execution_id' => (int) $context->execution->id,
            'sync_operation_id' => $idempotencyKey,
            'task_id' => $taskId > 0 ? $taskId : null,
            'product_review_create' => $productReviewCreate,
            'product_review_sync' => $productReviewSync,
        ], [], $idempotencyKey);

        return AutomationActionResult::success(
            output: [
                'article_id' => $articleId,
                'post_type' => $postType,
                'wp_post_id' => $wpPostId > 0 ? $wpPostId : null,
                'wordpress_connection_id' => $siteId > 0 ? $siteId : null,
                'sync_status' => 'completed',
                'message' => (string) ($result['message'] ?? 'synced'),
                'mode' => $mode,
                'idempotency_key' => $idempotencyKey,
                'wp_success' => true,
                'task_id' => $taskId > 0 ? $taskId : null,
                'reconciled_token_mismatch' => $reconciledTokenMismatch,
                'product_review_create' => $productReviewCreate,
                'product_review_sync' => $productReviewSync,
            ],
            message: 'WordPress article sync completed.',
        );
    }

    /**
     * Attempt id of the Publishing Queue dispatch this job belongs to.
     *
     * Prefers publish_attempt_id; legacy publish_attempt_token is redacted to "[redacted]"
     * by the business-event sanitizer, so redacted values are ignored (never compared).
     *
     * @param  array<string, mixed>  $input
     */
    private function resolveAttemptToken(AutomationActionContext $context, array $input): string
    {
        $executionContext = is_array($context->execution->context ?? null) ? $context->execution->context : [];
        $payload = is_array($context->businessEvent?->payload ?? null) ? $context->businessEvent->payload : [];

        foreach ([
            $input['publish_attempt_id'] ?? null,
            $executionContext['publish_attempt_id'] ?? null,
            $payload['publish_attempt_id'] ?? null,
            $input['publish_attempt_token'] ?? null,
            $executionContext['publish_attempt_token'] ?? null,
            $payload['publish_attempt_token'] ?? null,
        ] as $candidate) {
            $value = trim((string) ($candidate ?? ''));
            if ($value !== '' && ! str_contains($value, '[redacted]') && ! str_contains($value, '{{')) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Write the real WordPress failure back to the Publishing Queue item (retry_wait with
     * bounded backoff, or failed when the user must act). Never throws into the action.
     */
    private function recordQueueFailure(
        int $taskId,
        string $code,
        string $message,
        string $attemptToken,
        ?int $httpStatus = null,
    ): void {
        if ($taskId <= 0) {
            return;
        }

        try {
            ($this->publishingQueue ?? app(ContentProjectPublishingQueueService::class))->recordPublisherFailure(
                $taskId,
                $code,
                $message,
                $attemptToken !== '' ? $attemptToken : null,
                $httpStatus,
            );
        } catch (\Throwable $e) {
            // Stuck recovery still reconciles this item on lease expiry.
            RuntimeLogger::warning('publishing.publisher_failure_record_failed', [
                'task_id' => $taskId,
                'error_code' => $code,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
