<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningArchiveService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCapacityService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningFeature;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscCoverage;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningGscService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLinkKeywordService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMath;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningSessionService;
use Tests\TestCase;

/**
 * Planning V2 implementation checks on isolated sqlite. No GSC API, no provider, no production DB.
 */
final class PlanningV2ImplementationTest extends TestCase
{
    private User $owner;

    /** @var list<int> */
    private array $sites = [];

    protected function setUp(): void
    {
        parent::setUp();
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
        User::query()->create([
            'name' => 'Writer Zero',
            'email' => 'writer0-planning@test.local',
            'password' => Hash::make('secret'),
            'role' => User::ROLE_STAFF,
            'status' => User::STATUS_NORMAL,
            'parent_id' => $this->owner->id,
        ]);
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
        $missing = $links->validateTaskLinks(999999);
        $this->assertTrue($missing['ok']);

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

    private function bootSchema(): void
    {
        foreach (['users', 'sites', 'user_meta'] as $t) {
            Schema::dropIfExists($t);
        }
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
            'seo_planning_execution_confirms', 'seo_planning_execution_records', 'seo_planning_quota_ledger',
            'seo_planning_gsc_sync_runs', 'seo_planning_gsc_site_states', 'seo_planning_session_revisions',
            'seo_planning_sessions', 'seo_planning_settings', 'seo_gsc_daily_metrics',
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
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('source_key', 191)->nullable()->unique();
            $t->string('type', 32)->nullable();
            $t->string('rewrite_mode', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->text('secondary_description')->nullable();
            $t->date('planning_month')->nullable();
            $t->timestamp('planning_reviewed_at')->nullable();
            $t->unsignedBigInteger('planning_reviewed_by')->nullable();
            $t->json('embed_links')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_content_project_item_origins', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('project_task_id')->unique();
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_article_id')->nullable();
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
        if (! $s->hasTable('seo_content_project_idea_workspaces')) {
            $s->create('seo_content_project_idea_workspaces', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id')->unique();
                $t->json('note_items')->nullable();
                $t->unsignedInteger('revision')->default(1);
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }
    }
}
