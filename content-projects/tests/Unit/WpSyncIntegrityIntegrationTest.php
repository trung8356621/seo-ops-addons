<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility;
use Omnichannel\Addons\Publishing\Services\Publishing\ObservedWordPressStatusReconcileAction;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use Omnichannel\Addons\WordPress\Services\WordPressIntakeStatusRecorder;
use Omnichannel\Addons\WordPress\Services\WordPressPublishIntegrityIssueService;
use Omnichannel\Addons\WordPress\Support\WordPressPublishDeliveryEvidence;
use Tests\TestCase;

/**
 * Phase 2 — WP Sync Integrity regression (sqlite):
 * Publish Integrity confirm, WP Intake status hold/drift, Rewrite Eligibility, Status Drift.
 */
final class WpSyncIntegrityIntegrationTest extends TestCase
{
    private const SITE_ID = 6;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.omi_seo_ai' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('omi_seo_ai');
        $this->createSchema();
    }

    // --- C. Publish Integrity ------------------------------------------------------------

    public function test_real_wp_response_draft_fails_active_task_and_never_marks_published(): void
    {
        $articleId = $this->article(1, 'draft', body: null, wpPostId: 1176, observed: 'draft');
        $taskId = $this->task(793, $articleId, 'processing');

        $summary = app(WordPressArticleSyncService::class)->confirmContentProjectPublishDelivery(
            SeoArticle::query()->findOrFail($articleId),
            null,
            null,
            false,
            ['success' => true, 'status' => 'draft'],
        );

        self::assertSame(1, $summary['rejected']);
        self::assertSame(0, $summary['confirmed']);
        $row = DB::connection('omi_seo_ai')->table('seo_project_tasks')->find($taskId);
        self::assertSame('failed', $row->publish_queue_status);
        self::assertSame(WordPressPublishDeliveryEvidence::REASON_NOT_PUBLISHED, $row->last_publish_error_code);
        self::assertStringContainsString('draft', (string) $row->last_publish_error);
        self::assertNotNull(app(WordPressPublishIntegrityIssueService::class)->read(SeoArticle::query()->findOrFail($articleId)));
        self::assertSame('draft', DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('article_id', $articleId)->value('observed_post_status'));
    }

    public function test_skipped_editor_sync_without_rewrite_content_is_rejected_without_observe(): void
    {
        $articleId = $this->article(2, 'draft', body: null, wpPostId: 1460, observed: null);
        $taskId = $this->task(794, $articleId, 'queued_for_delivery');

        $summary = app(WordPressArticleSyncService::class)->confirmContentProjectPublishDelivery(
            SeoArticle::query()->findOrFail($articleId),
            null,
            null,
            false,
            ['success' => true, 'synthetic' => true, 'skipped' => true, 'skip_reason' => 'no_local_unsynced_body'],
        );

        self::assertSame(WordPressPublishDeliveryEvidence::REASON_CONTENT_MISSING, $summary['reason']);
        self::assertSame('failed', DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)->value('publish_queue_status'));
    }

    public function test_rejection_does_not_fail_a_waiting_scheduled_task(): void
    {
        $articleId = $this->article(3, 'draft', body: null, wpPostId: 1439, observed: 'draft');
        $taskId = $this->task(795, $articleId, 'waiting');

        $summary = app(WordPressArticleSyncService::class)->confirmContentProjectPublishDelivery(
            SeoArticle::query()->findOrFail($articleId),
            null,
            null,
            false,
            ['success' => true, 'status' => 'draft'],
        );

        self::assertSame(0, $summary['rejected']);
        self::assertSame('waiting', DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)->value('publish_queue_status'));
    }

    public function test_integrity_failed_task_is_not_flipped_to_published_by_a_later_caller(): void
    {
        $articleId = $this->article(4, 'draft', body: null, wpPostId: 1414, observed: 'draft');
        $taskId = $this->task(796, $articleId, 'failed', errorCode: WordPressPublishDeliveryEvidence::REASON_CONTENT_MISSING);

        $summary = app(WordPressArticleSyncService::class)->confirmContentProjectPublishDelivery(
            SeoArticle::query()->findOrFail($articleId),
            $taskId,
        );

        self::assertSame(1, $summary['rejected']);
        self::assertSame('failed', DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)->value('publish_queue_status'));
    }

    public function test_taxonomy_term_is_confirmed_by_real_write_without_post_observe(): void
    {
        $articleId = $this->article(8, 'published', body: null, wpPostId: 77, observed: null);
        DB::connection('omi_seo_ai')->table('article_meta')->insert([
            'article_id' => $articleId,
            'meta_key' => \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_WP_IS_TERM,
            'meta_value' => '1',
        ]);

        $evidence = app(WordPressArticleSyncService::class)->resolvePublishDeliveryEvidence(
            SeoArticle::query()->findOrFail($articleId),
            ['success' => true, 'message' => 'term updated'],
        );

        self::assertTrue($evidence['confirmed']);
    }

    // --- A. WP Intake ----------------------------------------------------------------------

    public function test_intake_records_drift_when_managed_publish_post_turns_draft_and_clears_on_publish(): void
    {
        $articleId = $this->article(5, 'published', body: null, wpPostId: 1084, observed: 'publish');
        $article = SeoArticle::query()->findOrFail($articleId);
        $recorder = app(WordPressIntakeStatusRecorder::class);

        $recorder->record($article, 'draft', 'test');

        $issue = app(WordPressPublishIntegrityIssueService::class)->read($article);
        self::assertSame(WordPressIntakeStatusRecorder::REASON_STATUS_DRIFT, $issue['reason'] ?? null);
        self::assertSame('publish', $issue['previous_status'] ?? null);
        self::assertSame('draft', $this->observed($articleId));
        self::assertSame('published', DB::connection('omi_seo_ai')->table('articles')->where('id', $articleId)->value('status'), 'Data is kept.');

        $recorder->record($article->fresh(), 'publish', 'test');

        self::assertNull(app(WordPressPublishIntegrityIssueService::class)->read($article));
        self::assertSame('publish', $this->observed($articleId));
    }

    public function test_intake_does_not_raise_drift_for_never_published_post(): void
    {
        $articleId = $this->article(6, 'draft', body: null, wpPostId: 1436, observed: null);
        $article = SeoArticle::query()->findOrFail($articleId);

        app(WordPressIntakeStatusRecorder::class)->record($article, 'draft', 'test');

        self::assertNull(app(WordPressPublishIntegrityIssueService::class)->read($article));
        self::assertSame('draft', $this->observed($articleId));
    }

    public function test_reconcile_only_update_keeps_last_observed_status(): void
    {
        $articleId = $this->article(7, 'published', body: null, wpPostId: 1493, observed: 'draft');

        app(\Omnichannel\Addons\WordPress\Services\WordPressObservedStateService::class)->persist(
            SeoArticle::query()->findOrFail($articleId),
            ['reconcile_status' => 'needs_attention'],
        );

        self::assertSame('draft', $this->observed($articleId), 'needs_attention must not overwrite the WP status with "missing".');
    }

    public function test_domain_sync_never_creates_article_for_wp_draft_and_holds_mapped_one(): void
    {
        $site = new \App\Models\Site;
        $site->forceFill(['id' => self::SITE_ID, 'user_id' => 1, 'domain' => 'example.test']);
        $existingId = $this->article(50, 'published', body: null, wpPostId: 5000, observed: 'publish');

        $synced = app(\Omnichannel\Addons\WordPress\Services\SyncDomainContentService::class)->importItems($site, [
            ['wp_id' => 5001, 'type' => 'article', 'title' => 'New WP draft', 'status' => 'draft'],
            ['wp_id' => 5002, 'type' => 'article', 'title' => 'No status'],
            ['wp_id' => 5000, 'type' => 'article', 'title' => 'Changed title on WP', 'status' => 'draft'],
        ]);

        self::assertSame(2, $synced['skipped_not_publish'] ?? 0);
        self::assertSame(1, $synced['held_not_publish'] ?? 0);
        self::assertSame(1, DB::connection('omi_seo_ai')->table('articles')->count(), 'No Article for WP Draft / unknown status.');
        self::assertSame('Article 50', DB::connection('omi_seo_ai')->table('articles')->where('id', $existingId)->value('title'), 'Mapped data kept.');
        self::assertSame('draft', $this->observed($existingId));
        self::assertSame(WordPressIntakeStatusRecorder::REASON_STATUS_DRIFT, app(WordPressPublishIntegrityIssueService::class)->read(SeoArticle::query()->findOrFail($existingId))['reason'] ?? null);
    }

    public function test_site_sync_v3_hold_marks_link_seen_so_it_is_not_pruned_as_deleted(): void
    {
        $site = new \App\Models\Site;
        $site->forceFill(['id' => self::SITE_ID, 'user_id' => 1, 'domain' => 'example.test']);
        $existingId = $this->article(60, 'published', body: null, wpPostId: 6000, observed: 'publish');
        DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('article_id', $existingId)->update(['last_seen_sync_generation' => 41]);

        $importer = app(\Omnichannel\Addons\SiteSync\Services\V3\SiteSyncV3BulkImporter::class);
        $held = (new \ReflectionMethod($importer, 'holdNonPublishedItem'))->invoke($importer, $site, 6000, false, [], 42, 'draft');
        $unmapped = (new \ReflectionMethod($importer, 'holdNonPublishedItem'))->invoke($importer, $site, 6001, false, [], 42, 'draft');

        self::assertTrue($held);
        self::assertFalse($unmapped);
        self::assertSame(42, (int) DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('article_id', $existingId)->value('last_seen_sync_generation'));
        self::assertSame('draft', $this->observed($existingId));
        self::assertNull(DB::connection('omi_seo_ai')->table('articles')->where('id', $existingId)->value('deleted_at'));
    }

    // --- B. Rewrite Eligibility ----------------------------------------------------------

    public function test_candidate_filter_uses_wp_observed_status_over_internal_status(): void
    {
        $this->article(10, 'published', body: null, wpPostId: 100, observed: 'publish');   // eligible
        $this->article(11, 'published', body: null, wpPostId: 101, observed: 'draft');     // WP Draft → out
        $this->article(12, 'draft', body: '<p>x</p>', wpPostId: 102, observed: 'publish'); // internal draft, live → in
        $this->article(13, 'draft', body: null, wpPostId: 103, observed: null);            // unverified → out
        $this->article(14, 'published', body: null, wpPostId: 104, observed: null);        // mirror publish → in
        $this->article(15, 'published', body: null, wpPostId: 105, observed: 'future');    // WP Scheduled → out

        $q = DB::connection('omi_seo_ai')->table('articles as a')->where('a.site_id', self::SITE_ID);
        ArticleRewriteEligibility::applyCandidateFilter($q, 'a');

        self::assertSame([10, 12, 14], $q->orderBy('a.id')->pluck('a.id')->map(static fn ($v): int => (int) $v)->all());
    }

    public function test_evaluate_distinguishes_wp_draft_from_internal_draft(): void
    {
        $wpDraft = SeoArticle::query()->findOrFail($this->article(20, 'published', body: null, wpPostId: 200, observed: 'draft'));
        $internalDraftLive = SeoArticle::query()->findOrFail($this->article(21, 'draft', body: '<p>x</p>', wpPostId: 201, observed: 'publish'));

        self::assertFalse(ArticleRewriteEligibility::evaluate($wpDraft)['eligible']);
        self::assertSame(ArticleRewriteEligibility::REASON_WP_NOT_PUBLISHED, ArticleRewriteEligibility::evaluate($wpDraft)['reason']);
        self::assertTrue(ArticleRewriteEligibility::evaluate($internalDraftLive)['eligible']);
    }

    public function test_model_guard_blocks_attaching_wp_draft_to_rewrite_task(): void
    {
        $articleId = $this->article(30, 'published', body: null, wpPostId: 300, observed: 'draft');

        $this->expectException(\DomainException::class);

        $task = new SeoProjectTask;
        $task->forceFill([
            'project_id' => 1,
            'site_id' => self::SITE_ID,
            'type' => SeoProjectTask::TYPE_REWRITE,
            'status' => 'pending',
            'article_id' => $articleId,
        ])->save();
    }

    public function test_model_guard_allows_create_tasks_and_live_articles(): void
    {
        $draftId = $this->article(31, 'draft', body: null, wpPostId: 310, observed: 'draft');
        $liveId = $this->article(32, 'draft', body: null, wpPostId: 311, observed: 'publish');

        $create = new SeoProjectTask;
        $create->forceFill(['project_id' => 1, 'site_id' => self::SITE_ID, 'type' => SeoProjectTask::TYPE_CREATE, 'status' => 'pending', 'article_id' => $draftId])->save();
        $rewrite = new SeoProjectTask;
        $rewrite->forceFill(['project_id' => 1, 'site_id' => self::SITE_ID, 'type' => SeoProjectTask::TYPE_REWRITE, 'status' => 'pending', 'article_id' => $liveId])->save();

        self::assertGreaterThan(0, (int) $create->getKey());
        self::assertGreaterThan(0, (int) $rewrite->getKey());
    }

    public function test_rewrite_gate_is_fail_closed_when_wp_status_cannot_be_observed(): void
    {
        // Mirror says published, never observed, WordPress unreachable (no site row) → not eligible.
        $articleId = $this->article(33, 'published', body: '<p>x</p>', wpPostId: 330, observed: null);
        $verdict = ArticleRewriteEligibility::verify(SeoArticle::query()->findOrFail($articleId));
        self::assertFalse($verdict['eligible']);
        self::assertSame(ArticleRewriteEligibility::REASON_WP_STATUS_UNVERIFIED, $verdict['reason']);

        $this->expectException(\DomainException::class);
        $task = new SeoProjectTask;
        $task->forceFill(['project_id' => 1, 'site_id' => self::SITE_ID, 'type' => SeoProjectTask::TYPE_REWRITE, 'status' => 'pending', 'article_id' => $articleId])->save();
    }

    // --- D. Status Drift -------------------------------------------------------------------

    public function test_published_task_with_wp_draft_goes_to_attention_without_republish(): void
    {
        $articleId = $this->article(40, 'draft', body: '<p>rewrite</p>', wpPostId: 1176, observed: 'draft');
        $taskId = $this->task(797, $articleId, 'published');

        $action = app(ObservedWordPressStatusReconcileAction::class);
        $repair = (new \ReflectionMethod($action, 'repairTask'))->invoke(
            $action,
            SeoProjectTask::query()->findOrFail($taskId),
            SeoArticle::query()->findOrFail($articleId),
            ['ok' => true, 'observed_post_status' => 'draft', 'timeout' => false],
        );

        self::assertSame('needs_attention', $repair['action']);
        self::assertSame('draft', $repair['wp_status']);
        $row = DB::connection('omi_seo_ai')->table('seo_project_tasks')->find($taskId);
        self::assertSame('failed', $row->publish_queue_status);
        self::assertSame(ObservedWordPressStatusReconcileAction::DRIFT_CODE, $row->last_publish_error_code);
        self::assertSame('<p>rewrite</p>', DB::connection('omi_seo_ai')->table('articles')->where('id', $articleId)->value('body'), 'Rewrite content is kept.');
        self::assertSame('needs_attention', DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('article_id', $articleId)->value('reconcile_status'));
    }

    // --- helpers -----------------------------------------------------------------------------

    private function observed(int $articleId): ?string
    {
        $v = DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('article_id', $articleId)->value('observed_post_status');

        return $v === null ? null : (string) $v;
    }

    private function article(int $id, string $status, ?string $body, int $wpPostId, ?string $observed): int
    {
        DB::connection('omi_seo_ai')->table('articles')->insert([
            'id' => $id,
            'site_id' => self::SITE_ID,
            'title' => 'Article '.$id,
            'status' => $status,
            'body' => $body,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('wordpress_article_links')->insert([
            'article_id' => $id,
            'site_id' => self::SITE_ID,
            'wp_post_id' => $wpPostId,
            'observed_post_status' => $observed,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function task(int $id, int $articleId, string $queueStatus, ?string $errorCode = null): int
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            'id' => $id,
            'project_id' => 1,
            'site_id' => self::SITE_ID,
            'article_id' => $articleId,
            'type' => 'rewrite',
            'status' => 'completed',
            'publish_queue_status' => $queueStatus,
            'last_publish_error_code' => $errorCode,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createSchema(): void
    {
        if (! Schema::hasTable('site_meta')) {
            Schema::create('site_meta', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->string('meta_key');
                $t->longText('meta_value')->nullable();
                $t->timestamps();
            });
        }
        $schema = Schema::connection('omi_seo_ai');
        $schema->create('articles', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->string('status')->nullable();
            $t->string('review_status')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->longText('blocks')->nullable();
            $t->text('excerpt')->nullable();
            $t->timestamp('last_ai_content_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('article_meta', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id')->unique();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('observed_post_status', 32)->nullable();
            $t->text('observed_permalink')->nullable();
            $t->timestamp('observed_modified_at')->nullable();
            $t->timestamp('observed_at')->nullable();
            $t->string('reconcile_status', 32)->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->unsignedBigInteger('last_seen_sync_generation')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_project_tasks', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->string('keyword')->nullable();
            $t->string('title')->nullable();
            $t->string('publish_queue_status')->nullable();
            $t->string('publish_attempt_token')->nullable();
            $t->string('publish_operation_key')->nullable();
            $t->timestamp('publish_published_at')->nullable();
            $t->timestamp('scheduled_publish_at')->nullable();
            $t->timestamp('last_publish_attempt_at')->nullable();
            $t->text('last_publish_error')->nullable();
            $t->string('last_publish_error_code')->nullable();
            $t->text('last_publish_error_message')->nullable();
            $t->unsignedSmallInteger('last_publish_http_status')->nullable();
            $t->timestamp('last_publish_failed_at')->nullable();
            $t->timestamp('next_publish_retry_at')->nullable();
            $t->timestamp('connected_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }
}
