<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningArchiveService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAutomationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCapacityService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningFeature;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscCoverage;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLinkKeywordService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExportService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMath;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareBlockedException;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningSessionService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAgentContextService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Tests\TestCase;

/**
 * Planning V2 implementation checks on isolated sqlite. No GSC API, no provider, no production DB.
 */
class PlanningV2ImplementationTest extends TestCase // extended by the database lane (real schema, real engines)
{
    private User $owner;

    /** @var list<int> */
    private array $sites = [];

    /** @var array<int, array<string, mixed>> per-site Prepare status overrides (SiteFoundationService::status shape) */
    private array $prepare = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Carbon::setTestNow('2026-12-30 10:00:00'); // the plans below are those of December 2026
        config(['seo-content-ai.planning_v2.enabled' => true]);
        $this->bootSchema();
        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-planning@test.local',
            'password' => Hash::make('secret'),
            'role' => User::ROLE_OWNER,
            'status' => User::STATUS_NORMAL,
        ]);
        for ($i = 0; $i < 6; $i++) {
            $id = 800 + $i;
            DB::table('sites')->insert([
                'id' => $id,
                'user_id' => $this->owner->id,
                'domain' => 'site'.$i.'.test',
                'status' => 'active',
                'ssl' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->sites[] = $id;
        }
        for ($i = 1; $i <= 11; $i++) {
            User::query()->create([
                'name' => 'Writer '.$i,
                'email' => 'writer'.$i.'-planning@test.local',
                'password' => Hash::make('secret'),
                'role' => User::ROLE_STAFF,
                'status' => User::STATUS_NORMAL,
                'parent_id' => $this->owner->id,
            ]);
        }
        $roles = app(\App\Core\Permissions\SeoRoleAssignment::class);
        foreach (User::query()->where('role', User::ROLE_STAFF)->get() as $staff) {
            $roles->assign($staff, User::SEO_ROLE_CONTENT_MANAGER);
        }
        User::query()->create([
            'name' => 'Writer Zero',
            'email' => 'writer0-planning@test.local',
            'password' => Hash::make('secret'),
            'role' => User::ROLE_STAFF,
            'status' => User::STATUS_NORMAL,
            'parent_id' => $this->owner->id,
        ]);
        $roles->assign(User::query()->where('email', 'writer0-planning@test.local')->firstOrFail(), User::SEO_ROLE_CONTENT_MANAGER);
    }

    public function test_feature_flag_defaults_on_in_testing(): void
    {
        config(['seo-content-ai.planning_v2.enabled' => null]);
        $this->assertTrue(PlanningFeature::enabled());
        config(['seo-content-ai.planning_v2.enabled' => false]);
        $this->assertFalse(PlanningFeature::enabled());
        config(['seo-content-ai.planning_v2.enabled' => true]);
    }

    public function test_largest_remainder_preserves_330_and_80_20(): void
    {
        $split = PlanningMath::allocate(330, ['new' => 80, 'rewrite' => 20]);
        $this->assertSame(264, $split['new']);
        $this->assertSame(66, $split['rewrite']);
        $sites = PlanningMath::allocate(100, ['a' => 1, 'b' => 1, 'c' => 1]);
        $this->assertSame(100, array_sum($sites));
        $this->assertSame([34, 33, 33], array_values($sites));
    }

    public function test_capacity_330_with_zero_writer_and_override(): void
    {
        $writers = User::query()->where('parent_id', $this->owner->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $zeroId = $writers[11];
        app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)
            ->setUserOverride($zeroId, 0);
        app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)
            ->setUserOverride($writers[0], 60);

        $snap = app(PlanningCapacityService::class)->snapshot((int) $this->owner->id, '2026-12', $writers);
        $this->assertSame(30 * 10 + 60, $snap['team_capacity']);
        $zero = collect($snap['writers'])->firstWhere('id', $zeroId);
        $this->assertFalse($zero['counted']);
        $this->assertSame(30, $snap['pack_limit']);
    }

    public function test_gsc_coverage_distinguishes_missing_blank_snapshot_and_retry_upsert(): void
    {
        $window = ['start' => '2026-01-01', 'end' => '2026-01-31', 'complete_end' => '2026-01-31'];
        $present = [];
        for ($d = 1; $d <= 31; $d++) {
            if ($d <= 3) {
                continue;
            }
            $present[] = sprintf('2026-01-%02d', $d);
        }
        $summary = PlanningGscCoverage::summarize($window['start'], $window['end'], $present, [], false, null, false);
        $this->assertSame(3, $summary['missing_days']);
        $this->assertSame('partial', $summary['status']);

        $blank = PlanningGscCoverage::summarize($window['start'], $window['end'], [], [], false, null, true);
        $this->assertSame('blank', $blank['status']);
        $snap = PlanningGscCoverage::summarize($window['start'], $window['end'], [], [], true, null, false);
        $this->assertSame('snapshot_only', $snap['status']);
        $err = PlanningGscCoverage::summarize($window['start'], $window['end'], [], [], false, 'permission', false);
        $this->assertSame('error', $err['status']);

        $this->assertSame(0.0, PlanningMath::ctr(0, 0));
        $this->assertSame(10.0, PlanningMath::ctr(10, 100));
        $this->assertSame(2.0, PlanningMath::weightedPosition([
            ['position' => 1, 'impressions' => 50],
            ['position' => 3, 'impressions' => 50],
        ]));

        $gsc = app(PlanningGscService::class);
        $calls = [];
        $gsc->setSyncMonthHandler(function (int $siteId, int $actorId, string $month) use (&$calls): array {
            $calls[] = $month;
            $from = $month.'-01';
            $to = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
            $cursor = new \DateTimeImmutable($from);
            $end = new \DateTimeImmutable($to);
            while ($cursor <= $end) {
                DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->updateOrInsert(
                    ['property_id' => 1, 'data_hash' => hash('sha256', $siteId.'|'.$cursor->format('Y-m-d'))],
                    [
                        'site_id' => $siteId,
                        'metric_date' => $cursor->format('Y-m-d'),
                        'query' => 'q',
                        'page' => null,
                        'clicks' => 1,
                        'impressions' => 10,
                        'position' => 4,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ],
                );
                $cursor = $cursor->modify('+1 day');
            }

            return ['ok' => true, 'message' => 'ok', 'query_count' => 1];
        });
        $first = $gsc->syncSite((int) $this->owner->id, $this->sites[0], (int) $this->owner->id);
        $count1 = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->where('site_id', $this->sites[0])->count();
        $second = $gsc->retrySite((int) $this->owner->id, $this->sites[0], (int) $this->owner->id);
        $count2 = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->where('site_id', $this->sites[0])->count();
        $this->assertSame('ok', $first['status']);
        $this->assertSame($count1, $count2);
        $this->assertNotEmpty($calls);
        $this->assertSame('ok', $second['status']);
    }

    public function test_gsc_connection_status_urls_and_twelve_month_sync_without_google(): void
    {
        $this->bootGscConnectionSchema();
        $gsc = app(PlanningGscService::class);
        $missing = $gsc->statusForSites((int) $this->owner->id, $this->sites);
        $this->assertCount(6, $missing['all_sites']);
        $this->assertTrue($missing['connection']['needs_connect']);
        $this->assertSame('/seo/settings/api', $missing['connection']['connect_path']);
        $this->assertSame('Chưa kết nối Google Search Console', $missing['all_sites'][0]['connection']['state_label']);
        $this->assertSame('Chưa cấu hình property cho website', $missing['all_sites'][0]['connection']['mapping_label']);
        $this->assertFalse($missing['all_sites'][0]['connection']['can_sync']);

        $blocked = $gsc->syncSite((int) $this->owner->id, $this->sites[0], (int) $this->owner->id);
        $this->assertSame('error', $blocked['status']);
        $this->assertSame('Chưa kết nối Google Search Console.', $blocked['message']);

        $connection = \Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Google Search Console',
            'status' => 'connected',
            'oauth_client_id' => 'client-id',
            'oauth_client_secret' => 'client-secret',
            'credentials' => ['access_token' => 'access', 'refresh_token' => 'refresh'],
            'is_global' => false,
        ]);
        $unmapped = $gsc->statusForSites((int) $this->owner->id, $this->sites);
        $this->assertTrue($unmapped['connection']['needs_mapping']);
        $this->assertSame('/seo/settings/api/google-search-console/'.$connection->id.'/edit', $unmapped['connection']['configure_path']);
        $this->assertSame('mapping_required', $unmapped['all_sites'][0]['permission']);

        foreach ($this->sites as $siteId) {
            \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()->create([
                'gsc_connection_id' => $connection->id,
                'site_id' => $siteId,
                'property_url' => 'https://site.test/',
            ]);
        }
        $ready = $gsc->statusForSites((int) $this->owner->id, $this->sites);
        $this->assertSame(6, $ready['connection']['ready_to_sync']);
        $this->assertTrue($ready['all_sites'][0]['connection']['can_sync']);
        $this->assertSame('Đã kết nối Google Search Console', $ready['all_sites'][0]['connection']['state_label']);

        $calls = [];
        $gsc->setSyncMonthHandler(function (int $siteId, int $actorId, string $month) use (&$calls): array {
            $calls[] = $siteId.'|'.$month;
            if ($siteId === $this->sites[1] && $month === '2026-01') {
                return ['ok' => false, 'message' => 'Map a Search Console property to the current domain before syncing.', 'query_count' => 0];
            }

            return ['ok' => true, 'message' => 'ok', 'query_count' => 1];
        });
        $bulk = $gsc->syncConnectedSites((int) $this->owner->id, $this->sites, (int) $this->owner->id);
        $this->assertSame('error', $bulk['status']);
        $this->assertContains($this->sites[1], $bulk['failed_site_ids']);
        $failed = collect($bulk['sites'])->firstWhere('site_id', $this->sites[1]);
        $this->assertSame('Hãy cấu hình property Search Console cho website này trước khi đồng bộ.', $failed['message']);
        $this->assertNotEmpty($calls);
    }

    public function test_gsc_mapping_suggests_exact_domain_and_confirm_unlocks_sync_without_google(): void
    {
        $this->bootGscConnectionSchema();
        $gsc = app(PlanningGscService::class);
        $connection = \Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Google Search Console',
            'status' => 'connected',
            'oauth_client_id' => 'client-id',
            'oauth_client_secret' => 'client-secret',
            'credentials' => ['access_token' => 'access', 'refresh_token' => 'refresh'],
            'is_global' => false,
            'metadata' => [
                'properties' => [
                    'https://site0.test/',
                    'sc-domain:site1.test',
                    'https://blog.site0.test/',
                    'https://site2.test/',
                    'https://www.site2.test/',
                    'sc-domain:other.test',
                ],
            ],
        ]);

        $preview = $gsc->mappingPreview((int) $this->owner->id, $this->sites, false);
        $this->assertTrue($preview['ok']);
        $this->assertSame('/seo/settings/api/google-search-console/'.$connection->id.'/edit', $preview['configure_path']);
        $bySite = [];
        foreach ($preview['sites'] as $row) {
            $bySite[(int) $row['site_id']] = $row;
        }
        $this->assertSame('suggested', $bySite[$this->sites[0]]['status']);
        $this->assertSame('https://site0.test/', $bySite[$this->sites[0]]['suggested_property']);
        $this->assertNotContains('https://blog.site0.test/', $bySite[$this->sites[0]]['candidates']);
        $this->assertSame('suggested', $bySite[$this->sites[1]]['status']);
        $this->assertSame('sc-domain:site1.test', $bySite[$this->sites[1]]['suggested_property']);
        $this->assertSame('ambiguous', $bySite[$this->sites[2]]['status']);
        $this->assertContains('https://site2.test/', $bySite[$this->sites[2]]['candidates']);
        $this->assertContains('https://www.site2.test/', $bySite[$this->sites[2]]['candidates']);
        $this->assertSame('unmatched', $bySite[$this->sites[3]]['status']);
        $this->assertSame(0, \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()->count());

        try {
            $gsc->confirmMappings((int) $this->owner->id, $this->sites, [
                ['site_id' => $this->sites[0], 'property_url' => 'https://blog.site0.test/'],
            ]);
            $this->fail('Subdomain property must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('không khớp đúng domain', $e->getMessage());
        }

        $beforeMetrics = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count();
        $saved = $gsc->confirmMappings((int) $this->owner->id, $this->sites, [
            ['site_id' => $this->sites[0], 'property_url' => 'https://site0.test/'],
            ['site_id' => $this->sites[1], 'property_url' => 'sc-domain:site1.test'],
            ['site_id' => $this->sites[2], 'property_url' => 'https://site2.test/'],
        ]);
        $this->assertTrue($saved['ok']);
        $this->assertSame(3, $saved['ready_to_sync']);
        $this->assertTrue($saved['gsc']['all_sites'][0]['connection']['can_sync']);
        $this->assertFalse($saved['gsc']['all_sites'][3]['connection']['can_sync']);
        $this->assertSame('Chưa cấu hình property Search Console cho website này.', $saved['gsc']['all_sites'][3]['connection']['block_reason']);
        $this->assertSame($beforeMetrics, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());
        $this->assertSame(3, \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()->count());
        $routes = \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow::routes();
        $this->assertArrayHasKey('gsc-mapping-preview', $routes);
        $this->assertArrayHasKey('gsc-mapping-confirm', $routes);
        $this->assertFalse($routes['gsc-mapping-preview']);
        $this->assertTrue($routes['gsc-mapping-confirm']);
    }

    public function test_gsc_background_run_survives_timeout_retry_and_does_not_duplicate_facts(): void
    {
        $this->bootGscConnectionSchema();
        $connection = \Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Google Search Console',
            'status' => 'connected',
            'oauth_client_id' => 'client-id',
            'oauth_client_secret' => 'client-secret',
            'credentials' => ['access_token' => 'access', 'refresh_token' => 'refresh'],
            'is_global' => false,
        ]);
        foreach ($this->sites as $siteId) {
            \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()->create([
                'gsc_connection_id' => $connection->id,
                'site_id' => $siteId,
                'property_url' => 'https://site.test/',
            ]);
        }

        $gsc = app(PlanningGscService::class);
        $this->app->instance(PlanningGscService::class, $gsc);
        $failOnce = true;
        $calls = [];
        $gsc->setSyncMonthHandler(function (int $siteId, int $actorId, string $month) use (&$calls, &$failOnce): array {
            $calls[] = $siteId.'|'.$month;
            if ($failOnce && $siteId === $this->sites[1] && $month === '2026-02') {
                $failOnce = false;

                return ['ok' => false, 'message' => 'Google API lỗi tạm thời', 'query_count' => 0];
            }
            $from = $month.'-01';
            $to = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
            $cursor = new \DateTimeImmutable($from);
            $end = new \DateTimeImmutable($to);
            while ($cursor <= $end) {
                DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->updateOrInsert(
                    ['property_id' => $siteId, 'data_hash' => hash('sha256', $siteId.'|'.$cursor->format('Y-m-d'))],
                    [
                        'site_id' => $siteId,
                        'metric_date' => $cursor->format('Y-m-d'),
                        'query' => 'q',
                        'page' => null,
                        'clicks' => 1,
                        'impressions' => 10,
                        'position' => 4,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ],
                );
                $cursor = $cursor->modify('+1 day');
            }

            return ['ok' => true, 'message' => 'ok', 'query_count' => 1, 'daily_facts_count' => 1];
        });

        \Illuminate\Support\Facades\Queue::fake();
        $runs = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscRunService::class);
        $started = $runs->start((int) $this->owner->id, $this->sites, (int) $this->owner->id);
        $this->assertTrue($started['accepted']);
        $this->assertSame('queued', $started['status']);
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());
        \Illuminate\Support\Facades\Queue::assertPushed(\Omnichannel\Addons\ContentProjects\Jobs\PlanningGscSyncJob::class);

        $again = $runs->start((int) $this->owner->id, $this->sites, (int) $this->owner->id);
        $this->assertFalse($again['accepted']);
        $this->assertSame($started['run_ref'], $again['run_ref']);

        $reopened = $runs->status((int) $this->owner->id, $this->sites);
        $this->assertSame($started['run_ref'], $reopened['run_ref']);
        $this->assertTrue($reopened['active']);

        $guard = 0;
        while ($runs->processNext($started['run_ref']) && $guard < 200) {
            $guard++;
        }
        $partial = $runs->status((int) $this->owner->id, $this->sites, $started['run_ref']);
        $this->assertSame('partial', $partial['status']);
        $failedSiteFacts = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->where('site_id', $this->sites[1])->count();
        $this->assertGreaterThan(0, $failedSiteFacts);
        $beforeRetry = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count();

        \Illuminate\Support\Facades\Queue::fake();
        $retry = $runs->start((int) $this->owner->id, $this->sites, (int) $this->owner->id, true);
        $this->assertTrue($retry['accepted']);
        $guard = 0;
        while ($runs->processNext($retry['run_ref']) && $guard < 80) {
            $guard++;
        }
        $done = $runs->status((int) $this->owner->id, $this->sites, $retry['run_ref']);
        $this->assertSame('ok', $done['status']);
        $afterRetry = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count();
        $this->assertGreaterThan($beforeRetry, $afterRetry);
        $this->assertSame($afterRetry, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());

        $dup = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
            ->select('site_id', 'metric_date', DB::raw('COUNT(*) as c'))
            ->groupBy('site_id', 'metric_date')
            ->having('c', '>', 1)
            ->count();
        $this->assertSame(0, $dup);

        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->insert([
            'run_ref' => 'gscb_stale_test',
            'owner_user_id' => $this->owner->id,
            'status' => 'running',
            'retry_failed_only' => false,
            'site_ids' => json_encode($this->sites),
            'progress' => json_encode(['sites' => [], 'months_total' => 1, 'months_done' => 0]),
            'heartbeat_at' => now()->subMinutes(20),
            'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
        ]);
        $stale = $runs->status((int) $this->owner->id, $this->sites, 'gscb_stale_test');
        $this->assertSame('stale', $stale['status']);
        $this->assertStringContainsString('Dữ liệu đã lấy vẫn được giữ', $stale['message']);
        $this->assertSame($afterRetry, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());
        $this->assertNotEmpty($calls);
    }

    public function test_gsc_run_status_is_light_queried_empty_days_are_not_retried_and_failed_job_closes_run(): void
    {
        $this->bootGscConnectionSchema();
        $connection = \Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Google Search Console',
            'status' => 'connected',
            'oauth_client_id' => 'client-id',
            'oauth_client_secret' => 'client-secret',
            'credentials' => ['access_token' => 'access', 'refresh_token' => 'refresh'],
            'is_global' => false,
        ]);
        $siteId = $this->sites[0];
        \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()->create([
            'gsc_connection_id' => $connection->id,
            'site_id' => $siteId,
            'property_url' => 'https://site.test/',
        ]);
        $gsc = app(PlanningGscService::class);
        $this->app->instance(PlanningGscService::class, $gsc);
        $calls = [];
        // Google returns no rows for day 10 of every month: queried-empty, not missing.
        $gsc->setSyncMonthHandler(function (int $site, int $actorId, string $month) use (&$calls): array {
            $calls[] = $month;
            $cursor = new \DateTimeImmutable($month.'-01');
            $end = $cursor->modify('last day of this month');
            while ($cursor <= $end) {
                if ($cursor->format('d') !== '10') {
                    foreach (['a', 'b'] as $q) {
                        DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->updateOrInsert(
                            ['property_id' => $site, 'data_hash' => hash('sha256', $site.'|'.$cursor->format('Y-m-d').'|'.$q)],
                            [
                                'site_id' => $site,
                                'metric_date' => $cursor->format('Y-m-d'),
                                'query' => $q,
                                'page' => null,
                                'clicks' => $q === 'a' ? 2 : 0,
                                'impressions' => $q === 'a' ? 10 : 30,
                                'position' => $q === 'a' ? 2 : 6,
                                'updated_at' => now(),
                                'created_at' => now(),
                            ],
                        );
                    }
                }
                $cursor = $cursor->modify('+1 day');
            }

            return ['ok' => true, 'message' => 'ok', 'query_count' => 2, 'daily_facts_count' => 2];
        });

        \Illuminate\Support\Facades\Queue::fake();
        $runs = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscRunService::class);
        $started = $runs->start((int) $this->owner->id, [$siteId], (int) $this->owner->id);
        $this->assertTrue($started['accepted']);
        $this->assertNull($started['gsc']);

        // A duplicate job cannot process the run while another worker holds it.
        $held = \Illuminate\Support\Facades\Cache::lock('planning-gsc-batch:'.$started['run_ref'], 300);
        $this->assertTrue($held->get());
        $this->assertFalse($runs->processNext($started['run_ref']));
        $held->release();
        $this->assertSame([], $calls);

        $this->assertTrue($runs->processNext($started['run_ref']));
        $firstStart = DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('run_ref', $started['run_ref'])->value('started_at');
        $polling = $runs->status((int) $this->owner->id, [$siteId], $started['run_ref']);
        $this->assertTrue($polling['active']);
        $this->assertNull($polling['gsc']);
        $this->assertNotNull($polling['heartbeat_at']);
        $this->travel(5)->seconds();
        $guard = 0;
        while ($runs->processNext($started['run_ref']) && $guard < 40) {
            $guard++;
        }
        $this->assertSame($firstStart, DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('run_ref', $started['run_ref'])->value('started_at'));
        $done = $runs->status((int) $this->owner->id, [$siteId], $started['run_ref']);
        $this->assertSame('ok', $done['status']);
        $this->assertIsArray($done['gsc']);
        $site = $done['gsc']['all_sites'][0];
        $this->assertSame([], $site['months_needing_sync']);
        $this->assertGreaterThan(0, $site['coverage']['synced_empty_days']);
        $this->assertSame(0, $site['coverage']['missing_days']);
        $this->assertFalse($done['gsc']['retry_available']);
        $this->assertSame([], $gsc->monthsNeedingSync((int) $this->owner->id, $siteId));
        // SQL aggregate: weighted position (2*10 + 6*30) / 40 = 5; impressions 40 per 2 clicks.
        $this->assertEquals(5.0, $site['metrics']['position']);
        $this->assertSame($site['metrics']['clicks'] * 20, $site['metrics']['impressions']);
        // Owner-wide monthly read model sums the same collected query rows; no row-limit hit here.
        $monthly = $done['gsc']['monthly'];
        $this->assertCount(count(PlanningGscCoverage::monthKeys($done['gsc']['window']['start'], $done['gsc']['window']['end'])), $monthly);
        $this->assertSame($site['metrics']['clicks'], array_sum(array_column($monthly, 'clicks')));
        $this->assertSame($site['metrics']['impressions'], array_sum(array_column($monthly, 'impressions')));
        $this->assertSame('collected_query_rows', $done['gsc']['data_quality']['metric_source']);
        $this->assertSame(25000, $done['gsc']['data_quality']['row_limit_per_month']);
        $this->assertTrue($done['gsc']['data_quality']['query_rows_verified_complete']);
        $this->assertSame([], $site['row_capped_months']);
        $this->assertNotNull($done['gsc']['last_data_update_at']);
        // Website Performance dataset (dimensions=[date]) present for the whole window → KPIs switch to it.
        (require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_17_220000_create_gsc_collection_tables.php')->up();
        $perfRows = [];
        $cpRows = [];
        for ($d = new \DateTimeImmutable($done['gsc']['window']['start']); $d <= new \DateTimeImmutable($done['gsc']['window']['end']); $d = $d->modify('+1 day')) {
            $perfRows[] = ['site_id' => $siteId, 'property_id' => $siteId, 'metric_date' => $d->format('Y-m-d'), 'search_type' => 'web', 'clicks' => 3, 'impressions' => 100, 'position' => 4.0, 'created_at' => now(), 'updated_at' => now()];
            $cpRows[] = ['site_id' => $siteId, 'property_id' => $siteId, 'dataset' => 'performance', 'metric_date' => $d->format('Y-m-d'), 'search_type' => 'web', 'status' => 'complete', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($perfRows, 200) as $chunk) {
            DB::connection('omi_seo_ai')->table('seo_gsc_site_daily_performance')->insert($chunk);
        }
        foreach (array_chunk($cpRows, 200) as $chunk) {
            DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')->insert($chunk);
        }
        $withPerf = $gsc->statusForSites((int) $this->owner->id, [$siteId]);
        $perfSite = $withPerf['all_sites'][0];
        $this->assertTrue($perfSite['performance']['complete']);
        $this->assertSame(3 * count($perfRows), $perfSite['performance']['clicks']);
        $this->assertSame(100 * count($perfRows), $perfSite['performance']['impressions']);
        $this->assertSame('legacy_unverified', $perfSite['query_coverage']['status']);
        $this->assertSame('website_performance', $withPerf['data_quality']['metric_source']);
        $this->assertSame(3 * count($perfRows), array_sum(array_column($withPerf['monthly'], 'clicks')), 'monthly chart follows Website Performance');
        // Query rows are untouched: they stay the detail dataset.
        $this->assertSame($site['metrics']['clicks'], $perfSite['metrics']['clicks']);
        $facts = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count();

        try {
            $runs->start((int) $this->owner->id, [$siteId], (int) $this->owner->id, true);
            $this->fail('Retry must not start when every queried month is covered.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Không có phần lỗi', $e->getMessage());
        }

        // Worker crash closes the run, keeps facts, and allows retry.
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->insert([
            'run_ref' => 'gscb_crash_test',
            'owner_user_id' => $this->owner->id,
            'status' => 'running',
            'retry_failed_only' => false,
            'site_ids' => json_encode([$siteId]),
            'progress' => json_encode(['sites' => [[
                'site_id' => $siteId, 'status' => 'running', 'months' => ['2026-01'], 'months_total' => 1,
                'months_done' => 0, 'current_month' => '2026-01', 'message' => '',
            ]], 'months_total' => 1, 'months_done' => 0, 'current_site_id' => $siteId, 'current_month' => '2026-01']),
            'heartbeat_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // PlanningGscSyncJob::failed() delegates here after bootstrapping the production SEO connection.
        $this->assertTrue(method_exists(\Omnichannel\Addons\ContentProjects\Jobs\PlanningGscSyncJob::class, 'failed'));
        $runs->markFailed('gscb_crash_test', 'Illuminate\\Queue\\TimeoutExceededException: Job has timed out');
        $crashed = $runs->status((int) $this->owner->id, [$siteId], 'gscb_crash_test');
        $this->assertSame('error', $crashed['status']);
        $this->assertFalse($crashed['active']);
        $this->assertTrue($crashed['retryable']);
        $this->assertSame('error', $crashed['progress']['sites'][0]['status']);
        $this->assertStringContainsString('timed out', (string) $crashed['technical_error']);
        $this->assertSame($facts, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());
    }

    public function test_blank_does_not_block_cluster_and_error_does_not_fallback(): void
    {
        $gsc = app(PlanningGscService::class);
        $gsc->markBlank((int) $this->owner->id, $this->sites[5], 'Site mới chưa có GSC', (int) $this->owner->id);
        $status = $gsc->statusForSites((int) $this->owner->id, $this->sites);
        $this->assertContains($this->sites[0], $status['blocking_site_ids']);
        $this->assertNotContains($this->sites[5], $status['blocking_site_ids']);
        $filtered = $gsc->statusForSites((int) $this->owner->id, $this->sites, $this->sites[0]);
        $this->assertSame(6, $filtered['owner_totals']['site_count']);
        $this->assertCount(1, $filtered['sites']);
    }

    public function test_session_revision_approve_and_content_plan_direct_execution_without_draft(): void
    {
        $ownerId = (int) $this->owner->id;
        $sessions = app(PlanningSessionService::class);
        $created = $sessions->create($ownerId, $this->sites, [
            'title' => 'Kỳ 12',
            'period_start' => '2026-12',
            'period_end' => '2026-12',
            'new_percent' => 80,
            'rewrite_percent' => 20,
        ], $ownerId);
        $this->assertSame('draft', $created['status']);
        $this->assertFalse($created['holds_writer_capacity']);
        $revised = $sessions->revise($ownerId, $created['session_ref'], $this->sites, [
            'allocations' => $created['allocations'],
            'reason' => 'chỉnh tỷ trọng giữ nguyên số',
        ], $ownerId);
        $this->assertSame(2, $revised['current_revision']);
        $approved = $sessions->approve($ownerId, $created['session_ref'], $this->sites, $ownerId, 'duyệt');
        $this->assertSame('approved', $approved['status']);

        $plans = app(PlanningContentService::class);
        $plan = $plans->create($ownerId, $this->sites, [
            'session_ref' => $created['session_ref'],
            'plan_group' => 'new',
            'site_ids' => $this->sites,
            'title' => 'NEW 12',
        ], $ownerId);
        $keywordId = DB::connection('omi_seo_ai')->table('keywords')->insertGetId([
            'phrase' => 'balo laptop',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $added = $plans->addItems($ownerId, $plan['plan_ref'], $this->sites, [[
            'site_id' => $this->sites[0],
            'kind' => 'new',
            'object_type' => 'keyword',
            'object_id' => $keywordId,
            'proposal' => ['title' => 'Balo laptop', 'primary_keyword' => 'balo laptop'],
        ]], $ownerId);
        $this->assertSame(1, $added['added']);
        $plans->approveItem($ownerId, $plan['plan_ref'], $this->sites, 'keyword:'.$keywordId, $ownerId);

        $writerId = (int) User::query()->where('email', 'writer1-planning@test.local')->value('id');
        $exec = app(PlanningExecutionService::class);
        $preview = $exec->preview($ownerId, $plan['plan_ref'], $this->sites, '2026-12', [$writerId]);
        $this->assertFalse($preview['creates_draft']);
        $this->assertCount(1, $preview['assigned']);
        $confirm = $exec->confirm($ownerId, $plan['plan_ref'], $this->sites, '2026-12', [$writerId], $preview['preview_hash'], $ownerId);
        $replay = $exec->confirm($ownerId, $plan['plan_ref'], $this->sites, '2026-12', [$writerId], $preview['preview_hash'], $ownerId);
        $this->assertSame($confirm['created'][0]['task_id'], $replay['created'][0]['task_id']);
        $this->assertSame(0, SeoProject::query()->where('status', SeoProject::STATUS_DRAFT)->count());
        $this->assertSame(0, (int) ($confirm['draft_projects'] ?? 0));
        $projectId = (int) $confirm['project_ids'][0];
        $project = SeoProject::query()->find($projectId);
        $this->assertNull($project->source_draft_project_id);
        $this->assertSame('planning_v2', $project->meta['planning_source'] ?? null);
        $item = SeoContentPlanItem::query()->where('plan_id', $plan['id'])->first();
        $this->assertNotNull($item->task_id);

        $cancel = $exec->cancelUnstartedProject($ownerId, $projectId, $this->sites);
        $this->assertFalse($cancel['depends_on_source_draft']);
        $this->assertContains((int) $item->id, $cancel['restored_item_ids']);
        $this->assertNull(SeoContentPlanItem::query()->find($item->id)->task_id);
    }

    public function test_archive_progress_counts_completed_only_and_required_link_guards(): void
    {
        $archive = app(PlanningArchiveService::class);
        DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->insert([
            [
                'owner_user_id' => $this->owner->id,
                'plan_id' => 1,
                'plan_item_id' => 11,
                'task_id' => 21,
                'project_id' => 31,
                'article_id' => 41,
                'site_id' => $this->sites[0],
                'kind' => 'new',
                'month' => '2026-12',
                'status' => 'assigned',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'owner_user_id' => $this->owner->id,
                'plan_id' => 1,
                'plan_item_id' => 12,
                'task_id' => 22,
                'project_id' => 31,
                'article_id' => 42,
                'site_id' => $this->sites[0],
                'kind' => 'new',
                'month' => '2026-12',
                'status' => 'assigned',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        $archive->recordArchive(21, 41, 'completed');
        $archive->recordArchive(22, 42, 'cancelled');
        $progress = $archive->progress((int) $this->owner->id);
        $this->assertSame(1, $progress['completed']);

        $item = SeoContentPlanItem::query()->create([
            'plan_id' => 1,
            'site_id' => $this->sites[0],
            'kind' => 'new',
            'object_type' => 'keyword',
            'object_id' => 9,
            'state' => 'idea',
        ]);
        DB::connection('omi_seo_ai')->table('articles')->insert([
            'id' => 77,
            'site_id' => $this->sites[1],
            'title' => 'Other site',
            'status' => 'publish',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $links = app(PlanningLinkKeywordService::class);
        $this->expectException(\InvalidArgumentException::class);
        $links->attachRequiredLink($item, [
            'target_article_id' => 77,
            'reason' => 'growth',
        ]);
    }

    public function test_capacity_query_failure_is_unavailable_and_blocks_confirm(): void
    {
        Schema::connection('omi_seo_ai')->drop('seo_project_tasks');
        $writers = User::query()->where('parent_id', $this->owner->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $snap = app(PlanningCapacityService::class)->snapshot((int) $this->owner->id, '2026-12', $writers);
        $this->assertFalse($snap['usage_available']);
        $this->assertTrue($snap['confirm_blocked']);
        $this->assertNull($snap['team_used']);
        $this->assertNull($snap['writers'][0]['remaining']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CAPACITY_UNAVAILABLE');
        app(PlanningCapacityService::class)->assertUsageAvailable($snap);
    }

    public function test_completion_fixtures_execution_quota_overlap_and_no_draft(): void
    {
        $ownerId = (int) $this->owner->id;
        $writers = User::query()->where('email', 'like', 'writer%-planning@test.local')->where('email', '!=', 'writer0-planning@test.local')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(11, $writers);
        app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)->setUserOverride($writers[0], 60);
        app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)->setUserOverride($writers[3], 60);

        $sessions = app(PlanningSessionService::class);
        $first = $sessions->create($ownerId, $this->sites, [
            'title' => 'Kỳ chồng 1',
            'period_start' => '2026-12',
            'period_end' => '2027-01',
            'new_percent' => 80,
            'rewrite_percent' => 20,
        ], $ownerId);
        $sessions->approve($ownerId, $first['session_ref'], $this->sites, $ownerId, 'duyệt 1');
        $second = $sessions->create($ownerId, $this->sites, [
            'title' => 'Kỳ chồng 2',
            'period_start' => '2027-01',
            'period_end' => '2027-02',
            'new_percent' => 80,
            'rewrite_percent' => 20,
        ], $ownerId);
        $this->assertNotEmpty($second['session_ref']);
        $approvedSecond = $sessions->approve($ownerId, $second['session_ref'], $this->sites, $ownerId, 'duyệt 2');
        $this->assertSame('approved', $approvedSecond['status']);
        $this->assertSame('superseded', $sessions->show($ownerId, $first['session_ref'], $this->sites)['status']);

        $other = User::query()->create([
            'name' => 'Other Owner',
            'email' => 'other-owner-planning@test.local',
            'password' => Hash::make('secret'),
            'role' => User::ROLE_OWNER,
            'status' => User::STATUS_NORMAL,
        ]);
        try {
            $sessions->show((int) $other->id, $second['session_ref'], $this->sites);
            $this->fail('Cross-owner session must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Không tìm thấy', $e->getMessage());
        }

        $plans = app(PlanningContentService::class);
        $planA = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'new', 'site_ids' => $this->sites, 'title' => 'NEW A'], $ownerId);
        $planB = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'new', 'site_ids' => $this->sites, 'title' => 'NEW B'], $ownerId);
        $keywordId = DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => 'trung keyword', 'created_at' => now(), 'updated_at' => now()]);
        $added = $plans->addItems($ownerId, $planA['plan_ref'], $this->sites, [[
            'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $keywordId,
            'proposal' => ['title' => 'Trùng', 'primary_keyword' => 'trung keyword'],
        ]], $ownerId);
        $this->assertSame(1, $added['added']);
        $dup = $plans->addItems($ownerId, $planB['plan_ref'], $this->sites, [[
            'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $keywordId,
            'proposal' => ['title' => 'Trùng', 'primary_keyword' => 'trung keyword'],
        ]], $ownerId);
        $this->assertSame(0, $dup['added']);
        $this->assertSame('reserved_other_plan', $dup['rejected'][0]['reason']);

        DB::connection('omi_seo_ai')->table('seo_content_quarantines')->insert(['site_id' => $this->sites[1], 'object_type' => 'keyword', 'object_id' => 55]);
        $q = $plans->addItems($ownerId, $planA['plan_ref'], $this->sites, [[
            'site_id' => $this->sites[1], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => 55,
        ]], $ownerId);
        $this->assertSame('quarantined', $q['rejected'][0]['reason']);

        $articleId = DB::connection('omi_seo_ai')->table('articles')->insertGetId(['site_id' => $this->sites[0], 'title' => 'Bài trùng', 'status' => 'publish', 'created_at' => now(), 'updated_at' => now()]);
        $rw = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'rewrite', 'site_ids' => $this->sites, 'title' => 'RW'], $ownerId);
        $rw2 = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'rewrite', 'site_ids' => $this->sites, 'title' => 'RW2'], $ownerId);
        $this->assertSame(1, $plans->addItems($ownerId, $rw['plan_ref'], $this->sites, [['site_id' => $this->sites[0], 'kind' => 'rewrite', 'object_type' => 'article', 'object_id' => $articleId]], $ownerId)['added']);
        $this->assertSame('reserved_other_plan', $plans->addItems($ownerId, $rw2['plan_ref'], $this->sites, [['site_id' => $this->sites[0], 'kind' => 'rewrite', 'object_type' => 'article', 'object_id' => $articleId]], $ownerId)['rejected'][0]['reason']);

        $ideas = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningIdeaBridge::class);
        $ideas->addManual($this->sites[0], [['seed_text' => 'balo chống nước', 'dna' => ['balo chống nước']]], $ownerId);
        $store = fn (): object => DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('site_id', $this->sites[0])->first();
        $webHash = static fn (object $row): string => \Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaManager\IdeaWorkspacePersistenceService::contentHash(json_decode($row->note_items, true));
        $firstHash = $store()->content_hash;
        $this->assertSame($webHash($store()), $firstHash);
        $ideas->addManual($this->sites[0], [['seed_text' => 'balo du lịch', 'dna' => ['balo du lịch']]], $ownerId);
        $this->assertSame(2, (int) $store()->revision);
        $this->assertSame($webHash($store()), $store()->content_hash);
        $this->assertNotSame($firstHash, $store()->content_hash);
        // The same idea again, in other case and spacing or twice in one request, is not added a second time.
        $before = (array) $store();
        $again = $ideas->addManual($this->sites[0], [['seed_text' => ' Balo  Chống nước ']], $ownerId);
        $this->assertSame([0, 1, 2], [$again['added'], $again['duplicate'], $again['total']]);
        $this->assertSame($before, (array) $store());
        $mixed = $ideas->keywordIntake($this->sites[0], [['phrase' => 'balo du lịch'], ['phrase' => 'balo trẻ em'], ['phrase' => 'Balo trẻ em']], $ownerId);
        $this->assertSame([1, 2, 3], [$mixed['added'], $mixed['duplicate'], $mixed['total']]);
        $kept = json_decode($store()->note_items, true);
        $this->assertSame(json_decode($before['note_items'], true), array_slice($kept, 0, 2));
        // Another website keeps its own store.
        $this->assertSame(1, $ideas->addManual($this->sites[1], [['seed_text' => 'balo du lịch']], $ownerId)['added']);
        $generated = $ideas->generatePlanProposals($ownerId, $this->sites[0], [['seed_text' => 'balo chống nước', 'dna' => ['balo chống nước']]], (int) $planA['id'], $ownerId);
        $this->assertFalse($generated['creates_shared_draft']);
        $this->assertFalse($generated['creates_private_draft']);
        $this->assertNotEmpty($generated['proposals']);

        $packPlan = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'new', 'site_ids' => $this->sites, 'title' => 'PACK'], $ownerId);
        for ($i = 1; $i <= 90; $i++) {
            $kid = DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => 'pack '.$i, 'created_at' => now(), 'updated_at' => now()]);
            $site = $this->sites[$i % 6];
            $plans->addItems($ownerId, $packPlan['plan_ref'], $this->sites, [[
                'site_id' => $site, 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $kid,
                'proposal' => ['title' => 'Pack '.$i, 'primary_keyword' => 'pack '.$i],
            ]], $ownerId);
        }
        foreach ($plans->present($plans->requirePlan($ownerId, $packPlan['plan_ref'], $this->sites))['items'] as $item) {
            $plans->approveItem($ownerId, $packPlan['plan_ref'], $this->sites, $item['ref'], $ownerId);
        }
        $exec = app(PlanningExecutionService::class);
        $three = array_slice($writers, 0, 3);
        $preview = $exec->preview($ownerId, $packPlan['plan_ref'], $this->sites, '2026-12', $three);
        $this->assertCount(90, $preview['assigned']);
        $confirm = $exec->confirm($ownerId, $packPlan['plan_ref'], $this->sites, '2026-12', $three, $preview['preview_hash'], $ownerId);
        $this->assertCount(3, $confirm['project_ids']);
        $this->assertSame(0, SeoProject::query()->where('status', SeoProject::STATUS_DRAFT)->count());
        $sitesInProjects = SeoProject::query()->whereIn('id', $confirm['project_ids'])->get()->flatMap(fn ($p) => $p->tasks()->pluck('site_id'))->unique()->count();
        $this->assertGreaterThan(1, $sitesInProjects);

        $replay = $exec->confirm($ownerId, $packPlan['plan_ref'], $this->sites, '2026-12', $three, $preview['preview_hash'], $ownerId);
        $this->assertTrue(($replay['replayed'] ?? false) || $replay['created'][0]['task_id'] === $confirm['created'][0]['task_id']);

        try {
            $exec->confirm($ownerId, $packPlan['plan_ref'], $this->sites, '2026-12', $three, 'deadbeef', $ownerId);
            $this->fail('Stale preview must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('STALE_PREVIEW', $e->getMessage());
        }

        $oneWriterPlan = $plans->create($ownerId, $this->sites, ['session_ref' => $second['session_ref'], 'plan_group' => 'new', 'site_ids' => [$this->sites[0]], 'title' => '31'], $ownerId);
        for ($i = 1; $i <= 31; $i++) {
            $kid = DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => 'p31 '.$i, 'created_at' => now(), 'updated_at' => now()]);
            $plans->addItems($ownerId, $oneWriterPlan['plan_ref'], $this->sites, [[
                'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $kid,
                'proposal' => ['title' => 'P31 '.$i, 'primary_keyword' => 'p31 '.$i],
            ]], $ownerId);
        }
        foreach ($plans->present($plans->requirePlan($ownerId, $oneWriterPlan['plan_ref'], $this->sites))['items'] as $item) {
            $plans->approveItem($ownerId, $oneWriterPlan['plan_ref'], $this->sites, $item['ref'], $ownerId);
        }
        $p31 = $exec->preview($ownerId, $oneWriterPlan['plan_ref'], $this->sites, '2026-12', [$writers[3]]);
        $this->assertCount(31, $p31['assigned']);
        $c31 = $exec->confirm($ownerId, $oneWriterPlan['plan_ref'], $this->sites, '2026-12', [$writers[3]], $p31['preview_hash'], $ownerId);
        $this->assertCount(2, $c31['project_ids']);
        foreach ($c31['project_ids'] as $pid) {
            $this->assertLessThanOrEqual(30, SeoProject::query()->find($pid)->tasks()->count());
        }

        $archive = app(PlanningArchiveService::class);
        $records = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('plan_id', $packPlan['id'])->orderBy('id')->limit(90)->get();
        $this->assertCount(90, $records);
        foreach ($records as $i => $record) {
            $article = 1000 + $i;
            DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $record->task_id)->update(['article_id' => $article, 'status' => $i < 60 ? 'completed' : 'pending']);
            $archive->recordArchive((int) $record->task_id, $article, $i < 60 ? 'completed' : 'pending');
        }
        $packRows = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('plan_id', $packPlan['id'])->get();
        $packCompleted = $packRows->where('status', 'completed')->count();
        $this->assertSame(60, $packCompleted);
        $this->assertSame(66.67, round(($packCompleted / 90) * 100, 2));
        $kept = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('plan_id', $packPlan['id'])->whereNotNull('article_id')->count();
        $this->assertSame(90, $kept);

        $cancelProject = (int) $c31['project_ids'][0];
        $cancel = $exec->cancelUnstartedProject($ownerId, $cancelProject, $this->sites);
        $this->assertNotEmpty($cancel['restored_item_ids']);

        $windowStart = '2025-12-16';
        $windowEnd = '2026-12-15';
        $present = [];
        $cursor = new \DateTimeImmutable($windowStart);
        $end = new \DateTimeImmutable($windowEnd);
        $skip = 0;
        while ($cursor <= $end) {
            if ($skip < 34) {
                $skip++;
            } else {
                $present[] = $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify('+1 day');
        }
        $coverage = PlanningGscCoverage::summarize($windowStart, $windowEnd, $present, [], false, null, false);
        $this->assertSame(34, $coverage['missing_days']);

        $left = $sessions->create($ownerId, $this->sites, ['title' => 'So 1', 'period_start' => '2026-10', 'period_end' => '2026-10'], $ownerId);
        $right = $sessions->create($ownerId, $this->sites, ['title' => 'So 2', 'period_start' => '2026-11', 'period_end' => '2026-11'], $ownerId);
        $cmp = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningHistoryService::class)->compare($ownerId, $left['session_ref'], $right['session_ref'], $this->sites);
        $this->assertTrue($cmp['baseline_preserved']);
        $this->assertNotEmpty($cmp['weight_delta']);

        $linkItem = SeoContentPlanItem::query()->create([
            'plan_id' => $planA['id'], 'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => 901, 'state' => 'idea',
        ]);
        $links = app(PlanningLinkKeywordService::class);
        try {
            $links->attachRequiredLink($linkItem, ['target_url' => 'not-a-url', 'reason' => 'growth']);
            $this->fail('Invalid URL must fail');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('URL', $e->getMessage());
        }
        try {
            $links->attachRequiredLink($linkItem, ['target_url' => 'https://example.test/a']);
            $this->fail('Missing reason must fail');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('lý do', $e->getMessage());
        }
        $ok = $links->attachRequiredLink($linkItem->fresh(), ['target_url' => 'https://example.test/growth', 'reason' => 'growth']);
        $this->assertNotEmpty($ok['required_links']);
        try {
            $links->validateTaskLinks(1, [1], 999999);
            $this->fail('A task nobody knows is not "ok".');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Không tìm thấy bài này', $e->getMessage());
        }

        config(['seo-content-ai.planning_v2.enabled' => true, 'seo-content-ai.planning_v2.legacy_nav' => false]);
        $this->assertTrue(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hideProjectPlanner());
        $this->assertTrue(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hideIdeaManager());
        config(['seo-content-ai.planning_v2.legacy_nav' => true]);
        $this->assertFalse(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hideProjectPlanner());
        $this->assertFalse(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hidePerformanceHub());
        $hub = file_get_contents(dirname(__DIR__, 3).'/search-intelligence/src/Filament/Pages/SeoPerformanceHub.php');
        $rank = file_get_contents(dirname(__DIR__, 3).'/search-intelligence/src/Filament/Resources/KeywordResource.php');
        $bulk = file_get_contents(dirname(__DIR__, 3).'/search-intelligence/src/Services/GoogleSearchConsoleBulkSyncService.php');
        $this->assertStringContainsString('GscCanonicalSyncService', $hub);
        $this->assertStringContainsString("KeywordRankWorkspace::route('/rank')", $rank);
        $this->assertStringContainsString('GscCanonicalSyncService', $bulk);
        $this->assertStringNotContainsString('syncSiteWithDetails', $hub);
    }

    /** The Owner approves every open Idea (plan-approve-bulk in the app). */
    /**
     * An approved month plan of which one employee's part was handed over.
     *
     * @return array{0: int, 1: PlanningAutomationService, 2: string, 3: int, 4: array<string, mixed>}
     */
    private function partlyHandedOverPlan(): array
    {
        $this->planClosingSchema();
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $part = ['staff_ids' => [$writers[0]]];
        $view = $auto->handoffPreview($ownerId, $this->sites, $ref, now()->format('Y-m'), $part);
        $auto->handoff($ownerId, $this->sites, $ref, now()->format('Y-m'), $part, $view['hash'], $ownerId);
        $this->assertGreaterThan(0, SeoContentPlanItem::query()->whereNotNull('task_id')->count());
        $this->assertGreaterThan(0, SeoContentPlanItem::query()->whereNull('task_id')->count());

        return [$ownerId, $auto, $ref, (int) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $ref)->value('id'), ['staff_ids' => [$writers[1]]]];
    }

    /** Closing a plan also gives back the internal links its Ideas had claimed. */
    private function planClosingSchema(): void
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_internal_link_requirements')) {
            Schema::connection('omi_seo_ai')->create('seo_internal_link_requirements', static function (Blueprint $table): void {
                $table->id();
                $table->string('status');
                $table->unsignedBigInteger('matched_plan_item_id')->nullable();
                $table->unsignedBigInteger('matched_task_id')->nullable();
            });
        }
        foreach (['completed_at', 'cancelled_at', 'publish_started_at'] as $column) {
            if (! Schema::connection('omi_seo_ai')->hasColumn('seo_content_plans', $column)) {
                Schema::connection('omi_seo_ai')->table('seo_content_plans', static fn (Blueprint $table) => $table->timestamp($column)->nullable());
            }
        }
    }

    /** Everything that closing a plan must leave alone. @return array<string, mixed> */
    private function producedWork(int $sessionId): array
    {
        $db = DB::connection('omi_seo_ai');
        $rows = static fn (string $table, array $except = []): array => $db->table($table)->orderBy('id')->get()->map(static fn ($r): array => array_diff_key((array) $r, array_flip($except)))->all();

        return [
            'tasks' => $rows('seo_project_tasks'),
            'projects' => $rows('seo_projects'),
            'kpi' => $rows('seo_planning_execution_records'),
            'quota' => $db->table('seo_planning_quota_ledger')->where('session_id', $sessionId)->orderBy('id')->get()->map(static fn ($r): array => (array) $r)->all(),
            'ideas' => $rows('seo_content_plan_items', ['reservation_key', 'updated_at']),
        ];
    }

    private function heldKeys(int $sessionId): int
    {
        return SeoContentPlanItem::query()->whereNotNull('reservation_key')
            ->whereIn('plan_id', SeoContentPlan::query()->where('planning_session_id', $sessionId)->select('id'))->count();
    }

    public function test_a_replaced_plan_gives_back_its_keywords_and_leaves_the_assigned_work(): void
    {
        [$ownerId, $auto, $ref, $id, $rest] = $this->partlyHandedOverPlan();
        $sessions = app(PlanningSessionService::class);
        $month = now()->format('Y-m');
        $next = $sessions->create($ownerId, $this->sites, ['period_start' => $month, 'period_end' => $month], $ownerId);
        $before = $this->producedWork($id);
        $this->assertGreaterThan(0, $this->heldKeys($id), 'a plan of the current month keeps its keywords while its successor is a draft');

        $sessions->approve($ownerId, $next['session_ref'], $this->sites, $ownerId);

        $this->assertSame('superseded', $sessions->show($ownerId, $ref, $this->sites)['status']);
        $this->assertSame(0, $this->heldKeys($id));
        $this->assertEquals($before, $this->producedWork($id), 'tasks, projects, KPI and Ideas unchanged');
        foreach (SeoContentPlan::query()->where('planning_session_id', $id)->get() as $plan) {
            $this->assertSame($plan->items()->whereNotNull('task_id')->exists() ? 'completed' : 'cancelled', $plan->status);
        }
        // What was handed over stays busy through its task; the rest is free, but not from the closed plan.
        $given = SeoContentPlanItem::query()->whereNotNull('task_id')->where('kind', 'new')->firstOrFail();
        $this->assertContains(app(PlanningExecutionService::class)->refusals([$given])[(int) $given->id] ?? null, ['keyword_open_task']);
        try {
            $auto->handoffPreview($ownerId, $this->sites, $ref, $month, $rest);
            $this->fail('A closed plan hands nothing over');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('PLAN_NOT_APPROVED', $e->getMessage());
        }
        // Again, and cancelling what is already replaced: nothing moves and the status is not rewritten.
        $this->assertSame('superseded', $sessions->cancel($ownerId, $ref)['status']);
        $sessions->approve($ownerId, $next['session_ref'], $this->sites, $ownerId);
        $this->assertEquals($before, $this->producedWork($id));
        $this->expectExceptionMessage('Phiên đã đóng');
        $sessions->approve($ownerId, $ref, $this->sites, $ownerId);
    }

    public function test_cancelling_a_draft_plan_is_all_or_nothing_and_may_be_repeated(): void
    {
        $this->planClosingSchema();
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $id = (int) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $ref)->value('id');
        $held = $this->heldKeys($id);
        $this->assertGreaterThan(0, $held);
        $this->assertGreaterThan(1, SeoContentPlan::query()->where('planning_session_id', $id)->count());
        $sessions = app(PlanningSessionService::class);

        $seen = 0;
        $fail = true;
        SeoContentPlan::updating(static function () use (&$seen, &$fail): void {
            if ($fail && ++$seen === 2) {
                throw new \RuntimeException('lost connection');
            }
        });
        try {
            $sessions->cancel($ownerId, $ref);
            $this->fail('The second plan fails');
        } catch (\RuntimeException $e) {
            $this->assertSame('lost connection', $e->getMessage());
        }
        $fail = false;
        $this->assertSame('draft', $sessions->show($ownerId, $ref, $this->sites)['status']);
        $this->assertSame($held, $this->heldKeys($id), 'nothing was given back');

        $before = $this->producedWork($id);
        $this->assertSame('cancelled', $sessions->cancel($ownerId, $ref)['status']);
        $this->assertSame(0, $this->heldKeys($id));
        $this->assertEquals($before, $this->producedWork($id));
        $plans = SeoContentPlan::query()->where('planning_session_id', $id)->orderBy('id')->get()->toArray();
        $this->assertSame('cancelled', $sessions->cancel($ownerId, $ref)['status']);
        $this->assertSame($plans, SeoContentPlan::query()->where('planning_session_id', $id)->orderBy('id')->get()->toArray(), 'a second run changes nothing');
        // The same keywords can be planned again at once.
        $again = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $again, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $again, $this->tracedProposal($auto, $ownerId, $again, [20, 20, 15, 15, 15, 15], [], 'run_again'), $ownerId, 'test-provider');
        $this->assertSame($held, $this->heldKeys((int) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $again)->value('id')));
    }

    public function test_a_new_plan_frees_the_keywords_of_months_that_are_over(): void
    {
        [$ownerId, , $ref, $id] = $this->partlyHandedOverPlan();
        $db = DB::connection('omi_seo_ai');
        $sessions = app(PlanningSessionService::class);
        $month = now()->format('Y-m');
        $past = now()->startOfMonth()->subMonth()->format('Y-m');
        $before = $this->producedWork($id);
        $draft = $sessions->create($ownerId, $this->sites, ['period_start' => $month, 'period_end' => $month], $ownerId);
        $this->assertGreaterThan(0, $this->heldKeys($id));
        $plan = ['site_id' => $this->sites[0], 'language' => null, 'status' => 'candidates', 'source' => 'planning_v2', 'requested_count' => 1, 'rewrite_percent' => 0, 'article_scope' => 'outside_projects', 'created_by' => $ownerId];
        $old = SeoContentPlan::query()->create($plan + ['plan_ref' => 'cp_old_draft', 'planning_session_id' => (int) $draft['id'], 'owner_user_id' => $ownerId]);
        $single = SeoContentPlan::query()->create($plan + ['plan_ref' => 'cp_single', 'planning_session_id' => null, 'owner_user_id' => $ownerId]);
        foreach ([$old, $single] as $n => $p) {
            SeoContentPlanItem::query()->create(['plan_id' => $p->id, 'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => 990 + $n, 'state' => 'candidate', 'reservation_key' => 'k'.$n]);
        }
        $before['ideas'] = $this->producedWork($id)['ideas'];
        $db->table('seo_planning_sessions')->whereIn('id', [$id, (int) $draft['id']])->update(['period_start' => $past, 'period_end' => $past]);

        $sessions->create($ownerId, $this->sites, ['period_start' => $month, 'period_end' => $month], $ownerId);

        $this->assertSame(0, $this->heldKeys($id));
        $this->assertSame('approved', $sessions->show($ownerId, $ref, $this->sites)['status'], 'an approved month that is over still reads as completed');
        $this->assertSame('completed', app(PlanningAutomationService::class)->phase($db->table('seo_planning_sessions')->find($id)));
        $this->assertSame('cancelled', $sessions->show($ownerId, $draft['session_ref'], $this->sites)['status']);
        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame(['candidates', 1], [$single->fresh()->status, $single->items()->whereNotNull('reservation_key')->count()], 'a single plan belongs to no session');
        $this->assertEquals($before, $this->producedWork($id));
    }

    private function approveIdeas(): void
    {
        SeoContentPlanItem::query()->whereNull('task_id')->whereNull('approved_at')->update(['approved_at' => now(), 'approved_by' => (int) $this->owner->id]);
    }

    /** Hand over part of the month: one employee first, then the rest, with retries, returns and a topic on hold. */
    public function test_part_of_the_month_is_handed_over_per_employee_without_duplicates_or_plan_changes(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit): array {
            $rows = [];
            for ($i = 1; $i <= min($limit, 40); $i++) {
                $id = $siteId * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                $rows[] = $kind === 'rewrite'
                    ? ['object_type' => 'article', 'object_id' => $id, 'title' => 'Bài '.$id]
                    : ['object_type' => 'keyword', 'object_id' => $id, 'phrase' => $i === 1 && in_array($siteId, [$this->sites[0], $this->sites[1]], true) ? 'balo chống nước' : 'từ khóa '.$id];
            }

            return $rows;
        });
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $month = now()->format('Y-m');
        $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
        $wf = app(PlanningWorkflow::class);
        $call = static fn (string $action, array $input): array => $wf->handle($action, 'POST', ['session_ref' => $ref, 'month' => $month] + $input, $actor);
        $db = DB::connection('omi_seo_ai');
        $tasks = static fn (): int => (int) $db->table('seo_project_tasks')->whereNull('deleted_at')->count();
        $this->assertStringStartsWith('PLAN_NOT_APPROVED', $call('session-handoff-preview', ['staff_ids' => [$writers[0]]])['body']['error']['message']);
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();

        // The undecided duplicate topic waits for the Owner; everything else of the employee may go.
        $dup = collect($auto->workPlan($ownerId, $this->sites, $ref)['exceptions'])->firstWhere('type', 'cross_site_duplicate');
        $open = $call('session-handoff-preview', ['site_ids' => [$this->sites[0], $this->sites[1]]])['body'];
        $this->assertSame(2, collect($open['not_ready'])->where('reason', 'decision_open')->count());
        $this->assertSame([], $open['blockers']);
        $plan = $auto->decideWorkPlan($ownerId, $this->sites, $ref, null, [$dup['key'] => 'keep_site:'.$this->sites[0]], $ownerId);
        $before = collect($plan['items'])->where('status', 'planned')->pluck('staff_id', 'key')->all();
        $held = collect($plan['items'])->where('status', 'held')->pluck('key')->all();
        $this->assertCount(1, $held);

        // Start with the employee who has the kept topic; one of their Ideas is not approved yet.
        $keptKey = $this->sites[0].':keyword:'.($this->sites[0] * 1000 + 1);
        $a = $before[$keptKey];
        $b = $writers[0] === $a ? $writers[1] : $writers[0];
        $mine = array_keys($before, $a, true);
        $waitingKey = collect($mine)->first(static fn (string $k): bool => $k !== $keptKey);
        [$siteId, $type, $oid] = explode(':', $waitingKey);
        $waiting = SeoContentPlanItem::query()->where('site_id', (int) $siteId)->where('object_type', $type)->where('object_id', (int) $oid)->firstOrFail();
        $waiting->forceFill(['approved_at' => null])->save();

        $this->assertSame(422, $call('session-handoff-preview', [])['status'], 'a part must be chosen');
        $view = $call('session-handoff-preview', ['staff_ids' => [$a]])['body'];
        $this->assertCount(count($mine) - 1, $view['items']);
        $this->assertSame([[$waitingKey, 'not_approved']], array_map(static fn (array $r): array => [$r['key'], $r['reason']], $view['not_ready']));
        $this->assertSame([$a], array_column($view['by_staff'], 'staff_id'));
        $this->assertSame(0, $tasks(), 'a preview assigns nothing');
        $this->assertSame(409, $call('session-handoff', ['staff_ids' => [$a], 'batch_hash' => str_repeat('0', 64)])['status']);
        $this->assertSame(0, $tasks());

        $done = $call('session-handoff', ['staff_ids' => [$a], 'batch_hash' => $view['hash']])['body'];
        $this->assertSame(count($mine) - 1, $done['assigned']);
        $this->assertSame([$a], SeoProject::query()->pluck('user_id')->map(static fn ($v): int => (int) $v)->unique()->values()->all(), 'one Content Project per employee');
        $this->assertSame([$month], SeoProject::query()->get()->map(static fn (SeoProject $p): string => substr((string) $p->month, 0, 7))->unique()->values()->all());
        $again = $call('session-handoff', ['staff_ids' => [$a], 'batch_hash' => $view['hash']])['body'];
        $this->assertTrue($again['replayed'], 'a retry returns the recorded result');
        $this->assertSame($done['task_ids'], $again['task_ids']);
        $this->assertSame(count($mine) - 1, $tasks());

        // The rest of the plan is what the Owner saw: same employee per item, the topic on hold stays on hold.
        $rest = $auto->workPlan($ownerId, $this->sites, $ref);
        $expected = array_diff_key($before, array_flip(array_column($view['items'], 'key')));
        $after = collect($rest['items'])->where('status', 'planned')->pluck('staff_id', 'key')->all();
        ksort($expected);
        ksort($after);
        $this->assertSame($expected, $after);
        $this->assertSame($held, collect($rest['items'])->where('status', 'held')->pluck('key')->all());
        $this->assertSame(count($before) + 1, $rest['mix']['target']['new'] + $rest['mix']['target']['rewrite'], 'the month target never changes');
        $this->assertSame(count($mine) - 1, $rest['mix']['assigned']['new'] + $rest['mix']['assigned']['rewrite']);
        $board = $auto->board($ownerId, $this->sites, $ref);
        $this->assertSame([], $board['deployments'], 'the month itself is not deployed yet');
        $this->assertSame(count($mine) - 1, $board['handoffs'][$month][0]['assigned']);

        // The project is cancelled before anyone starts: its items come back and can be handed over again.
        foreach ($done['project_ids'] as $projectId) {
            app(PlanningExecutionService::class)->cancelUnstartedProject($ownerId, $projectId, $this->sites);
        }
        $this->assertSame(0, $tasks());
        $second = $call('session-handoff-preview', ['staff_ids' => [$a]])['body'];
        $this->assertSame(array_column($view['items'], 'key'), array_column($second['items'], 'key'));
        $this->assertNotSame($view['hash'], $second['hash']);
        $this->assertSame(count($mine) - 1, $call('session-handoff', ['staff_ids' => [$a], 'batch_hash' => $second['hash']])['body']['assigned']);
        $this->assertSame(count($mine) - 1, $tasks());

        // Next part by website, then the whole rest of the month. Nothing twice, nothing lost.
        $siteOfB = (int) explode(':', (string) array_key_first(array_filter($before, static fn (int $s): bool => $s === $b)))[0];
        $part = $call('session-handoff-preview', ['staff_ids' => [$b], 'site_ids' => [$siteOfB]])['body'];
        $this->assertNotSame([], $part['items']);
        $this->assertSame(count($part['items']), $call('session-handoff', ['staff_ids' => [$b], 'site_ids' => [$siteOfB], 'batch_hash' => $part['hash']])['body']['assigned']);
        $waiting->forceFill(['approved_at' => now()])->save();
        $last = $auto->workPlan($ownerId, $this->sites, $ref);
        $result = $auto->deployMonth($ownerId, $this->sites, $ref, $month, $ownerId, $last['approval']['hash']);
        $this->assertSame(count($before), $tasks());
        $this->assertSame(count($before) - (count($mine) - 1) - count($part['items']), $result['assigned']);
        $this->assertSame(0, $auto->deployMonth($ownerId, $this->sites, $ref, $month, $ownerId, $last['approval']['hash'])['assigned']);
        foreach (SeoContentPlanItem::query()->whereNotNull('task_id')->get() as $item) {
            $task = $db->table('seo_project_tasks')->where('id', $item->task_id)->first();
            $this->assertSame($before[$item->site_id.':'.$item->ref()], (int) $db->table('seo_projects')->where('id', $task->project_id)->value('user_id'), 'employee of the reviewed plan');
            $this->assertSame((int) $item->site_id, (int) $task->site_id);
        }
        $this->assertSame(count($before), (int) $db->table('seo_planning_execution_records')->where('status', 'assigned')->where('month', $month)->count());
        $this->assertSame(array_sum(array_column($board['allocation_rows'], 'total')), 20, 'plan structure untouched');
    }

    /** The browser: Manager session only, whitelisted actions, own websites, and the same hand-over as Native. */
    public function test_web_manager_plans_and_hands_over_through_the_panel_session(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureApplicationInstalled::class, \App\Http\Middleware\RedirectFreshUnlicensedToQuickSetup::class, \Omnichannel\Addons\SearchFoundation\Http\Middleware\SetDynamicSeoDatabase::class]);
        $this->app->bind(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class, \Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider::class);
        $web = '/api/seo/manager/';
        $get = fn (string $a, array $q = []) => $this->getJson($web.$a.($q === [] ? '' : '?'.http_build_query($q)));
        $post = fn (string $a, array $b = []) => $this->postJson($web.$a, $b);

        $get('planning/overview')->assertStatus(401);
        $this->actingAs(User::query()->findOrFail($writers[0]));
        $get('planning/overview')->assertStatus(403)->assertJsonPath('error.code', 'manager_required');
        $this->assertFalse(\Omnichannel\Addons\ContentProjects\Http\Controllers\WebPlanningController::allows(User::query()->findOrFail($writers[0])));
        $manager = User::query()->where('email', 'writer3-planning@test.local')->firstOrFail();
        app(\App\Core\Permissions\SeoRoleAssignment::class)->assign($manager, User::SEO_ROLE_MANAGER);
        $this->flushSession();
        $this->actingAs($manager->fresh());
        $get('planning/overview')->assertOk();
        $this->withSession(['seo_simulated_role' => User::SEO_ROLE_CONTENT_MANAGER]);
        $get('planning/overview')->assertStatus(403);
        $this->withSession(['seo_simulated_role' => User::SEO_ROLE_MANAGER]);

        // Agent work, writing and any other workflow stay closed to the browser.
        foreach (['planning/session-agent-result', 'planning/session-agent-context', 'planning/session-deploy-month', 'generation/submit', 'foundation/propose', 'market-research/submit', 'content-plans/publish'] as $closed) {
            $post($closed)->assertStatus(404)->assertJsonPath('error.code', 'unknown_action');
        }
        $middleware = app('router')->getRoutes()->getByName('seo.manager.workflow')->gatherMiddleware();
        $this->assertContains(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class, $middleware);
        // Another account's website is refused.
        $other = User::query()->create(['name' => 'Other', 'email' => 'other-planning@test.local', 'password' => Hash::make('secret'), 'role' => User::ROLE_OWNER, 'status' => User::STATUS_NORMAL]);
        DB::table('sites')->insert(['id' => 990, 'user_id' => $other->id, 'domain' => 'other.test', 'status' => 'active', 'ssl' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $get('foundation/status', ['site_id' => 990])->assertStatus(403);

        $ref = $post('planning/session-start', ['duration_months' => 1])->assertOk()->json('session.session_ref');
        $post('planning/session-advance', ['session_ref' => $ref])->assertOk();
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $post('planning/session-approve-plan', ['session_ref' => $ref])->assertOk();
        $this->approveIdeas();
        $part = ['session_ref' => $ref, 'month' => now()->format('Y-m'), 'staff_ids' => [$writers[0]]];
        $view = $post('planning/session-handoff-preview', $part)->assertOk()->json();
        $this->assertNotSame([], $view['items']);
        $post('planning/session-handoff', $part + ['batch_hash' => str_repeat('0', 64)])->assertStatus(409);
        $done = $post('planning/session-handoff', $part + ['batch_hash' => $view['hash']])->assertOk()->json();
        $this->assertSame(count($view['items']), $done['assigned']);
        $this->assertSame([$writers[0]], array_column($done['by_staff'], 'staff_id'));
        $this->assertTrue($post('planning/session-handoff', $part + ['batch_hash' => $view['hash']])->assertOk()->json('replayed'));
        $this->assertSame($done['assigned'], (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->whereNull('deleted_at')->count());
        // Native reads the same plan and the same hand-over.
        $native = app(PlanningWorkflow::class)->handle('session-board', 'GET', ['session_ref' => $ref], new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId))['body'];
        $this->assertSame($done['assigned'], $native['handoffs'][now()->format('Y-m')][0]['assigned']);

        // The list says who has a handed-over article now, also after its task moved to another project; the others say nothing.
        $shown = fn (): \Illuminate\Support\Collection => collect($get('planning/plan-show', ['plan_ref' => $view['items'][0]['plan_ref']])->assertOk()->json('items'))->keyBy(static fn (array $i): string => $i['site_id'].':'.$i['ref']);
        $first = $shown()[$view['items'][0]['key']];
        $this->assertSame([$writers[0], User::query()->find($writers[0])->name], [$first['handed_to']['staff_id'], $first['handed_to']['staff_name']]);
        $this->assertContains($first['handed_to']['project_id'], $done['project_ids']);
        $this->assertSame([], $shown()->whereNull('task_id')->whereNotNull('handed_to')->all());
        $moved = SeoProject::query()->create(['name' => 'Chuyển người', 'user_id' => $writers[1], 'month' => now()->startOfMonth()->toDateString(), 'status' => SeoProject::STATUS_MANUAL]);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $first['task_id'])->update(['project_id' => $moved->id]);
        $this->assertSame($writers[1], $shown()[$view['items'][0]['key']]['handed_to']['staff_id']);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $first['task_id'])->update(['project_id' => $first['handed_to']['project_id']]);

        // The Owner of another account reaches neither the plan nor the session, also with the right references.
        $this->flushSession();
        $this->actingAs($other);
        foreach ([$get('planning/plan-show', ['plan_ref' => $view['items'][0]['plan_ref']]), $get('planning/session-work-plan', ['session_ref' => $ref]),
            $get('planning/session-export', ['session_ref' => $ref]), $post('planning/session-handoff-preview', $part), $post('planning/session-cancel', ['session_ref' => $ref]),
            $post('content-plans/exclude', ['plan_ref' => $view['items'][0]['plan_ref'], 'site_id' => 990, 'refs' => [$first['ref']]])] as $n => $answer) {
            $this->assertGreaterThanOrEqual(400, $answer->getStatusCode(), 'call '.$n);
            $this->assertLessThan(500, $answer->getStatusCode(), 'call '.$n);
        }
        $get('planning/session-board', ['session_ref' => $ref])->assertOk()->assertJsonPath('phase', 'none')->assertJsonPath('session', null);
        $this->flushSession();
        $this->actingAs($manager->fresh());

        // The articles left after a part was handed over stay open: reject, restore, edit, new Agent Idea. A handed-over one is closed.
        $this->planClosingSchema();
        $rest = $get('planning/session-work-plan', ['session_ref' => $ref])->assertOk()->json('items');
        [$site, $item] = explode(':', $rest[0]['key'], 2);
        $child = \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->where('plan_ref', $rest[0]['plan_ref'])->firstOrFail();
        $child->forceFill(['status' => 'publishing'])->save();
        $at = ['plan_ref' => $rest[0]['plan_ref'], 'site_id' => (int) $site];
        $post('content-plans/exclude', $at + ['refs' => [$item]])->assertOk()->assertJsonPath('changed', 1);
        $post('content-plans/include', $at + ['refs' => [$item]])->assertOk()->assertJsonPath('changed', 1);
        $post('content-plans/edit', $at + ['ref' => $item, 'fields' => ['instruction' => 'Thêm bảng giá']])->assertOk();
        $this->assertSame(200, app(\Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService::class)->saveIdeas($child->fresh(), [['ref' => $item, 'title' => 'Idea mới của Agent']], true, [], (int) $site)['status']);
        [$handedSite, $handedItem] = explode(':', $view['items'][0]['key'], 2);
        $handed = ['plan_ref' => $view['items'][0]['plan_ref'], 'site_id' => (int) $handedSite];
        $post('content-plans/edit', $handed + ['ref' => $handedItem, 'fields' => ['title' => 'Đổi sau khi giao']])->assertStatus(409)->assertJsonPath('error.code', 'item_not_editable');
        $post('content-plans/exclude', $handed + ['refs' => [$handedItem]])->assertOk()->assertJsonPath('changed', 0);
        $child->forceFill(['publish_started_at' => now()])->save(); // a running Step 3 Publish still locks the list
        $post('content-plans/exclude', $at + ['refs' => [$item]])->assertStatus(409);
        $child->forceFill(['publish_started_at' => null])->save();

        // A replacement plans with what the running plan still holds, so it is not reported as over capacity.
        $held = (int) $native['capacity']['reserved_for_sessions'];
        $this->assertGreaterThan(0, $held);
        $next = $post('planning/session-start', ['duration_months' => 1])->assertOk()->json();
        $this->assertNotSame($ref, $next['session']['session_ref']);
        $this->assertSame(0, $next['capacity']['reserved_for_sessions']);
        $this->assertSame($native['capacity']['remaining'], $next['summary']['target']);
        $post('planning/session-cancel', ['session_ref' => $next['session']['session_ref']])->assertOk();
        $back = $get('planning/session-board')->assertOk()->json();
        $this->assertSame([$ref, $held], [$back['session']['session_ref'], $back['capacity']['reserved_for_sessions']]);
    }

    /** A keyword Web already gave to a writer is not handed over again, and says so. */
    public function test_keyword_with_a_live_web_task_is_left_out_and_cancelling_frees_it(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $item = $plan['items'][0];
        $project = SeoProject::query()->create(['name' => 'Web', 'user_id' => $writers[0], 'site_id' => $item['site_id'], 'month' => now()->startOfMonth()->toDateString(), 'status' => SeoProject::STATUS_MANUAL, 'kind' => SeoProject::KIND_MONTHLY, 'total_tasks' => 1]);
        $web = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()->create(['project_id' => (int) $project->id, 'site_id' => $item['site_id'], 'type' => 'create',
            'source_content' => mb_strtoupper($item['keyword']), 'target_date' => now()->toDateString(), 'status' => 'pending']);

        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $plan['approval']['hash']);
            $this->fail('The reviewed plan has a keyword Web is already writing.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('WORK_PLAN_CHANGED', $e->getMessage());
        }
        $now = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertNotContains($item['key'], array_column($now['items'], 'key'));
        $this->assertSame([$item['key']], collect($now['exceptions'])->firstWhere('key', 'open_task:items')['items']);
        $this->assertSame($now['totals']['planned'], $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $now['approval']['hash'])['assigned']);
        $this->assertNull(SeoContentPlanItem::query()->where('site_id', $item['site_id'])->where('object_id', (int) explode(':', $item['ref'])[1])->value('task_id'), 'kept in the plan, not lost');

        $web->forceFill(['status' => 'cancelled'])->save();
        $this->assertContains($item['key'], array_column($auto->workPlan($ownerId, $this->sites, $ref)['items'], 'key'));
    }

    /**
     * The first December lot (25/12): 14 keywords and 6 articles were handed over through standalone plans. Even if the
     * same topics are back in the month plan, no later part and no month deploy may hand them over again.
     */
    public function test_articles_handed_over_outside_the_month_plan_are_never_handed_over_again(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        foreach ($writers as $w) {
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)->setUserOverride($w, 30);
        }
        $this->settingsMix($ownerId, 70);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 70], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $items = collect($auto->workPlan($ownerId, $this->sites, $ref)['items'])->where('status', 'planned');
        $lot = $items->where('kind', 'new')->take(14)->concat($items->where('kind', 'rewrite')->take(6))->values();
        $this->assertCount(20, $lot);
        $project = SeoProject::query()->create(['name' => 'Lot 25/12', 'user_id' => $writers[0], 'month' => now()->startOfMonth()->toDateString(), 'status' => SeoProject::STATUS_MANUAL, 'kind' => SeoProject::KIND_MONTHLY, 'total_tasks' => 20]);
        foreach ($lot as $n => $i) {
            $article = $i['kind'] === 'rewrite' ? (int) explode(':', $i['ref'])[1] : null;
            \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()->create(['project_id' => (int) $project->id, 'site_id' => $i['site_id'], 'type' => $article ? 'rewrite' : 'create', 'article_id' => $article,
                'keyword' => $i['keyword'], 'source_content' => $i['keyword'] ?: $i['title'], 'source_key' => 'planning_v2:'.(900000 + $n), 'target_date' => now()->toDateString(), 'status' => $n % 2 ? 'pending' : 'reviewing']);
        }

        $view = $auto->handoffPreview($ownerId, $this->sites, $ref, now()->format('Y-m'), ['site_ids' => $this->sites]);
        $this->assertNotSame([], $view['items']);
        $this->assertSame([], array_values(array_intersect($lot->pluck('key')->all(), array_column($view['items'], 'key'))));
        $done = $auto->handoff($ownerId, $this->sites, $ref, now()->format('Y-m'), ['site_ids' => $this->sites], $view['hash'], $ownerId);
        $tasks = DB::connection('omi_seo_ai')->table('seo_project_tasks')->get();
        $this->assertCount(20 + $done['assigned'], $tasks);
        $this->assertSame([], $tasks->whereNotNull('article_id')->countBy('article_id')->filter(static fn (int $c): bool => $c > 1)->all());
        $this->assertSame([], $tasks->where('type', 'create')->countBy(static fn (object $t): string => $t->site_id.'|'.mb_strtolower((string) ($t->keyword ?: $t->source_content)))->filter(static fn (int $c): bool => $c > 1)->all());
    }

    /** Owner decision 26/12: the lot of 25/12 counts towards the month target; projects, tasks and KPI stay as they are. */
    public function test_a_plan_replaced_while_the_hand_over_waits_for_its_lock_gives_out_nothing(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $month = now()->format('Y-m');
        $selection = ['site_ids' => $this->sites];
        $view = $auto->handoffPreview($ownerId, $this->sites, $ref, $month, $selection);
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertNotSame([], $view['items']);

        // Another Manager replaces the plan after the first status check, before this call gets the row.
        $db = DB::connection('omi_seo_ai');
        $armed = false;
        $db->beforeExecuting(static function (string $sql, array $b, $c) use (&$armed, $ref): void {
            if ($armed && $c->transactionLevel() > 0 && preg_match('/^select \* from ["`]seo_planning_sessions["`] where ["`]id["`] = /', $sql) === 1) {
                $armed = false;
                $c->table('seo_planning_sessions')->where('session_ref', $ref)->update(['status' => 'superseded']);
            }
        });
        $calls = [
            'handoff' => fn () => $auto->handoff($ownerId, $this->sites, $ref, $month, $selection, $view['hash'], $ownerId),
            'deployMonth' => fn () => $auto->deployMonth($ownerId, $this->sites, $ref, $month, $ownerId, $plan['approval']['hash']),
        ];
        foreach ($calls as $name => $call) {
            $armed = true;
            try {
                $call();
                $answer = 'handed over';
            } catch (\RuntimeException $e) {
                $answer = strtok($e->getMessage(), ':');
            }
            $this->assertFalse($armed, $name.': the plan was replaced at the lock');
            $this->assertSame([$name, 'PLAN_NOT_APPROVED', 0], [$name, $answer, $db->table('seo_project_tasks')->count()]);
        }

        // The refused calls left nothing behind: a plan still approved is handed over as before, and a repeat is the same batch.
        $done = $auto->handoff($ownerId, $this->sites, $ref, $month, $selection, $view['hash'], $ownerId);
        $this->assertSame(count($view['items']), $done['assigned']);
        $this->assertTrue($auto->handoff($ownerId, $this->sites, $ref, $month, $selection, $view['hash'], $ownerId)['replayed']);
    }

    /**
     * 01/2027 pilot (30/12): two rewrites were handed over and written, so two pages went back to draft and the rest of
     * the month was refused as stale. The published count is not a reason to refuse; changed research still is.
     */
    public function test_writing_part_of_the_month_does_not_block_the_rest(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $strategy = 2;
        $this->app->instance(PlanningAgentContextService::class, app(PlanningAgentContextService::class)->withSources(function (int $siteId) use (&$strategy): array {
            $base = $this->prepareSources($siteId);
            $base['strategy']['version'] = $strategy;

            return $base;
        }));
        $db = DB::connection('omi_seo_ai');
        $status = static fn (int $id, int $site, string $to) => $db->table('articles')->updateOrInsert(['id' => $id], ['site_id' => $site, 'title' => 'Bài '.$id, 'status' => $to]);
        foreach ($this->sites as $site) {
            foreach (range(501, 540) as $n) {
                $status($site * 1000 + $n, $site, 'publish');
            }
        }
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $month = now()->format('Y-m');
        $give = function (array $sites) use ($auto, $ownerId, $ref, $month): array {
            $view = $auto->handoffPreview($ownerId, $this->sites, $ref, $month, ['site_ids' => $sites]);

            return $auto->handoff($ownerId, $this->sites, $ref, $month, ['site_ids' => $sites], $view['hash'], $ownerId);
        };
        $refused = function (array $sites) use ($give): string {
            try {
                $give($sites);
            } catch (\RuntimeException $e) {
                return (string) strtok($e->getMessage(), ':');
            }

            return 'handed over';
        };
        // As analysed before the basis was kept.
        $legacy = function () use ($db): void {
            foreach ($db->table('seo_planning_session_revisions')->get() as $row) {
                $p = json_decode((string) $row->agent_proposal, true);
                unset($p['context_basis_ref']);
                $db->table('seo_planning_session_revisions')->where('id', $row->id)->update(['agent_proposal' => $p === null ? null : json_encode($p)]);
            }
            foreach ($db->table('seo_planning_sessions')->get() as $row) {
                $m = json_decode((string) $row->meta, true);
                unset($m['context_basis_ref']);
                $db->table('seo_planning_sessions')->where('id', $row->id)->update(['meta' => json_encode($m)]);
            }
        };
        $first = $give([$this->sites[0]]);
        $rewrites = $db->table('seo_project_tasks')->where('type', 'rewrite')->pluck('article_id')->all();
        $this->assertNotSame([], $rewrites);
        $db->table('articles')->whereIn('id', $rewrites)->update(['status' => 'draft']);

        $legacy();
        $status(990001, $this->sites[1], 'publish');
        $this->assertSame('AGENT_CONTEXT_STALE', $refused([$this->sites[1]]), 'an old plan still sees a change it did not make');
        $db->table('articles')->where('id', 990001)->delete();
        $this->assertGreaterThan(0, $give([$this->sites[1]])['assigned'], 'an old plan knows its own rewrites');

        $status(990002, $this->sites[2], 'publish');
        $this->assertGreaterThan(0, $give([$this->sites[2]])['assigned'], 'daily publishing does not block the plan');
        $strategy = 3;
        $this->assertSame('AGENT_CONTEXT_STALE', $refused([$this->sites[3]]), 'a changed strategy does');
        $this->assertGreaterThan(0, $first['assigned']);
    }

    /** Decision 29/12: what a finished month did not hand over goes into the next plan, never into the old one. */
    public function test_a_finished_month_hands_over_nothing_more_and_keeps_what_it_already_gave(): void
    {
        $tz = app(PlanningAutomationService::class)->timezone();
        $lastMinute = \Carbon\Carbon::parse('2026-11-30 23:58:00', $tz);
        $nextMonth = \Carbon\Carbon::parse('2026-12-01 00:00:00', $tz);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30 12:00:00', $tz));
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $month = '2026-11';
        $db = DB::connection('omi_seo_ai');
        $site = static fn (int $id): array => ['site_ids' => [$id]];

        // The last minute of the month, business time, still hands over.
        $this->travelTo($lastMinute);
        $first = $auto->handoffPreview($ownerId, $this->sites, $ref, $month, $site($this->sites[0]));
        $done = $auto->handoff($ownerId, $this->sites, $ref, $month, $site($this->sites[0]), $first['hash'], $ownerId);
        $this->assertGreaterThan(0, $done['assigned']);
        $rest = $auto->handoffPreview($ownerId, $this->sites, $ref, $month, $site($this->sites[1]));
        $this->assertNotSame([], $rest['items']);
        $this->assertSame([], $rest['blockers']);
        $hash = (string) $auto->workPlan($ownerId, $this->sites, $ref, $month)['approval']['hash'];
        $state = static fn (): array => [
            $db->table('seo_project_tasks')->orderBy('id')->get()->toArray(), $db->table('seo_projects')->orderBy('id')->get()->toArray(),
            $db->table('seo_content_plan_items')->orderBy('id')->get()->toArray(), $db->table('seo_planning_sessions')->orderBy('id')->get()->toArray(),
        ];
        $before = $state();
        $calls = [
            'handoff' => fn () => $auto->handoff($ownerId, $this->sites, $ref, $month, $site($this->sites[1]), $rest['hash'], $ownerId),
            'deployMonth' => fn () => $auto->deployMonth($ownerId, $this->sites, $ref, $month, $ownerId, $hash),
        ];
        $answer = static function (callable $call): string {
            try {
                $call();
            } catch (\RuntimeException $e) {
                return (string) strtok($e->getMessage(), ':');
            }

            return 'handed over';
        };

        // Midnight passes while the call waits for the session row: the clock is read after the lock.
        $armed = false;
        $db->beforeExecuting(function (string $sql, array $b, $c) use (&$armed, $nextMonth): void {
            if ($armed && $c->transactionLevel() > 0 && preg_match('/^select \* from ["`]seo_planning_sessions["`] where ["`]id["`] = /', $sql) === 1) {
                $armed = false;
                $this->travelTo($nextMonth);
            }
        });
        foreach ($calls as $name => $call) {
            $this->travelTo($lastMinute);
            $armed = true;
            $this->assertSame([$name, 'PLAN_MONTH_PAST', false], [$name, $answer($call), $armed]);
        }

        // The month is over from its first call on, and the preview says so.
        foreach ($calls as $name => $call) {
            $this->assertSame([$name, 'PLAN_MONTH_PAST'], [$name, $answer($call)]);
        }
        $this->assertContains('month_past', array_column($auto->handoffPreview($ownerId, $this->sites, $ref, $month, $site($this->sites[1]))['blockers'], 'key'));
        $this->assertEquals($before, $state(), 'no task, project, item or plan changed');

        // A retry after a lost answer still returns the recorded batch and creates nothing.
        $again = $auto->handoff($ownerId, $this->sites, $ref, $month, $site($this->sites[0]), $first['hash'], $ownerId);
        $this->assertTrue($again['replayed']);
        $this->assertSame($done['task_ids'], $again['task_ids']);
        $this->assertEquals($before, $state());
    }

    /** Directive 30/12: the Owner plans, approves and hands over a month ahead; the running month is not touched. */
    public function test_a_month_ahead_is_planned_and_handed_over_beside_the_running_month(): void
    {
        $tz = app(PlanningAutomationService::class)->timezone();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 12:00:00', $tz));
        [$ownerId, $auto, $ref, $id, $rest] = $this->partlyHandedOverPlan();
        $db = DB::connection('omi_seo_ai');
        $run = function (string $sessionRef) use ($auto, $ownerId): void {
            $auto->advance($ownerId, $this->sites, $sessionRef, $ownerId);
            $auto->storeAgentResult($ownerId, $this->sites, $sessionRef, $this->tracedProposal($auto, $ownerId, $sessionRef, [20, 20, 15, 15, 15, 15], [], 'run_'.$sessionRef), $ownerId, 'test-provider');
            $auto->approvePlan($ownerId, $this->sites, $sessionRef, $ownerId);
            $this->approveIdeas();
        };

        foreach (['2026-11' => 'đã kết thúc', '2027-13' => 'YYYY-MM', '2027-07' => 'tối đa'] as $bad => $why) {
            try {
                $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'start_month' => $bad], $ownerId);
                $this->fail($bad.' must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }

        $work = $this->producedWork($id);
        // Other keywords than the running month still holds.
        $auto->setCandidateProvider(static fn (int $siteId, string $kind): array => array_map(static fn (int $i): array => $kind === 'rewrite'
            ? ['object_type' => 'article', 'object_id' => $siteId * 1000 + 700 + $i, 'title' => 'Bài tháng sau '.$siteId.' '.$i]
            : ['object_type' => 'keyword', 'object_id' => $siteId * 1000 + 200 + $i, 'phrase' => 'tháng sau '.$siteId.' '.$i, 'content_type' => 'article'], range(1, 40)));
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'start_month' => '2027-01'], $ownerId);
        $next = $board['session']['session_ref'];
        $this->assertFalse($board['reused']);
        $this->assertSame(['2027-01', '2027-01', '2027-01'], [$board['session']['period_start'], $board['session']['period_end'], $board['capacity']['month']]);
        $this->assertSame([0, 20], [$board['capacity']['used'], $board['summary']['target']], 'the staff is free next month, whatever this month took');
        $this->assertSame([$next, $ref], array_column($board['open_sessions'], 'session_ref'));
        $run($next);

        $this->assertSame('approved', $db->table('seo_planning_sessions')->where('id', $id)->value('status'), 'approving January replaces nothing in December');
        $this->assertGreaterThan(0, $this->heldKeys($id));
        $now = $this->producedWork($id);
        $now['ideas'] = array_slice($now['ideas'], 0, count($work['ideas'])); // the rest are January's
        $this->assertEquals($work, $now);

        $plan = $auto->workPlan($ownerId, $this->sites, $next);
        $this->assertSame(['2027-01', '2027-01'], [$plan['month'], substr((string) $plan['workdays']['first'], 0, 7)]);
        $view = $auto->handoffPreview($ownerId, $this->sites, $next, '2027-01', $rest);
        $this->assertSame([], $view['blockers']);
        $done = $auto->handoff($ownerId, $this->sites, $next, '2027-01', $rest, $view['hash'], $ownerId);
        $this->assertGreaterThan(0, $done['assigned']);
        $tasks = $db->table('seo_project_tasks as t')->join('seo_projects as p', 'p.id', '=', 't.project_id')->whereIn('t.id', $done['task_ids'])->get(['p.month', 'p.user_id', 't.planning_month']);
        $this->assertSame([['2027-01-01', $rest['staff_ids'][0], '2027-01-01']], $tasks->map(static fn ($t): array => [substr((string) $t->month, 0, 10), (int) $t->user_id, substr((string) $t->planning_month, 0, 10)])->unique()->values()->all());
        $this->assertSame(['2027-01'], $db->table('seo_planning_execution_records')->whereIn('task_id', $done['task_ids'])->distinct()->pluck('month')->all());
        $this->assertSame($done['assigned'], $auto->schedule($ownerId, $this->sites, '2027-01')['assigned']);
        $this->assertSame([$ref, $next], [$auto->schedule($ownerId, $this->sites, '2026-12')['session_ref'], $auto->schedule($ownerId, $this->sites, '2027-01')['session_ref']]);

        // December goes on by itself, and is still closed once it is over.
        $this->assertSame('2026-12', $auto->board($ownerId, $this->sites, $ref)['capacity']['month']);
        $dec = $auto->handoffPreview($ownerId, $this->sites, $ref, '2026-12', $rest);
        $this->assertSame([], $dec['blockers']);
        $this->assertNotSame([], $dec['items']);
        $this->travelTo(\Carbon\Carbon::parse('2027-01-02 09:00:00', $tz));
        $this->assertContains('month_past', array_column($auto->handoffPreview($ownerId, $this->sites, $ref, '2026-12', $rest)['blockers'], 'key'));
        $this->assertSame([$next], array_column($auto->board($ownerId, $this->sites)['open_sessions'], 'session_ref'));
    }

    public function test_later_months_of_a_plan_made_ahead_stay_a_schedule(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 12:00:00', app(PlanningAutomationService::class)->timezone()));
        [$ownerId, , $auto] = $this->automationFixture();
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 3, 'start_month' => '2027-01'], $ownerId)['session']['session_ref'];
        $this->assertSame('2027-01', $auto->board($ownerId, $this->sites, $ref)['capacity']['month']);
        DB::connection('omi_seo_ai')->table('seo_planning_sessions')->update(['status' => 'approved']);
        $this->expectExceptionMessage('Tháng tương lai');
        $auto->handoffPreview($ownerId, $this->sites, $ref, '2027-02', []);
    }

    public function test_counting_a_standalone_lot_lowers_what_the_month_still_needs_and_changes_no_work_or_kpi(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $month = now()->format('Y-m');
        $db = DB::connection('omi_seo_ai');
        $plans = app(PlanningContentService::class);
        $lot = $plans->create($ownerId, $this->sites, ['standalone' => true, 'plan_group' => 'new', 'title' => 'Lô 25/12', 'site_ids' => [$this->sites[0]]], $ownerId);
        foreach ([777001, 777002, 777003] as $id) {
            $plans->addItems($ownerId, $lot['plan_ref'], $this->sites, [['site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $id, 'proposal' => ['title' => 'Lô '.$id, 'keyword' => 'lô '.$id]]], $ownerId);
            $plans->approveItem($ownerId, $lot['plan_ref'], $this->sites, 'keyword:'.$id, $ownerId);
        }
        $this->assertSame(3, $auto->deployStandalone($ownerId, $this->sites, $lot['plan_ref'], $ownerId)['assigned']);
        $this->assertSame(0, SeoContentPlanItem::query()->whereIn('object_id', [777001, 777002, 777003])->whereNotNull('reservation_key')->count(), 'nothing left to hand over: nothing held');

        // Web and Planning read one capacity: personal → saved by the Owner → common default.
        $settings = app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class);
        $planning = app(PlanningCapacityService::class);
        $both = fn (int $id): array => [$settings->capacityForUser($id), array_column($planning->snapshot($ownerId, $month)['writers'], 'capacity', 'id')[$id]];
        $this->assertSame([10, 10], $both($writers[0]), 'personal');
        $settings->clearUserOverride($writers[0]);
        $this->assertSame([0, 0], $both($writers[0]), 'the Owner saved 0 here: only people with a personal number take work');
        $planning->saveOwnerSettings($ownerId, ['new_percent' => 80, 'projects_per_writer_month' => 2], $ownerId);
        $this->assertSame([60, 60], $both($writers[0]));
        $settings->setUserOverride($writers[0], 10);

        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $before = $auto->workPlan($ownerId, $this->sites, $ref);
        $target = $before['mix']['target']['new'];
        $this->assertSame(0, $before['mix']['assigned']['new']);
        $work = static fn (): array => [$db->table('seo_project_tasks')->orderBy('id')->get()->toArray(), $db->table('seo_projects')->orderBy('id')->get()->toArray(), $db->table('seo_planning_execution_records')->orderBy('id')->get()->toArray()];
        $kpi = static fn (): array => app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService::class)->itemBreakdownByUserId($writers, $month);
        [$workBefore, $kpiBefore] = [$work(), $kpi()];

        $count = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCountedPlanService::class);
        $dry = $count->count($ref, $month, [$lot['plan_ref']], $ownerId);
        $this->assertSame([false, 3, 3], [$dry['applied'], $dry['articles_added']['new'], $dry['assigned_after']['new']]);
        $this->assertSame(0, $auto->workPlan($ownerId, $this->sites, $ref)['mix']['assigned']['new'], 'a dry run writes nothing');
        $count->count($ref, $month, [$lot['plan_ref']], $ownerId, true);
        $again = $count->count($ref, $month, [$lot['plan_ref']], $ownerId, true);
        $this->assertSame([[], 0, 3], [$again['plans_added'], $again['articles_added']['new'], $again['assigned_after']['new']], 'counted once');

        $after = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertSame([$target, 3], [$after['mix']['target']['new'], $after['mix']['assigned']['new']]);
        $this->assertSame($target - 3, $auto->reservedForSessions($ownerId, $month));
        $this->assertSame(3, $auto->board($ownerId, $this->sites, $ref)['progress']['assigned']);
        $this->assertSame(3, $auto->historyRows($ownerId, $this->sites)[0]['assigned']);
        $this->assertLessThanOrEqual($target - 3, $after['totals']['planned'] + $after['totals']['unplaced'] + $after['totals']['held']);
        $this->assertEquals($workBefore, $work(), 'tasks, projects and execution records are not touched');
        $this->assertSame($kpiBefore, $kpi());

        try {
            $count->count($ref, now()->addMonths(3)->format('Y-m'), [$lot['plan_ref']], $ownerId, true);
            $this->fail('a month outside the plan');
        } catch (\InvalidArgumentException) {
        }
        $child = SeoContentPlanItem::query()->whereNotNull('plan_id')->where('plan_id', '!=', $db->table('seo_content_plans')->where('plan_ref', $lot['plan_ref'])->value('id'))->value('plan_id');
        $this->expectException(\InvalidArgumentException::class);
        $count->count($ref, $month, [(string) $db->table('seo_content_plans')->where('id', $child)->value('plan_ref')], $ownerId, true);
    }

    /** Two writers × 10 articles: small, real capacity for the automation fixtures. */
    private function automationFixture(): array
    {
        $ownerId = (int) $this->owner->id;
        app(PlanningCapacityService::class)->saveOwnerSettings($ownerId, ['projects_per_writer_month' => 0, 'new_percent' => 75, 'rewrite_percent' => 25], $ownerId);
        $writers = User::query()->whereIn('email', ['writer1-planning@test.local', 'writer2-planning@test.local'])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($writers as $w) {
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)->setUserOverride($w, 10);
        }
        $this->installPrepareGate();
        $this->app->instance(PlanningAgentContextService::class, app(PlanningAgentContextService::class)->withSources(fn (int $siteId): array => $this->prepareSources($siteId)));
        $auto = app(PlanningAutomationService::class);
        $this->app->instance(PlanningAutomationService::class, $auto);
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit): array {
            $rows = [];
            for ($i = 1; $i <= min($limit, 40); $i++) {
                $id = $siteId * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                $rows[] = $kind === 'rewrite'
                    ? ['object_type' => 'article', 'object_id' => $id, 'title' => 'Bài '.$id]
                    : ['object_type' => 'keyword', 'object_id' => $id, 'phrase' => 'từ khóa '.$id, 'content_type' => $i % 2 === 0 ? 'product' : 'article'];
            }

            return $rows;
        });

        return [$ownerId, $writers, $auto];
    }

    /** Active Prepare records of one test website (Website Direction, Master Strategy, Keyword Foundation, approved Market Research). */
    private function prepareSources(int $siteId, array $override = []): array
    {
        return $override + [
            'industry' => null, // none here; the tables of this test do not have it
            'direction' => ['version' => 3, 'direction' => 'Hướng website '.$siteId, 'confirmed_at' => '2026-12-10'],
            'strategy' => ['version' => 2, 'approved_at' => '2026-12-12', 'body' => ['directions' => [['id' => 'd'.$siteId, 'name' => 'Chủ đề '.$siteId, 'audience' => 'văn phòng', 'status' => 'active']]]],
            'foundation' => ['unlocked' => true, 'run_ref' => 'fr_'.$siteId, 'verified_at' => '2026-12-15'],
            'market_research' => ['snapshot_ref' => 'mrs_'.$siteId, 'version' => 1, 'content_hash' => 'h'.$siteId, 'approved_at' => '2026-12-11', 'sections' => []],
        ];
    }

    /**
     * Agent result that honours the Planning Context contract: reads every website through planning_context in one
     * run, then cites only refs those reads returned.
     *
     * @param  list<int>  $insufficient  websites the Agent marks as lacking data
     * @return array<string, mixed>
     */
    private function tracedProposal(PlanningAutomationService $auto, int $ownerId, string $ref, array $weights, array $childPlans = [], string $runId = 'run_plan', array $insufficient = []): array
    {
        $context = $auto->agentContext($ownerId, $this->sites, $ref)['context_ref'];
        $cites = [];
        foreach ($this->sites as $siteId) {
            $cites[$siteId] = $auto->readContext($ownerId, $this->sites, $ref, $siteId, 'từ khóa', $runId)['cite'];
        }
        $p = $this->agentProposal($weights, $childPlans);
        foreach ($p['sites'] as &$row) {
            $c = $cites[$row['site_id']];
            if (in_array($row['site_id'], $insufficient, true)) {
                $row['decision'] = 'insufficient';
                $row['missing'] = ['keyword_foundation'];

                continue;
            }
            $row['sources'] = array_values(array_filter([$c['website_direction'], $c['master_strategy'], $c['master_strategy_directions'][0] ?? null, $c['keyword_foundation'], $c['market_research'], $c['gsc'] ?? null]));
        }
        unset($row);
        $p['assessment']['growing_site_ids'] = array_values(array_filter($p['assessment']['growing_site_ids'], static fn (int $id): bool => ($cites[$id]['gsc'] ?? null) !== null));
        foreach ($p['child_plans'] as &$plan) {
            foreach ($plan['sites'] as &$s) {
                $c = $cites[$s['site_id']];
                $s['topic_refs'] = array_values(array_filter(array_merge([$c['master_strategy_directions'][0] ?? null], array_filter($c['inventory'], static fn (string $r): bool => ! str_ends_with($r, ':none')))));
            }
            unset($s);
        }
        unset($plan);

        return ['context_ref' => $context, 'run_id' => $runId] + $p;
    }

    /** @return array<string, mixed> */
    private function agentProposal(array $weights, array $childPlans = []): array
    {
        $sites = [];
        foreach ($this->sites as $i => $siteId) {
            $sites[] = ['site_id' => $siteId, 'weight' => $weights[$i], 'direction' => 'Giữ nhịp', 'reason' => 'Lý do '.$i];
        }

        return [
            'summary' => 'Cụm ổn định, cần mở rộng chủ đề.',
            'assessment' => ['strengths' => ['A'], 'weaknesses' => ['B'], 'growing_site_ids' => [$this->sites[0]], 'declining_site_ids' => [999999], 'opportunities' => ['C'], 'risks' => ['Dữ liệu GSC chưa đủ']],
            'strategy' => ['cluster' => 'Tăng độ phủ', 'short_term' => 'NEW', 'medium_term' => 'REWRITE', 'long_term' => 'Duy trì', 'reasoning' => 'Theo dữ liệu'],
            'sites' => $sites,
            'child_plans' => $childPlans,
        ];
    }

    public function test_automation_session_starts_today_with_ratio_and_one_active_session(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(9, 0));
        $this->settingsMix($ownerId, 100);
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 3, 'new_percent' => 100], $ownerId);
        $this->assertSame('analyzing', $board['phase']);
        $this->assertSame('2026-12-17', $board['session']['start_date']);
        $this->assertSame(['2026-12', '2027-02'], [$board['session']['period_start'], $board['session']['period_end']]);
        $this->assertSame(100, $board['session']['new_percent']);
        $this->assertSame(0, $board['summary']['rewrite']);
        $this->assertSame(3, $board['session']['duration_months']);
        $again = $auto->start($ownerId, $this->sites, ['duration_months' => 1], $ownerId);
        $this->assertTrue($again['reused']);
        $this->assertSame($board['session']['session_ref'], $again['session']['session_ref']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_planning_sessions')->count());
        try {
            $auto->start($ownerId, $this->sites, ['duration_months' => 2], $ownerId);
        } catch (\InvalidArgumentException) {
            // Reused session wins before duration validation; a fresh Owner must still get the validation.
        }
        DB::connection('omi_seo_ai')->table('seo_planning_sessions')->update(['status' => 'cancelled']);
        $this->expectException(\InvalidArgumentException::class);
        $auto->start($ownerId, $this->sites, ['duration_months' => 2], $ownerId);
    }

    public function test_automation_workflow_agent_child_plans_adjust_and_deploy_twice_without_duplicates(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 75);
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 75], $ownerId);
        $ref = $board['session']['session_ref'];
        $this->assertSame(20, $board['summary']['target'], 'plans only remaining capacity: 2 writers × 10');

        $board = $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $steps = collect($board['workflow']['steps'])->keyBy('key');
        $this->assertSame('attention', $steps['gsc_sync']['status'], 'GSC not connected: explained, analysis continues');
        $this->assertSame('done', $steps['snapshot']['status']);
        $this->assertSame('waiting', $steps['analysis']['status']);
        $this->assertTrue($board['workflow']['needs_agent']);
        $this->assertSame('pending', $steps['child_plans']['status']);
        $this->assertSame(0, \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->count(), 'no plan before a valid Agent result');

        // Bad Agent output: one website takes everything.
        try {
            $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [100, 0, 0, 0, 0, 0]), $ownerId);
            $this->fail('A single site above 70% must be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('70%', $e->getMessage());
        }
        $this->assertTrue($auto->board($ownerId, $this->sites, $ref)['workflow']['needs_agent']);

        $board = $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [40, 20, 10, 10, 10, 10], [
            ['group' => 'new', 'title' => 'Cụm A', 'goal' => 'Mở rộng', 'topics' => ['balo'], 'sites' => [['site_id' => $this->sites[0], 'count' => 3, 'product_count' => 3], ['site_id' => $this->sites[1], 'count' => 2, 'product_count' => 0]], 'mix_reason' => 'Nhu cầu mẫu balo', 'reason' => 'GSC'],
            ['group' => 'new', 'title' => 'Cụm B', 'goal' => 'Mở rộng', 'topics' => ['túi'], 'sites' => [['site_id' => $this->sites[0], 'count' => 3, 'product_count' => 0]], 'reason' => 'GSC'],
        ]), $ownerId, 'test-provider');
        // The Agent's mix becomes the type of each new item; the owner changes nothing by hand.
        $mixed = $board['child_plans']['new'][0];
        $this->assertSame([$mixed['site_counts'][$this->sites[0]], 'Nhu cầu mẫu balo'], [$mixed['products'], $mixed['mix_reason']]);
        $typed = SeoContentPlanItem::query()->where('kind', 'new')->get()->groupBy(static fn (SeoContentPlanItem $i): string => (string) $i->proposal['content_type'])->map->count();
        $this->assertSame([$mixed['products'], $board['summary']['new'] - $mixed['products']], [$typed['product'], $typed['article']]);
        $this->assertSame('review', $board['phase']);
        $this->assertFalse($board['workflow']['needs_agent']);
        $this->assertSame([], $board['assessment']['growing_site_ids'], 'no GSC ref in this fixture: no trend claim');
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($board['allocation_rows'], 'weight')), 0.01);
        $this->assertSame(20, array_sum(array_column($board['allocation_rows'], 'total')));
        $this->assertSame($board['summary']['new'], array_sum(array_column($board['allocation_rows'], 'new')));
        $this->assertCount(2, $board['child_plans']['new']);
        $this->assertCount(1, $board['child_plans']['rewrite'], 'Agent gave no REWRITE plan: one default plan for the cluster');
        $childTarget = array_sum(array_column(array_merge($board['child_plans']['new'], $board['child_plans']['rewrite']), 'target'));
        $this->assertSame(20, $childTarget);
        $this->assertSame(20, SeoContentPlanItem::query()->count());

        // Valid result is never requested again; replaying it changes nothing.
        $again = $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [40, 20, 10, 10, 10, 10]), $ownerId);
        $this->assertTrue($again['already_valid'] ?? false);
        $this->assertSame(20, SeoContentPlanItem::query()->count());
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'review never assigns work');

        // Owner adjusts: new revision, plans regenerated, old snapshot kept.
        $revBefore = $board['session']['revision'];
        // Owner changes the mix in Settings first; adjust then follows Settings.
        $this->settingsMix($ownerId, 100);
        $adjusted = $auto->adjust($ownerId, $this->sites, $ref, ['weights' => array_combine($this->sites, [30, 30, 10, 10, 10, 10]), 'new_percent' => 100], $ownerId);
        try {
            $auto->adjust($ownerId, $this->sites, $ref, ['weights' => array_combine($this->sites, [30, 30, 10, 10, 10, 10]), 'new_percent' => 60], $ownerId);
            $this->fail('A mix different from Settings must be refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Settings', $e->getMessage());
        }
        $this->assertSame($revBefore + 1, $adjusted['session']['revision']);
        $this->assertSame('review', $adjusted['phase']);
        $this->assertSame(0, $adjusted['summary']['rewrite']);
        $this->assertSame([], $adjusted['child_plans']['rewrite'], 'REWRITE 0% → no empty plan');
        $this->assertSame(20, SeoContentPlanItem::query()->count(), 'old revision candidates released, no duplicates');
        $snapshots = DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')->whereNotNull('gsc_snapshot')->count();
        $this->assertGreaterThanOrEqual(3, $snapshots, 'every revision keeps its snapshot');
        try {
            $auto->adjust($ownerId, $this->sites, $ref, ['weights' => array_combine($this->sites, [50, 30, 10, 10, 10, 10])], $ownerId);
            $this->fail('Weights must add up to 100.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('100%', $e->getMessage());
        }

        try {
            $auto->deploy($ownerId, $this->sites, $ref, $ownerId);
            $this->fail('Approve and assign never happen in one call.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('PLAN_NOT_APPROVED', $e->getMessage());
        }
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count());
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'approval assigns nothing');
        try {
            $auto->deploy($ownerId, $this->sites, $ref, $ownerId);
            $this->fail('A month is assigned only from the Work Plan the Owner reviewed.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('WORK_PLAN_NOT_APPROVED', $e->getMessage());
        }
        $hash = $auto->workPlan($ownerId, $this->sites, $ref)['approval']['hash'];
        $deployed = $auto->deploy($ownerId, $this->sites, $ref, $ownerId, $hash);
        $this->assertSame('deploying', $deployed['phase']);
        $this->assertSame(20, $deployed['deployment']['assigned']);
        $tasks = DB::connection('omi_seo_ai')->table('seo_project_tasks')->count();
        $this->assertSame(20, $tasks);
        $perWriter = DB::connection('omi_seo_ai')->table('seo_project_tasks as t')->join('seo_projects as p', 'p.id', '=', 't.project_id')->selectRaw('p.user_id, COUNT(*) n')->groupBy('p.user_id')->pluck('n', 'user_id')->all();
        foreach ($writers as $w) {
            $this->assertLessThanOrEqual(10, (int) ($perWriter[$w] ?? 0), 'never above a writer capacity');
        }
        foreach (SeoProject::query()->get() as $project) {
            $this->assertLessThanOrEqual(30, $project->tasks()->count());
            $this->assertNotSame(SeoProject::STATUS_DRAFT, $project->status);
        }
        $projectCount = SeoProject::query()->count();
        $twice = $auto->deploy($ownerId, $this->sites, $ref, $ownerId, $hash);
        $this->assertSame(0, $twice['deployment']['assigned']);
        $this->assertSame(20, $twice['deployment']['already_assigned']);
        $this->assertSame($tasks, DB::connection('omi_seo_ai')->table('seo_project_tasks')->count());
        $this->assertSame($projectCount, SeoProject::query()->count());
        $topUp = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId);
        $this->assertSame(0, $topUp['assigned'], 'top-up finds nothing new to assign');
        $this->assertSame($tasks, DB::connection('omi_seo_ai')->table('seo_project_tasks')->count());
        $this->assertSame(20, $twice['progress']['target']);
        $this->assertSame(20, $twice['progress']['assigned']);
        $this->assertSame(0, $twice['progress']['completed']);
        $this->assertSame(0.0, (float) $twice['progress']['percent']);

        $life = $auto->lifecycle($ownerId, $this->sites);
        $this->assertSame('deploying', $life['phase']);
        $this->assertSame('Xem tiến độ triển khai', $life['cta']['label']);
        $schedule = $auto->schedule($ownerId, $this->sites, now()->format('Y-m'));
        $this->assertSame(20, $schedule['assigned']);
        $this->assertSame(0, $schedule['planned']);
        $this->assertSame(0, $schedule['remaining']);
        $future = $auto->schedule($ownerId, $this->sites, now()->addMonth()->format('Y-m'));
        $this->assertTrue($future['is_future']);
        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->addMonth()->format('Y-m'), $ownerId);
            $this->fail('Future months are schedule only.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Tháng tương lai', $e->getMessage());
        }
    }

    public function test_a_search_two_websites_share_goes_to_the_one_whose_strategy_covers_it(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit): array {
            $rows = [];
            for ($i = 1; $i <= min($limit, 40); $i++) {
                $id = $siteId * 1000 + $i;
                $first = $i === 1 && in_array($siteId, [$this->sites[0], $this->sites[1]], true);
                $rows[] = [
                    'object_type' => 'keyword', 'object_id' => $id,
                    'phrase' => $first ? ($siteId === $this->sites[0] ? 'xưởng may túi canvas' : 'công ty may túi vải canvas giá rẻ') : 'từ khóa '.$id,
                    'score' => 50 - $i, 'signals' => ['in_strategy' => $siteId === $this->sites[1]],
                ];
            }

            return $rows;
        });
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [40, 20, 10, 10, 10, 10]), $ownerId, 'test-provider');
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);

        $canvas = array_values(array_filter($plan['items'], static fn (array $i): bool => str_contains((string) $i['keyword'], 'canvas')));
        $this->assertCount(1, $canvas, 'one article for one search across the cluster');
        $this->assertSame($this->sites[1], $canvas[0]['site_id']);
        $this->assertSame(20, $plan['totals']['items'], 'the other website fills its share with its own keywords');
    }

    public function test_work_plan_draft_approve_without_assignment_and_cross_site_duplicate_decision(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        // Site 0 and site 1 both propose "balo laptop chống nước" (with and without diacritics).
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit): array {
            $rows = [];
            for ($i = 1; $i <= min($limit, 40); $i++) {
                $id = $siteId * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                $phrase = $i === 1 && in_array($siteId, [$this->sites[0], $this->sites[1]], true)
                    ? ($siteId === $this->sites[0] ? 'Balo laptop chống nước' : 'balo laptop chong nuoc')
                    : 'từ khóa '.$id;
                $rows[] = $kind === 'rewrite'
                    ? ['object_type' => 'article', 'object_id' => $id, 'title' => 'Bài '.$id, 'seo_score' => 40 + $i]
                    : ['object_type' => 'keyword', 'object_id' => $id, 'phrase' => $phrase, 'search_volume' => $siteId === $this->sites[1] && $i === 1 ? 2000 : 100 + $i];
            }

            return $rows;
        });
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $board = $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [40, 20, 10, 10, 10, 10]), $ownerId, 'test-provider');
        $this->assertSame('review', $board['phase']);

        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertTrue($plan['draft']);
        $this->assertFalse($plan['assigns_staff']);
        $this->assertSame(20, $plan['totals']['items']);
        $dup = collect($plan['exceptions'])->firstWhere('type', 'cross_site_duplicate');
        $this->assertNotNull($dup, 'same topic on two websites is reported');
        $this->assertSame($this->sites[1].':keyword:'.($this->sites[1] * 1000 + 1), $dup['recommended_keep'], 'higher search volume is a suggestion');
        $this->assertSame('weak', $dup['basis'], 'volume alone is not a basis: Agent or Owner decides');
        $this->assertTrue($dup['decision_required']);
        $this->assertFalse($plan['owner_review']['ready_to_assign']);
        foreach ($plan['items'] as $row) {
            $this->assertContains($row['writer_id'], $writers);
            $this->assertSame($row['writer_id'], $row['staff_id'], 'the employee responsible reviews the Agent draft');
            $this->assertNotNull($row['prepare_due']);
        }
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'reading the draft assigns nothing');

        // Deploy never approves: it refuses an unapproved session.
        try {
            $auto->deploy($ownerId, $this->sites, $ref, $ownerId, $plan['approval']['hash']);
            $this->fail('Deploy must not approve the session.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('PLAN_NOT_APPROVED', $e->getMessage());
        }
        $this->assertSame('draft', (string) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $ref)->value('status'));

        // Owner approves the overall plan only.
        $approved = $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $this->assertTrue($approved['approved_only']);
        $this->assertSame('deploying', $approved['phase']);
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'approval never assigns staff');
        $this->assertSame(0, SeoProject::query()->count());
        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $auto->workPlan($ownerId, $this->sites, $ref)['approval']['hash']);
            $this->fail('Month assignment must wait for the Owner decision.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('WORK_PLAN_EXCEPTIONS_OPEN', $e->getMessage());
        }
        try {
            $auto->decideWorkPlan($ownerId, $this->sites, $ref, null, ['dup:unknown' => 'recommended'], $ownerId);
            $this->fail('Unknown exception keys are refused.');
        } catch (\InvalidArgumentException) {
        }

        $decided = $auto->decideWorkPlan($ownerId, $this->sites, $ref, null, [$dup['key'] => 'recommended'], $ownerId);
        $this->assertTrue($decided['owner_review']['ready_to_assign']);
        $this->assertSame(1, $decided['totals']['held']);
        $draftWriter = [];
        foreach ($decided['items'] as $row) {
            if ($row['status'] === 'planned') {
                $draftWriter[$row['ref']] = $row['writer_id'];
            }
        }

        $result = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $decided['approval']['hash']);
        $this->assertSame(1, $result['held']);
        $this->assertSame(count($draftWriter), $result['assigned']);
        $heldRef = 'keyword:'.($this->sites[0] * 1000 + 1);
        $this->assertNull(SeoContentPlanItem::query()->where('object_type', 'keyword')->where('object_id', $this->sites[0] * 1000 + 1)->value('task_id'), 'held item is not assigned');
        $this->assertArrayNotHasKey($heldRef, $draftWriter);
        foreach (SeoContentPlanItem::query()->whereNotNull('task_id')->get() as $item) {
            $writer = (int) SeoProject::query()->find(DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $item->task_id)->value('project_id'))?->user_id;
            $this->assertSame($draftWriter[$item->ref()], $writer, 'assignment follows the reviewed draft writer');
        }
    }

    public function test_agent_assesses_duplicates_only_from_planning_context_reads_and_owner_keeps_what_lacks_basis(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        app(PlanningCapacityService::class)->saveOwnerSettings($ownerId, ['projects_per_writer_month' => 1, 'new_percent' => 80, 'rewrite_percent' => 20], $ownerId);
        [$a, $b, $c, $d] = [$this->sites[0], $this->sites[1], $this->sites[2], $this->sites[3]];
        $msVersion = 2;
        $kfLockedOnD = false;
        // Prepare outputs per website (active records). Website $d loses its Keyword Foundation after the plan.
        $ctx = app(PlanningAgentContextService::class)->withSources(function (int $siteId) use (&$msVersion, &$kfLockedOnD, $d): array {
            return $this->prepareSources($siteId, [
                'direction' => ['version' => 3, 'direction' => 'Balo chống nước cho dân văn phòng', 'confirmed_at' => '2026-12-10'],
                'strategy' => ['version' => $msVersion, 'approved_at' => '2026-12-12', 'body' => ['directions' => [['id' => 'd'.$siteId, 'name' => 'Balo chống nước', 'audience' => 'văn phòng', 'status' => 'active']]]],
                'foundation' => $siteId === $d && $kfLockedOnD ? ['unlocked' => false] : ['unlocked' => true, 'run_ref' => 'fr_'.$siteId, 'verified_at' => '2026-12-15'],
            ]);
        });
        $this->app->instance(PlanningAgentContextService::class, $ctx);
        $article = DB::connection('omi_seo_ai')->table('articles')->insertGetId(['site_id' => $b, 'title' => 'Balo chống nước cao cấp', 'status' => 'publish', 'created_at' => now(), 'updated_at' => now()]);
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit) use ($a, $b, $c, $d): array {
            $rows = [];
            for ($i = 1; $i <= min($limit, $kind === 'new' ? 12 : 40); $i++) {
                $id = $siteId * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                $phrase = match (true) {
                    $kind === 'new' && $i === 1 && in_array($siteId, [$a, $b], true) => 'Balo chống nước',
                    $kind === 'new' && $i === 2 && in_array($siteId, [$c, $d], true) => 'Túi canvas trơn',
                    default => 'từ khóa riêng '.$id,
                };
                $rows[] = $kind === 'rewrite' ? ['object_type' => 'article', 'object_id' => $id, 'title' => 'Bài '.$id] : ['object_type' => 'keyword', 'object_id' => $id, 'phrase' => $phrase];
            }

            return $rows;
        });
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $context = $auto->agentContext($ownerId, $this->sites, $ref);
        $this->assertSame('planning_context', $context['foundation']['retrieval']['tool']);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $kfLockedOnD = true;
        $context = $auto->agentContext($ownerId, $this->sites, $ref);

        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $dups = collect($plan['exceptions'])->where('type', 'cross_site_duplicate')->keyBy(fn (array $e): string => str_contains($e['message'], 'Balo') ? 'balo' : 'canvas');
        $this->assertCount(2, $dups);
        $dump = getenv('PLANNING_E2E_ASSESS_FIXTURE');
        $fixture = null;
        if (is_string($dump) && $dump !== '') {
            // Real backend responses (synthetic data) for the Electron duplicate-assessment E2E.
            $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
            $wf = app(PlanningWorkflow::class);
            $fixture = ['session_ref' => $ref, 'sites' => $this->sites, 'responses' => [], 'reads' => []];
            foreach ([['bootstrap', []], ['overview', []], ['settings', []], ['catalog', []], ['prepare-readiness', []], ['history-sessions', []],
                ['session-board', []], ['session-board', ['session_ref' => $ref]], ['session-work-plan', ['session_ref' => $ref]], ['session-agent-context', ['session_ref' => $ref]]] as [$action, $input]) {
                $fixture['responses'][$action.($input === [] ? '' : '#ref')] = $wf->handle($action, 'GET', $input, $actor);
            }
        }
        $this->assertTrue($dups['balo']['decision_required'], 'no evidence: open');
        $this->assertTrue($dups['canvas']['decision_required']);

        // Tool read: run id required, website must belong to the session (owner isolation), every read recorded.
        foreach ([[$a, ''], [999999, 'run_t1']] as [$site, $run]) {
            try {
                $auto->readContext($ownerId, $this->sites, $ref, $site, 'Balo chống nước', $run);
                $this->fail('Invalid read must be refused.');
            } catch (\InvalidArgumentException) {
            }
        }
        try {
            $auto->readContext($ownerId + 999, $this->sites, $ref, $a, null, 'run_t1');
            $this->fail('Another owner cannot read this session.');
        } catch (\InvalidArgumentException) {
        }
        // Assessment before any read is not used.
        $early = $auto->assessDuplicates($ownerId, $this->sites, $ref, null, $context['context_ref'], 'run_t0', [
            ['key' => $dups['balo']['key'], 'decision' => 'keep_site:'.$b, 'reason' => 'x', 'basis' => [['ref' => 'wd:'.$b.':3']]],
        ], $ownerId);
        $this->assertSame('context_not_read:site_'.$a, $early['assessment']['rejected'][0]['reason']);

        $readA = $auto->readContext($ownerId, $this->sites, $ref, $a, 'Balo chống nước', 'run_t1');
        $readB = $auto->readContext($ownerId, $this->sites, $ref, $b, 'Balo chống nước', 'run_t1');
        $readC = $auto->readContext($ownerId, $this->sites, $ref, $c, 'Túi canvas trơn', 'run_t1');
        $readD = $auto->readContext($ownerId, $this->sites, $ref, $d, 'Túi canvas trơn', 'run_t1');
        if ($fixture !== null) {
            foreach ([$readA, $readB, $readC, $readD] as $read) {
                $fixture['reads'][(string) $read['site_id']] = $read;
            }
        }
        $this->assertSame($context['context_ref'], $readA['context_ref']);
        $this->assertTrue($readA['prepare_complete']);
        $this->assertFalse($readD['prepare_complete'], 'no Keyword Foundation on '.$d);
        $this->assertSame(['inv:'.$a.':none'], $readA['cite']['inventory']);
        $this->assertSame(['inv:'.$b.':a'.$article], $readB['cite']['inventory'], 'existing article matching the topic');
        $this->assertSame('wd:'.$b.':3', $readB['cite']['website_direction']);
        $this->assertSame('kf:'.$b.':fr_'.$b, $readB['cite']['keyword_foundation']);
        $this->assertContains('ms:'.$b.':2:dir:d'.$b, $readB['cite']['master_strategy_directions']);

        $basisB = [
            ['ref' => 'wd:'.$b.':3', 'note' => 'Website Direction nhắm balo chống nước'],
            ['ref' => 'ms:'.$b.':2:dir:d'.$b, 'note' => 'Hướng MS Balo chống nước'],
            ['ref' => 'kf:'.$b.':fr_'.$b, 'note' => 'KF đã khóa'],
            ['ref' => 'inv:'.$b.':a'.$article, 'note' => 'Đã có bài cùng chủ đề'],
            ['ref' => 'inv:'.$a.':none', 'note' => 'Website kia chưa có bài'],
        ];
        try {
            $auto->assessDuplicates($ownerId, $this->sites, $ref, null, 'ctx_0000000000000000', 'run_t1', [], $ownerId);
            $this->fail('An assessment on another context version is refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('AGENT_CONTEXT_STALE', $e->getMessage());
        }
        $result = $auto->assessDuplicates($ownerId, $this->sites, $ref, null, $context['context_ref'], 'run_t1', [
            // Forged ref (never returned by the tool) and a basis missing sources are rejected.
            ['key' => $dups['balo']['key'], 'decision' => 'keep_site:'.$b, 'reason' => 'forged', 'basis' => [['ref' => 'wd:'.$b.':9'], ...array_slice($basisB, 1)]],
            ['key' => $dups['balo']['key'], 'decision' => 'keep_site:'.$b, 'reason' => 'partial', 'basis' => array_slice($basisB, 0, 2)],
            ['key' => $dups['balo']['key'], 'decision' => 'keep_site:'.$b, 'reason' => $b.' đã có bài và đúng hướng Website Direction / Master Strategy.', 'basis' => $basisB],
            // Prepare incomplete on $d: a website cannot be chosen; the Agent's "insufficient" note is kept for the Owner.
            ['key' => $dups['canvas']['key'], 'decision' => 'keep_site:'.$c, 'reason' => 'x', 'basis' => [['ref' => 'wd:'.$c.':3']]],
            ['key' => $dups['canvas']['key'], 'decision' => 'insufficient', 'reason' => 'Website '.$d.' chưa có Keyword Foundation.'],
            ['key' => 'dup:unknown', 'decision' => 'keep_all', 'reason' => 'x'],
        ], $ownerId);
        if ($fixture !== null) {
            // The response for a clean assessment (what the mock agent posts: keep the website with the article,
            // insufficient where Prepare is incomplete).
            $clean = $auto->assessDuplicates($ownerId, $this->sites, $ref, null, $context['context_ref'], 'run_t1', [
                ['key' => $dups['balo']['key'], 'decision' => 'keep_site:'.$b, 'reason' => $b.' đã có bài cùng chủ đề.', 'basis' => $basisB],
                ['key' => $dups['canvas']['key'], 'decision' => 'insufficient', 'reason' => 'Prepare chưa hoàn tất ở website '.$d.'.'],
            ], $ownerId);
            $fixture['responses']['session-work-plan-assess'] = ['status' => 200, 'body' => $clean];
            file_put_contents($dump, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $reasons = array_column($result['assessment']['rejected'], 'reason');
        $this->assertSame('basis_not_from_tool:wd:'.$b.':9', $reasons[0]);
        $this->assertSame('basis_missing_source:keyword_foundation,inventory', $reasons[1]);
        $this->assertSame('prepare_incomplete:site_'.$d, $reasons[2]);
        $this->assertSame('not_open_duplicate', $reasons[3]);
        $this->assertSame(1, $result['assessment']['accepted']);
        $this->assertSame(1, $result['assessment']['insufficient']);
        $after = collect($result['exceptions'])->where('type', 'cross_site_duplicate')->keyBy(fn (array $e): string => str_contains($e['message'], 'Balo') ? 'balo' : 'canvas');
        $this->assertSame('agent', $after['balo']['decision_source']);
        $this->assertSame('recommended', $after['balo']['decision']);
        $this->assertSame($b, $result['items'][array_search($after['balo']['recommended_keep'], array_column($result['items'], 'key'), true)]['site_id']);
        $this->assertFalse($after['balo']['decision_required']);
        $this->assertTrue($after['canvas']['decision_required'], 'no basis: the Owner decides, nothing forced');
        $this->assertSame('insufficient', $after['canvas']['agent_assessment']['decision']);
        $this->assertSame(1, $result['owner_review']['decisions_open']);
        $this->assertSame(1, $result['owner_review']['resolved_by_agent']);

        // Prepare changes version → the old assessment is not used any more.
        $msVersion = 3;
        $stale = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertNotNull(collect($stale['exceptions'])->firstWhere('key', 'assessment:stale'));
        $this->assertTrue(collect($stale['exceptions'])->firstWhere('key', $dups['balo']['key'])['decision_required']);
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'nothing assigned');
    }

    public function test_owner_rules_eleven_eligible_staff_ratio_from_settings_and_new_shortage_not_filled_with_rewrite(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $capacity = app(PlanningCapacityService::class);
        // Owner rules: 30 articles per staff, 80/20 from Settings, target 12 staff. One account lacks the SEO role.
        $capacity->saveOwnerSettings($ownerId, ['projects_per_writer_month' => 1, 'new_percent' => 80, 'rewrite_percent' => 20], $ownerId);
        foreach (User::query()->where('role', User::ROLE_STAFF)->pluck('id') as $id) {
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class)->clearUserOverride((int) $id);
        }
        $zero = User::query()->where('email', 'writer0-planning@test.local')->firstOrFail();
        app(\App\Core\Permissions\SeoRoleAssignment::class)->assign($zero, null);
        config(['seo-content-ai.planning_v2.target_staff' => 12]);

        $snap = $capacity->snapshot($ownerId, now()->format('Y-m'));
        $this->assertSame(330, $snap['team_capacity'], '11 eligible staff × 30');
        $staff = $snap['staff'];
        $this->assertSame(12, count($staff['accounts']));
        $this->assertSame(11, $staff['counted_staff']);
        $this->assertSame(30, $staff['shortfall_articles']);
        $this->assertSame(1, $staff['shortfall_staff']);
        $missing = collect($staff['accounts'])->firstWhere('id', (int) $zero->id);
        $this->assertFalse($missing['counted']);
        $this->assertSame(['missing_content_manager_role'], $missing['reasons']);
        $this->assertSame(12, User::query()->where('role', User::ROLE_STAFF)->count(), 'no staff created');

        // Few NEW candidates (10 per site), plenty of REWRITE: the NEW gap is reported, never filled with REWRITE.
        $auto->setCandidateProvider(function (int $siteId, string $kind, ?string $lang, int $limit): array {
            $rows = [];
            $n = $kind === 'new' ? 10 : 60;
            for ($i = 1; $i <= min($limit, $n); $i++) {
                $id = $siteId * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                // Keyword 1 on the first two websites: same phrase, no evidence for either → the Owner names the website.
                $dup = $kind === 'new' && $i === 1 && in_array($siteId, [$this->sites[0], $this->sites[1]], true);
                $rows[] = $kind === 'rewrite'
                    ? ['object_type' => 'article', 'object_id' => $id, 'title' => 'Bài '.$id, 'seo_score' => 40]
                    : ['object_type' => 'keyword', 'object_id' => $id, 'phrase' => $dup ? 'Balo chống nước' : 'từ khóa riêng '.$id, 'search_volume' => $dup ? null : 100];
            }

            return $rows;
        });
        try {
            $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 70], $ownerId);
            $this->fail('A mix other than Settings is refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('80/20', $e->getMessage());
        }
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $context = $auto->agentContext($ownerId, $this->sites, $ref);
        $this->assertMatchesRegularExpression('/^ctx_[a-f0-9]{16}$/', $context['context_ref']);
        $this->assertCount(6, $context['foundation']['sites']);
        $this->assertArrayHasKey('versions', $context['foundation']['sites'][0]);
        try {
            $auto->storeAgentResult($ownerId, $this->sites, $ref, ['context_ref' => 'ctx_0000000000000000'] + $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
            $this->fail('A result built on another context version is refused.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('AGENT_CONTEXT_STALE', $e->getMessage());
        }
        $board = $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $this->assertSame([330, 264, 66], [$board['summary']['target'], $board['summary']['new'], $board['summary']['rewrite']], 'month keeps the exact Settings mix');

        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertSame(['new' => 264, 'rewrite' => 66], $plan['mix']['target']);
        $this->assertSame(60, $plan['mix']['planned']['new'], 'only the 60 real NEW candidates');
        $this->assertSame(66, $plan['mix']['planned']['rewrite'], 'REWRITE stays at its own target');
        $this->assertSame(204, $plan['mix']['shortage']['new']);
        $this->assertTrue($plan['mix']['matches_settings']);
        $this->assertTrue($plan['context']['consistent']);
        $short = collect($plan['exceptions'])->firstWhere('key', 'mix:new_shortage');
        $this->assertSame(204, $short['count']);
        $this->assertFalse($short['blocking']);
        $this->assertSame(11, $plan['capacity']['staff']['counted_staff']);
        $dup = collect($plan['exceptions'])->firstWhere('type', 'cross_site_duplicate');
        $this->assertNull($dup['recommended_keep'], 'no evidence → no recommended website');
        $this->assertSame(['keep_site:'.$this->sites[0], 'keep_site:'.$this->sites[1], 'keep_all', 'hold_all'], $dup['options']);
        $this->assertSame(0, $plan['totals']['held']);

        // Optional: dump the real backend responses (synthetic data) for the Electron Planning E2E fixture server.
        $dump = getenv('PLANNING_E2E_FIXTURE');
        if (is_string($dump) && $dump !== '') {
            $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
            $wf = app(PlanningWorkflow::class);
            $out = ['session_ref' => $ref, 'sites' => $this->sites, 'responses' => []];
            foreach ([['bootstrap', []], ['overview', []], ['settings', []], ['catalog', []], ['prepare-readiness', []], ['history-sessions', []],
                ['session-board', []], ['session-board', ['session_ref' => $ref]], ['session-work-plan', ['session_ref' => $ref]]] as [$action, $input]) {
                $out['responses'][$action.($input === [] ? '' : '#ref')] = $wf->handle($action, 'GET', $input, $actor);
            }
            file_put_contents($dump, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        // Settings change after planning: approval and assignment refuse the stale mix.
        $capacity->saveOwnerSettings($ownerId, ['projects_per_writer_month' => 1, 'new_percent' => 70, 'rewrite_percent' => 30], $ownerId);
        try {
            $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
            $this->fail('Approval checks the mix against Settings.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Settings', $e->getMessage());
        }
        $stale = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertFalse($stale['owner_review']['ready_to_assign']);
        $this->assertNotNull(collect($stale['exceptions'])->firstWhere('key', 'mix:settings_changed'));
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count());
    }

    public function test_standalone_plans_are_separate_from_child_plans_and_respect_session_capacity(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $plans = app(PlanningContentService::class);
        $standalone = $plans->create($ownerId, $this->sites, ['standalone' => true, 'plan_group' => 'new', 'title' => 'Kế hoạch lẻ', 'site_ids' => [$this->sites[0]]], $ownerId);
        $this->assertSame('standalone', $standalone['plan_kind']);
        $this->assertNull($standalone['planning_session_id']);
        \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->create([
            'plan_ref' => 'cp_legacy1', 'site_id' => $this->sites[0], 'status' => 'candidates', 'source' => 'agent', 'title' => 'Legacy', 'meta' => [],
        ]);

        $this->settingsMix($ownerId, 100);
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId);
        $ref = $board['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId);

        $list = $plans->list($ownerId, $this->sites, null, null, 'standalone');
        $kinds = array_count_values(array_column($list, 'plan_kind'));
        $this->assertSame(1, $kinds['standalone'] ?? 0);
        $this->assertSame(1, $kinds['legacy'] ?? 0, 'legacy plan kept, not attached to a session');
        $this->assertArrayNotHasKey('child', $kinds);
        $children = $plans->list($ownerId, $this->sites, null, null, 'child');
        $this->assertNotEmpty($children);
        $this->assertSame(['child'], array_values(array_unique(array_column($children, 'plan_kind'))));
        $this->assertNull(\Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->where('plan_ref', 'cp_legacy1')->value('planning_session_id'));

        // The approved session needs all 20 slots this month: a standalone plan may not take them.
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $auto->deploy($ownerId, $this->sites, $ref, $ownerId, $auto->workPlan($ownerId, $this->sites, $ref)['approval']['hash']);
        $plans->addItems($ownerId, $standalone['plan_ref'], $this->sites, [[
            'site_id' => $this->sites[0], 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => 777001, 'proposal' => ['title' => 'Lẻ'],
        ]], $ownerId);
        $plans->approveItem($ownerId, $standalone['plan_ref'], $this->sites, 'keyword:777001', $ownerId);
        $this->expectException(\InvalidArgumentException::class);
        $auto->deployStandalone($ownerId, $this->sites, $standalone['plan_ref'], $ownerId);
    }

    public function test_child_plan_ideas_follow_the_session_rule_and_an_included_prefilled_item_is_no_idea(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId);
        $child = \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->whereNotNull('planning_session_id')->firstOrFail();
        $item = $child->items()->firstOrFail();
        $site = (int) $item->site_id;
        $ideas = app(\Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService::class);

        // Prefilled title + keyword only: excluding and including gives the candidate back, not an Idea.
        $item->forceFill(['state' => SeoContentPlanItem::STATE_EXCLUDED])->save();
        $ideas->setExcluded($child->fresh(), [$item->ref()], false, $site);
        $this->assertSame(SeoContentPlanItem::STATE_CANDIDATE, $item->fresh()->state);
        $ideas->saveIdeas($child->fresh(), [['ref' => $item->ref(), 'title' => 'Idea thật', 'reason' => 'có căn cứ']], false, [], $site);
        $this->assertSame(SeoContentPlanItem::STATE_IDEA, $item->fresh()->state);
        $this->assertNull($item->fresh()->approved_at, 'an Idea waits for the Owner');

        $wf = app(PlanningWorkflow::class);
        $wf->assertPlanSessionEligible($child->fresh(), $ownerId);
        $db = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $ref);
        $meta = json_decode((string) $db->value('meta'), true);
        unset($meta['prepare_gate']);
        $db->update(['meta' => json_encode($meta)]);
        $this->expectException(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareBlockedException::class);
        $wf->assertPlanSessionEligible($child->fresh(), $ownerId);
    }

    public function test_standalone_capacity_excludes_undeployed_session_target(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 100);
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId);
        $ref = $board['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId);
        app(PlanningSessionService::class)->approve($ownerId, $ref, $this->sites, $ownerId);
        $this->assertSame(20, $auto->reservedForSessions($ownerId, now()->format('Y-m')), 'approved but not yet assigned → reserved');
        $history = $auto->historyRows($ownerId, $this->sites);
        $this->assertSame(20, $history[0]['target']);
        $this->assertTrue($history[0]['has_snapshot']);
        $this->assertSame(0, $history[0]['completed']);
    }

    public function test_history_without_snapshot_is_not_invented(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $sessions = app(PlanningSessionService::class);
        $a = $sessions->create($ownerId, $this->sites, ['period_start' => '2026-10', 'period_end' => '2026-10', 'new_percent' => 80, 'rewrite_percent' => 20], $ownerId);
        $b = $sessions->create($ownerId, $this->sites, ['period_start' => '2026-11', 'period_end' => '2026-11', 'new_percent' => 80, 'rewrite_percent' => 20], $ownerId);
        DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')->update(['gsc_snapshot' => json_encode(['sites' => []])]);
        $rows = $auto->historyRows($ownerId, $this->sites);
        $this->assertFalse($rows[0]['has_snapshot']);
        $this->assertSame('legacy', $rows[0]['phase']);
        $cmp = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningHistoryService::class)->compare($ownerId, $a['session_ref'], $b['session_ref'], $this->sites);
        $this->assertNull($cmp['kpi']['left_clicks']);
        $this->assertNull($cmp['kpi']['right_ctr']);
        $this->assertNull($cmp['kpi']['left_position']);
        $this->assertFalse($cmp['kpi']['left_has_snapshot']);
        $this->assertSame('none', $auto->board($ownerId, $this->sites)['phase'], 'legacy drafts never become the active session');
    }

    // ---------------------------------------------------------------- strict Prepare gate + export

    /** A website whose Prepare is complete (SiteFoundationService::status shape). */
    private function readyStatus(): array
    {
        return [
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-15 09:00:00', 'verified_at' => '2026-12-15 09:00:00',
            'run_ref' => 'fr_1', 'legacy_execution' => false, 'requires_reinit' => false, 'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [],
            'strategy' => ['active_version' => 2, 'draft_version' => null, 'draft_legacy' => false, 'active_legacy' => false],
            'industry_init' => [
                'state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true,
                'cluster_direction_total_sites' => 6, 'cluster_direction_confirmed_count' => 6, 'direction_confirmed_at' => '2026-12-10 10:00:00',
                'industry_context_key' => 'balo', 'core_revision_id' => 5, 'confirmed_at' => '2026-12-01 10:00:00', 'reasons' => [],
            ],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 2, 'confirmed_at' => '2026-12-12 10:00:00', 'audit_strategy_version' => 2],
        ];
    }

    private function installPrepareGate(): PlanningPrepareGate
    {
        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(fn (int $siteId): array => array_replace_recursive($this->readyStatus(), $this->prepare[$siteId] ?? []));
        $this->app->instance(PlanningPrepareGate::class, $gate);

        return $gate;
    }

    private function blockAll(array $override): void
    {
        foreach ($this->sites as $id) {
            $this->prepare[$id] = $override;
        }
    }

    private function assertStartBlocked(PlanningAutomationService $auto, int $ownerId, string $step, int $readySites): array
    {
        $before = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->count();
        try {
            $this->settingsMix($ownerId, 80);
            $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId);
            $this->fail('Start must be blocked: '.$step);
        } catch (PlanningPrepareBlockedException $e) {
            $r = $e->readiness();
            $this->assertFalse($r['ready']);
            $this->assertSame($readySites, $r['ready_site_count']);
            $this->assertSame(6, $r['site_count']);
            $steps = collect($r['steps'])->keyBy('key');
            $this->assertFalse($steps[$step]['ready'], $step.' must be the missing step');
            $this->assertSame('Hoàn tất Prepare', $r['cta']['label']);
            $this->assertNotEmpty($r['affected_domains']);
            $this->assertSame('not_implemented', $steps['market_research']['status']);
            $this->assertNull($steps['market_research']['ready'], 'Step 1.5 is never a fake PASS');
        }
        $this->assertSame($before, DB::connection('omi_seo_ai')->table('seo_planning_sessions')->count(), 'no session created');

        return $r;
    }

    public function test_prepare_gate_blocks_every_incomplete_prepare_even_with_gsc(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        // GSC data present does not matter: Prepare decides.
        $cols = \Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->getColumnListing('seo_gsc_daily_metrics');
        $row = array_intersect_key(['site_id' => $this->sites[0], 'metric_date' => '2026-12-01', 'query' => 'balo', 'page' => 'https://site0.test/', 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 3, 'property_id' => 1, 'data_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()], array_flip($cols));
        DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->insert($row);
        $this->assertGreaterThan(0, DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')->count());

        // Website Direction 0/6.
        $this->blockAll(['industry_init' => ['website_direction_confirmed' => false, 'cluster_direction_ready' => false, 'cluster_direction_confirmed_count' => 0, 'direction_confirmed_at' => null]]);
        $r = $this->assertStartBlocked($auto, $ownerId, 'website_direction', 0);
        $this->assertSame(6, count($r['affected_site_ids']));
        $this->assertSame('website-strategy', $r['next_step']['prepare_step']);

        // Direction missing on one website: the whole cluster is not ready.
        $this->prepare = [$this->sites[3] => ['industry_init' => ['website_direction_confirmed' => false, 'direction_confirmed_at' => null]]];
        foreach ($this->sites as $id) {
            $this->prepare[$id]['industry_init']['cluster_direction_ready'] = false;
        }
        $this->assertStartBlocked($auto, $ownerId, 'website_direction', 0);

        // Legacy Master Strategy.
        $this->prepare = [$this->sites[1] => ['strategy' => ['active_legacy' => true]]];
        $r = $this->assertStartBlocked($auto, $ownerId, 'master_strategy', 5);
        $this->assertSame(['site1.test'], $r['affected_domains']);

        // Master Strategy confirmed before the current Website Direction: impact review, never an invalidation (O2).
        $this->prepare = [$this->sites[2] => ['strategy_init' => ['confirmed_at' => '2026-12-01 10:00:00']]];
        $r = $this->app->make(PlanningPrepareGate::class)->evaluate($ownerId, $this->sites);
        $this->assertTrue($r['ready'], 'a direction change does not invalidate the confirmed strategy');
        $site2 = collect($r['sites'])->firstWhere('site_id', $this->sites[2]);
        $this->assertSame(['strategy_review_suggested'], array_column($site2['warnings'], 'reason'));
        $this->assertSame('review_suggested', $site2['lifecycle']['master_strategy']['review']);
        $this->assertSame([$this->sites[2]], collect($r['steps'])->firstWhere('key', 'master_strategy')['review_suggested_site_ids']);
        $this->assertNotContains('strategy_predates_website_direction', array_column($r['blocking'], 'reason'));

        // Master Strategy not confirmed (production shape: draft only).
        $this->prepare = [$this->sites[4] => ['strategy' => ['active_version' => null], 'strategy_init' => ['state' => 'not_started', 'confirmed_version' => null, 'confirmed_at' => null]]];
        $this->assertStartBlocked($auto, $ownerId, 'master_strategy', 5);

        // Keyword Foundation locked on one website.
        $this->prepare = [$this->sites[5] => ['unlocked' => false, 'unlocked_at' => null, 'reasons' => ['decisions_pending']]];
        $r = $this->assertStartBlocked($auto, $ownerId, 'keyword_foundation', 5);
        $this->assertSame('foundation', $r['next_step']['prepare_step']);

        // Status unreadable: fail closed.
        $gate = app(PlanningPrepareGate::class);
        $gate->setStatusProvider(fn (int $id): array => $id === $this->sites[0] ? throw new \RuntimeException('db down') : $this->readyStatus());
        $this->assertStartBlocked($auto, $ownerId, 'industry_context', 5);

        // Prepare complete: start allowed and the gate provenance is kept on the session.
        $this->installPrepareGate();
        $this->prepare = [];
        $this->settingsMix($ownerId, 80);
        $board = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId);
        $this->assertSame('analyzing', $board['phase']);
        $this->assertTrue($board['prepare']['ready']);
        $this->assertTrue($board['session']['eligibility']['eligible']);
        $meta = json_decode((string) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->value('meta'), true);
        $this->assertTrue($meta['prepare_gate']['passed']);
        $this->assertSame(PlanningPrepareGate::VERSION, $meta['prepare_gate']['version']);
        $this->assertSame(2, $meta['prepare_gate']['sites'][0]['provenance']['strategy_active_version']);
    }

    public function test_prepare_regression_blocks_agent_advance_and_deploy_without_writes(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $this->prepare = [$this->sites[2] => ['unlocked' => false, 'unlocked_at' => null]];
        $metaBefore = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->value('meta');
        $blocked = $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $this->assertSame('prepare_required', $blocked['blocked']);
        $this->assertSame($metaBefore, DB::connection('omi_seo_ai')->table('seo_planning_sessions')->value('meta'), 'blocked advance writes nothing');
        foreach ([
            fn () => $auto->agentContext($ownerId, $this->sites, $ref),
            fn () => $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId),
            fn () => $auto->retryStep($ownerId, $this->sites, $ref, $ownerId),
        ] as $call) {
            try {
                $call();
                $this->fail('Agent/retry must be blocked while Prepare is incomplete.');
            } catch (PlanningPrepareBlockedException $e) {
                $this->assertSame('planning_prepare_required', $e->errorCode());
            }
        }
        $this->assertSame(0, \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->count());

        // Prepare complete again → Agent result accepted, then Prepare regresses before approval.
        $this->prepare = [];
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider', ['prompt' => 'P', 'raw_response' => '```manager-task {} ```', 'model' => 'm-1']);
        $this->prepare = [$this->sites[0] => ['strategy' => ['active_legacy' => true]]];
        try {
            $auto->deploy($ownerId, $this->sites, $ref, $ownerId);
            $this->fail('Deploy re-checks readiness.');
        } catch (PlanningPrepareBlockedException) {
        }
        $this->assertSame('draft', DB::connection('omi_seo_ai')->table('seo_planning_sessions')->value('status'), 'not approved');
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count());
    }

    /** Production case: a session that ran while Prepare was incomplete. */
    private function trialSession(PlanningAutomationService $auto, int $ownerId): string
    {
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $db = DB::connection('omi_seo_ai');
        $meta = json_decode((string) $db->table('seo_planning_sessions')->where('session_ref', $ref)->value('meta'), true);
        unset($meta['prepare_gate'], $meta['agent_attempts']);
        $meta['workflow']['steps']['prepare'] = ['status' => 'attention', 'message' => '5 website chưa mở khóa Keyword Foundation (Prepare).', 'data' => ['locked_site_ids' => [801, 802]]];
        $meta['data_sources']['api_key'] = 'sk-live-ABCDEFGHIJKLMNOPQRSTUV';
        $meta['data_sources']['note'] = 'token ya29.a0AfH6SMBxxxxxxxxxxxxxxxxxxxx';
        $db->table('seo_planning_sessions')->where('session_ref', $ref)->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
        $rev = (int) $db->table('seo_planning_sessions')->where('session_ref', $ref)->value('current_revision');
        $sid = (int) $db->table('seo_planning_sessions')->where('session_ref', $ref)->value('id');
        $p = json_decode((string) $db->table('seo_planning_session_revisions')->where('session_id', $sid)->where('revision', $rev)->value('agent_proposal'), true);
        unset($p['agent_run'], $p['based_on_revision']);
        $db->table('seo_planning_session_revisions')->where('session_id', $sid)->where('revision', $rev)->update(['agent_proposal' => json_encode($p, JSON_UNESCAPED_UNICODE)]);

        return $ref;
    }

    public function test_trial_session_is_kept_readonly_not_approvable_and_never_blocks_a_valid_session(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $ref = $this->trialSession($auto, $ownerId);
        $db = DB::connection('omi_seo_ai');
        $before = [$db->table('seo_planning_sessions')->get()->toJson(), $db->table('seo_planning_session_revisions')->get()->toJson(), $db->table('seo_content_plan_items')->count()];

        $board = $auto->board($ownerId, $this->sites, $ref);
        $this->assertSame('review', $board['phase'], 'reopened as it was');
        $this->assertFalse($board['session']['eligibility']['eligible']);
        $this->assertSame('Chưa đủ điều kiện triển khai', $board['session']['eligibility']['label']);
        $this->assertNotNull($board['agent_summary']);
        foreach ([
            fn () => $auto->deploy($ownerId, $this->sites, $ref, $ownerId),
            fn () => $auto->adjust($ownerId, $this->sites, $ref, ['weights' => array_combine($this->sites, [20, 20, 15, 15, 15, 15])], $ownerId),
            fn () => $auto->reanalyze($ownerId, $this->sites, $ref, true, $ownerId),
        ] as $call) {
            try {
                $call();
                $this->fail('Trial session must stay read only.');
            } catch (PlanningPrepareBlockedException $e) {
                $this->assertSame('planning_session_ineligible', $e->errorCode());
            }
        }
        $this->assertSame('session_ineligible', $auto->advance($ownerId, $this->sites, $ref, $ownerId)['blocked']);

        // Route level: old approve endpoint is refused too; nothing bypasses the gate.
        $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
        $wf = app(PlanningWorkflow::class);
        $res = $wf->handle('session-approve', 'POST', ['session_ref' => $ref], $actor);
        $this->assertSame(423, $res['status']);
        $this->assertSame('planning_session_ineligible', $res['body']['error']['code']);
        $planRef = \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->value('plan_ref');
        $res = $wf->handle('execution-confirm', 'POST', ['plan_ref' => $planRef, 'month' => now()->format('Y-m'), 'writer_ids' => [1], 'preview_hash' => 'x'], $actor);
        $this->assertSame(423, $res['status']);
        $this->assertSame([$before[0], $before[1], $before[2]], [$db->table('seo_planning_sessions')->get()->toJson(), $db->table('seo_planning_session_revisions')->get()->toJson(), $db->table('seo_content_plan_items')->count()], 'trial session untouched');

        // Export works for the trial session, is read only, separates missing data and leaks no secret.
        $export = app(PlanningExportService::class)->export($ownerId, $this->sites, $ref);
        $this->assertSame(PlanningExportService::FILES, array_column($export['files'], 'name'));
        $all = implode("\n", array_column($export['files'], 'content'));
        $this->assertStringNotContainsString('sk-live-ABCDEFGHIJKLMNOPQRSTUV', $all);
        $this->assertStringNotContainsString('ya29.a0AfH6SMB', $all);
        foreach ($export['files'] as $file) {
            if (str_ends_with($file['name'], '.json')) {
                $this->assertIsArray(json_decode($file['content'], true), $file['name'].' is valid UTF-8 JSON');
            }
            $this->assertTrue(mb_check_encoding($file['content'], 'UTF-8'));
        }
        $sections = array_column($export['manifest']['missing'], 'section');
        $this->assertContains('prompt', $sections);
        $this->assertContains('raw_response', $sections);
        $this->assertContains('snapshot.prepare_gate', $sections);
        $this->assertContains('market_research', $sections);
        $this->assertFalse($export['manifest']['guarantees']['external_calls']['ai_provider']);
        $prepare = json_decode($export['files'][1]['content'], true);
        $this->assertSame('attention', $prepare['snapshot']['workflow_prepare_step']['status'], 'snapshot is what the session stored');
        $this->assertTrue($prepare['read_at_export']['ready'], 'current readiness is labelled separately');
        $this->assertStringContainsString('Chưa đủ điều kiện triển khai', $export['files'][0]['content']);
        $this->assertSame([$before[0], $before[1], $before[2]], [$db->table('seo_planning_sessions')->get()->toJson(), $db->table('seo_planning_session_revisions')->get()->toJson(), $db->table('seo_content_plan_items')->count()], 'export writes nothing');
        $res = $wf->handle('session-export', 'GET', ['session_ref' => $ref], $actor);
        $this->assertSame(200, $res['status']);

        // The trial session does not block a valid new session once Prepare is complete.
        $this->assertSame('none', $auto->board($ownerId, $this->sites)['phase']);
        $this->assertSame($ref, $auto->board($ownerId, $this->sites)['trial_sessions'][0]['session_ref']);
        $this->settingsMix($ownerId, 80);
        $new = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId);
        $this->assertFalse($new['reused']);
        $this->assertNotSame($ref, $new['session']['session_ref']);
        $history = collect($auto->historyRows($ownerId, $this->sites))->keyBy('session_ref');
        $this->assertFalse($history[$ref]['eligibility']['eligible']);
        $this->assertTrue($history[$new['session']['session_ref']]['eligibility']['eligible']);
    }

    public function test_export_keeps_agent_run_and_rejected_attempts_as_snapshot(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 75);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 75], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        try {
            $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [100, 0, 0, 0, 0, 0]), $ownerId, 'p1', ['raw_response' => 'bad']);
        } catch (\InvalidArgumentException) {
        }
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [40, 20, 10, 10, 10, 10]), $ownerId, 'p1', [
            'prompt' => 'PROMPT-TEXT', 'context' => ['sites' => [1], 'access_token' => 'abc'], 'raw_response' => 'RAW-OUT', 'model' => 'model-x',
        ]);
        $auto->adjust($ownerId, $this->sites, $ref, ['weights' => array_combine($this->sites, [30, 30, 10, 10, 10, 10])], $ownerId);
        $files = collect(app(PlanningExportService::class)->export($ownerId, $this->sites, $ref)['files'])->keyBy('name');
        $input = json_decode($files['08-agent-input.json']['content'], true);
        $this->assertSame('PROMPT-TEXT', $input['snapshot']['agent_run']['prompt']);
        $this->assertStringNotContainsString('"abc"', $files['08-agent-input.json']['content']);
        $output = json_decode($files['09-agent-output.json']['content'], true);
        $this->assertSame('RAW-OUT', $output['snapshot']['raw_response']);
        $this->assertSame('model-x', $output['snapshot']['model']);
        $this->assertFalse($output['snapshot']['attempts'][0]['valid']);
        $this->assertStringContainsString('70%', $output['snapshot']['attempts'][0]['errors'][0]);
        $alloc = json_decode($files['10-website-allocation.json']['content'], true);
        $this->assertNotEmpty($alloc['snapshot']['adjustments_after_agent'], 'Owner adjustments after the Agent are listed');
        $this->assertSame(75.0, (float) $alloc['snapshot']['mix']['new_percent_setting']);
        $children = json_decode($files['11-child-plans.json']['content'], true);
        $this->assertNotEmpty($children['snapshot']['plans']);
    }

    /** @return array<string, int> rows a refused Planning write must not change */
    private function planningRowCounts(): array
    {
        $db = DB::connection('omi_seo_ai');
        $out = [];
        foreach (['seo_planning_sessions', 'seo_content_plans', 'seo_content_plan_items', 'seo_planning_idea_runs', 'seo_project_tasks'] as $table) {
            $out[$table] = (int) $db->table($table)->count();
        }

        return $out;
    }

    private function assertPrepareRefused(array $res, string $label): void
    {
        $this->assertSame(423, $res['status'], $label);
        $this->assertSame('planning_prepare_required', $res['body']['error']['code'], $label);
        $this->assertFalse($res['body']['prepare']['ready'], $label);
    }

    public function test_plans_cannot_be_created_while_prepare_is_incomplete(): void
    {
        [$ownerId] = $this->automationFixture();
        // One website of the scope is behind; the plan itself targets another website that is ready.
        $this->prepare[$this->sites[5]] = ['unlocked' => false, 'unlocked_at' => null];
        $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
        $wf = app(PlanningWorkflow::class);
        $before = $this->planningRowCounts();
        foreach (['new', 'rewrite'] as $group) {
            $this->assertPrepareRefused($wf->handle('plan-create', 'POST', ['standalone' => true, 'plan_group' => $group, 'title' => 'Lẻ', 'site_ids' => [$this->sites[0]]], $actor), 'standalone '.$group);
            $this->assertPrepareRefused($wf->handle('plan-create', 'POST', ['plan_group' => $group, 'title' => 'Con', 'session_id' => 999], $actor), 'session_id '.$group);
        }
        // The service refuses on its own: no caller can skip the route guard.
        try {
            app(PlanningContentService::class)->create($ownerId, $this->sites, ['standalone' => true, 'plan_group' => 'rewrite', 'title' => 'Lẻ', 'site_ids' => [$this->sites[0]]], $ownerId);
            $this->fail('createStandalone must assert the Prepare gate.');
        } catch (PlanningPrepareBlockedException $e) {
            $this->assertSame('planning_prepare_required', $e->errorCode());
        }
        $this->assertPrepareRefused($wf->handle('session-start', 'POST', ['duration_months' => 1, 'new_percent' => 80], $actor), 'session-start');
        $this->assertPrepareRefused($wf->handle('session-create', 'POST', ['period_start' => now()->format('Y-m'), 'period_end' => now()->format('Y-m'), 'new_percent' => 80, 'rewrite_percent' => 20], $actor), 'session-create');
        $life = app(PlanningAutomationService::class)->lifecycle($ownerId, $this->sites);
        $this->assertSame('Hoàn tất Prepare', $life['cta']['label']);
        $this->assertSame($before, $this->planningRowCounts());

        $this->prepare = [];
        foreach (['new', 'rewrite'] as $group) {
            $res = $wf->handle('plan-create', 'POST', ['standalone' => true, 'plan_group' => $group, 'title' => 'Lẻ '.$group, 'site_ids' => [$this->sites[0]]], $actor);
            $this->assertSame(200, $res['status'], $group);
            $this->assertSame('standalone', $res['body']['plan_kind']);
        }
    }

    public function test_existing_standalone_plan_is_read_only_while_prepare_is_incomplete(): void
    {
        [$ownerId] = $this->automationFixture();
        $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
        $wf = app(PlanningWorkflow::class);
        $ref = $wf->handle('plan-create', 'POST', ['standalone' => true, 'plan_group' => 'new', 'title' => 'Lẻ', 'site_ids' => [$this->sites[0]]], $actor)['body']['plan_ref'];
        $item = static fn (int $id, int $site): array => ['site_id' => $site, 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $id, 'proposal' => ['title' => 'x'.$id]];
        $this->assertSame(200, $wf->handle('plan-add-items', 'POST', ['plan_ref' => $ref, 'items' => [$item(991, $this->sites[0]), $item(992, $this->sites[0])]], $actor)['status']);
        $itemRef = $wf->handle('plan-show', 'GET', ['plan_ref' => $ref], $actor)['body']['items'][0]['ref'];
        $idea = [['seed_text' => 'balo laptop', 'keyword_id' => 993]];
        $target = ['site_id' => $this->sites[0], 'target_site_id' => $this->sites[0]];

        $this->blockAll(['unlocked' => false, 'unlocked_at' => null]);
        $before = $this->planningRowCounts();
        $items = DB::connection('omi_seo_ai')->table('seo_content_plan_items')->orderBy('id')->get()->toJson();
        $month = now()->format('Y-m');
        foreach ([
            'plan-add-items' => ['items' => [$item(994, $this->sites[0])]],
            'plan-approve-item' => ['item_ref' => $itemRef],
            'plan-approve-bulk' => ['item_refs' => [$itemRef]],
            'plan-save-proposal' => ['item_ref' => $itemRef, 'proposal' => ['title' => 'đổi']],
            'execution-preview' => ['month' => $month, 'writer_ids' => [1]],
            'execution-confirm' => ['month' => $month, 'writer_ids' => [1], 'preview_hash' => 'x'],
            'standalone-deploy' => [],
            'ideas-generate' => $target + ['ideas' => $idea, 'write' => true],
            'ideas-propose' => $target + ['ideas' => $idea],
        ] as $action => $input) {
            $this->assertPrepareRefused($wf->handle($action, 'POST', ['plan_ref' => $ref] + $input, $actor), $action);
        }
        // `write` defaults to true: leaving it out is a plan write too.
        $this->assertPrepareRefused($wf->handle('ideas-generate', 'POST', ['plan_ref' => $ref, 'ideas' => $idea] + $target, $actor), 'ideas-generate default');
        $this->assertSame($before, $this->planningRowCounts());
        $this->assertSame($items, DB::connection('omi_seo_ai')->table('seo_content_plan_items')->orderBy('id')->get()->toJson());

        // History stays readable, and ideas can still be drafted without touching a plan.
        $this->assertSame(200, $wf->handle('plans', 'GET', ['scope' => 'standalone'], $actor)['status']);
        $this->assertCount(2, $wf->handle('plan-show', 'GET', ['plan_ref' => $ref], $actor)['body']['items']);
        $this->assertSame(200, $wf->handle('history-sessions', 'GET', [], $actor)['status']);
        $this->assertSame(200, $wf->handle('ideas-history', 'GET', [], $actor)['status']);
        foreach ([['ideas' => $idea] + $target, ['ideas' => $idea, 'plan_ref' => $ref, 'write' => false] + $target] as $input) {
            $res = $wf->handle('ideas-generate', 'POST', $input, $actor);
            $this->assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
            $this->assertFalse($res['body']['written']);
        }
        $this->assertSame($before['seo_content_plan_items'], $this->planningRowCounts()['seo_content_plan_items']);
        $dump = ['blocked' => $this->gateResponses($wf, $actor, $ref)];

        // Prepare finished: the same write goes through.
        $this->prepare = [];
        $dump['ready'] = ['prepare-readiness' => $wf->handle('prepare-readiness', 'GET', [], $actor)];
        $this->assertTrue($dump['ready']['prepare-readiness']['body']['ready']);
        // Optional: the real responses (synthetic data) for desktop-agent test/e2e/electron-planning-prepare-gate-e2e.js.
        if (is_string($file = getenv('PLANNING_GATE_E2E_FIXTURE')) && $file !== '') {
            file_put_contents($file, json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        }
        $res = $wf->handle('ideas-generate', 'POST', ['plan_ref' => $ref, 'ideas' => $idea, 'write' => true] + $target, $actor);
        $this->assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        $this->assertTrue($res['body']['written']);
        $this->assertSame(200, $wf->handle('plan-approve-item', 'POST', ['plan_ref' => $ref, 'item_ref' => $itemRef], $actor)['status']);
    }

    /** @return array<string, array{status: int, body: mixed}> what the standalone plans screen reads */
    private function gateResponses(PlanningWorkflow $wf, ExternalAgentManagerActor $actor, string $planRef): array
    {
        $out = [];
        foreach (['bootstrap' => [], 'overview' => [], 'settings' => [], 'catalog' => [], 'prepare-readiness' => [], 'history-sessions' => [], 'session-board' => [],
            'plans' => ['scope' => 'standalone'], 'plan-show' => ['plan_ref' => $planRef], 'ideas' => []] as $action => $input) {
            $res = $wf->handle($action, 'GET', $input, $actor);
            $this->assertSame(200, $res['status'], $action);
            $out[$action] = $res;
        }

        return $out;
    }

    private function bootGscConnectionSchema(): void
    {
        $core = Schema::connection('mysql');
        $core->dropIfExists('seo_gsc_property_mappings');
        $core->dropIfExists('seo_gsc_master_connections');
        $core->create('seo_gsc_master_connections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->string('status')->default('not_configured');
            $table->text('credentials')->nullable();
            $table->string('account_email')->nullable();
            $table->string('oauth_client_id')->nullable();
            $table->text('oauth_client_secret')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_global')->default(false);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        $core->create('seo_gsc_property_mappings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('gsc_connection_id');
            $table->unsignedBigInteger('site_id');
            $table->string('property_url');
            $table->string('property_type')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });
    }

    /** The NEW/REWRITE mix comes only from Owner Settings: tests set Settings, never override per session. */
    public function test_month_deploy_only_from_frozen_owner_reviewed_work_plan_and_legacy_paths_closed(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $db = DB::connection('omi_seo_ai');
        $tasks = static fn (): int => (int) $db->table('seo_project_tasks')->count();
        $actor = new ExternalAgentManagerActor($ownerId, 1, $this->sites, 'owner', $ownerId);
        $wf = app(PlanningWorkflow::class);

        // Combined approve + assign is closed.
        $res = $wf->handle('session-deploy', 'POST', ['session_ref' => $ref], $actor);
        $this->assertSame(409, $res['status']);
        $this->assertStringStartsWith('PLAN_NOT_APPROVED', $res['body']['error']['message']);
        $this->assertSame('draft', (string) $db->table('seo_planning_sessions')->where('session_ref', $ref)->value('status'));

        // Legacy paths: child plans are never executed or published directly.
        $child = \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->whereNotNull('planning_session_id')->firstOrFail();
        foreach (['execution-preview', 'execution-confirm'] as $action) {
            $res = $wf->handle($action, 'POST', ['plan_ref' => $child->plan_ref, 'month' => now()->format('Y-m'), 'writer_ids' => $writers, 'preview_hash' => 'x'], $actor);
            $this->assertSame(409, $res['status'], $action);
            $this->assertStringStartsWith('WORK_PLAN_ONLY', $res['body']['error']['message']);
        }
        $pub = app(\Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher::class)->publish($child, now()->format('Y-m'), $writers, $ownerId);
        $this->assertSame(409, $pub['status']);
        $this->assertSame('work_plan_only', $pub['body']['error']['code']);
        $this->assertSame(0, $tasks());

        // Approval assigns nothing.
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $this->assertSame(0, $tasks(), 'approval never assigns');
        $this->assertSame(0, SeoProject::query()->count());
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $hash = $plan['approval']['hash'];
        $this->assertCount($plan['totals']['planned'], $plan['approval']['items']);
        foreach (['' => 'WORK_PLAN_NOT_APPROVED', str_repeat('0', 64) => 'WORK_PLAN_CHANGED'] as $h => $code) {
            try {
                $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, (string) $h);
                $this->fail($code);
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith($code, $e->getMessage());
            }
        }
        // A reviewed item skipped after the Owner's review: the plan changed, nothing is assigned.
        $first = $plan['approval']['items'][0];
        [$type, $oid] = explode(':', $first['ref']);
        $item = SeoContentPlanItem::query()->where('object_type', $type)->where('object_id', (int) $oid)->where('site_id', $first['site_id'])->firstOrFail();
        $state = $item->state;
        $item->forceFill(['state' => 'skipped'])->save();
        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $hash);
            $this->fail('Changed data must be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('WORK_PLAN_CHANGED', $e->getMessage());
        }
        $this->assertSame(0, $tasks());
        $item->forceFill(['state' => $state])->save();

        // An Idea nobody approved is refused by the server and never approved on the way.
        $item->forceFill(['approved_at' => null])->save();
        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $hash);
            $this->fail('An unapproved Idea must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('IDEA_NOT_APPROVED', $e->getMessage());
        }
        $this->assertSame(0, $tasks());
        $this->assertNull($item->fresh()->approved_at);
        $this->approveIdeas();

        $result = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $hash);
        $this->assertSame(count($plan['approval']['items']), $result['assigned']);
        foreach ($plan['approval']['items'] as $row) {
            [$type, $oid] = explode(':', $row['ref']);
            $it = SeoContentPlanItem::query()->where('object_type', $type)->where('object_id', (int) $oid)->where('site_id', $row['site_id'])->firstOrFail();
            $task = $db->table('seo_project_tasks')->where('id', $it->task_id)->first();
            $this->assertSame((int) $row['staff_id'], (int) $db->table('seo_projects')->where('id', $task->project_id)->value('user_id'), 'approved employee');
            $this->assertSame((int) $row['site_id'], (int) $task->site_id, 'approved website');
        }
        $count = $tasks();
        // Second run (same, or resumed through schedule-deploy): no duplicates.
        $again = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $hash);
        $this->assertSame(0, $again['assigned']);
        $this->assertSame($count, $again['already_assigned']);
        $res = $wf->handle('schedule-deploy', 'POST', ['session_ref' => $ref, 'month' => now()->format('Y-m')], $actor);
        $this->assertSame(200, $res['status']);
        $this->assertSame(0, $res['body']['assigned']);
        $this->assertSame($count, $tasks());

        // Another employee, a cancelled and a deleted task are decisions of the Content Project: counted as handed over,
        // reported, never made again.
        $rows = SeoProjectTask::query()->orderBy('id')->get();
        $db->table('seo_projects')->where('id', $rows[0]->project_id)->update(['user_id' => $ownerId]);
        $rows[1]->forceFill(['status' => 'cancelled'])->save();
        $rows[2]->delete();
        $again = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId);
        $this->assertSame([0, $count], [$again['assigned'], $again['already_assigned']]);
        $this->assertSame($count, $tasks());
        $dropped = array_column($auto->board($ownerId, $this->sites, $ref)['progress']['dropped'], 'state', 'task_id');
        $this->assertSame([(int) $rows[1]->id => 'cancelled', (int) $rows[2]->id => 'deleted'], $dropped);

        // A live task on another website is wrong data: reported, never silently re-assigned.
        $tid = (int) $db->table('seo_project_tasks')->value('id');
        $db->table('seo_project_tasks')->where('id', $tid)->update(['site_id' => 999]);
        try {
            $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId);
            $this->fail('Conflict must be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('WORK_PLAN_CONFLICT', $e->getMessage());
            $this->assertStringContainsString('assigned_differently', $e->getMessage());
        }
        $this->assertSame($count, $tasks());
    }

    /** Planning → Content Project → Native Agent queue: what the Owner approved is exactly what can be written. */
    public function test_deployed_month_is_ready_to_write_in_the_native_generation_queue_for_new_and_rewrite(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $this->settingsMix($ownerId, 80);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 80], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $this->assertSame([], $this->generationQueue(), 'an approved plan is not work yet');

        $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $plan['approval']['hash']);

        $queued = $this->generationQueue();
        $this->assertCount(count($plan['approval']['items']), $queued);
        $this->assertSame(['create' => 16, 'rewrite' => 4], array_count_values(array_column($queued, 'type')), '80/20 kept through the handoff');
        $approved = array_column($plan['approval']['items'], 'site_id', 'ref');
        foreach ($queued as $item) {
            $this->assertSame(['awaiting', 'eligible'], [$item['state'], $item['eligibility']], $item['type'].' '.$item['title']);
            if ($item['type'] === 'rewrite') {
                $this->assertSame($item['site_id'], $approved['article:'.$item['article_id']] ?? null, 'the approved article of the same website');
            } else {
                $this->assertNull($item['article_id'], 'a new article has no source');
                $this->assertNotSame('', $item['keyword']);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function generationQueue(): array
    {
        $out = [];
        foreach ($this->sites as $siteId) {
            foreach (app(\Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService::class)->queue($siteId, now()->format('Y-m'))['items'] as $item) {
                $out[] = $item + ['site_id' => $siteId];
            }
        }

        return $out;
    }

    public function test_capacity_counts_assigned_and_in_review_once_per_article_and_never_over_assigns(): void
    {
        [$ownerId, $writers, $auto] = $this->automationFixture();
        $ledger = app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService::class);
        $month = now()->startOfMonth()->toDateString();
        $project = static fn (int $userId): SeoProject => SeoProject::query()->create(['name' => 'Cap '.uniqid('', true), 'user_id' => $userId, 'site_id' => null, 'month' => $month, 'status' => SeoProject::STATUS_MANUAL, 'kind' => SeoProject::KIND_MONTHLY, 'total_tasks' => 0]);
        $T = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::class;
        $seq = 0;
        $task = static function (SeoProject $p, array $attrs) use (&$seq, $T, $month): void {
            $T::query()->create($attrs + ['project_id' => (int) $p->id, 'site_id' => null, 'type' => $T::TYPE_CREATE,
                'source_content' => 'cap-'.(++$seq), 'keyword' => 'cap-kw-'.$seq, 'target_date' => $month, 'status' => $T::STATUS_PENDING]);
        };
        // One article edited three times counts once (reviewed); a second article waits for review.
        $p = $project($writers[0]);
        $task($p, ['article_id' => 70001, 'status' => $T::STATUS_PENDING]);
        $task($p, ['article_id' => 70001, 'status' => $T::STATUS_REVIEWING]);
        $task($p, ['article_id' => 70001, 'status' => $T::STATUS_COMPLETED]);
        $task($p, ['article_id' => 70002, 'status' => $T::STATUS_REVIEWING]);
        $task($p, ['article_id' => 70003, 'type' => $T::TYPE_REWRITE]);
        $b = $ledger->itemBreakdownByUserId([$writers[0]], now()->format('Y-m'))[$writers[0]];
        $this->assertSame(3, $b['total'], 'distinct articles, not edits');
        $this->assertSame(1, $b['reviewed'], 'approved tracked separately');
        $this->assertSame(1, $b['in_review']);
        $this->assertSame([2, 1], [$b['new'], $b['rewrite']]);

        // Owner rule: 30 per staff at 80/20 → 24 NEW + 6 REWRITE quota.
        $settings = app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService::class);
        $settings->setUserOverride($writers[1], 30);
        $this->settingsMix($ownerId, 80);
        $row = collect(app(PlanningCapacityService::class)->snapshot($ownerId, now()->format('Y-m'))['writers'])->firstWhere('id', $writers[1]);
        $this->assertSame([24, 6], [$row['quota_new'], $row['quota_rewrite']]);
        $settings->setUserOverride($writers[1], 10);

        // Scope: only eligible staff, only websites of their account.
        $cap = app(PlanningCapacityService::class);
        $stranger = User::query()->create(['name' => 'Other owner', 'email' => 'other-owner@test.local', 'password' => Hash::make('x'), 'role' => User::ROLE_OWNER, 'status' => User::STATUS_NORMAL]);
        DB::table('sites')->insert(['id' => 899, 'user_id' => $stranger->id, 'domain' => 'other.test', 'status' => 'active', 'ssl' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($cap->staffRefusal($ownerId, $writers[1], $this->sites[0]));
        $this->assertSame('site_out_of_staff_scope', $cap->staffRefusal($ownerId, $writers[1], 899));
        $this->assertSame('staff_not_eligible', $cap->staffRefusal($ownerId, (int) $stranger->id, $this->sites[0]));

        // Writer 1 fills up after the plan was analysed: the shortage is reported, nothing goes above capacity.
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        $auto->storeAgentResult($ownerId, $this->sites, $ref, $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15]), $ownerId, 'test-provider');
        $auto->approvePlan($ownerId, $this->sites, $ref, $ownerId);
        $this->approveIdeas();
        $q = $project($writers[0]);
        for ($i = 0; $i < 7; $i++) {
            $task($q, ['article_id' => 71000 + $i]);
        }
        $this->assertSame(10, $ledger->itemBreakdownByUserId([$writers[0]], now()->format('Y-m'))[$writers[0]]['total'], 'writer 1 full: 3 + 7');
        $plan = $auto->workPlan($ownerId, $this->sites, $ref);
        $planned = collect($plan['items'])->where('status', 'planned');
        $this->assertSame(0, $planned->where('staff_id', $writers[0])->count(), 'full staff gets nothing');
        $this->assertSame(10, $planned->count());
        // Target 17 (writer 1 had 3 of 10 at start), writer 1 filled since: 10 placed, exactly 7 reported short.
        $this->assertSame(7, $plan['totals']['unplaced'], 'exact shortage');
        $this->assertSame($plan['totals']['items'], $plan['totals']['planned'] + $plan['totals']['unplaced'] + $plan['totals']['held']);
        $this->assertNotNull(collect($plan['exceptions'])->firstWhere('key', 'capacity:unplaced'));
        $r = $auto->deployMonth($ownerId, $this->sites, $ref, now()->format('Y-m'), $ownerId, $plan['approval']['hash']);
        $this->assertSame(10, $r['assigned']);
        $this->assertSame(7, $r['unfilled']);
        foreach ($writers as $w) {
            $this->assertLessThanOrEqual(10, $ledger->itemBreakdownByUserId([$w], now()->format('Y-m'))[$w]['total']);
        }
    }

    public function test_agent_result_is_refused_unless_traceable_to_this_runs_planning_context_reads(): void
    {
        [$ownerId, , $auto] = $this->automationFixture();
        $msVersion = 2;
        $this->app->instance(PlanningAgentContextService::class, app(PlanningAgentContextService::class)->withSources(function (int $siteId) use (&$msVersion): array {
            $base = $this->prepareSources($siteId);
            $base['strategy']['version'] = $msVersion;

            return $base;
        }));
        $this->settingsMix($ownerId, 100);
        $ref = $auto->start($ownerId, $this->sites, ['duration_months' => 1, 'new_percent' => 100], $ownerId)['session']['session_ref'];
        $auto->advance($ownerId, $this->sites, $ref, $ownerId);
        [$s0, $s1] = [$this->sites[0], $this->sites[1]];
        $child = [['group' => 'new', 'title' => 'A', 'goal' => 'g', 'topics' => ['x'], 'sites' => [['site_id' => $s0, 'count' => 2]], 'reason' => 'r']];
        $good = $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 15, 15, 15, 15], $child, 'run_ok');
        $refuse = function (array $proposal, string $expect) use ($auto, $ownerId, $ref): void {
            try {
                $auto->storeAgentResult($ownerId, $this->sites, $ref, $proposal, $ownerId, 'test-provider');
                $this->fail('Must be refused: '.$expect);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($expect, $e->getMessage());
            }
        };
        $missing = $good;
        unset($missing['context_ref']);
        $refuse($missing, 'AGENT_CONTEXT_MISSING');
        $refuse(['run_id' => 'run_never'] + $good, 'context_not_read');
        $foreign = $good;
        $foreign['sites'][0]['sources'] = $good['sites'][1]['sources'];
        $refuse($foreign, 'foreign_site_ref');
        $forged = $good;
        $forged['sites'][0]['sources'][0] = 'wd:'.$s0.':99';
        $refuse($forged, 'ref_not_from_tool');
        $noMr = $good;
        $noMr['sites'][0]['sources'] = array_values(array_filter($noMr['sites'][0]['sources'], static fn (string $r): bool => ! str_starts_with($r, 'mr:')));
        $refuse($noMr, 'missing_source:market_research');
        $trend = $good;
        $trend['assessment']['growing_site_ids'] = [$s0];
        $refuse($trend, 'missing_source:gsc');
        $fakeTopic = $good;
        $fakeTopic['child_plans'][0]['sites'][0]['topic_refs'] = ['ms:'.$s0.':2:dir:invented'];
        $refuse($fakeTopic, 'ref_not_from_tool');
        $otherTopic = $good;
        $otherTopic['child_plans'][0]['sites'][0]['topic_refs'] = ['ms:'.$s1.':2:dir:d'.$s1];
        $refuse($otherTopic, 'foreign_site_ref');
        $noTopic = $good;
        $noTopic['child_plans'][0]['sites'][0]['topic_refs'] = [];
        $refuse($noTopic, 'missing_topic_id');
        $noMix = $good;
        $noMix['child_plans'][0]['sites'][0]['product_count'] = null;
        $refuse($noMix, 'product_count_missing_or_invalid');
        $rewrite = $good;
        $rewrite['child_plans'][0]['group'] = 'rewrite';
        $refuse($rewrite, 'rewrite_without_inventory');
        // Prepare changed after the reads: the result is on an old context.
        $msVersion = 3;
        $refuse($good, 'AGENT_CONTEXT_STALE');
        $attempts = json_decode((string) DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('session_ref', $ref)->value('meta'), true)['agent_attempts'];
        $this->assertFalse(end($attempts)['valid'], 'rejected attempts are kept, never become the plan');

        // Not enough data anywhere: kept as the Agent's note, nothing forced.
        $none = $this->tracedProposal($auto, $ownerId, $ref, [0, 0, 0, 0, 0, 0], [], 'run_none', $this->sites);
        $board = $auto->storeAgentResult($ownerId, $this->sites, $ref, $none, $ownerId, 'test-provider');
        $this->assertSame('analyzing', $board['phase']);
        $this->assertCount(6, $board['agent_insufficient']);
        $this->assertSame(0, \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->count());

        // One website insufficient, the rest decided from the tool: accepted, that website gets no weight.
        $partial = $this->tracedProposal($auto, $ownerId, $ref, [20, 20, 20, 20, 20, 0], [], 'run_partial', [$this->sites[5]]);
        $board = $auto->storeAgentResult($ownerId, $this->sites, $ref, $partial, $ownerId, 'test-provider');
        $this->assertSame('review', $board['phase']);
        $show = app(PlanningSessionService::class)->show($ownerId, $ref, $this->sites);
        $bySite = collect($show['agent_proposal']['sites'])->keyBy('site_id');
        $this->assertSame('insufficient', $bySite[$this->sites[5]]['decision']);
        $this->assertSame('decided', $bySite[$s0]['decision']);
        $this->assertContains('mr:'.$s0.':mrs_'.$s0, $bySite[$s0]['sources']);
        $this->assertSame('run_partial', $show['agent_proposal']['context_run_id']);
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->count(), 'nothing assigned');
    }

    private function settingsMix(int $ownerId, int $new): void
    {
        $capacity = app(PlanningCapacityService::class);
        $current = $capacity->ownerSettings($ownerId);
        $capacity->saveOwnerSettings($ownerId, ['projects_per_writer_month' => $current['projects_per_writer_month'], 'new_percent' => $new, 'rewrite_percent' => 100 - $new] + (isset($current['site_weights']) ? ['site_weights' => $current['site_weights']] : []), $ownerId);
    }

    protected function bootSchema(): void
    {
        foreach (['users', 'sites', 'user_meta', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'roles', 'permissions'] as $t) {
            Schema::dropIfExists($t);
        }
        // Spatie tables: Planning counts staff through the Content Project mapping (SEO role content_manager).
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default(User::ROLE_OWNER);
            $table->string('status')->default(User::STATUS_NORMAL);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_system')->nullable();
            $table->text('settings')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('user_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('domain');
            $table->string('status')->default('active');
            $table->boolean('ssl')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        $s = Schema::connection('omi_seo_ai');
        foreach ([
            'seo_task_keyword_claims', 'seo_project_task_events', 'seo_planning_execution_confirms', 'seo_planning_execution_records', 'seo_planning_quota_ledger',
            'seo_planning_gsc_sync_runs', 'seo_planning_gsc_site_states', 'seo_planning_session_revisions',
            'seo_planning_sessions', 'seo_planning_settings', 'seo_gsc_daily_metrics',
            'seo_gsc_collection_checkpoints', 'seo_gsc_site_daily_performance',
            'seo_content_plan_items', 'seo_content_plans', 'seo_content_quarantines',
            'seo_content_project_item_origins', 'seo_project_archive_items', 'seo_project_archives',
            'seo_project_tasks', 'seo_projects', 'articles', 'keywords', 'site_meta',
        ] as $t) {
            $s->dropIfExists($t);
        }
        $s->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->string('phrase');
            $t->timestamps();
        });
        foreach (['article_meta' => 'article_id', 'keyword_meta' => 'keyword_id'] as $table => $owner) {
            $s->create($table, function (Blueprint $t) use ($owner): void {
                $t->unsignedBigInteger($owner);
                $t->string('meta_key');
                $t->text('meta_value')->nullable();
            });
        }
        $s->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->string('kind', 32)->nullable();
            $t->date('month')->nullable();
            $t->integer('total_tasks')->default(0);
            $t->unsignedBigInteger('source_draft_project_id')->nullable();
            $t->text('meta')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('post_type', 32)->nullable();
            $t->text('description')->nullable();
            $t->date('target_date'); // required on the real table, which has no user_id
            $t->string('source_key', 191)->nullable();
            $t->string('type', 32)->nullable();
            $t->string('rewrite_mode', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->text('secondary_description')->nullable();
            $t->string('loai_san_pham', 500)->nullable();
            $t->text('rewrite_notes')->nullable();
            $t->date('planning_month')->nullable();
            $t->timestamp('planning_reviewed_at')->nullable();
            $t->unsignedBigInteger('planning_reviewed_by')->nullable();
            $t->json('embed_links')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['project_id', 'source_key'], 'seo_project_tasks_project_id_source_key_unique'); // as in production
            $t->softDeletes();
        });
        $s->create('seo_project_task_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('run_id')->nullable();
            $t->string('event', 64);
            $t->string('from_status', 50)->nullable();
            $t->string('to_status', 50)->nullable();
            $t->json('payload')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('seo_content_project_item_origins', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('project_task_id')->unique();
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->json('reason_codes')->nullable();
            $t->string('source_fingerprint', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('seo_project_archives', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->timestamp('restored_at')->nullable();
            $t->timestamps();
        });
        $s->create('seo_project_archive_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('seo_project_archive_id');
            $t->unsignedBigInteger('article_id')->nullable();
        });
        $s->create('seo_gsc_daily_metrics', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('property_id');
            $t->date('metric_date');
            $t->string('query', 500)->nullable();
            $t->string('page', 2048)->nullable();
            $t->unsignedInteger('clicks')->default(0);
            $t->unsignedInteger('impressions')->default(0);
            $t->decimal('position', 8, 3)->nullable();
            $t->char('data_hash', 64);
            $t->timestamps();
            $t->unique(['property_id', 'data_hash']);
        });
        $s->create('seo_content_plans', function (Blueprint $t): void {
            $t->id();
            $t->string('plan_ref', 40)->unique();
            $t->unsignedBigInteger('site_id');
            $t->string('language', 16)->nullable();
            $t->string('status', 24)->default('candidates');
            $t->string('source', 16)->default('agent');
            $t->unsignedInteger('requested_count')->default(0);
            $t->unsignedTinyInteger('rewrite_percent')->default(50);
            $t->string('article_scope', 24)->default('outside_projects');
            $t->string('title', 300)->nullable();
            $t->json('meta')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        $s->create('seo_content_plan_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('site_id');
            $t->string('kind', 16);
            $t->string('object_type', 16);
            $t->unsignedBigInteger('object_id');
            $t->string('reservation_key', 80)->nullable()->unique();
            $t->string('state', 16)->default('candidate');
            $t->json('original')->nullable();
            $t->json('proposal')->nullable();
            $t->json('embed_links')->nullable();
            $t->text('instruction')->nullable();
            $t->unsignedTinyInteger('urgency')->nullable();
            $t->unsignedInteger('regen_count')->default(0);
            $t->unsignedBigInteger('task_id')->nullable();
            $t->timestamps();
        });
        $s->create('seo_content_quarantines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('object_type', 16);
            $t->unsignedBigInteger('object_id');
        });
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_190000_create_seo_planning_v2_tables.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_191000_create_seo_planning_idea_runs_table.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_210000_create_seo_planning_gsc_sync_batches_table.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_26_100000_wave3_prepare_planning_guards.php')->up();
        if (! $s->hasTable('seo_content_project_idea_workspaces')) {
            (require dirname(__DIR__, 2).'/database/migrations/2026_11_27_100000_create_seo_content_project_idea_workspaces_table.php')->up();
        }
    }
}
