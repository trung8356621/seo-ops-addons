<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Actions\SyncArticleToWordPressHookAction;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Support\AutomationSnapshotSanitizer;
use Omnichannel\Addons\Agent\Automation\Support\SensitivePayloadRedactor;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers\ProcessScheduledProjectItemPublishHandler;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectIdempotencyStore;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueService;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassifier;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishDueItemService;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingActiveProcessing;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingDueItemSelector;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingProcessingMarkerClearer;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingStuckRecoveryService;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use ReflectionClass;
use Tests\TestCase;

/**
 * Publishing Queue auto recovery (incident 2026-12-10, project 8).
 *
 * Behaviour runs on in-memory sqlite only (never a real database / storage):
 *  - worker failure is written back to the item (retry_wait with backoff, or failed for 4xx / user action);
 *  - stale / duplicate publisher jobs never write WordPress twice;
 *  - stalled delivery re-dispatch uses bounded backoff and never asks for manual retry;
 *  - sticky idempotency rows are released under the project-site tenant too;
 *  - retry state lives in the DB and is picked up after worker / scheduler restarts.
 */
final class PublishingQueueAutoRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $conn = DB::connection('omi_seo_ai');
        if ($conn->getDriverName() !== 'sqlite' || (string) $conn->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires in-memory sqlite for omi_seo_ai.');
        }

        $schema = Schema::connection('omi_seo_ai');
        foreach (['seo_project_tasks', 'seo_projects', 'seo_content_project_idempotency_keys', 'articles'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->default('draft');
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->default('p');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('status')->default('completed');
            $t->string('type')->default('create');
            $t->string('publish_queue_status')->nullable();
            $t->timestamp('publishing_queued_at')->nullable();
            $t->timestamp('scheduled_publish_at')->nullable();
            $t->timestamp('next_publish_retry_at')->nullable();
            $t->timestamp('delivery_dispatched_at')->nullable();
            $t->timestamp('publisher_started_at')->nullable();
            $t->timestamp('publishing_started_at')->nullable();
            $t->timestamp('publish_lease_expires_at')->nullable();
            $t->timestamp('last_publish_attempt_at')->nullable();
            $t->timestamp('last_publish_failed_at')->nullable();
            $t->timestamp('publish_published_at')->nullable();
            $t->integer('publish_attempt_count')->default(0);
            $t->integer('publish_retry_count')->default(0);
            $t->integer('dispatch_count')->default(0);
            $t->string('publish_attempt_token')->nullable();
            $t->string('publish_claim_token')->nullable();
            $t->timestamp('publish_claimed_at')->nullable();
            $t->string('publish_operation_key')->nullable();
            $t->text('last_publish_error')->nullable();
            $t->string('last_publish_error_code')->nullable();
            $t->text('last_publish_error_message')->nullable();
            $t->integer('last_publish_http_status')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_content_project_idempotency_keys', function (Blueprint $t): void {
            $t->id();
            $t->string('tenant_key');
            $t->string('action');
            $t->string('idempotency_key');
            $t->string('status');
            $t->text('result_payload')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function task(array $attrs = []): SeoProjectTask
    {
        $projectId = (int) ($attrs['project_id'] ?? DB::connection('omi_seo_ai')->table('seo_projects')->insertGetId([
            'name' => 'project 8',
            'site_id' => 6,
        ]));
        unset($attrs['project_id']);

        $articleId = (int) ($attrs['article_id'] ?? 11750);
        if ($articleId > 0 && ! DB::connection('omi_seo_ai')->table('articles')->where('id', $articleId)->exists()) {
            DB::connection('omi_seo_ai')->table('articles')->insert(['id' => $articleId, 'site_id' => 5, 'title' => 'Máy hộp phát quà tặng']);
        }

        $id = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId(array_merge([
            'project_id' => $projectId,
            'site_id' => 5,
            'article_id' => 11750,
            'publish_queue_status' => 'processing',
            'publishing_queued_at' => now()->subDay(),
            'scheduled_publish_at' => now()->subDay(),
            'publish_attempt_token' => 'TOKEN-CURRENT',
            'publish_operation_key' => 'content-project-item:236:article:11750:publish:abc',
            'publisher_started_at' => now()->subMinute(),
            'publish_lease_expires_at' => now()->addMinutes(4),
            'publish_attempt_count' => 1,
            'dispatch_count' => 1,
        ], $attrs));

        return SeoProjectTask::query()->findOrFail($id);
    }

    private function queue(): ContentProjectPublishingQueueService
    {
        return app(ContentProjectPublishingQueueService::class);
    }

    private function row(int $id): object
    {
        return DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $id)->first();
    }

    // --- Worker failure write-back --------------------------------------------------------

    public function test_wordpress_5xx_goes_to_retry_wait_with_bounded_backoff_then_recovers(): void
    {
        $task = $this->task();

        $outcome = $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_FAILED',
            'WordPress trả lỗi HTTP 503 — Service Unavailable',
            'TOKEN-CURRENT',
        );

        self::assertSame('retry_wait', $outcome);
        $row = $this->row((int) $task->id);
        self::assertSame('retrying', $row->publish_queue_status);
        self::assertSame(503, (int) $row->last_publish_http_status);
        self::assertStringContainsString('HTTP 503', (string) $row->last_publish_error_message);
        $minutes = now()->diffInMinutes($row->next_publish_retry_at);
        self::assertEqualsWithDelta(5, $minutes, 1, 'attempt 1 → +5 minutes');

        // Due retry is picked up from the DB by the scheduler (survives worker / VPS restart).
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $task->id)
            ->update(['next_publish_retry_at' => now()->subMinute()]);
        $due = (new PublishingDueItemSelector)->dueTasks();
        self::assertContains((int) $task->id, $due->pluck('id')->map(static fn ($v): int => (int) $v)->all());
    }

    public function test_wordpress_timeout_is_retryable(): void
    {
        $task = $this->task();

        self::assertSame('retry_wait', $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_EXCEPTION',
            'cURL error 28: Operation timed out after 60001 milliseconds',
            'TOKEN-CURRENT',
        ));
    }

    public function test_recognised_422_cause_needs_the_user(): void
    {
        $task = $this->task();

        $outcome = $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_FAILED',
            'WordPress trả lỗi HTTP 422 — Unsupported WordPress post type.',
            'TOKEN-CURRENT',
        );

        self::assertSame('failed', $outcome);
        $row = $this->row((int) $task->id);
        self::assertSame('failed', $row->publish_queue_status);
        self::assertNull($row->next_publish_retry_at);
        self::assertSame(422, (int) $row->last_publish_http_status);
    }

    public function test_request_body_dropped_by_site_server_is_transient_not_a_user_error(): void
    {
        // Production site 5: LiteSpeed drops JSON bodies > ~16 KiB, the bridge then reports the
        // title missing although Laravel sent it. WordPress wrote nothing → safe to retry forever.
        $task = $this->task(['publish_attempt_count' => 7]);

        $outcome = $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_FAILED',
            'WordPress trả lỗi HTTP 422 — Post title is required.',
            'TOKEN-CURRENT',
        );

        self::assertSame('retry_wait', $outcome);
        $row = $this->row((int) $task->id);
        self::assertSame(PublishFailureClassifier::CODE_REQUEST_BODY_LOST, $row->last_publish_error_code);
        self::assertEqualsWithDelta(120, now()->diffInMinutes($row->next_publish_retry_at), 1);

        $c = new PublishFailureClassifier;
        self::assertTrue($c->classify(null, ['message' => 'WordPress trả lỗi HTTP 400 — Missing parameter(s): attachment_id'])->transient);
        self::assertTrue($c->classify(null, ['message' => 'WordPress trả lỗi HTTP 400 — Invalid JSON body passed.'])->transient);
    }

    public function test_unrecognised_4xx_is_retried_a_few_times_then_needs_attention(): void
    {
        $c = new PublishFailureClassifier;
        $unknown = $c->classify(null, ['message' => 'WordPress trả lỗi HTTP 409 — Something unexpected']);
        self::assertTrue($unknown->retryable, '409 is not blindly the user\'s fault');
        self::assertFalse($unknown->transient);

        $first = $this->task(['publish_attempt_count' => 1]);
        self::assertSame('retry_wait', $this->queue()->recordPublisherFailure((int) $first->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 409 — Something unexpected', 'TOKEN-CURRENT'));

        $capped = $this->task(['publish_attempt_count' => 4]);
        self::assertSame('failed', $this->queue()->recordPublisherFailure((int) $capped->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 409 — Something unexpected', 'TOKEN-CURRENT'));

        foreach ([401, 403, 404] as $status) {
            self::assertFalse($c->classify(null, ['message' => "WordPress trả lỗi HTTP {$status} — x"])->retryable, (string) $status);
        }
    }

    public function test_missing_local_media_file_is_permanent(): void
    {
        $task = $this->task(['site_id' => 6, 'article_id' => 11695]);

        self::assertSame('failed', $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'featured_media_sync_failed',
            'Đã đồng bộ bài viết từ SEO editor. Ảnh chưa đẩy được: Ảnh #1577: không tìm thấy file local hoặc file ảnh hỏng.',
            'TOKEN-CURRENT',
        ));
    }

    public function test_transient_failures_keep_retrying_past_four_attempts(): void
    {
        foreach ([4 => 60, 5 => 120, 9 => 120, 50 => 120] as $attempt => $minutes) {
            $task = $this->task(['publish_attempt_count' => $attempt]);

            self::assertSame('retry_wait', $this->queue()->recordPublisherFailure(
                (int) $task->id,
                'WORDPRESS_SYNC_FAILED',
                'WordPress trả lỗi HTTP 502',
                'TOKEN-CURRENT',
            ), "attempt {$attempt}");
            $row = $this->row((int) $task->id);
            self::assertSame('retrying', $row->publish_queue_status);
            self::assertEqualsWithDelta($minutes, now()->diffInMinutes($row->next_publish_retry_at), 1, "attempt {$attempt}");
        }

        // Past 4 attempts the queue says it has been retrying for long, without stopping.
        $policy = new \Omnichannel\Addons\Publishing\Application\Publishing\PublishingRetryPolicy;
        self::assertFalse($policy->isProlonged(4));
        self::assertTrue($policy->isProlonged(5));
        $src = (string) file_get_contents((string) (new ReflectionClass(ContentProjectPublishingQueueService::class))->getFileName());
        self::assertStringContainsString("RuntimeLogger::warning('publishing.retry_prolonged'", $src);
    }

    public function test_retrying_item_is_claimable_again_after_four_attempts(): void
    {
        $task = $this->task([
            'publish_queue_status' => 'retrying',
            'publish_attempt_count' => 6,
            'next_publish_retry_at' => now()->subMinute(),
            'publisher_started_at' => null,
            'publish_lease_expires_at' => null,
            'publish_attempt_token' => null,
        ]);

        $claim = $this->queue()->claimForDispatch($task);
        self::assertTrue($claim->isClaimed(), 'old cap rejected attempt 6 with ATTEMPTS_EXHAUSTED: '.$claim->code.' '.$claim->message);
    }

    public function test_no_retry_for_archived_cancelled_or_deleted_items(): void
    {
        $archivedTask = $this->task(['archived_at' => now()]);
        $cancelled = $this->task(['status' => 'cancelled']);
        $noArticle = $this->task(['article_id' => 999001]);
        DB::connection('omi_seo_ai')->table('articles')->where('id', 999001)->delete();
        $projectId = (int) DB::connection('omi_seo_ai')->table('seo_projects')->insertGetId(['name' => 'archived', 'site_id' => 6, 'archived_at' => now()]);
        $archivedProject = $this->task(['project_id' => $projectId]);

        foreach ([$archivedTask, $cancelled, $noArticle, $archivedProject] as $task) {
            self::assertSame('failed', $this->queue()->recordPublisherFailure(
                (int) $task->id,
                'WORDPRESS_SYNC_FAILED',
                'WordPress trả lỗi HTTP 503',
                'TOKEN-CURRENT',
            ), 'task '.$task->id);
            $row = $this->row((int) $task->id);
            self::assertSame('PUBLISH_NOT_ELIGIBLE', $row->last_publish_error_code);
            self::assertNull($row->next_publish_retry_at);
        }
    }

    public function test_failure_of_superseded_attempt_never_overwrites_newer_attempt(): void
    {
        $task = $this->task(['publish_attempt_token' => 'TOKEN-NEWER']);

        self::assertSame('superseded', $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_FAILED',
            'WordPress trả lỗi HTTP 422 — Post title is required.',
            'TOKEN-OLD',
        ));
        self::assertSame('processing', $this->row((int) $task->id)->publish_queue_status);
    }

    public function test_failure_after_terminal_state_is_ignored(): void
    {
        $task = $this->task(['publish_queue_status' => 'published', 'publish_published_at' => now()]);

        self::assertSame('skipped', $this->queue()->recordPublisherFailure(
            (int) $task->id,
            'WORDPRESS_SYNC_FAILED',
            'WordPress trả lỗi HTTP 503',
            'TOKEN-CURRENT',
        ));
        self::assertSame('published', $this->row((int) $task->id)->publish_queue_status);
    }

    public function test_classifier_reads_http_status_from_pipeline_message(): void
    {
        $c = new PublishFailureClassifier;
        $permanent = $c->classify(null, ['code' => 'WORDPRESS_SYNC_FAILED', 'message' => 'WordPress trả lỗi HTTP 403 — Sorry, you are not allowed.']);
        self::assertFalse($permanent->retryable);
        self::assertSame(403, $permanent->httpStatus);

        $transient = $c->classify(null, ['code' => 'WORDPRESS_SYNC_FAILED', 'message' => 'WordPress trả lỗi HTTP 504 — Gateway Timeout']);
        self::assertTrue($transient->retryable);
        self::assertTrue($transient->transient);
        self::assertSame(504, $transient->httpStatus);

        // Infrastructure / worker problems stay retryable.
        self::assertTrue($c->classify(null, ['code' => 'DELIVERY_WORKER_STALLED', 'message' => 'Đã claim dispatch nhưng bộ xuất bản không khởi động trong thời gian cho phép.'])->transient);
        self::assertTrue($c->classify(null, ['message' => 'Connection refused'])->retryable);
    }

    // --- Concurrency / duplicate jobs -----------------------------------------------------

    public function test_second_worker_on_same_item_sees_already_active(): void
    {
        $task = $this->task([
            'publish_queue_status' => 'queued_for_delivery',
            'publisher_started_at' => null,
            'publish_lease_expires_at' => null,
            'publish_attempt_count' => 0,
        ]);

        self::assertSame('started', $this->queue()->beginPublisherAttempt($task, 'TOKEN-CURRENT'));
        self::assertSame('already_active', $this->queue()->beginPublisherAttempt($task->fresh(), 'TOKEN-CURRENT'));
        self::assertSame(1, (int) $this->row((int) $task->id)->publish_attempt_count, 'one publisher attempt only');
    }

    public function test_stale_job_after_redispatch_is_superseded(): void
    {
        $task = $this->task([
            'publish_queue_status' => 'queued_for_delivery',
            'publisher_started_at' => null,
            'publish_lease_expires_at' => null,
            'publish_attempt_token' => 'TOKEN-NEWER',
        ]);

        self::assertSame('superseded', $this->queue()->beginPublisherAttempt($task, 'TOKEN-OLD'));
    }

    public function test_worker_noops_on_superseded_or_active_instead_of_writing_wordpress(): void
    {
        $src = (string) file_get_contents((string) (new ReflectionClass(SyncArticleToWordPressHookAction::class))->getFileName());
        $begin = strpos($src, '$queue->beginPublisherAttempt(');
        $pipeline = strpos($src, '$this->pipeline->run(');
        self::assertNotFalse($begin);
        self::assertNotFalse($pipeline);
        $guard = substr($src, $begin, $pipeline - $begin);
        self::assertStringContainsString("\$start === 'superseded'", $guard);
        self::assertStringContainsString("\$start === 'already_active'", $guard);
        self::assertSame(2, substr_count($guard, 'return AutomationActionResult::success('), 'both cases return before any WordPress write');
        self::assertStringNotContainsString('wp_sync_token_mismatch_continue', $src);
    }

    // --- Attempt id survives the business-event sanitizer -----------------------------------

    public function test_attempt_id_survives_event_sanitizer_and_token_key_does_not(): void
    {
        $sanitizer = new AutomationSnapshotSanitizer(new SensitivePayloadRedactor);
        $stored = $sanitizer->sanitize([
            'task_id' => 236,
            'publish_attempt_id' => '01M9D01Y425X05XN62HPS4YJ26',
            'publish_attempt_token' => '01M9D01Y425X05XN62HPS4YJ26',
        ]);

        self::assertSame('01M9D01Y425X05XN62HPS4YJ26', $stored['publish_attempt_id']);
        self::assertSame('[redacted]', $stored['publish_attempt_token'], 'root cause: worker only ever saw [redacted]');

        $handler = (string) file_get_contents((string) (new ReflectionClass(ProcessScheduledProjectItemPublishHandler::class))->getFileName());
        self::assertStringContainsString("'publish_attempt_id' => \$attemptToken", $handler);
    }

    public function test_worker_resolves_attempt_id_and_ignores_redacted_values(): void
    {
        $action = (new ReflectionClass(SyncArticleToWordPressHookAction::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($action, 'resolveAttemptToken');

        $event = new \Omnichannel\Addons\Agent\Automation\BusinessHook\Models\BusinessEvent;
        $event->setRawAttributes(['payload' => json_encode([
            'publish_attempt_id' => 'ULID-REAL',
            'publish_attempt_token' => '[redacted]',
        ])]);
        $execution = new \Omnichannel\Addons\Agent\Automation\BusinessHook\Models\AutomationExecution;
        $execution->setRawAttributes(['id' => 1, 'context' => json_encode([])]);
        $context = new \Omnichannel\Addons\Agent\Automation\BusinessHook\Data\AutomationActionContext(
            businessEvent: $event,
            rule: null,
            execution: $execution,
            subject: null,
            subjectData: [],
            siteId: 5,
            projectId: 8,
            actorId: null,
            correlationId: null,
            automationDepth: 0,
        );

        // Rule input mapping `{{ payload.publish_attempt_token }}` yields "[redacted]" — ignored.
        self::assertSame('ULID-REAL', $method->invoke($action, $context, ['publish_attempt_token' => '[redacted]']));

        $legacy = new \Omnichannel\Addons\Agent\Automation\BusinessHook\Models\BusinessEvent;
        $legacy->setRawAttributes(['payload' => json_encode(['publish_attempt_token' => '[redacted]'])]);
        $legacyContext = new \Omnichannel\Addons\Agent\Automation\BusinessHook\Data\AutomationActionContext(
            businessEvent: $legacy,
            rule: null,
            execution: $execution,
            subject: null,
            subjectData: [],
            siteId: 5,
            projectId: 8,
            actorId: null,
            correlationId: null,
            automationDepth: 0,
        );
        self::assertSame('', $method->invoke($action, $legacyContext, []), 'unknown attempt → no comparison, not "superseded"');
    }

    // --- Stalled delivery: bounded backoff, never manual -----------------------------------

    public function test_stalled_delivery_backoff_is_bounded_and_never_hot_loops(): void
    {
        $service = (new ReflectionClass(PublishingStuckRecoveryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($service, 'retryPolicy'))->setValue($service, new \Omnichannel\Addons\Publishing\Application\Publishing\PublishingRetryPolicy);
        $method = new \ReflectionMethod($service, 'resolveStalledDeliveryRetryAt');

        $expected = [1 => 5, 2 => 15, 3 => 30, 4 => 60, 5 => 120, 6 => 120, 125 => 120];
        foreach ($expected as $dispatchCount => $minutes) {
            $task = new SeoProjectTask;
            $task->forceFill([
                'dispatch_count' => $dispatchCount,
                'publish_attempt_count' => 0,
                // Overdue schedule used to force "now" on every cycle (item #100: 125 dispatches/day).
                'scheduled_publish_at' => now()->subDays(2),
                'next_publish_retry_at' => now()->subHour(),
            ]);
            $at = $method->invoke($service, $task, 0);
            self::assertEqualsWithDelta($minutes, now()->diffInMinutes($at), 1, "dispatch_count={$dispatchCount}");
        }
    }

    public function test_worker_not_starting_is_detected_and_stays_automatic(): void
    {
        $task = $this->task([
            'publish_queue_status' => 'queued_for_delivery',
            'publisher_started_at' => null,
            'publish_lease_expires_at' => null,
            'delivery_dispatched_at' => now()->subMinutes(11),
            'publish_attempt_count' => 0,
        ]);
        $active = new PublishingActiveProcessing;
        self::assertTrue($active->isDeliveryWorkerStalled($task));
        self::assertFalse($active->isActivelyPublishing($task));

        // DELIVERY_WORKER_STALLED does not burn publisher attempts → never exhausts to failed.
        $src = (string) file_get_contents((string) (new ReflectionClass(PublishingStuckRecoveryService::class))->getFileName());
        self::assertStringContainsString("'code' => 'DELIVERY_WORKER_STALLED'", $src);
        self::assertStringContainsString('Preserve publish_attempt_count explicitly.', $src);
    }

    public function test_worker_restart_mid_publish_expires_lease_and_goes_through_wordpress_reconcile(): void
    {
        $task = $this->task([
            'publisher_started_at' => now()->subMinutes(20),
            'publish_lease_expires_at' => now()->subMinutes(15),
        ]);

        $service = (new ReflectionClass(PublishingStuckRecoveryService::class))->newInstanceWithoutConstructor();
        self::assertTrue($service->isLeaseExpiredOrLegacyStuck($task));
        self::assertFalse((new PublishingActiveProcessing)->isActivelyPublishing($task));

        // Publisher had started → recovery must reconcile WordPress first (never blind retry).
        $src = (string) file_get_contents((string) (new ReflectionClass(PublishingStuckRecoveryService::class))->getFileName());
        $stallBranch = strpos($src, 'return $this->recoverStalledDelivery($task, $batchId);');
        $reconcile = strpos($src, '$this->reconciler->reconcile(');
        $published = strpos($src, '$this->finalizePublished($task, $reconcile);');
        self::assertTrue($stallBranch < $reconcile && $reconcile < $published);
    }

    public function test_wordpress_created_but_response_lost_is_linked_not_duplicated(): void
    {
        // Laravel side: look up the post by article meta before creating; send stable operation id.
        $sync = (string) file_get_contents((string) (new ReflectionClass(WordPressArticleSyncService::class))->getFileName());
        $lookup = strpos($sync, '$linked = $this->linkExistingWordPressPostByArticleMeta(');
        $create = strpos($sync, "'/wp-json/omi-seo-ai/v1/posts',");
        self::assertNotFalse($lookup);
        self::assertNotFalse($create);
        self::assertTrue($lookup < $create);
        self::assertStringContainsString("'operation_id' => \$syncKey,", $sync);

        // WordPress plugin side: replay stored result for a known operation id before inserting.
        $pluginFile = dirname(__DIR__, 4).'/wp-seo-ai/includes/class-rest-controller.php';
        if (is_file($pluginFile)) {
            $plugin = (string) file_get_contents($pluginFile);
            $handler = substr($plugin, (int) strpos($plugin, 'public static function handle_create_post('), 4000);
            self::assertStringContainsString('Operation_Store::lookup($operationId)', $handler);
        }
    }

    // --- Sticky idempotency tenants (project site ≠ item site) ------------------------------

    public function test_release_covers_project_site_tenant_for_multi_domain_projects(): void
    {
        $task = $this->task(['publish_queue_status' => 'retrying']);
        $store = app(ContentProjectIdempotencyStore::class);
        $action = 'content_project.process_scheduled_publish';
        $opKey = (string) $task->publish_operation_key;

        // Handler stores under the PROJECT site (6); item lives on site 5 (production project 8).
        DB::connection('omi_seo_ai')->table('seo_content_project_idempotency_keys')->insert([
            'tenant_key' => 'site:6:queue',
            'action' => $action,
            'idempotency_key' => $opKey.':attempt:2',
            'status' => 'succeeded',
            'result_payload' => json_encode(['success' => true, 'code' => 'items.publish_queued']),
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertNotNull($store->begin('site:6:queue', $action, $opKey.':attempt:2'), 'precondition: replay');

        $service = (new ReflectionClass(PublishDueItemService::class))->newInstanceWithoutConstructor();
        $tenants = (new \ReflectionMethod($service, 'stickyIdempotencyTenants'))->invoke($service, $task->load('project'));
        self::assertContains('site:5:queue', $tenants);
        self::assertContains('site:6:queue', $tenants);

        (new PublishingProcessingMarkerClearer($store))->applySideEffects($task->load('project'), 'test');
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_content_project_idempotency_keys')
            ->where('tenant_key', 'site:6:queue')->count(), 'marker clearer releases the handler row too');
    }

    public function test_due_service_reports_stale_replay_instead_of_phantom_dispatch(): void
    {
        $src = (string) file_get_contents((string) (new ReflectionClass(PublishDueItemService::class))->getFileName());
        self::assertStringContainsString("reason: 'stale_idempotent_replay'", $src);
        self::assertStringContainsString('publishing.due_item_stale_replay', $src);
    }

    public function test_project_model_resolves(): void
    {
        $task = $this->task();
        self::assertInstanceOf(SeoProject::class, $task->project);
        self::assertSame(6, (int) $task->project->site_id);
    }

    public function test_quick_actions_eligibility_handles_all_queue_states_and_blocks_permanent_errors(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_articles')) {
            $schema->create('seo_articles', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id')->default(6);
                $t->string('title')->default('');
                $t->string('status')->default('draft');
                $t->timestamps();
            });
        }
        if (! $schema->hasTable('wordpress_article_links')) {
            $schema->create('wordpress_article_links', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('article_id')->index();
                $t->unsignedBigInteger('wp_post_id')->nullable();
                $t->timestamps();
            });
        }
        $mkArticle = static function (int $id): int {
            DB::connection('omi_seo_ai')->table('seo_articles')->insertOrIgnore([
                'id' => $id, 'site_id' => 6, 'title' => "Article {$id}", 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
            ]);
            return $id;
        };

        $unscheduled = $this->task(['article_id' => $mkArticle(2001), 'publish_queue_status' => 'none', 'scheduled_publish_at' => null]);
        $project = $unscheduled->project;
        $pid = (int) $project->id;
        $scheduled = $this->task(['project_id' => $pid, 'article_id' => $mkArticle(2002), 'publish_queue_status' => 'waiting', 'scheduled_publish_at' => now()->addHours(2)]);
        $retryWait = $this->task([
            'project_id' => $pid, 'article_id' => $mkArticle(2003), 'publish_queue_status' => 'retrying', 'scheduled_publish_at' => now()->subDay(),
            'last_publish_error_code' => 'WP_REQUEST_BODY_LOST', 'last_publish_error' => 'HTTP 422 Post title is required',
        ]);
        $skippedNoErr = $this->task([
            'project_id' => $pid, 'article_id' => $mkArticle(2004), 'publish_queue_status' => 'skipped', 'scheduled_publish_at' => now()->subDays(5),
            'last_publish_error_code' => null, 'last_publish_error' => '',
        ]);
        $failedPerm = $this->task([
            'project_id' => $pid, 'article_id' => $mkArticle(2005), 'publish_queue_status' => 'failed', 'scheduled_publish_at' => now()->subDay(),
            'last_publish_error_code' => 'featured_media_sync_failed', 'last_publish_error' => 'Ảnh #1577: không tìm thấy file local hoặc file ảnh hỏng.',
        ]);
        $cancelled = $this->task(['project_id' => $pid, 'article_id' => $mkArticle(2006), 'publish_queue_status' => 'cancelled', 'scheduled_publish_at' => null]);
        $published = $this->task(['project_id' => $pid, 'article_id' => $mkArticle(2007), 'publish_queue_status' => 'published', 'publish_published_at' => now()->subHour()]);
        $processing = $this->task(['project_id' => $pid, 'article_id' => $mkArticle(2008), 'publish_queue_status' => 'processing', 'publishing_started_at' => now()]);

        $svc = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectAutoScheduleService::class);
        $preview = $svc->preview($project, [], ['mode' => 'urgent', 'allow_reschedule' => true]);

        $eligible = $preview['eligible_ids'];
        self::assertContains((int) $unscheduled->id, $eligible);
        self::assertContains((int) $scheduled->id, $eligible);
        self::assertContains((int) $retryWait->id, $eligible);
        self::assertContains((int) $skippedNoErr->id, $eligible);

        self::assertNotContains((int) $failedPerm->id, $eligible);
        self::assertNotContains((int) $cancelled->id, $eligible);
        self::assertNotContains((int) $published->id, $eligible);
        self::assertNotContains((int) $processing->id, $eligible);

        $reasons = collect($preview['excluded'])->pluck('reason', 'id')->all();
        self::assertSame('blocked_error', $reasons[(int) $failedPerm->id] ?? null);
        self::assertSame('cancelled', $reasons[(int) $cancelled->id] ?? null);
        self::assertSame('published', $reasons[(int) $published->id] ?? null);
        self::assertSame('publishing', $reasons[(int) $processing->id] ?? null);
    }
}
