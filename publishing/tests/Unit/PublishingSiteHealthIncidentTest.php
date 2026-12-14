<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Tests\Unit;

use App\Core\Capability\CapabilityRegistry;
use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Enums\ContentProjectPublishQueueStatus;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassification;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassifier;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishingSiteIncidentClassifier;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingSiteHealthTracker;
use Omnichannel\Addons\SiteSync\Contracts\SiteHealthNotificationCapability;
use Omnichannel\Addons\SiteSync\Models\SiteHealthIncident;
use Omnichannel\Addons\SiteSync\Models\SiteHealthState;
use Omnichannel\Addons\SiteSync\Services\SiteHealth\SiteHealthMonitor;
use Tests\TestCase;

final class PublishingSiteHealthIncidentTest extends TestCase
{
    private RecordingPublishingSiteNotifications $notifications;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestTables();
        $this->notifications = new RecordingPublishingSiteNotifications();
        $registry = new CapabilityRegistry();
        $registry->register(SiteHealthNotificationCapability::ID, $this->notifications, 'test');
        $this->app->instance(CapabilityRegistry::class, $registry);
    }

    public function test_eighteen_articles_same_error_on_one_site_create_one_incident_and_one_notification(): void
    {
        $siteId = $this->insertSite('example-one.test');
        $projectA = $this->insertProject($siteId, 'Project A');
        $projectB = $this->insertProject($siteId, 'Project B');

        $tracker = app(PublishingSiteHealthTracker::class);
        $classifier = new PublishFailureClassifier();
        $classification = $classifier->classify(null, [
            'http_status' => 422,
            'message' => 'WordPress trả lỗi HTTP 422 — Post title is required.',
        ]);
        self::assertSame(PublishFailureClassifier::CODE_REQUEST_BODY_LOST, $classification->code);

        for ($i = 1; $i <= 18; $i++) {
            $projectId = $i <= 9 ? $projectA : $projectB;
            $task = $this->insertFailedTask($projectId, $siteId, $i, $classification);
            $tracker->recordFailure($task, $classification);
        }

        // Re-running scheduler on an existing task must not duplicate incident or notification.
        $firstTask = SeoProjectTask::query()->firstOrFail();
        $tracker->recordFailure($firstTask, $classification);

        self::assertSame(1, SiteHealthIncident::query()->where('site_id', $siteId)->count());
        self::assertSame([$siteId], $this->notifications->activeSites);
        self::assertCount(1, $this->notifications->activeSites);

        $state = SiteHealthState::query()->where('site_id', $siteId)->firstOrFail();
        self::assertSame('degraded', $state->status);
        self::assertSame('publishing_queue', $state->source);
        self::assertSame('request_body_lost', $state->incident_category);

        $summary = $tracker->affectedSummaryForSites([$siteId], [$siteId => $state->fingerprint]);
        self::assertSame(18, $summary[$siteId]['affected_count']);
    }

    public function test_two_sites_with_same_error_create_two_independent_incidents(): void
    {
        $site1 = $this->insertSite('site-alpha.test');
        $site2 = $this->insertSite('site-beta.test');
        $p1 = $this->insertProject($site1, 'P1');
        $p2 = $this->insertProject($site2, 'P2');

        $tracker = app(PublishingSiteHealthTracker::class);
        $classification = (new PublishFailureClassifier())->classify(null, [
            'http_status' => 403,
            'message' => 'WordPress trả lỗi HTTP 403 — Forbidden',
        ]);

        foreach ([[$site1, $p1], [$site2, $p2]] as [$sid, $pid]) {
            for ($i = 1; $i <= 2; $i++) {
                $task = $this->insertFailedTask($pid, $sid, $i, $classification);
                $tracker->recordFailure($task, $classification);
            }
        }

        self::assertSame(2, SiteHealthIncident::query()->count());
        self::assertSame('action_required', SiteHealthState::query()->where('site_id', $site1)->value('status'));
        self::assertSame('action_required', SiteHealthState::query()->where('site_id', $site2)->value('status'));
    }

    public function test_article_validation_and_404_rules_do_not_degrade_site(): void
    {
        $siteId = $this->insertSite('article-errors.test');
        $projectId = $this->insertProject($siteId, 'P1');
        $tracker = app(PublishingSiteHealthTracker::class);
        $incidentClassifier = new PublishingSiteIncidentClassifier();

        // HTTP 422 validation error (NOT request body lost, NOT disk full) -> article-level.
        $validation = new PublishFailureClassification(false, 'validation_error', 'HTTP 422 validation failed for slug', 422);
        self::assertNull($incidentClassifier->classify($validation));

        // Generic 404 post not found -> article-level.
        $post404 = new PublishFailureClassification(false, 'http_404', 'HTTP 404 post not found', 404);
        self::assertNull($incidentClassifier->classify($post404));

        // Bridge 404 rest_no_route -> site-level action_required.
        $bridge404 = new PublishFailureClassification(false, 'http_404', 'HTTP 404 rest_no_route /wp-json/omi-seo-ai/v1/posts', 404);
        $bridgeSignal = $incidentClassifier->classify($bridge404);
        self::assertNotNull($bridgeSignal);
        self::assertSame('action_required', $bridgeSignal->stateStatus);

        // Disk full only with direct evidence.
        $diskFull = new PublishFailureClassification(false, 'http_500', 'Write failed: No space left on device (errno 28)', 500);
        $diskSignal = $incidentClassifier->classify($diskFull);
        self::assertNotNull($diskSignal);
        self::assertSame('DISK_FULL', $diskSignal->errorCode);

        for ($i = 1; $i <= 5; $i++) {
            $task = $this->insertFailedTask($projectId, $siteId, $i, $validation);
            $tracker->recordFailure($task, $validation);
        }

        self::assertSame(0, SiteHealthIncident::query()->count());
        self::assertSame(0, SiteHealthState::query()->where('site_id', $siteId)->count());
    }

    public function test_request_body_lost_uses_large_body_probe_and_recovers_via_recovering_to_healthy(): void
    {
        $siteId = $this->insertSite('body-probe.test');
        $this->insertSiteToken($siteId, 'secret-read-token');
        $projectId = $this->insertProject($siteId, 'P1');
        $tracker = app(PublishingSiteHealthTracker::class);

        $classification = (new PublishFailureClassifier())->classify(null, [
            'http_status' => 422,
            'message' => 'WordPress trả lỗi HTTP 422 — Post title is required.',
        ]);

        for ($i = 1; $i <= 2; $i++) {
            $task = $this->insertFailedTask($projectId, $siteId, $i, $classification);
            $tracker->recordFailure($task, $classification);
        }

        $site = Site::query()->findOrFail($siteId);
        $monitor = app(SiteHealthMonitor::class);

        // First probe: >16 KB body still dropped (400), even if homepage GET would return 200 -> stays degraded.
        Http::fake([
            'https://body-probe.test/wp-json/omi-seo-ai/v1/attachments/usage' => Http::sequence()
                ->push(['success' => false, 'message' => 'Field "attachment_id" is required.'], 400)
                ->push(['success' => false, 'attachment_id' => 1, 'message' => 'Attachment không tồn tại.'], 404)
                ->push(['success' => true, 'attachment_id' => 1], 200),
            'https://body-probe.test' => Http::response('ok', 200),
        ]);

        $afterFailProbe = $monitor->check($site);
        self::assertSame('degraded', $afterFailProbe->status);

        // 1st >16 KB probe OK -> recovering (incident remains open).
        $afterFirstOk = $monitor->check($site);
        self::assertSame('recovering', $afterFirstOk->status);
        self::assertNotNull($afterFirstOk->active_incident_id);

        // 2nd consecutive >16 KB probe OK -> healthy & incident resolved (history preserved).
        $afterSecondOk = $monitor->check($site);
        self::assertSame('healthy', $afterSecondOk->status);
        self::assertNull($afterSecondOk->active_incident_id);
        self::assertSame(1, SiteHealthIncident::query()->where('site_id', $siteId)->count());
        self::assertNotNull(SiteHealthIncident::query()->where('site_id', $siteId)->value('resolved_at'));
        self::assertSame([$siteId], $this->notifications->resolvedSites);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), '/wp-json/omi-seo-ai/v1/attachments/usage')) {
                return false;
            }

            return strlen($request->body()) > 16384;
        });
    }

    private function insertSite(string $domain): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('sites')->insertGetId([
            'user_id' => 1,
            'domain' => $domain,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSiteToken(int $siteId, string $token): void
    {
        \Illuminate\Support\Facades\DB::table('site_meta')->insert([
            'site_id' => $siteId,
            'meta_key' => 'seo_read_token',
            'meta_value' => $token,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProject(int $siteId, string $name): int
    {
        return (int) \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_projects')->insertGetId([
            'site_id' => $siteId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertFailedTask(int $projectId, int $siteId, int $index, PublishFailureClassification $classification): SeoProjectTask
    {
        $id = (int) \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId([
            'project_id' => $projectId,
            'site_id' => $siteId,
            'keyword' => 'kw-'.$index,
            'status' => SeoProjectTask::STATUS_COMPLETED,
            'publish_queue_status' => ContentProjectPublishQueueStatus::Retrying->value,
            'last_publish_error' => $classification->message,
            'last_publish_error_code' => $classification->code,
            'last_publish_error_message' => $classification->message,
            'last_publish_http_status' => $classification->httpStatus,
            'last_publish_failed_at' => now(),
            'next_publish_retry_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SeoProjectTask::query()->findOrFail($id);
    }

    private function createTestTables(): void
    {
        $default = Schema::connection(null);
        $default->dropIfExists('site_meta');
        $default->dropIfExists('sites');
        $default->create('sites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->default(1);
            $table->string('domain');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        $default->create('site_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });

        $seo = Schema::connection('omi_seo_ai');
        $seo->dropIfExists('seo_site_health_states');
        $seo->dropIfExists('seo_site_health_incidents');
        $seo->dropIfExists('seo_project_tasks');
        $seo->dropIfExists('seo_projects');

        $seo->create('seo_projects', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('name');
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $seo->create('seo_project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('article_id')->nullable();
            $table->string('keyword')->nullable();
            $table->string('status')->default('completed');
            $table->string('publish_queue_status')->default('none');
            $table->text('last_publish_error')->nullable();
            $table->string('last_publish_error_code')->nullable();
            $table->text('last_publish_error_message')->nullable();
            $table->unsignedSmallInteger('last_publish_http_status')->nullable();
            $table->timestamp('last_publish_failed_at')->nullable();
            $table->timestamp('last_publish_attempt_at')->nullable();
            $table->timestamp('next_publish_retry_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $seo->create('seo_site_health_incidents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('source')->default('hosting_probe');
            $table->string('status');
            $table->string('severity');
            $table->string('error_code');
            $table->string('fingerprint')->nullable();
            $table->string('incident_category')->nullable();
            $table->text('reason')->nullable();
            $table->text('technical_error')->nullable();
            $table->json('diagnostic_stages')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('last_occurred_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        $seo->create('seo_site_health_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->unique();
            $table->unsignedBigInteger('active_incident_id')->nullable();
            $table->string('source')->default('hosting_probe');
            $table->string('status')->default('healthy');
            $table->string('severity')->nullable();
            $table->string('error_code')->nullable();
            $table->string('fingerprint')->nullable();
            $table->string('incident_category')->nullable();
            $table->text('reason')->nullable();
            $table->text('technical_error')->nullable();
            $table->json('diagnostic_stages')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('first_failure_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamps();
        });
    }
}

final class RecordingPublishingSiteNotifications implements SiteHealthNotificationCapability
{
    /** @var list<int> */
    public array $activeSites = [];

    /** @var list<int> */
    public array $resolvedSites = [];

    public function incidentActive(Site $site, SiteHealthIncident $incident): void
    {
        $this->activeSites[] = (int) $site->id;
    }

    public function incidentResolved(Site $site, SiteHealthIncident $incident): void
    {
        $this->resolvedSites[] = (int) $site->id;
    }
}
