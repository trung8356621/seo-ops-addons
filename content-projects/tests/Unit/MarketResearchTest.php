<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Core\Addon\AddonDiscovery;
use App\Core\Addon\AddonReadinessValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\Foundation\WebsiteDirectionVersions;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchClusterResolver;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchException;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGscIntelligence;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchNoticeService;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchInputCollector;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchOutputValidator;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchWorkflow;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMarketResearchReadiness;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
use Tests\TestCase;

/**
 * Prepare Step 1.5 — Market Research. Isolated sqlite, synthetic fixtures, fake Drive. No provider, no network.
 */
class MarketResearchTest extends TestCase
{
    protected const OWNER = 77;

    protected const KEY = 'demo-backpacks';

    /** @var array<int, array<string, mixed>> */
    protected array $siteMap = [];

    protected object $drive;

    protected string $directionAt = '2026-12-10 10:00:00';

    protected ?string $strategyAt = '2026-12-12 10:00:00';

    /** @var (callable(): void)|null fires once inside input collection (simulates a concurrent start) */
    protected $race = null;

    /** @var array<string, mixed> */
    protected array $driveStatus = ['available' => true, 'status' => 'connected'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['seo-content-ai.market_research.gate' => 'advisory', 'seo-content-ai.market_research.max_age_days' => 180]);
        $this->configureDatabase();
        $schema = Schema::connection('omi_seo_ai');
        foreach (['seo_website_direction_versions', 'seo_market_research_finding_revisions', 'seo_market_research_notices', 'seo_market_research_links', 'seo_market_research_exports', 'seo_market_research_decisions', 'seo_market_research_snapshots', 'seo_market_research_imports', 'seo_market_research_findings', 'seo_market_research_sources', 'seo_market_research_sessions'] as $t) {
            $schema->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_18_090000_create_seo_market_research_tables.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090000_market_research_finding_revisions.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090100_create_website_direction_versions.php')->up();
        // The module is wired exactly like production: addon discovery -> readiness -> provider classes registered.
        $this->registerContentProjectsAddon();

        $this->siteMap = [
            9101 => ['owner_id' => self::OWNER, 'domain' => 'balo-a.test', 'industry_context_key' => self::KEY, 'industry_name' => 'Balo demo', 'core_revision_id' => 5, 'step0_ready' => true],
            9102 => ['owner_id' => self::OWNER, 'domain' => 'balo-b.test', 'industry_context_key' => self::KEY, 'industry_name' => 'Balo demo', 'core_revision_id' => 5, 'step0_ready' => true],
            9103 => ['owner_id' => self::OWNER, 'domain' => 'other.test', 'industry_context_key' => 'other-industry', 'industry_name' => 'Other', 'core_revision_id' => 9, 'step0_ready' => true],
            9104 => ['owner_id' => self::OWNER, 'domain' => 'unbound.test', 'industry_context_key' => null, 'step0_ready' => false],
            9201 => ['owner_id' => 88, 'domain' => 'tenant-b.test', 'industry_context_key' => self::KEY, 'industry_name' => 'Balo demo', 'core_revision_id' => 5, 'step0_ready' => true],
        ];
        $resolver = new MarketResearchClusterResolver;
        $resolver->setSiteSource(fn (int $id): ?array => $this->siteMap[$id] ?? null);
        $this->app->instance(MarketResearchClusterResolver::class, $resolver);

        $collector = new MarketResearchInputCollector;
        $collector->setIndustrySource(fn (int $siteId): array => $this->fireRace() + [
            'available' => true,
            'industry_context_key' => self::KEY,
            'name' => 'Balo demo',
            'core_revision_id' => $this->siteMap[$siteId]['core_revision_id'] ?? null,
            'core' => ['identity' => ['name' => 'Balo demo (synthetic)'], 'audiences' => [['name' => 'Phụ huynh']]],
            'discovery' => ['topics' => ['balo chống gù']],
            'breakout' => null,
            'match' => null,
            'cluster_website_directions' => [['site_id' => 9101, 'direction' => 'Synthetic direction A']],
        ]);
        $collector->setGscSource(static fn (array $siteIds): array => [
            'window' => ['start' => '2025-12-01', 'end' => '2026-11-30', 'days' => 365, 'query_window_days' => 90],
            'sites' => array_combine($siteIds, array_map(static fn (int $id): array => [
                'site_id' => $id,
                'available' => $id === 9101,
                'performance' => $id === 9101
                    ? ['days_with_data' => 365, 'source' => 'website_performance', 'total_12m' => ['clicks' => 9100, 'impressions' => 151000], 'seasonality' => ['peak_months' => ['2026-07', '2026-08']]]
                    : ['days_with_data' => 0, 'source' => 'none'],
                'queries' => $id === 9101
                    ? ['available' => true, 'distinct_queries' => 1840, 'lists' => ['top_impressions' => [['query' => 'balo học sinh', 'clicks' => 300, 'impressions' => 5000, 'position' => 8.1]]]]
                    : ['available' => false, 'distinct_queries' => 0, 'lists' => []],
                'captured_at' => '2026-12-15T07:00:00+07:00',
            ], $siteIds)),
        ]);
        $collector->setDriveStatusSource(fn (int $ownerId): array => $this->driveStatus);
        $this->app->instance(MarketResearchInputCollector::class, $collector);

        $this->drive = $this->fakeDrive(true);
        $this->app->instance(GoogleDriveStorage::class, $this->drive);
        $notices = $this->app->make(MarketResearchNoticeService::class);
        $notices->setDriveStatusSource(fn (int $ownerId): array => $this->driveStatus);
        $this->app->instance(MarketResearchNoticeService::class, $notices);
    }

    // ------------------------------------------------------------ lifecycle

    public function test_owner_starts_once_agent_submits_owner_approves_immutable_snapshot(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102, 9103, 9104];

        $started = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null, ['capabilities' => ['web_search']]);
        $this->assertFalse($started['reused']);
        $ref = $started['session']['session_ref'];
        $this->assertSame('awaiting_agent', $started['session']['status']);
        $this->assertSame([9101, 9102], $started['session']['cluster']['site_ids'], 'cluster = Owner websites bound to the same Industry key; other tenants excluded');
        $this->assertSame($ref, $svc->start(self::OWNER, self::OWNER, $scope, 9102, null)['session']['session_ref'], 'start is idempotent per cluster');
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->count());

        // Inputs reused automatically: approved Industry Context, website directions, GSC.
        $input = $svc->agentInput($ref, self::OWNER, $scope);
        $this->assertSame(MarketResearchContract::INPUT, $input['contract']);
        $this->assertSame(5, $input['input']['industry_context']['core_revision_id']);
        $this->assertSame('Synthetic direction A', $input['input']['sites'][0]['website_direction']['direction']);
        $this->assertSame(151000, $input['input']['sites'][0]['gsc']['performance']['total_12m']['impressions']);
        $this->assertSame('balo học sinh', $input['input']['sites'][0]['gsc']['queries']['lists']['top_impressions'][0]['query']);
        $citable = array_column($input['citable_sources'], null, 'ref');
        $this->assertSame('internal', $citable['SYS-INDUSTRY']['scope']);
        $this->assertArrayHasKey('SYS-GSC-9101', $citable);
        $this->assertArrayHasKey('SYS-GSCQ-9101', $citable);
        $this->assertArrayNotHasKey('SYS-GSC-9102', $citable, 'no GSC source for a blank property');
        $this->assertContains('competitor_traffic_tool', $input['capabilities']['missing'], 'missing paid tools are reported, not required');
        $this->assertSame([], $input['capabilities']['required']);
        // Declared is not available: an agent tool only counts after the claim probe verifies it.
        $this->assertSame('declared', $input['capabilities']['statuses']['web_search']['status']);
        $this->assertSame(['gsc', 'google_drive'], $input['capabilities']['verified']);
        $this->assertSame(['web_fetch', 'web_search', 'imported_research', 'missing_evidence'], array_column($input['input']['research_plan']['products_pricing']['fallback'], 'step'));
        $this->assertTrue($input['input']['research_plan']['competitors']['evidence']['external_required']);

        $claim = $svc->claim($ref, self::OWNER, $scope, 'desktop-agent', $this->probe());
        $this->assertEqualsCanonicalizing(['google_drive', 'gsc', 'web_search', 'web_fetch', 'serp_snapshot', 'trend_tool'], $claim['capabilities']['verified']);
        $this->assertSame('agent_probe', $claim['capabilities']['statuses']['serp_snapshot']['verified_by']);
        $this->assertNotEmpty($claim['lease_token']);
        try {
            $svc->claim($ref, self::OWNER, $scope);
            $this->fail('second claim must be refused while leased');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_leased', $e->errorCode());
        }

        // Invalid output: nothing stored except the validation record.
        $bad = $this->agentOutput($ref, $claim['lease_token']);
        unset($bad['sections']['seasonality']);
        $bad['sections']['market_demand']['findings'][0]['evidence_refs'] = [];
        $bad['sources'][0]['url'] = 'ftp://example.org/x';
        try {
            $svc->submit($ref, self::OWNER, $scope, $bad, self::OWNER);
            $this->fail('invalid output must be rejected');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_output_invalid', $e->errorCode());
            $codes = array_column($e->details()['validation']['issues'], 'code');
            $this->assertContains('section_required', $codes);
            $this->assertContains('verified_fact_unsourced', $codes);
            $this->assertContains('source_url_invalid', $codes);
        }
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_market_research_findings')->count());

        // Wrong lease token is refused.
        try {
            $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, 'not-the-token'), self::OWNER);
            $this->fail('lease mismatch must be refused');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_lease_mismatch', $e->errorCode());
        }

        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $claim['lease_token']), self::OWNER);
        $this->assertSame('review', $review['session']['status']);
        $this->assertSame(['verified_fact' => 7, 'inference' => 4, 'assumption' => 1, 'missing_evidence' => 1], $review['result']['claim_counts']);
        $basis = collect($review['result']['sections']['market_demand']['findings'])->pluck('evidence_basis', 'key')->all();
        $this->assertSame(['school-backpack-demand' => 'internal', 'demand-growth' => 'external'], $basis, 'internal GSC evidence is distinguished from external market evidence');
        $this->assertSame([], $review['actions']['approve_requires_ack'], 'no per-gap acknowledgement any more');
        $this->assertSame('single_version', $review['actions']['approval_mode']);
        $this->assertSame(['competitors/competitor-traffic-share', 'capability:competitor_traffic_tool'], array_column($review['unresolved_gaps']['items'], 'id'));
        $this->assertSame(['competitors' => 1], $review['unresolved_gaps']['by_section']);
        $this->assertSame(['competitor_traffic_tool'], $review['unresolved_gaps']['capabilities']);
        $s1 = collect($review['result']['sources'])->firstWhere('ref', 'S1');
        $this->assertSame('https://example.org/synthetic/school-bag-market-2026', $s1['url'], 'source URL preserved');
        $this->assertSame('2026-11-20', $s1['research_date'], 'publication date preserved');
        $this->assertNotNull($s1['retrieved_at'], 'retrieval date preserved');
        $this->assertSame('exported', $review['exports'][0]['status'], 'session archived to Drive automatically');
        $this->assertArrayHasKey('02-report.md', $this->drive->files);

        // Readiness: review pending is not ready.
        $readiness = $this->app->make(MarketResearchReadiness::class);
        $this->assertSame(['market_research_review_pending'], $readiness->site(self::OWNER, 9101)['reasons']);

        // One explicit approval of the version the Owner saw; a stale draft_hash is refused.
        try {
            $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, 'stale-hash');
            $this->fail('approval must name the current draft version');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_draft_changed', $e->errorCode());
        }
        // A connection that does not see the whole cluster cannot approve for it.
        try {
            $svc->approve($ref, self::OWNER, [9101], self::OWNER, $review['actions']['approve_requires_ack']);
            $this->fail('partial scope must not approve');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_scope_incomplete', $e->errorCode());
        }

        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], 'Đồng ý, bổ sung traffic sau.', $review['actions']['draft_hash']);
        $this->assertSame('approved', $approved['session']['status']);
        $snap = $approved['snapshot'];
        $this->assertSame(1, $snap['version']);
        $this->assertSame('ok', $snap['integrity']);
        $row = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->first();
        $this->assertSame(hash('sha256', $row->content), $row->content_hash);
        $doc = json_decode($row->content, true);
        $this->assertSame(MarketResearchContract::SNAPSHOT_V2, $doc['contract']);
        $this->assertSame(2, $doc['unresolved_gaps']['count'], 'unresolved gaps are stored with the approved version');
        $this->assertSame('single_version', $doc['approval']['mode']);
        $approvedDecision = DB::connection('omi_seo_ai')->table('seo_market_research_decisions')->where('decision', 'approved')->first();
        $this->assertSame(2, json_decode($approvedDecision->context, true)['unresolved_gaps']['count']);
        $this->assertSame('2026-12-15', $doc['research_date']);
        $this->assertSame(['competitors/competitor-traffic-share', 'capability:competitor_traffic_tool'], $doc['acknowledged_gaps']);
        $this->assertSame('missing_evidence', collect($doc['sections']['competitors']['findings'])->firstWhere('key', 'competitor-traffic-share')['claim_type']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_market_research_decisions')->where('decision', 'approved')->count());

        // Drive archive holds the verbatim snapshot (hash-equal) and a history index.
        $this->assertSame($row->content, $this->drive->files['snapshot.json']);
        $this->assertArrayHasKey('index.json', $this->drive->files);
        $this->assertContains('SEO-OPS/Market Research/demo-backpacks/snapshots/v001-'.$row->ref, $this->drive->folders);

        // Ready for every website of the cluster; consumers get the compact snapshot.
        $ready = $readiness->site(self::OWNER, 9102);
        $this->assertTrue($ready['ready']);
        $this->assertSame($row->ref, $ready['version']);
        $compact = $readiness->compactForSite(9101);
        $this->assertTrue($compact['available']);
        $this->assertSame(MarketResearchContract::COMPACT, $compact['contract']);
        $this->assertSame('verified_fact', $compact['sections']['market_demand']['findings'][0]['claim_type'], 'facts first for consumers');
        $this->assertSame([], $compact['sections']['competitors']['findings'] === [] ? [] : array_values(array_filter(array_column($compact['sections']['competitors']['findings'], 'claim_type'), static fn ($c): bool => $c === 'missing_evidence')), 'missing evidence is not analytical input');
        $this->assertSame(1, $compact['evidence_gaps']['count']);
        $this->assertSame('competitors/competitor-traffic-share', $compact['evidence_gaps']['items'][0]['id']);
        $this->assertSame(['competitor_traffic_tool'], $compact['evidence_gaps']['capabilities']);
        $this->assertSame(MarketResearchContract::consumerRules(), $compact['consumer_rules']);
        $this->assertArrayHasKey('internal_evidence', $compact['usage_rules']);
        $this->assertFalse($readiness->site(self::OWNER, 9103)['ready'], 'other industry cluster has its own research');
        $this->assertSame(['market_research_industry_required'], $readiness->site(self::OWNER, 9104)['reasons']);
    }

    public function test_refresh_versions_compare_and_history_never_rewritten(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $v1 = $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'));
        $v1Row = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $v1)->first();

        $refresh = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null, [], true);
        $this->assertSame('refresh', $refresh['session']['trigger']);
        $this->assertSame($v1, $refresh['session']['parent_snapshot_ref']);
        $ref = $refresh['session']['session_ref'];
        $input = $svc->agentInput($ref, self::OWNER, $scope);
        $this->assertSame($v1, $input['input']['previous_snapshot']['snapshot_ref'], 'agent sees the previous approved snapshot');
        $this->assertTrue($this->app->make(MarketResearchReadiness::class)->site(self::OWNER, 9101)['ready'], 'v1 stays current while v2 is researched');

        $out = $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope));
        // Strengthen an assumption, drop one finding, add one finding.
        $out['sections']['customer_segments']['findings'][1] = ['key' => 'teen-self-buyers', 'statement' => 'Học sinh THPT tự chọn mẫu và ưu tiên thiết kế.', 'claim_type' => 'verified_fact', 'confidence' => 'medium', 'evidence_refs' => ['S1']];
        array_pop($out['sections']['market_demand']['findings']);
        $out['sections']['market_trends']['findings'][] = ['key' => 'eco-fabric', 'statement' => 'Vải tái chế được nhắc đến nhiều hơn.', 'claim_type' => 'assumption'];
        $review = $svc->submit($ref, self::OWNER, $scope, $out, self::OWNER);
        $cmp = $review['comparison'];
        $this->assertTrue($cmp['has_changes']);
        $this->assertSame(1, $cmp['totals']['added']);
        $this->assertSame(1, $cmp['totals']['removed']);
        $this->assertSame(1, $cmp['totals']['strengthened']);
        $this->assertSame('strengthened', $cmp['sections']['customer_segments']['changed'][0]['evidence']);

        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, $review['actions']['approve_requires_ack']);
        $v2 = $approved['snapshot']['snapshot_ref'];
        $this->assertSame(2, $approved['snapshot']['version']);

        $v1After = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $v1)->first();
        $this->assertSame($v1Row->content, $v1After->content, 'superseded snapshot content untouched');
        $this->assertSame($v1Row->content_hash, $v1After->content_hash);
        $this->assertNotNull($v1After->superseded_at);

        $history = $svc->history(self::OWNER, $scope, 9101, null);
        $this->assertSame([2, 1], array_column($history['snapshots'], 'version'));
        $this->assertSame($v2, $history['current_snapshot']['snapshot_ref']);
        $this->assertSame($v1, $history['snapshots'][1]['snapshot_ref']);
        $this->assertSame($v2, $history['snapshots'][1]['superseded_by']);
        $this->assertSame('ok', $history['snapshots'][1]['integrity']);
        $this->assertCount(2, $history['sessions']);

        $diff = $svc->compare($v1, $v2, self::OWNER, $scope);
        $this->assertSame(['added' => 1, 'removed' => 1, 'changed' => 1], array_intersect_key($diff['totals'], array_flip(['added', 'removed', 'changed'])));
        $this->assertSame($v1, $svc->compare(null, $v2, self::OWNER, $scope)['base']['snapshot_ref'], 'default base = the snapshot it superseded');
        $this->assertSame($v2, $this->app->make(MarketResearchReadiness::class)->site(self::OWNER, 9102)['version']);
    }

    // ------------------------------------------------------------ gate integration

    public function test_prepare_gate_modes_enforce_advisory_off(): void
    {
        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(fn (int $siteId): array => $this->readyPrepareStatus());
        $this->assertInstanceOf(MarketResearchReadiness::class, $this->app->make(PlanningMarketResearchReadiness::class), 'readiness bound by the real addon provider, no manual binding');

        config(['seo-content-ai.market_research.gate' => 'enforce']);
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertFalse($r['ready'], 'enforce: no approved research blocks Planning');
        $step = collect($r['steps'])->firstWhere('key', 'market_research');
        $this->assertSame('required', $step['status']);
        $this->assertTrue($step['required']);
        $this->assertFalse($step['ready']);
        $this->assertSame('market_research', $r['next_step']['step']);
        $this->assertContains('market_research_required', array_column($r['blocking'], 'reason'));

        config(['seo-content-ai.market_research.gate' => 'advisory']);
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertTrue($r['ready'], 'advisory does not block');
        $step = collect($r['steps'])->firstWhere('key', 'market_research');
        $this->assertSame('advisory', $step['status']);
        $this->assertFalse($step['ready'], 'advisory is never a PASS without a snapshot');
        $this->assertSame('not_started', $r['sites'][0]['checks']['market_research']['state']);

        config(['seo-content-ai.market_research.gate' => 'off']);
        $step = collect($gate->evaluate(self::OWNER, [9101])['steps'])->firstWhere('key', 'market_research');
        $this->assertSame('disabled', $step['status']);
        $this->assertNull($step['ready']);

        config(['seo-content-ai.market_research.gate' => 'enforce']);
        $snapshotRef = $this->approveCycle($this->svc(), [9101, 9102], $this->agentOutput('__', '__'));
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        // New research does not invalidate the existing Direction (Owner decision 6), even in enforce mode.
        $this->assertTrue($r['ready'], 'a direction confirmed before the research stays in effect');
        $this->assertTrue($r['sites'][0]['checks']['website_direction']['ok']);
        $this->assertSame([], $r['sites'][0]['provenance']['outdated_by_market_research']);
        $this->assertSame(['website_direction'], $r['sites'][0]['provenance']['review_suggested']);
        $this->assertSame('website_direction_review_suggested', $r['sites'][0]['warnings'][0]['reason']);
        $this->assertSame(['approved', 'in_effect', 'review_suggested'], [$r['sites'][0]['lifecycle']['website_direction']['approval'], $r['sites'][0]['lifecycle']['website_direction']['effect'], $r['sites'][0]['lifecycle']['website_direction']['review']]);
        $this->assertSame([9101, 9102], collect($r['steps'])->firstWhere('key', 'website_direction')['review_suggested_site_ids']);
        $this->assertSame(['approved', 'in_effect', 'fresh'], [$r['sites'][0]['lifecycle']['market_research']['approval'], $r['sites'][0]['lifecycle']['market_research']['effect'], $r['sites'][0]['lifecycle']['market_research']['freshness']]);

        // Impact review outcome "keep": a kept link on the current snapshot ends the suggestion; no new version.
        DB::connection('omi_seo_ai')->table('seo_market_research_links')->insert(['consumer' => 'website_direction', 'site_id' => 9101, 'consumer_ref' => 'site:9101', 'snapshot_ref' => $snapshotRef, 'gate_mode' => 'kept', 'actor_id' => self::OWNER, 'created_at' => now()]);
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertSame('kept', $r['sites'][0]['lifecycle']['website_direction']['review']);
        $this->assertSame([], $r['sites'][0]['warnings']);
        $this->assertSame('review_suggested', $r['sites'][1]['lifecycle']['website_direction']['review'], 'per website');

        // Owner confirms a changed Direction after the research: the Strategy is flagged for impact review only.
        $this->directionAt = now()->addMinute()->toDateTimeString();
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertTrue($r['ready'], 'a direction change does not invalidate the strategy (O2)');
        $this->assertSame([], $r['sites'][0]['checks']['master_strategy']['reasons']);
        $this->assertContains('strategy_review_suggested', array_column($r['sites'][0]['warnings'], 'reason'));
        $this->strategyAt = now()->addMinutes(2)->toDateTimeString();
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertTrue($r['ready']);
        $this->assertNotContains('strategy_review_suggested', array_column($r['sites'][0]['warnings'], 'reason'));
        $this->assertSame($snapshotRef, $gate->provenance($r)['sites'][0]['provenance']['market_research_snapshot'], 'plan provenance pins the snapshot');


        // Industry Context changes after approval: stale, never silently accepted; history kept.
        $this->siteMap[9101]['core_revision_id'] = 6;
        $this->siteMap[9102]['core_revision_id'] = 6;
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertFalse($r['ready']);
        $this->assertContains('market_research_stale_industry_context', array_column($r['blocking'], 'reason'));
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->count(), 'stale snapshot is kept');

        // A website added to the cluster later is not covered by the old snapshot.
        $this->siteMap[9101]['core_revision_id'] = 5;
        $this->siteMap[9102]['core_revision_id'] = 5;
        $this->siteMap[9103]['industry_context_key'] = self::KEY;
        $this->siteMap[9103]['core_revision_id'] = 5;
        $this->assertSame(['market_research_site_not_covered'], $this->app->make(MarketResearchReadiness::class)->site(self::OWNER, 9103)['reasons']);

        // Expiry: an explicit warning, never an invalidation of the research in effect or of decisions built on it (O3).
        config(['seo-content-ai.market_research.max_age_days' => 30]);
        $this->travel(31)->days();
        $expired = $this->app->make(MarketResearchReadiness::class)->site(self::OWNER, 9101);
        $this->assertTrue($expired['ready']);
        $this->assertSame([], $expired['reasons']);
        $this->assertSame(['market_research_expired'], $expired['warnings']);
        $this->assertSame(['expired', 'expired'], [$expired['state'], $expired['freshness']]);
        $r = $gate->evaluate(self::OWNER, [9101, 9102]);
        $this->assertTrue($r['ready'], 'expired research does not block existing decisions');
        $this->assertContains('market_research_expired', array_column($r['sites'][0]['warnings'], 'reason'));
        $this->assertSame('expired', $r['sites'][0]['lifecycle']['market_research']['freshness']);
        $dir = $this->app->make(MarketResearchReadiness::class)->directionGate(self::OWNER, [9101, 9102]);
        $this->assertTrue($dir['allowed'], 'enforce: expired research warns before a direction confirmation');
        $this->assertSame(['market_research_expired'], $dir['warnings'][9101]);
    }

    public function test_gate_fails_closed_when_tables_are_missing(): void
    {
        config(['seo-content-ai.market_research.gate' => 'enforce']);
        Schema::connection('omi_seo_ai')->dropIfExists('seo_market_research_snapshots');
        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(fn (int $siteId): array => $this->readyPrepareStatus());
        $r = $gate->evaluate(self::OWNER, [9101]);
        $this->assertFalse($r['ready']);
        $this->assertSame(['market_research_unavailable'], $r['sites'][0]['checks']['market_research']['reasons']);
    }

    public function test_approval_refused_when_industry_context_changed_after_collection(): void
    {
        $svc = $this->svc();
        $ref = $svc->start(self::OWNER, self::OWNER, [9101, 9102], 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, [9101, 9102], $this->agentOutput($ref, $this->claimProbed($svc, $ref, [9101, 9102])), self::OWNER);
        $this->siteMap[9101]['core_revision_id'] = 6;
        $this->siteMap[9102]['core_revision_id'] = 6;
        try {
            $svc->approve($ref, self::OWNER, [9101, 9102], self::OWNER, $review['actions']['approve_requires_ack']);
            $this->fail('stale input must not be approved');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_input_stale', $e->errorCode());
        }
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->count());
    }

    // ------------------------------------------------------------ optional capabilities, imports, Drive

    public function test_drive_unavailable_and_missing_tools_do_not_block(): void
    {
        $this->app->instance(GoogleDriveStorage::class, $this->fakeDrive(false));
        $this->driveStatus = ['available' => false, 'status' => 'not_connected'];
        $svc = $this->svc();
        $started = $svc->start(self::OWNER, self::OWNER, [9101, 9102], 9101, null); // no capabilities declared
        $this->assertNotContains('google_drive', $started['session']['capabilities']['available']);
        $ref = $started['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, [9101, 9102], $this->agentOutput($ref, $this->claimProbed($svc, $ref, [9101, 9102])), self::OWNER);
        $this->assertSame('drive_unavailable', $review['exports'][0]['status']);
        $approved = $svc->approve($ref, self::OWNER, [9101, 9102], self::OWNER, $review['actions']['approve_requires_ack']);
        $this->assertSame('approved', $approved['session']['status'], 'Drive is an archive, never a gate');
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_exports')->where('status', 'drive_unavailable')->count());

        // Once Drive is connected the pending archives are retried.
        $drive = $this->fakeDrive(true);
        $this->app->instance(GoogleDriveStorage::class, $drive);
        $res = $this->workflow()->handle('export', 'POST', [], $this->actor([9101, 9102]));
        $this->assertCount(2, $res['body']['requeued_export_ids']);
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_exports')->where('status', 'exported')->count());
        $this->assertArrayHasKey('snapshot.json', $drive->files);
    }

    public function test_desktop_dataset_import_is_citable_evidence(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $envelope = $this->dataset();
        $import = $svc->import($ref, self::OWNER, $scope, $envelope, self::OWNER);
        $this->assertSame(2, $import['rows_stored']);
        $this->assertSame(180, $import['row_count'], 'total rows of the Desktop dataset are kept as metadata');
        $this->assertTrue($svc->import($ref, self::OWNER, $scope, $envelope, self::OWNER)['duplicate'], 'same dataset id is not imported twice');
        $again = $envelope;
        $again['dataset']['id'] = 'ds_other';
        $this->assertTrue($svc->import($ref, self::OWNER, $scope, $again, self::OWNER)['duplicate'], 'same file hash is not imported twice');

        foreach ([['dataset_type' => 'pdf'], ['vendor' => 'unknown'], ['mode' => 'live'], ['collected_at' => null], ['site_id' => 9201]] as $broken) {
            $bad = $envelope;
            $bad['dataset'] = array_merge($bad['dataset'], $broken, ['id' => 'ds_bad', 'file_hash' => 'x'.md5((string) json_encode($broken))]);
            try {
                $svc->import($ref, self::OWNER, $scope, $bad, self::OWNER);
                $this->fail('invalid dataset accepted: '.json_encode($broken));
            } catch (MarketResearchException $e) {
                $this->assertSame('market_research_import_invalid', $e->errorCode());
            }
        }

        $session = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame('verified', $session['session']['capabilities']['statuses']['imported_research']['status'], 'server verifies imported research');
        $this->assertSame(['dataset_id' => 'ds_01JFSYNTH', 'vendor' => 'semrush', 'dataset_type' => 'competitors', 'subject' => 'competitor'], array_intersect_key($session['imports'][0], array_flip(['dataset_id', 'vendor', 'dataset_type', 'subject'])));
        $input = $svc->agentInput($ref, self::OWNER, $scope);
        $this->assertSame('shop-a.test', $input['imported_data'][0]['rows'][0]['domain']);

        $out = $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope));
        $out['sections']['competitors']['findings'][1] = ['key' => 'competitor-traffic-share', 'statement' => 'shop-a.test có traffic tự nhiên ước tính cao nhất.', 'claim_type' => 'verified_fact', 'confidence' => 'medium', 'evidence_refs' => [$import['source_ref']]];
        $out['capabilities_missing'] = [];
        $review = $svc->submit($ref, self::OWNER, $scope, $out, self::OWNER);
        $this->assertSame([], $review['actions']['approve_requires_ack'], 'imported data closes the gap');
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER);
        $doc = json_decode((string) DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $approved['snapshot']['snapshot_ref'])->value('content'), true);
        $src = collect($doc['sources'])->firstWhere('ref', $import['source_ref']);
        $this->assertSame('import', $src['source_type']);
        $this->assertSame('2026-12-14', $src['research_date'], 'collected_at of the tool export is the research date');
        $this->assertSame('import.semrush', $src['tool'], 'Desktop seo-tool-catalog id preserved');
    }

    // ------------------------------------------------------------ external research discipline

    public function test_capabilities_must_be_verified_and_internal_evidence_is_not_market_evidence(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null, ['capabilities' => ['web_search', 'serp_snapshot', 'trend_tool', 'web_fetch']])['session']['session_ref'];
        // Probe: serp failed, trend tested 3 days ago, gsc cannot be self-verified.
        $probe = $this->probe();
        $probe[2]['status'] = 'failed';
        $probe[3]['checked_at'] = now()->subDays(3)->toIso8601String();
        $probe[] = ['capability' => 'gsc', 'status' => 'verified', 'checked_at' => now()->toIso8601String(), 'evidence' => 'x'];
        $claim = $svc->claim($ref, self::OWNER, $scope, 'desktop-agent', $probe);
        $this->assertSame(['probe_stale', 'capability_server_verified'], array_column($claim['probe_issues'], 'code'));
        $this->assertEqualsCanonicalizing(['google_drive', 'gsc', 'web_search', 'web_fetch'], $claim['capabilities']['verified']);

        $out = $this->agentOutput($ref, $claim['lease_token']);
        $out['sections']['market_demand']['findings'][0]['site_ids'] = []; // market-level fact backed only by GSC
        $out['sources'][] = ['ref' => 'S9', 'source_type' => 'web', 'url' => 'https://example.org/x', 'retrieved_at' => '2026-12-15T09:00:00+07:00'];
        try {
            $svc->submit($ref, self::OWNER, $scope, $out, self::OWNER);
            $this->fail('unverified capabilities and internal-only market facts must be rejected');
        } catch (MarketResearchException $e) {
            $byCode = [];
            foreach ($e->details()['validation']['issues'] as $i) {
                $byCode[$i['code']][] = $i['path'];
            }
            $this->assertSame(['sources[1].capability', 'sources[2].capability', 'capabilities_used'], array_slice($byCode['capability_not_verified'], 0, 3), 'serp (failed) and trend (stale probe) are not available');
            $this->assertSame(['sources[4].capability'], $byCode['source_capability_required']);
            $this->assertCount(1, $byCode['market_fact_internal_only']);
        }

        // Validator rules: freshness and retrieval date.
        $v = new MarketResearchOutputValidator;
        $extras = [['ref' => 'SYS-GSC-9101', 'source_type' => 'gsc', 'origin' => 'system'], ['ref' => 'SYS-WEB-9101', 'source_type' => 'website', 'origin' => 'system']];
        $o = $this->agentOutput('mr_x', '');
        $o['sources'][3]['published_at'] = '2025-01-01';
        $res = $v->validate($o, 'mr_x', $scope, $extras, ['web_search', 'web_fetch', 'serp_snapshot', 'trend_tool', 'gsc']);
        $this->assertTrue($res['ok'], (string) json_encode($res['issues']));
        $this->assertContains('source_outdated', array_column($res['warnings'], 'code'), 'price source older than 90 days is flagged');
        $o['sources'][0]['retrieved_at'] = '2026-12-17T12:00:00+07:00';
        $this->assertContains('retrieved_after_research_date', array_column($v->validate($o, 'mr_x', $scope, $extras, null)['issues'], 'code'));
    }

    // ------------------------------------------------------------ GSC intelligence

    public function test_gsc_intelligence_uses_12_months_bounded_aggregation_and_targeted_retrieval(): void
    {
        $this->seedGsc();
        $gsc = new MarketResearchGscIntelligence;
        $res = $gsc->forSites([9101, 9102], '2026-11-30');
        $site = $res['sites'][9101];
        $perf = $site['performance'];
        $this->assertSame('website_performance', $perf['source']);
        $this->assertSame(365, $perf['days_with_data']);
        $this->assertCount(12, $perf['monthly']);
        $this->assertSame(['2026-08', '2026-07'], array_slice($perf['seasonality']['peak_months'], 0, 2));
        $this->assertSame('up', $perf['trend']['direction']);
        $this->assertSame(28, $perf['windows']['last_28']['current']['days']);
        $this->assertNotNull($perf['windows']['last_90']['change']['impressions_pct']);

        $q = $site['queries'];
        $this->assertSame(120, $q['distinct_queries'], 'all queries counted, not only the top 50');
        $this->assertCount(50, $q['lists']['top_impressions']);
        $this->assertFalse($q['coverage']['pool_truncated']);
        $this->assertEquals(1.0, $q['coverage']['pool_impressions_share']);
        $this->assertSame('balo mới 2027', $q['lists']['new_28d'][0]['query']);
        $this->assertSame('balo q1', $q['lists']['rising_28d'][0]['query']);
        $this->assertNotEmpty($q['lists']['position_4_20_opportunities']);
        $this->assertFalse($res['sites'][9102]['available']);

        $t = $gsc->queries(9101, ['Q99', 'q42'], 365, 5, 'impressions', '2026-11-30');
        $this->assertSame(['balo q99', 'balo q42'], array_column($t['rows'], 'query'), 'case-insensitive term match');
        $this->assertFalse($t['truncated']);
        $this->assertSame(500, $gsc->queries(9101, [], 90, 10000, 'impressions', '2026-11-30')['limit'], 'targeted retrieval is bounded');

        // Fallback: no Website Performance rows -> sum of query rows, flagged.
        DB::connection('omi_seo_ai')->table('seo_gsc_site_daily_performance')->delete();
        $fallback = $gsc->forSites([9101], '2026-11-30')['sites'][9101];
        $this->assertSame('query_rows_sum', $fallback['performance']['source']);
        $this->assertNotEmpty(array_filter($fallback['limitations'], static fn (string $l): bool => str_contains($l, 'truy vấn ẩn danh')));

        // API: targeted retrieval only for an open session's websites.
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $actor = $this->actor([9101, 9102]);
        $ref = $provider->handle('market-research', 'start', 'POST', ['site_id' => 9101], $actor)['body']['session']['session_ref'];
        $api = $provider->handle('market-research', 'gsc-queries', 'GET', ['session_ref' => $ref, 'site_id' => 9101, 'terms' => 'q1', 'days' => 90], $actor);
        $this->assertSame(200, $api['status']);
        $this->assertSame('SYS-GSCQ-9101', $api['body']['source_ref']);
        $this->assertSame(403, $provider->handle('market-research', 'gsc-queries', 'GET', ['session_ref' => $ref, 'site_id' => 9201], $actor)['status']);
        $this->assertSame(422, $provider->handle('market-research', 'gsc-queries', 'GET', ['session_ref' => $ref], $actor)['status']);
    }

    // ------------------------------------------------------------ automation

    public function test_legacy_gap_acknowledgement_is_recorded_but_no_longer_required(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $hash = $review['actions']['gaps_hash'];
        try {
            $svc->acknowledgeGaps($ref, self::OWNER, $scope, self::OWNER, 'all', 'stale-hash');
            $this->fail('a changed gap list must not be acknowledged blindly');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_gaps_changed', $e->errorCode());
        }
        $acked = $svc->acknowledgeGaps($ref, self::OWNER, $scope, self::OWNER, 'all', $hash, 'Đã xem.');
        $this->assertSame([], $acked['actions']['approve_requires_ack']);
        $this->assertCount(2, $acked['actions']['acknowledged_gaps']);

        // Request changes + resubmission: acknowledgements of the previous attempt do not carry over (recorded only).
        $svc->requestChanges($ref, self::OWNER, $scope, self::OWNER, 'Bổ sung nguồn.');
        $again = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $this->assertSame([], $again['actions']['acknowledged_gaps']);
        $this->assertSame([], $again['actions']['approve_requires_ack'], 'approval never requires per-gap acknowledgement');
        $this->assertNotSame($hash, $again['actions']['gaps_hash']);
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $res = $provider->handle('market-research', 'acknowledge-gaps', 'POST', ['session_ref' => $ref, 'gap_ids' => 'all', 'gaps_hash' => $again['actions']['gaps_hash']], $this->actor($scope));
        $this->assertSame(200, $res['status']);
        // Old Desktop path (no draft_hash) still approves while require_draft_hash is off.
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER);
        $this->assertSame('approved', $approved['session']['status']);
        $ctx = json_decode((string) DB::connection('omi_seo_ai')->table('seo_market_research_decisions')->where('decision', 'approved')->value('context'), true);
        $this->assertCount(2, $ctx['legacy_acknowledged']);
        $this->assertFalse($ctx['hash_supplied']);
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_decisions')->where('decision', 'gaps_acknowledged')->count());
    }

    public function test_refresh_notices_stale_snapshots_and_drive_retry_after_reconnect(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $notices = $this->app->make(MarketResearchNoticeService::class);
        $this->assertSame(['research_missing'], $this->kinds($this->scan($notices, $scope)));

        $this->siteMap[9101]['direction_confirmed_at'] = '2026-12-01 08:00:00';
        $this->driveStatus = ['available' => false, 'status' => 'not_connected'];
        $this->app->instance(GoogleDriveStorage::class, $this->fakeDrive(false));
        $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'));
        $open = $this->scan($notices, $scope);
        $this->assertSame(['direction_review_suggested', 'drive_export_pending'], $this->kinds($open), 'approval suggests an impact review of the direction; research_missing resolved');
        $review = collect($open)->firstWhere('kind', 'direction_review_suggested');
        $this->assertSame('info', $review['severity']);
        $this->assertSame([], $review['context']['invalidates'], 'new research invalidates nothing');
        $this->assertSame(['website_direction'], $review['context']['impact_review']);
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_exports')->where('status', 'drive_unavailable')->count());

        // Drive reconnected: the scheduled scan pushes the pending archives without an Owner action.
        $drive = $this->fakeDrive(true);
        $this->app->instance(GoogleDriveStorage::class, $drive);
        $this->driveStatus = ['available' => true, 'status' => 'connected'];
        $stats = $notices->scan(self::OWNER, $scope);
        $this->assertSame(2, $stats['exports_requeued']);
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_exports')->where('status', 'exported')->count());
        $this->assertArrayHasKey('snapshot.json', $drive->files);
        $this->assertNotContains('drive_export_pending', $this->kinds($this->scan($notices, $scope)));

        // Dismissed notices stay dismissed for the same condition.
        $dirNotice = collect($notices->forOwner(self::OWNER, $scope))->firstWhere('kind', 'direction_review_suggested');
        $notices->dismiss($dirNotice['notice_id'], self::OWNER, $scope, self::OWNER);
        $this->assertNotContains('direction_review_suggested', $this->kinds($this->scan($notices, $scope)));

        // Expiry approaching, then expired: notices only, history untouched.
        $this->travel(160)->days();
        $this->assertContains('snapshot_expiring', $this->kinds($this->scan($notices, $scope)));
        $this->travel(30)->days();
        $kinds = $this->kinds($this->scan($notices, $scope));
        $this->assertContains('snapshot_expired', $kinds);
        $this->assertNotContains('snapshot_expiring', $kinds);
        $expired = $this->app->make(MarketResearchReadiness::class)->site(self::OWNER, 9101);
        $this->assertSame([true, ['market_research_expired']], [$expired['ready'], $expired['warnings']], 'expired is a warning, not an invalidation (O3)');
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->count());

        // Refresh + approval resolves the stale notices.
        $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'), true);
        $this->assertNotContains('snapshot_expired', $this->kinds($this->scan($notices, $scope)));
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->count());

        $res = $this->app->make(ContentPlanningWorkflowProvider::class)->handle('market-research', 'notices', 'GET', ['status' => 'all'], $this->actor($scope));
        $this->assertSame(200, $res['status']);
        $this->assertContains('resolved', array_column($res['body']['notices'], 'status'));
    }

    // ------------------------------------------------------------ concurrency & recovery

    public function test_concurrent_start_reuses_the_winner_and_lease_expiry_recovers(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        // Another request creates the cluster session between our open-session check and our insert.
        $this->race = function (): void {
            DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->insert([
                'ref' => 'mr_concurrent', 'owner_user_id' => self::OWNER, 'industry_context_key' => self::KEY, 'site_ids' => '[9101,9102]',
                'status' => 'awaiting_agent', 'open_lock' => MarketResearchService::openLock(self::OWNER, self::KEY), 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $started = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null);
        $this->assertTrue($started['reused']);
        $this->assertSame('mr_concurrent', $started['session']['session_ref']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->count(), 'unique open lock prevents a duplicate open session');
        $svc->cancel('mr_concurrent', self::OWNER, $scope, self::OWNER, 'test');
        $this->assertNull(DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->where('ref', 'mr_concurrent')->value('open_lock'), 'closing releases the lock');

        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $first = $this->claimProbed($svc, $ref, $scope);
        // Agent crashes; lease expires; another agent recovers the session.
        $this->travel(91)->minutes();
        $this->assertTrue($svc->queue(self::OWNER, $scope)[0]['claimable']);
        $second = $this->claimProbed($svc, $ref, $scope);
        try {
            $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $first), self::OWNER);
            $this->fail('the crashed agent must not overwrite the recovered session');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_lease_mismatch', $e->errorCode());
        }
        $this->assertSame('review', $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $second), self::OWNER)['session']['status']);

        // Two clusters research in parallel; they never share sessions or snapshots.
        $other = $svc->start(self::OWNER, self::OWNER, [9103], 9103, null);
        $this->assertFalse($other['reused']);
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->whereNotNull('open_lock')->count());
    }

    public function test_direction_gate_needs_an_approved_report_in_enforce_and_advisory(): void
    {
        $readiness = $this->app->make(MarketResearchReadiness::class);
        config(['seo-content-ai.market_research.gate' => 'enforce']);
        $gate = $readiness->directionGate(self::OWNER, [9101, 9102]);
        $this->assertFalse($gate['allowed']);
        $this->assertSame(['market_research_required'], $gate['blocked'][9101]);
        // Owner rule (FlaUI P1): no approved report ⇒ no new Direction, in advisory mode too.
        config(['seo-content-ai.market_research.gate' => 'advisory']);
        $gate = $readiness->directionGate(self::OWNER, [9101, 9102]);
        $this->assertFalse($gate['allowed'], 'advisory: research not approved blocks the confirmation');
        $this->assertSame(['market_research_required'], $gate['blocked'][9102]);
        // A session waiting for the Owner's approval is still not approved research.
        $svc = $this->svc();
        $ref = $svc->start(self::OWNER, self::OWNER, [9101, 9102], 9101, null)['session']['session_ref'];
        $template = $this->agentOutput('__', '__');
        $template['session_ref'] = $ref;
        $template['lease_token'] = $this->claimProbed($svc, $ref, [9101, 9102]);
        $review = $svc->submit($ref, self::OWNER, [9101, 9102], $template, self::OWNER);
        $gate = $readiness->directionGate(self::OWNER, [9101, 9102]);
        $this->assertFalse($gate['allowed']);
        $this->assertSame(['market_research_review_pending'], $gate['blocked'][9101]);
        config(['seo-content-ai.market_research.gate' => 'off']);
        $this->assertTrue($readiness->directionGate(self::OWNER, [9101])['allowed'], 'off: research is not used');

        // Approved once, with findings still missing evidence: the confirmation is allowed (no per-finding work).
        config(['seo-content-ai.market_research.gate' => 'advisory']);
        $snap = $svc->approve($ref, self::OWNER, [9101, 9102], self::OWNER, $review['actions']['approve_requires_ack'])['snapshot']['snapshot_ref'];
        $row = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $snap)->first();
        $this->assertNotSame([], $svc->snapshotGapIds($row), 'fixture: the approved report keeps findings without evidence');
        $gate = $readiness->directionGate(self::OWNER, [9101, 9102]);
        $this->assertTrue($gate['allowed']);
        $this->assertSame($snap, $gate['snapshot_ref']);
        config(['seo-content-ai.market_research.gate' => 'enforce']);
        $this->assertTrue($readiness->directionGate(self::OWNER, [9101, 9102])['allowed']);

        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/Foundation/IndustryContextNativeService.php');
        $this->assertMatchesRegularExpression('/\$saved = \$this->saveDirectionDrafts\(\$key.*?marketResearchDirectionGate.*?MARKET_RESEARCH_REQUIRED/s', $source, 'drafts are saved before the confirmation gate');
    }

    // ------------------------------------------------------------ API contract

    public function test_manager_workflow_api_contract_and_scope(): void
    {
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $this->assertContains('market-research', $provider->workflows());
        $actor = $this->actor([9101, 9102, 9104]);

        $contract = $provider->handle('market-research', 'contract', 'GET', [], $actor);
        $this->assertSame(200, $contract['status']);
        $this->assertSame(MarketResearchWorkflow::API, $contract['body']['api']);
        $this->assertSame(array_keys(MarketResearchContract::SECTIONS), $contract['body']['output_schema']['properties']['sections']['required']);

        $this->assertSame(405, $provider->handle('market-research', 'start', 'GET', [], $actor)['status']);
        $this->assertSame(404, $provider->handle('market-research', 'nope', 'GET', [], $actor)['status']);
        $this->assertSame(403, $provider->handle('market-research', 'start', 'POST', ['site_id' => 9201], $actor)['status'], 'other tenant site is out of scope');
        $this->assertSame(423, $provider->handle('market-research', 'start', 'POST', ['site_id' => 9104], $actor)['status'], 'unbound website cannot start');

        $start = $provider->handle('market-research', 'start', 'POST', ['site_id' => 9101, 'capabilities' => ['web_search', 'serp_snapshot']], $actor);
        $this->assertSame(201, $start['status']);
        $ref = $start['body']['session']['session_ref'];
        $this->assertSame(200, $provider->handle('market-research', 'start', 'POST', ['site_id' => 9102], $actor)['status'], 'reuse returns 200');

        $queue = $provider->handle('market-research', 'queue', 'GET', [], $actor);
        $this->assertSame($ref, $queue['body']['sessions'][0]['session_ref']);
        $claim = $provider->handle('market-research', 'claim', 'POST', ['session_ref' => $ref, 'agent' => 'desktop-agent', 'capability_probe' => $this->probe()], $actor);
        $this->assertSame(200, $claim['status']);
        $token = $claim['body']['lease_token'];
        $this->assertSame(MarketResearchContract::INPUT, $claim['body']['input']['contract']);

        $out = $this->agentOutput($ref, $token);
        unset($out['lease_token']);
        $invalid = $out;
        $invalid['sections']['market_demand']['findings'][1]['evidence_refs'] = [];
        $bad = $provider->handle('market-research', 'submit', 'POST', ['session_ref' => $ref, 'lease_token' => $token, 'output' => $invalid], $actor);
        $this->assertSame(422, $bad['status']);
        $this->assertSame('market_research_output_invalid', $bad['body']['error']['code']);
        $this->assertSame('inference_without_basis', $bad['body']['error']['details']['validation']['issues'][0]['code']);

        $ok = $provider->handle('market-research', 'submit', 'POST', ['session_ref' => $ref, 'lease_token' => $token, 'output' => $out], $actor);
        $this->assertSame(200, $ok['status']);
        $preview = $provider->handle('market-research', 'export-preview', 'GET', ['session_ref' => $ref], $actor);
        $this->assertSame(['00-input.json', '01-result.json', '02-report.md', '03-sources.json', '04-finding-revisions.json'], array_column($preview['body']['files'], 'name'));
        $this->assertStringContainsString('[Thiếu bằng chứng]', $preview['body']['files'][2]['content']);

        $changes = $provider->handle('market-research', 'request-changes', 'POST', ['session_ref' => $ref, 'note' => 'Bổ sung nguồn cho xu hướng.'], $actor);
        $this->assertSame('awaiting_agent', $changes['body']['session']['status']);
        $token2 = $provider->handle('market-research', 'claim', 'POST', ['session_ref' => $ref, 'capability_probe' => $this->probe()], $actor)['body']['lease_token'];
        $again = $provider->handle('market-research', 'submit', 'POST', ['session_ref' => $ref, 'lease_token' => $token2, 'output' => $out], $actor);
        $this->assertSame(200, $again['status']);
        $this->assertSame(3, $again['body']['session']['attempt'], 'attempts count every submission, invalid ones included');
        $this->assertContains('resubmitted', array_column($again['body']['decisions'], 'decision'));

        $approve = $provider->handle('market-research', 'approve', 'POST', ['session_ref' => $ref, 'acknowledge_gaps' => $again['body']['actions']['approve_requires_ack']], $actor);
        $this->assertSame(200, $approve['status']);
        $snapRef = $approve['body']['snapshot']['snapshot_ref'];

        $status = $provider->handle('market-research', 'status', 'GET', [], $actor);
        $this->assertSame('advisory', $status['body']['gate_mode']);
        $this->assertSame([true, true, false], array_column($status['body']['sites'], 'ready'));
        $overview = $provider->handle('market-research', 'overview', 'GET', [], $actor);
        $this->assertSame('refresh_optional', $overview['body']['clusters'][0]['next_action']);
        $this->assertSame(9104, $overview['body']['unbound_sites'][0]['site_id']);
        $compact = $provider->handle('market-research', 'snapshot', 'GET', ['site_id' => 9102, 'format' => 'compact'], $actor);
        $this->assertSame($snapRef, $compact['body']['snapshot']['snapshot_ref']);

        // Another tenant's connection cannot read it.
        $other = new ExternalAgentManagerActor(88, 2, [9201], 'owner', 88);
        $this->assertSame(404, $provider->handle('market-research', 'session', 'GET', ['session_ref' => $ref], $other)['status']);
        $this->assertSame(404, $provider->handle('market-research', 'snapshot', 'GET', ['snapshot_ref' => $snapRef], $other)['status']);
        $this->assertSame(409, $provider->handle('market-research', 'approve', 'POST', ['session_ref' => $ref], $actor)['status'], 'an approved session cannot be approved again');
    }

    public function test_validator_rejects_secrets_and_reserved_refs(): void
    {
        $v = new MarketResearchOutputValidator;
        $out = $this->agentOutput('mr_x', '');
        $out['sections']['market_trends']['findings'][0]['statement'] = 'Key sk-live-ABCDEFGHIJKLMNOPQRSTUV leaked';
        $out['sources'][] = ['ref' => 'SYS-GSC-9101', 'source_type' => 'gsc', 'retrieved_at' => '2026-12-15'];
        $res = $v->validate($out, 'mr_x', [9101, 9102], [['ref' => 'SYS-GSC-9101', 'source_type' => 'gsc', 'origin' => 'system', 'verifiable' => true]]);
        $codes = array_column($res['issues'], 'code');
        $this->assertContains('secret_detected', $codes);
        $this->assertContains('source_ref_reserved', $codes);

        $out = $this->agentOutput('mr_x', '');
        $out['sections']['content_gaps']['findings'][0]['site_ids'] = [9201];
        $this->assertContains('site_outside_cluster', array_column($v->validate($out, 'mr_x', [9101, 9102], [['ref' => 'SYS-GSC-9101', 'source_type' => 'gsc', 'origin' => 'system'], ['ref' => 'SYS-WEB-9101', 'source_type' => 'website', 'origin' => 'system']])['issues'], 'code'));
    }

    // ------------------------------------------------------------ decision lifecycle: finding revisions, single approval

    public function test_new_research_suggests_a_direction_review_and_never_invalidates_it(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $versions = $this->app->make(WebsiteDirectionVersions::class);
        $notices = $this->app->make(MarketResearchNoticeService::class);
        $v1 = $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'));
        $v1Row = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $v1)->first();
        $gaps = $svc->snapshotGapIds($v1Row);
        $this->assertNotEmpty($gaps);

        // Owner confirms a direction on v1 that knowingly relies on one evidence gap.
        $this->assertSame(['version' => 1, 'created' => true], $versions->record(9101, self::KEY, 'Định hướng A', null, ['Ưu tiên: balo chống gù'], $v1, [$gaps[0]], self::OWNER));
        DB::connection('omi_seo_ai')->table('seo_market_research_links')->insert(['consumer' => 'website_direction', 'site_id' => 9101, 'consumer_ref' => 'site:9101', 'snapshot_ref' => $v1, 'gate_mode' => 'advisory', 'actor_id' => self::OWNER, 'created_at' => now()]);
        $this->siteMap[9101]['direction_confirmed_at'] = now()->toDateTimeString();
        $state = $versions->reviewState(9101, $v1, $v1Row->approved_at, $this->siteMap[9101]['direction_confirmed_at']);
        $this->assertSame(['current', [$gaps[0]]], [$state['state'], $state['depends_on_gaps']]);
        $this->assertNotContains('direction_review_suggested', $this->kinds($this->scan($notices, $scope)));

        // New research is approved: the direction stays in effect, an impact review is suggested.
        $this->travel(1)->minutes();
        $v2 = $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'), true);
        $v2Row = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $v2)->first();
        $state = $versions->reviewState(9101, $v2, $v2Row->approved_at, $this->siteMap[9101]['direction_confirmed_at']);
        $this->assertSame(['review_suggested', $v1, 1], [$state['state'], $state['reviewed_snapshot_ref'], $state['version']]);
        $active = $versions->active(9101);
        $this->assertSame(['active', 'Định hướng A', $v1, ['Ưu tiên: balo chống gù']], [$active['status'], $active['direction'], $active['based_on_snapshot_ref'], $active['period_priorities']]);
        $this->assertCount(1, $versions->history(9101), 'research never writes a direction version');
        $review = collect($this->scan($notices, $scope))->firstWhere('kind', 'direction_review_suggested');
        $this->assertSame(['info', 9101, 1, $v1, []], [$review['severity'], $review['context']['site_id'], $review['context']['direction_version'], $review['context']['reviewed_snapshot_ref'], $review['context']['invalidates']]);

        // Owner keeps the direction on v2: provenance link only, notice resolves, still version 1.
        DB::connection('omi_seo_ai')->table('seo_market_research_links')->insert(['consumer' => 'website_direction', 'site_id' => 9101, 'consumer_ref' => 'site:9101', 'snapshot_ref' => $v2, 'gate_mode' => 'kept', 'actor_id' => self::OWNER, 'created_at' => now()]);
        $notices->afterDirectionDecision(self::OWNER, self::KEY);
        $this->assertNotContains('direction_review_suggested', $this->kinds($notices->forOwner(self::OWNER, $scope)));
        $this->assertSame('kept', $versions->reviewState(9101, $v2, $v2Row->approved_at, $this->siteMap[9101]['direction_confirmed_at'])['state']);
        $this->assertSame(1, $versions->active(9101)['version']);

        // Owner confirms an actual change on v2: version 2, version 1 superseded and kept.
        $this->assertSame(['version' => 2, 'created' => true], $versions->record(9101, self::KEY, 'Định hướng A2', null, null, $v2, [], self::OWNER, 'đổi theo v2'));
        $this->assertSame([[2, 'active', $v2], [1, 'superseded', $v1]], array_map(static fn (array $v): array => [$v['version'], $v['status'], $v['based_on_snapshot_ref']], $versions->history(9101)));
    }

    public function test_red_findings_are_excluded_downstream_after_approval_with_unresolved_gaps(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $this->approveCycle($svc, $scope, $this->agentOutput('__', '__'));
        $snap = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $ref)->first();
        $doc = json_decode((string) $snap->content, true);
        $this->assertGreaterThan(0, $doc['unresolved_gaps']['count'], 'approved with unresolved red findings');
        $compact = $svc->compactContent($snap);
        $types = [];
        foreach ($compact['sections'] as $section) {
            foreach ((array) ($section['findings'] ?? []) as $f) {
                $types[] = $f['claim_type'];
            }
        }
        $this->assertNotContains('missing_evidence', $types, 'Direction, Strategy and Planning never get red findings as input');
        $this->assertSame([], array_diff(array_unique($types), ['verified_fact', 'inference', 'assumption']));
        $this->assertSame(array_sum($doc['unresolved_gaps']['by_section']), $compact['evidence_gaps']['count'], 'finding gaps kept separately');
        $this->assertSame($doc['unresolved_gaps']['capabilities'], $compact['evidence_gaps']['capabilities'], 'capability gaps kept separately');
        $this->assertSame($svc->snapshotGapIds($snap), array_column($compact['evidence_gaps']['items'], 'id'));
        $research = $svc->compactContent($snap, 'research');
        $this->assertContains('missing_evidence', array_merge(...array_map(static fn (array $s): array => array_column((array) ($s['findings'] ?? []), 'claim_type'), array_values($research['sections']))), 'the research agent still sees them');
    }

    /**
     * Production case mr_01ma56p9…: all gaps acknowledged, then rejected 6 s later with the old one-click button.
     * The rejected research must stay visible (overview latest_session), keep every finding, and be reopenable for
     * review IN PLACE (same ref, ids, revisions, decision log) without any agent run.
     */
    public function test_a_rejected_session_stays_visible_and_reopens_in_place_without_an_agent_run(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $actor = $this->actor($scope);
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $db = DB::connection('omi_seo_ai');
        $sid = (int) $db->table('seo_market_research_sessions')->where('ref', $ref)->value('id');
        $ids0 = $db->table('seo_market_research_findings')->where('session_id', $sid)->orderBy('id')->pluck('revision', 'id')->all();
        $gapId = (int) collect($review['gaps'])->firstWhere('id', 'competitors/competitor-traffic-share')['finding_id'];
        $serp = ['ref' => 'SERP-ab12cd34', 'title' => 'SERP', 'url' => 'https://www.google.com/search?q=balo', 'retrieved_at' => now()->subHour()->toIso8601String(), 'excerpt' => 'Top 10'];
        $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $gapId, 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Hai đối thủ chiếm top 3.', 'claim_type' => 'verified_fact', 'confidence' => 'medium', 'evidence_refs' => ['SERP-ab12cd34']], 'evidence' => [$serp]]);
        $svc->acknowledgeGaps($ref, self::OWNER, $scope, self::OWNER, 'all', $svc->show($ref, self::OWNER, $scope)['actions']['gaps_hash']);
        $rejected = $svc->reject($ref, self::OWNER, $scope, self::OWNER, null);
        $this->assertSame('rejected', $rejected['session']['status']);
        $this->assertTrue($rejected['actions']['can_reopen']);
        $this->assertFalse($rejected['actions']['can_approve']);
        $runs0 = $db->table('seo_market_research_sessions')->count();

        // Visible, not "no research": the cluster has no open session and no snapshot, but a latest (rejected) session.
        $ov = $this->workflow()->handle('overview', 'GET', [], $actor)['body']['clusters'][0];
        $this->assertNull($ov['open_session']);
        $this->assertNull($ov['current_snapshot']);
        $this->assertSame('start', $ov['next_action']);
        $this->assertSame($ref, $ov['latest_session']['session_ref']);
        $this->assertSame('rejected', $ov['latest_session']['status']);
        $this->assertSame('rejected', $ov['latest_session']['last_decision']['decision']);
        $this->assertSame(count($ids0), $ov['latest_session']['findings']);
        // Cluster level: the same answer whichever website of the cluster is asked about.
        foreach ($scope as $site) {
            $this->assertSame($ref, $svc->history(self::OWNER, $scope, $site, null)['sessions'][0]['session_ref']);
        }

        // Partial scope cannot reopen; nor can a non-rejected session.
        try {
            $svc->reopen($ref, self::OWNER, [9101], self::OWNER, null);
            $this->fail('partial scope must not reopen');
        } catch (MarketResearchException $e) {
            $this->assertContains($e->httpStatus(), [403, 404]);
        }

        $reopened = $this->workflow()->handle('reopen', 'POST', ['session_ref' => $ref, 'note' => 'Từ chối nhầm'], $actor)['body'];
        $this->assertSame('review', $reopened['session']['status']);
        $this->assertSame($ref, $reopened['session']['session_ref']);
        $this->assertTrue($reopened['actions']['can_approve']);
        $this->assertSame($runs0, $db->table('seo_market_research_sessions')->count(), 'no new session, no agent run');
        $this->assertSame($ids0 === [] ? [] : array_keys($ids0), $db->table('seo_market_research_findings')->where('session_id', $sid)->orderBy('id')->pluck('id')->all(), 'same finding ids');
        $this->assertSame(2, (int) $db->table('seo_market_research_findings')->where('id', $gapId)->value('revision'), 'revisions kept');
        $this->assertCount(2, $svc->findingHistory($ref, self::OWNER, $scope, $gapId)['revisions']);
        $this->assertSame(['gaps_acknowledged', 'rejected', 'reopened'], array_values(array_filter(array_column($reopened['decisions'], 'decision'), static fn ($d): bool => in_array($d, ['gaps_acknowledged', 'rejected', 'reopened'], true))));
        $ov = $this->workflow()->handle('overview', 'GET', [], $actor)['body']['clusters'][0];
        $this->assertSame(['session_ref' => $ref, 'status' => 'review', 'trigger' => 'start', 'has_changes' => true, 'changed_findings' => null], $ov['open_session']);
        $this->assertNull($ov['latest_session']);

        // Reopen twice is refused; a second open session in the cluster blocks reopening another rejected one.
        try {
            $svc->reopen($ref, self::OWNER, $scope, self::OWNER, null);
            $this->fail('only rejected sessions reopen');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_invalid_transition', $e->errorCode());
        }

        // Approval of the reopened draft works with unresolved gaps (single approval), snapshot as usual.
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $reopened['actions']['draft_hash']);
        $this->assertSame('approved', $approved['session']['status']);
        $this->assertNotNull($approved['snapshot']['snapshot_ref']);
    }

    public function test_current_gap_ids_for_a_site_come_from_the_current_snapshot_of_its_cluster(): void
    {
        $svc = $this->svc();
        $refs = $this->app->make(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGapRefs::class);
        self::assertSame([], $refs->forSite(9101), 'no approved research yet');
        $snapRef = $this->approveCycle($svc, [9101, 9102], $this->agentOutput('__', '__'));
        $snap = DB::connection('omi_seo_ai')->table('seo_market_research_snapshots')->where('ref', $snapRef)->first();
        $expected = $svc->snapshotGapIds($snap);
        self::assertNotSame([], $expected);
        self::assertSame($expected, $refs->forSite(9101));
        self::assertSame($expected, $refs->forSite(9102), 'same cluster, same gaps');
        self::assertSame([], $refs->forSite(9104), 'unbound website: nothing to reference');
    }

    public function test_a_rejected_session_cannot_reopen_over_newer_approved_research(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $old = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $svc->submit($old, self::OWNER, $scope, $this->agentOutput($old, $this->claimProbed($svc, $old, $scope)), self::OWNER);
        $svc->reject($old, self::OWNER, $scope, self::OWNER, 'sai');
        $this->travel(1)->minutes();
        $new = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($new, self::OWNER, $scope, $this->agentOutput($new, $this->claimProbed($svc, $new, $scope)), self::OWNER);
        $svc->approve($new, self::OWNER, $scope, self::OWNER, [], null, $review['actions']['draft_hash']);
        try {
            $svc->reopen($old, self::OWNER, $scope, self::OWNER, null);
            $this->fail('newer approved research wins');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_reopen_superseded', $e->errorCode());
        }
        $this->assertSame('rejected', DB::connection('omi_seo_ai')->table('seo_market_research_sessions')->where('ref', $old)->value('status'));
    }

    public function test_reaudit_updates_the_draft_finding_in_place_and_keeps_history(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $gap = collect($review['gaps'])->firstWhere('id', 'competitors/competitor-traffic-share');
        $gapId = (int) $gap['finding_id'];
        $this->assertGreaterThan(0, $gapId);
        $hash0 = $review['actions']['draft_hash'];
        $counts0 = $review['result']['claim_counts'];
        $db = DB::connection('omi_seo_ai');
        $sources0 = $db->table('seo_market_research_sources')->count();
        $serp = ['ref' => 'SERP-ab12cd34', 'title' => 'SERP: balo học sinh', 'url' => 'https://www.google.com/search?q=balo+h%E1%BB%8Dc+sinh', 'retrieved_at' => now()->subHour()->toIso8601String(), 'excerpt' => 'Top 10: shop-a.test, shop-b.test …'];

        // Red stays red: a pasted report (unverified), internal data and "needs evidence" never promote a gap.
        foreach ([
            [['ref' => 'RPT-1a2b3c4d', 'title' => 'Báo cáo Owner dán', 'excerpt' => 'Đối thủ A chiếm 40%'], ['RPT-1a2b3c4d'], 'market_research_evidence_insufficient'],
            [null, ['SYS-GSC-9101'], 'market_research_evidence_insufficient'],
            [null, ['S9'], 'market_research_evidence_invalid'],
        ] as [$evidence, $refs, $code]) {
            try {
                $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $gapId, 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Đối thủ A chiếm 40% traffic.', 'claim_type' => 'verified_fact', 'confidence' => 'high', 'evidence_refs' => $refs], 'evidence' => $evidence !== null ? [$evidence] : []]);
                $this->fail('limited evidence must not change the finding');
            } catch (MarketResearchException $e) {
                $this->assertSame($code, $e->errorCode());
            }
        }
        try {
            $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $gapId, 'expected_revision' => 1, 'verdict' => 'needs_evidence']);
            $this->fail('needs_evidence is not applicable');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_audit_not_applicable', $e->errorCode());
        }
        $still = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame('missing_evidence', collect($still['result']['sections']['competitors']['findings'])->firstWhere('id', $gapId)['claim_type'], 'red finding remains red');
        $this->assertSame($counts0, $still['result']['claim_counts']);
        $this->assertSame($hash0, $still['actions']['draft_hash']);
        $this->assertSame($sources0, $db->table('seo_market_research_sources')->count(), 'rejected evidence is not imported');

        // Valid external evidence + accepted re-audit: same id, revision 2, now eligible (not a gap any more).
        $applied = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, [
            'finding_id' => $gapId, 'expected_revision' => 1, 'verdict' => 'revised', 'audit_ref' => 'aud_01', 'objection' => 'Đã có SERP cho nhóm truy vấn chính.', 'reasoning' => 'SERP cho thấy 2 đối thủ chiếm top 3.', 'provider' => 'opencode', 'model' => 'm',
            'revised' => ['statement' => 'Hai đối thủ shop-a.test và shop-b.test chiếm top 3 cho "balo học sinh".', 'claim_type' => 'verified_fact', 'confidence' => 'medium', 'evidence_refs' => ['SERP-ab12cd34']],
            'evidence' => [$serp],
        ]);
        $this->assertSame(['verdict' => 'revised', 'finding_id' => $gapId, 'revision' => 2, 'status' => 'active'], $applied['applied']);
        $current = collect($applied['result']['sections']['competitors']['findings'])->firstWhere('id', $gapId);
        $this->assertSame('verified_fact', $current['claim_type']);
        $this->assertSame(['SERP-ab12cd34'], $current['evidence_refs']);
        $this->assertSame('external', $current['evidence_basis']);
        $this->assertSame('competitor-traffic-share', $current['key'], 'the finding keeps its key and id');
        $this->assertSame($counts0['verified_fact'] + 1, $applied['result']['claim_counts']['verified_fact']);
        $this->assertSame(0, $applied['result']['claim_counts']['missing_evidence'], 'counts follow the current revision');
        $this->assertSame(['capability:competitor_traffic_tool'], array_column($applied['gaps'], 'id'));
        $this->assertSame(1, $applied['unresolved_gaps']['count']);
        $this->assertSame(1, $applied['draft']['draft_revision']);
        $this->assertNotSame($hash0, $applied['actions']['draft_hash']);
        $this->assertSame('review', $db->table('seo_market_research_sources')->where('ref', 'SERP-ab12cd34')->value('origin'));
        $this->assertSame(1, $db->table('seo_market_research_findings')->where('session_id', $db->table('seo_market_research_sessions')->where('ref', $ref)->value('id'))->where('finding_key', 'competitor-traffic-share')->count(), 'updated in place, no duplicate row');

        // Stale concurrent edit.
        try {
            $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $gapId, 'expected_revision' => 1, 'verdict' => 'withdrawn']);
            $this->fail('stale revision must be refused');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_finding_stale', $e->errorCode());
            $this->assertSame(2, $e->details()['revision']);
        }

        // Withdrawn: out of the active report and counts, not a gap, kept in history.
        $teen = collect($applied['result']['sections']['customer_segments']['findings'])->firstWhere('key', 'teen-self-buyers');
        $w = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding' => 'customer_segments/teen-self-buyers', 'expected_revision' => $teen['revision'], 'verdict' => 'withdrawn', 'reasoning' => 'Không có cơ sở.']);
        $this->assertNull(collect($w['result']['sections']['customer_segments']['findings'])->firstWhere('key', 'teen-self-buyers'));
        $this->assertSame(0, $w['result']['claim_counts']['assumption']);
        $this->assertSame('teen-self-buyers', $w['result']['withdrawn'][0]['key']);
        $this->assertNotContains('customer_segments/teen-self-buyers', array_column($w['gaps'], 'id'), 'withdrawn is not missing evidence');

        // Upheld: recorded in history only.
        $trend = $w['result']['sections']['market_trends']['findings'][0];
        $u = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $trend['id'], 'expected_revision' => 1, 'verdict' => 'upheld', 'reasoning' => 'Nguồn vẫn đúng.']);
        $this->assertSame(1, collect($u['result']['sections']['market_trends']['findings'])->firstWhere('id', $trend['id'])['revision']);
        $this->assertSame($w['actions']['draft_hash'], $u['actions']['draft_hash'], 'upheld does not change the draft');

        // History: previous versions readable, objection and evidence kept; the report itself shows only the current text.
        $history = $svc->findingHistory($ref, self::OWNER, $scope, $gapId);
        $this->assertSame([[1, 'created', 'missing_evidence'], [2, 'reaudit_revised', 'verified_fact']], array_map(static fn (array $r): array => [$r['revision'], $r['event'], $r['claim_type']], $history['revisions']));
        $this->assertSame('Chưa xác định được thị phần traffic của đối thủ.', $history['revisions'][0]['statement']);
        $this->assertSame('Đã có SERP cho nhóm truy vấn chính.', $history['revisions'][1]['audit']['objection']);
        $this->assertSame('SERP-ab12cd34', $history['revisions'][1]['audit']['evidence'][0]['ref']);
        $this->assertSame(['created', 'reaudit_upheld'], array_column($svc->findingHistory($ref, self::OWNER, $scope, $trend['id'])['revisions'], 'event'));

        // Approval of the current version (with an unresolved capability gap) succeeds; an older hash does not.
        try {
            $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $hash0);
            $this->fail('approving an older draft version must be refused');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_draft_changed', $e->errorCode());
        }
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], 'Duyệt bản đã audit.', $u['actions']['draft_hash']);
        $snapRow = $db->table('seo_market_research_snapshots')->where('ref', $approved['snapshot']['snapshot_ref'])->first();
        $doc = json_decode($snapRow->content, true);
        $inSnap = collect($doc['sections']['competitors']['findings'])->firstWhere('key', 'competitor-traffic-share');
        $this->assertSame(['verified_fact', $gapId, 2], [$inSnap['claim_type'], $inSnap['id'], $inSnap['revision']]);
        $this->assertSame('teen-self-buyers', $doc['withdrawn_findings'][0]['key']);
        $this->assertNull(collect($doc['sections']['customer_segments']['findings'])->firstWhere('key', 'teen-self-buyers'), 'withdrawn findings never reach the snapshot');
        $this->assertSame(['capability:competitor_traffic_tool'], array_column($doc['unresolved_gaps']['items'], 'id'));

        // Approved research is immutable: no edit, only a new draft.
        try {
            $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $gapId, 'expected_revision' => 2, 'verdict' => 'withdrawn']);
            $this->fail('an approved session must never be edited');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_not_reviewable', $e->errorCode());
        }
        $this->assertTrue($approved['actions']['can_open_revision']);
        $draft = $svc->openRevision($snapRow->ref, self::OWNER, $scope, self::OWNER, 'Cập nhật đối thủ.');
        $this->assertSame(['review', 'revision'], [$draft['session']['status'], $draft['session']['trigger']]);
        $this->assertSame($snapRow->ref, $draft['draft']['derived_from_snapshot_ref']);
        $this->assertSame($approved['result']['claim_counts'], $draft['result']['claim_counts']);
        $copy = collect($draft['result']['sections']['competitors']['findings'])->firstWhere('key', 'competitor-traffic-share');
        $this->assertNotSame($gapId, $copy['id']);
        $v2 = $svc->applyAudit($draft['session']['session_ref'], self::OWNER, $scope, self::OWNER, ['finding_id' => $copy['id'], 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Shop-a.test dẫn đầu top 3.', 'claim_type' => 'inference', 'confidence' => 'medium', 'evidence_refs' => ['SERP-ab12cd34']]]);
        $approved2 = $svc->approve($draft['session']['session_ref'], self::OWNER, $scope, self::OWNER, [], null, $v2['actions']['draft_hash']);
        $this->assertSame(2, $approved2['snapshot']['version']);
        $after = $db->table('seo_market_research_snapshots')->where('ref', $snapRow->ref)->first();
        $this->assertSame([$snapRow->content, $snapRow->content_hash], [$after->content, $after->content_hash], 'approved snapshot untouched');
        $this->assertSame($snapRow->ref, json_decode($db->table('seo_market_research_snapshots')->where('ref', $approved2['snapshot']['snapshot_ref'])->value('content'), true)['provenance']['derived_from_snapshot_ref']);

        // API routes.
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $actor = $this->actor($scope);
        $this->assertSame(200, $provider->handle('market-research', 'finding-history', 'GET', ['session_ref' => $ref, 'finding_id' => $gapId], $actor)['status']);
        $this->assertSame(404, $provider->handle('market-research', 'finding-history', 'GET', ['session_ref' => $ref, 'finding_id' => $gapId], new ExternalAgentManagerActor(88, 2, [9201], 'owner', 88))['status']);
        $this->assertSame(409, $provider->handle('market-research', 'apply-audit', 'POST', ['session_ref' => $ref, 'finding_id' => $gapId, 'expected_revision' => 2, 'verdict' => 'upheld'], $actor)['status']);
        $this->assertSame(422, $provider->handle('market-research', 'apply-audit', 'POST', ['session_ref' => $ref, 'finding_id' => $gapId, 'verdict' => 'upheld'], $actor)['status'], 'expected_revision is required');
        $this->assertSame(409, $provider->handle('market-research', 'revise', 'POST', ['snapshot_ref' => $snapRow->ref], $actor)['status'], 'only the current snapshot can be revised');
    }

    /** Owner rule 2026-12-31: opening a revision asks nobody for an approval; only a changed report does. */
    public function test_a_revision_waits_for_approval_only_once_the_report_differs(): void
    {
        $svc = $this->svc();
        $db = DB::connection('omi_seo_ai');
        $scope = [9101, 9102];
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $overview = fn (): array => $provider->handle('market-research', 'overview', 'GET', [], $this->actor($scope))['body']['clusters'][0];
        $refusal = function (string $ref, ?string $hash = null) use ($svc, $scope): string {
            try {
                $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $hash);
            } catch (MarketResearchException $e) {
                return $e->errorCode();
            }

            return 'approved';
        };

        // A report an Agent researched waits for approval, also when there is nothing to compare it with.
        $start = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null);
        $ref = $start['session']['session_ref'];
        $token = $this->claimProbed($svc, $ref, $scope);
        $this->assertSame([null, 'wait_agent'], [$overview()['open_session']['has_changes'], $overview()['next_action']]);
        $first = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $token), self::OWNER);
        $this->assertSame([true, null, true], [$first['draft']['has_changes'], $first['draft']['changed_findings'], $first['actions']['can_approve']]);
        $this->assertSame('review', $overview()['next_action']);
        $snap = $svc->approve($ref, self::OWNER, $scope, self::OWNER)['snapshot']['snapshot_ref'];

        // Opened and untouched: a draft being edited. No approval, no new version, and nothing closes it.
        $draft = $svc->openRevision($snap, self::OWNER, $scope, self::OWNER);
        $ref = $draft['session']['session_ref'];
        $this->assertSame([false, 0, false, false], [$draft['draft']['has_changes'], $draft['draft']['changed_findings'], $draft['draft']['summary_changed'], $draft['actions']['can_approve']]);
        $this->assertSame([false, 0, 'edit'], [$overview()['open_session']['has_changes'], $overview()['open_session']['changed_findings'], $overview()['next_action']]);
        $this->assertSame('market_research_no_changes', $refusal($ref, $draft['actions']['draft_hash']));
        $db->table('seo_market_research_sessions')->where('ref', $ref)->update(['submitted_at' => now()->subDays(30)]);
        $pending = fn (): bool => in_array('review_pending', $this->kinds($this->scan($this->app->make(MarketResearchNoticeService::class), $scope)), true);
        $this->assertFalse($pending(), 'no reminder for a draft with nothing to approve');

        // Decisions, an upheld objection and new evidence stay in the draft without asking for an approval.
        $f = $draft['result']['sections']['market_trends']['findings'][0];
        $svc->reviewDecision($ref, self::OWNER, $scope, self::OWNER, ['decision' => 'keep', 'items' => [['finding_id' => $f['id'], 'expected_revision' => 1, 'reason' => 'Giữ nguyên.']]]);
        $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $f['id'], 'expected_revision' => 1, 'verdict' => 'upheld', 'objection' => 'Có chắc không?', 'reasoning' => 'Nguồn vẫn đúng.']);
        $svc->import($ref, self::OWNER, $scope, $this->dataset(), self::OWNER);
        $kept = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame([false, ['decisions' => 1, 'upheld' => 1, 'evidence' => 1]], [$kept['draft']['has_changes'], $kept['draft']['kept']]);
        $this->assertSame('market_research_no_changes', $refusal($ref));
        $this->assertSame('review', $db->table('seo_market_research_sessions')->where('ref', $ref)->value('status'), 'the draft stays open');
        $this->assertSame(1, $db->table('seo_market_research_snapshots')->count());

        // One finding really changes: that one is counted, and the approval makes one new version with everything kept.
        $edit = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $f['id'], 'expected_revision' => 1, 'verdict' => 'withdrawn']);
        $this->assertSame([true, 1, true], [$edit['draft']['has_changes'], $edit['draft']['changed_findings'], $edit['actions']['can_approve']]);
        $this->assertSame([true, 1, 'review'], [$overview()['open_session']['has_changes'], $overview()['open_session']['changed_findings'], $overview()['next_action']]);
        $this->assertTrue($pending());
        $this->assertSame(2, $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $edit['actions']['draft_hash'])['snapshot']['version']);
    }

    public function test_review_decisions_are_shared_belong_to_one_version_and_change_nothing_else(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $this->assertSame([[], true], [$review['review_decisions'], $review['actions']['can_record_decisions']]);
        $send = fn (string $decision, array $items, array $more = [], ?array $sites = null): array => $provider->handle('market-research', 'review-decision', 'POST', ['session_ref' => $ref, 'decision' => $decision, 'items' => $items] + $more, $this->actor($sites ?? $scope));
        $see = fn (): array => array_map(static fn (array $d): array => [$d['finding'], $d['decision'], $d['revision']], $svc->show($ref, self::OWNER, $scope)['review_decisions']);
        $db = DB::connection('omi_seo_ai');
        $events = static fn (): int => $db->table('seo_market_research_finding_revisions')->where('event', 'like', 'review_%')->count();
        $gap = 'competitors/competitor-traffic-share';
        $price = 'products_pricing/mid-price-band';

        $done = $send('skip', [['finding' => $gap, 'expected_revision' => 1, 'reason' => 'Mẫu nhỏ', 'evidence_refs' => ['SERP-b', 'SERP-a']], ['finding' => $price, 'expected_revision' => 7], ['finding' => 'competitors/none', 'expected_revision' => 1]]);
        $this->assertSame(200, $done['status']);
        $this->assertSame([[true, null], [false, 'market_research_finding_stale'], [false, 'market_research_finding_not_found']], array_map(static fn (array $r): array => [$r['ok'], $r['code'] ?? null], $done['body']['results']));
        $this->assertSame(200, $send('keep', [['finding' => $gap, 'expected_revision' => 1, 'audit_ref' => 'qa_1', 'reasons' => ['apply_failed']]])['status']);
        $this->assertSame([[$gap, 'skip', 1], [$gap, 'keep', 1]], $see(), 'another computer reads the same decisions; skip and keep are separate');
        $first = $svc->show($ref, self::OWNER, $scope)['review_decisions'][0];
        $this->assertSame(['Mẫu nhỏ', ['SERP-a', 'SERP-b'], self::OWNER, false], [$first['reason'], $first['evidence_refs'], $first['actor_id'], $first['imported']]);

        // Repeated: nothing new. An upload never replaces what was decided on the server.
        $send('skip', [['finding' => $gap, 'expected_revision' => 1, 'evidence_refs' => ['SERP-a', 'SERP-b']]]);
        $send('skip', [['finding' => $gap, 'expected_revision' => 1, 'evidence_refs' => ['SERP-old']]], ['source' => 'import']);
        $this->assertSame(2, $events());
        $send('reopen', [['finding' => $gap, 'expected_revision' => 1]]);
        $send('skip', [['finding' => $gap, 'expected_revision' => 1]], ['source' => 'import']);
        $this->assertSame([[$gap, 'reopen', 1], [$gap, 'keep', 1]], $see());
        $send('skip', [['finding' => $price, 'expected_revision' => 1, 'decided_at' => '2026-12-20T03:00:00Z']], ['source' => 'import']);
        $imported = collect($svc->show($ref, self::OWNER, $scope)['review_decisions'])->firstWhere('finding', $price);
        $this->assertSame([true, '2026-12-20'], [$imported['imported'], substr($imported['at'], 0, 10)]);

        // The report is untouched: same findings, same draft, the approval on screen stays valid.
        $now = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame([$review['result'], $review['draft'], $review['actions']['draft_hash']], [$now['result'], $now['draft'], $now['actions']['draft_hash']]);
        $history = $svc->findingHistory($ref, self::OWNER, $scope, $first['finding_id']);
        $this->assertSame(['created', 'review_skipped', 'review_kept', 'review_reopened'], array_column($history['revisions'], 'event'));

        // The finding changes: its old decisions no longer count, those of other findings do.
        $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding' => $gap, 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Chưa đo được thị phần traffic của đối thủ.', 'claim_type' => 'missing_evidence', 'missing_what' => 'Traffic đối thủ']]);
        $this->assertSame([[$price, 'skip', 1]], $see());
        $this->assertSame('market_research_finding_stale', $send('keep', [['finding' => $gap, 'expected_revision' => 1]])['body']['results'][0]['code']);

        // Refusals.
        $this->assertSame(422, $send('later', [['finding' => $price, 'expected_revision' => 1]])['status']);
        $this->assertSame(422, $send('skip', [])['status']);
        $this->assertSame(422, $send('skip', [['finding' => $price, 'expected_revision' => 1, 'reason' => 'password: hunter2hunter2 sk-abcdefghijklmnopqrstuvwxyz123456']])['status']);
        $this->assertSame(403, $send('skip', [['finding' => $price, 'expected_revision' => 1]], [], [9101])['status'], 'part of the cluster cannot decide for all of it');
        $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $svc->show($ref, self::OWNER, $scope)['actions']['draft_hash']);
        $this->assertSame(409, $send('skip', [['finding' => $price, 'expected_revision' => 1]])['status'], 'approved research is closed');
        $this->assertFalse($svc->show($ref, self::OWNER, $scope)['actions']['can_record_decisions']);
    }

    /** @return array{0: string, 1: \Closure, 2: \Closure} session ref, call(action, input), opinion seen by any computer */
    private function opinionSession(): array
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $provider = $this->app->make(ContentPlanningWorkflowProvider::class);
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $call = fn (string $action, array $input, ?array $sites = null): array => $provider->handle('market-research', $action, 'POST', $input + ['session_ref' => $ref], $this->actor($sites ?? $scope));
        $see = fn (?string $session = null): array => array_map(static fn (array $o): array => [$o['finding'], $o['state'], $o['version'], $o['text'], $o['result']['verdict'] ?? null], $svc->show($session ?? $ref, self::OWNER, $scope)['opinions']);

        return [$ref, $call, $see];
    }

    public function test_an_opinion_is_shared_and_an_edit_of_an_older_one_is_refused(): void
    {
        [$ref, $call, $see] = $this->opinionSession();
        $svc = $this->svc();
        $scope = [9101, 9102];
        $before = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame([[], true, true], [$before['opinions'], $before['actions']['can_save_opinions'], $before['actions']['can_restore_findings']]);
        $price = 'products_pricing/mid-price-band';
        $base = ['finding' => $price, 'expected_revision' => 1];
        $long = trim(str_repeat('Giá tham khảo đã cũ. ', 571));

        $one = $call('opinion', $base + ['op' => 'save', 'text' => $long, 'contexts' => [['id' => 'ctx_1', 'name' => 'Bảng giá.pdf']]]);
        $this->assertSame([200, true, 1, 'open'], [$one['status'], $one['body']['recorded'], $one['body']['opinion']['version'], $one['body']['opinion']['state']]);
        $this->assertSame([$long, [['id' => 'ctx_1', 'name' => 'Bảng giá.pdf']], self::OWNER], [$one['body']['opinion']['text'], $one['body']['opinion']['contexts'], $one['body']['opinion']['actor_id']], 'about 12,000 characters are kept whole');
        $op = $one['body']['opinion']['opinion_ref'];

        // Two computers saw version 1; the first edit wins, the second is refused and told what is there now.
        $v1 = $base + ['op' => 'save', 'opinion_ref' => $op, 'expected_version' => 1];
        $this->assertSame(2, $call('opinion', $v1 + ['text' => 'Máy A sửa ý kiến này.'])['body']['opinion']['version']);
        $late = $call('opinion', $v1 + ['text' => 'Máy B sửa ý kiến này.']);
        $this->assertSame([409, 'market_research_opinion_stale', 'Máy A sửa ý kiến này.', 2], [$late['status'], $late['body']['error']['code'], $late['body']['error']['details']['opinion']['text'], $late['body']['error']['details']['opinion']['version']]);
        $this->assertSame(409, $call('opinion', $base + ['op' => 'save', 'text' => 'Máy C chưa thấy ý kiến nào.'])['status'], 'a second opinion never hides the first');
        $this->assertFalse($call('opinion', $base + ['op' => 'save', 'text' => 'Máy A sửa ý kiến này.'])['body']['recorded'], 'sent twice, stored once');
        $this->assertSame([[$price, 'open', 2, 'Máy A sửa ý kiến này.', null]], $see());

        // The report is untouched and may be approved with the opinion still open.
        $now = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame([$before['result'], $before['draft'], $before['actions']['draft_hash']], [$now['result'], $now['draft'], $now['actions']['draft_hash']]);

        // Refusals.
        $this->assertSame(422, $call('opinion', $base + ['op' => 'save', 'text' => 'ngắn'])['status']);
        $this->assertSame(422, $call('opinion', $base + ['op' => 'save', 'text' => str_repeat('a', 12001)])['status'], 'never cut in silence');
        $this->assertSame('market_research_secret_detected', $call('opinion', ['finding' => 'market_trends/'.$now['result']['sections']['market_trends']['findings'][0]['key'], 'expected_revision' => 1, 'op' => 'save', 'text' => 'password: hunter2hunter2 sk-abcdefghijklmnopqrstuvwxyz123456'])['body']['error']['code']);
        $this->assertSame('market_research_finding_stale', $call('opinion', ['expected_revision' => 3] + $base + ['op' => 'save', 'text' => 'Trên bản không còn nữa.'])['body']['error']['code']);
        $this->assertSame(403, $call('opinion', $base + ['op' => 'save', 'text' => 'Chỉ có một website.'], [9101])['status']);
        $this->assertSame(422, $call('opinion', $base + ['op' => 'later'])['status']);

        // Closed by its writer; a new one starts again at version 1.
        $this->assertSame(409, $call('opinion', $base + ['op' => 'close', 'opinion_ref' => $op, 'expected_version' => 1])['status']);
        $this->assertSame('closed', $call('opinion', $base + ['op' => 'close', 'opinion_ref' => $op, 'expected_version' => 2])['body']['opinion']['state']);
        $this->assertFalse($call('opinion', $base + ['op' => 'close', 'opinion_ref' => $op, 'expected_version' => 2])['body']['recorded']);
        $this->assertSame(409, $call('opinion', $base + ['op' => 'save', 'text' => 'Sửa ý kiến đã đóng.', 'opinion_ref' => $op, 'expected_version' => 2])['status']);
        $up = $call('opinion', $base + ['op' => 'save', 'text' => 'Ý kiến đưa lên từ máy cũ.', 'source' => 'import', 'written_at' => '2026-12-28T03:00:00Z'])['body']['opinion'];
        $this->assertSame([1, true, '2026-12-28'], [$up['version'], $up['imported'], substr($up['updated_at'], 0, 10)]);
        $history = array_column($svc->findingHistory($ref, self::OWNER, $scope, $up['finding_id'])['revisions'], 'event');
        $this->assertSame(['created', 'opinion_saved', 'opinion_saved', 'opinion_closed', 'opinion_saved'], $history);
    }

    public function test_the_agent_never_applies_its_own_change_over_an_opinion_and_its_answer_is_shared(): void
    {
        [$ref, $call, $see] = $this->opinionSession();
        $price = 'products_pricing/mid-price-band';
        $gap = 'competitors/competitor-traffic-share';
        $base = ['finding' => $price, 'expected_revision' => 1];
        $revised = ['statement' => 'Chưa đủ căn cứ để nêu một khoảng giá chung.', 'claim_type' => 'assumption', 'confidence' => 'low', 'evidence_refs' => []];
        $auto = $base + ['verdict' => 'revised', 'decision_source' => 'auto', 'audit_ref' => 'aud_auto', 'provider' => 'claude', 'revised' => $revised];

        $o = $call('opinion', $base + ['op' => 'save', 'text' => 'Khoảng giá này không đúng với hàng đặt may.'])['body']['opinion'];
        $refused = $call('apply-audit', $auto);
        $this->assertSame([409, 'market_research_opinion_open'], [$refused['status'], $refused['body']['error']['code']]);
        $this->assertSame(200, $call('review-decision', ['decision' => 'keep', 'items' => [['finding' => $gap, 'expected_revision' => 1]]])['status']);
        $this->assertSame('market_research_opinion_open', $call('apply-audit', ['finding' => $gap] + $auto)['body']['error']['code'], 'a finding a person decided to keep is left alone as well');

        // The answer is stored with the opinion and changes nothing; an edited opinion waits for a new answer.
        $result = ['audit_ref' => 'aud_1', 'verdict' => 'revised', 'revised' => $revised, 'original' => ['statement' => 'x'], 'reasoning' => 'Nguồn chỉ nói về hàng bán lẻ.', 'provider' => 'claude', 'evidence' => [['ref' => 'SYS-GSC-9101', 'title' => 'GSC']]];
        $send = $base + ['op' => 'result', 'opinion_ref' => $o['opinion_ref'], 'expected_version' => 1, 'result' => $result];
        $this->assertSame(['aud_1', 'revised', $revised['statement']], [($r = $call('opinion', $send)['body']['opinion']['result'])['audit_ref'], $r['verdict'], $r['revised']['statement']]);
        $this->assertFalse($call('opinion', $send)['body']['recorded']);
        $this->assertSame('market_research_opinion_open', $call('apply-audit', $auto)['body']['error']['code'], 'still waiting for the person to choose');
        $this->assertSame(422, $call('opinion', ['result' => ['verdict' => 'sure', 'audit_ref' => 'a']] + $send)['status']);
        $this->assertSame([[$price, 'open', 1, 'Khoảng giá này không đúng với hàng đặt may.', 'revised']], $see());
        $call('opinion', $base + ['op' => 'save', 'text' => 'Khoảng giá này sai cho đơn từ 100 cái.', 'opinion_ref' => $o['opinion_ref'], 'expected_version' => 1]);
        $this->assertSame([[$price, 'open', 2, 'Khoảng giá này sai cho đơn từ 100 cái.', null]], $see());
        $this->assertSame(409, $call('opinion', $send)['status'], 'an answer to the older text is not an answer to this one');

        // Keeping the finding against the answer settles the opinion; applying one moves it to the history.
        $call('opinion', ['expected_version' => 2, 'result' => ['audit_ref' => 'aud_2'] + $result] + $send);
        $call('review-decision', ['decision' => 'keep', 'items' => [$base + ['audit_ref' => 'aud_2']]]);
        $this->assertSame([[$price, 'closed', 2, 'Khoảng giá này sai cho đơn từ 100 cái.', 'revised']], $see());
        $this->assertSame(200, $call('apply-audit', ['decision_source' => 'owner', 'audit_ref' => 'aud_2'] + $auto)['status'], 'a person may still change it');
        $this->assertSame([], $see());
    }

    public function test_an_opinion_on_the_approved_report_follows_its_finding_into_the_revision_only_while_the_text_is_the_same(): void
    {
        [$ref, $call, $see] = $this->opinionSession();
        $svc = $this->svc();
        $scope = [9101, 9102];
        $price = 'products_pricing/mid-price-band';
        $gap = 'competitors/competitor-traffic-share';
        $call('opinion', ['finding' => $gap, 'expected_revision' => 1, 'op' => 'save', 'text' => 'Có thể lấy số này từ Ahrefs.']);
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $svc->show($ref, self::OWNER, $scope)['actions']['draft_hash']);
        $this->assertSame('approved', $approved['session']['status'], 'an open opinion does not block the approval');
        $db = DB::connection('omi_seo_ai');
        $snap = fn (): array => (array) $db->table('seo_market_research_snapshots')->where('ref', $approved['snapshot']['snapshot_ref'])->first(['content', 'content_hash', 'superseded_at']);
        $frozen = $snap();

        // Written on the approved report: the report, its hash and its validity stay as they are.
        $o = $call('opinion', ['finding' => $price, 'expected_revision' => 1, 'op' => 'save', 'text' => 'Khoảng giá này không đúng với hàng đặt may.']);
        $this->assertSame([200, true], [$o['status'], $svc->show($ref, self::OWNER, $scope)['actions']['can_save_opinions']]);
        $this->assertSame([$frozen, 'ok', $approved['result']['sections']], [$snap(), $svc->show($ref, self::OWNER, $scope)['snapshot']['integrity'], $svc->show($ref, self::OWNER, $scope)['result']['sections']]);

        // The revision takes both along, and both reports show the same opinion afterwards.
        $draft = $svc->openRevision($approved['snapshot']['snapshot_ref'], self::OWNER, $scope, self::OWNER);
        $dref = $draft['session']['session_ref'];
        $this->assertSame([false, 0], [$draft['draft']['has_changes'], $draft['draft']['changed_findings']], 'an opinion is not a change of the report');
        $this->assertEqualsCanonicalizing($see(), $see($dref));
        $id = $o['body']['opinion']['opinion_ref'];
        $edit = ['finding' => $price, 'expected_revision' => 1, 'op' => 'save', 'opinion_ref' => $id];
        $this->assertSame(200, $call('opinion', ['session_ref' => $dref, 'expected_version' => 1, 'text' => 'Sửa trong bản nháp, báo cáo đang dùng cũng thấy.'] + $edit)['status']);
        $this->assertEqualsCanonicalizing($see(), $see($dref));
        $this->assertSame(200, $call('opinion', ['expected_version' => 2, 'text' => 'Sửa trên báo cáo đang dùng, bản nháp cũng thấy.'] + $edit)['status']);
        $this->assertEqualsCanonicalizing($see(), $see($dref));

        // The finding changes in the revision: there the opinion is history, on the report in use it is marked as decided.
        $revised = ['statement' => 'Chưa đủ căn cứ để nêu một khoảng giá chung.', 'claim_type' => 'assumption', 'confidence' => 'low', 'evidence_refs' => []];
        $this->assertSame(200, $call('apply-audit', ['session_ref' => $dref, 'finding' => $price, 'expected_revision' => 1, 'verdict' => 'revised', 'decision_source' => 'owner', 'revised' => $revised])['status']);
        $this->assertSame([$gap], array_column($see($dref), 0));
        $this->assertSame([$gap => false, $price => true], collect($svc->show($ref, self::OWNER, $scope)['opinions'])->sortBy('finding')->pluck('decided_in_draft', 'finding')->all());
        $this->assertSame(200, $call('opinion', ['expected_version' => 3, 'text' => 'Chỉ còn đúng trên báo cáo đang dùng.'] + $edit)['status']);
        $this->assertSame([$gap], array_column($see($dref), 0), 'never carried over to another text');
        $this->assertSame($frozen, $snap());

        // The revision is approved: the older report only reads.
        $next = $svc->approve($dref, self::OWNER, $scope, self::OWNER, [], null, $svc->show($dref, self::OWNER, $scope)['actions']['draft_hash']);
        $this->assertSame(2, $next['snapshot']['version']);
        $this->assertSame([409, false], [$call('opinion', ['expected_version' => 4, 'text' => 'Trên báo cáo đã được thay.'] + $edit)['status'], $svc->show($ref, self::OWNER, $scope)['actions']['can_save_opinions']]);
        $this->assertSame([$gap], array_column($see($dref), 0), 'the open opinion stays with the report now in use');
    }

    public function test_a_finding_taken_out_comes_back_with_its_text_sources_and_version_order(): void
    {
        [$ref, $call] = $this->opinionSession();
        $svc = $this->svc();
        $scope = [9101, 9102];
        $start = $svc->show($ref, self::OWNER, $scope);
        // Who decided is shown by name on every computer.
        Schema::create('users', static function ($t): void { $t->unsignedBigInteger('id'); $t->string('name'); });
        DB::table('users')->insert(['id' => self::OWNER, 'name' => 'Người duyệt (giả)']);
        $uid = 'customer_segments/teen-self-buyers';
        $of = static fn (array $w): ?array => collect($w['result']['sections']['customer_segments']['findings'])->firstWhere('key', 'teen-self-buyers');
        $text = static fn (?array $f): array => array_diff_key((array) $f, array_flip(['revision', 'last_event', 'revised_at']));
        $out = $call('apply-audit', ['finding' => $uid, 'expected_revision' => 1, 'verdict' => 'withdrawn', 'decision_source' => 'owner', 'reasoning' => 'Không thấy khách nhóm này.'])['body'];
        $this->assertNull($of($out));
        $this->assertSame(['person', 'Không thấy khách nhóm này.', true], [$out['result']['withdrawn'][0]['withdrawn_by'], $out['result']['withdrawn'][0]['reason'], $out['result']['withdrawn'][0]['restorable']]);
        $this->assertSame('Người duyệt (giả)', $out['result']['withdrawn'][0]['withdrawn_by_name']);

        $back = ['finding' => $uid, 'expected_revision' => 2, 'reason' => 'Bác bỏ nhầm phát hiện này.'];
        $this->assertSame(422, $call('restore-finding', ['reason' => 'nhầm'] + $back)['status'], 'a reason is required');
        $this->assertSame('market_research_finding_stale', $call('restore-finding', ['expected_revision' => 1] + $back)['body']['error']['code']);
        $this->assertSame(403, $call('restore-finding', $back, [9101])['status']);
        $this->assertSame('market_research_not_restorable', $call('restore-finding', ['finding' => 'products_pricing/mid-price-band', 'expected_revision' => 1] + $back)['body']['error']['code']);

        $done = $call('restore-finding', $back);
        $this->assertSame([200, 3, 'active'], [$done['status'], $done['body']['restored']['revision'], $done['body']['restored']['status']]);
        $this->assertSame($text($of($start)), $text($of($done['body'])), 'same id, text, confidence, sources and websites');
        $this->assertSame([[], $start['result']['claim_counts']], [$done['body']['result']['withdrawn'], $done['body']['result']['claim_counts']]);
        $this->assertNotSame($start['actions']['draft_hash'], $done['body']['actions']['draft_hash'], 'an approval on screen must be looked at again');
        $history = $svc->findingHistory($ref, self::OWNER, $scope, $of($start)['id'])['revisions'];
        $this->assertSame([[1, 'created', 'active'], [2, 'reaudit_withdrawn', 'withdrawn'], [3, 'finding_restored', 'active']], array_map(static fn (array $r): array => [$r['revision'], $r['event'], $r['status']], $history));
        $this->assertSame('Bác bỏ nhầm phát hiện này.', $history[2]['audit']['reason']);
        $this->assertSame(['Người duyệt (giả)', 'Người duyệt (giả)'], [$history[1]['actor_name'], $history[2]['actor_name']]);

        // Its basis left the report meanwhile: refused, with what is missing.
        $db = DB::connection('omi_seo_ai');
        $db->table('seo_market_research_findings')->where('id', $of($start)['id'])->update(['evidence_refs' => json_encode(['products_pricing/mid-price-band'])]);
        $db->table('seo_market_research_finding_revisions')->where('finding_id', $of($start)['id'])->update(['evidence_refs' => json_encode(['products_pricing/mid-price-band'])]);
        $call('apply-audit', ['finding' => $uid, 'expected_revision' => 3, 'verdict' => 'withdrawn', 'decision_source' => 'auto', 'provider' => 'claude', 'reasoning' => 'Chưa đủ căn cứ.']);
        $call('apply-audit', ['finding' => 'products_pricing/mid-price-band', 'expected_revision' => 1, 'verdict' => 'withdrawn', 'decision_source' => 'owner', 'reasoning' => 'Giá không đúng.']);
        $refused = $call('restore-finding', ['expected_revision' => 4] + $back);
        $this->assertSame([409, 'market_research_evidence_missing', ['products_pricing/mid-price-band']], [$refused['status'], $refused['body']['error']['code'], $refused['body']['error']['details']['missing_refs']]);
        $this->assertEqualsCanonicalizing(['verification', 'person'], array_column($svc->show($ref, self::OWNER, $scope)['result']['withdrawn'], 'withdrawn_by'));
        $this->assertSame(200, $call('restore-finding', ['finding' => 'products_pricing/mid-price-band', 'expected_revision' => 2] + $back)['status']);
        $this->assertSame(200, $call('restore-finding', ['expected_revision' => 4] + $back)['status'], 'once its basis is back it comes back too');

        // Never on an approved report.
        $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $svc->show($ref, self::OWNER, $scope)['actions']['draft_hash']);
        $this->assertSame('market_research_not_reviewable', $call('restore-finding', ['expected_revision' => 5] + $back)['body']['error']['code']);
    }

    public function test_numbers_the_cited_sources_do_not_carry_are_a_warning_and_never_a_refusal(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $out = $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope));
        $out['sections']['products_pricing']['findings'][] = ['key' => 'invented-price', 'claim_type' => 'verified_fact', 'confidence' => 'medium', 'evidence_refs' => ['S4'], 'statement' => 'Giá phổ biến 290.000 đ, mẫu cao cấp tới 1.250.000 đ và tăng 37% từ 2024 qua 3 mẫu.'];
        $view = $svc->submit($ref, self::OWNER, $scope, $out, self::OWNER);
        $this->assertSame('review', $view['session']['status'], 'the report is accepted');
        $warned = array_column($view['number_warnings'], 'numbers', 'finding');
        $this->assertSame(['1.250.000', '37%'], $warned['products_pricing/invented-price'], 'known price, year and small count are not reported');
        $this->assertArrayNotHasKey('products_pricing/mid-price-band', $warned);
        $this->assertTrue($view['actions']['can_approve']);

        // A corrected finding loses its warning.
        $view = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding' => 'products_pricing/invented-price', 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Giá phổ biến từ 290.000 đ.', 'claim_type' => 'verified_fact', 'evidence_refs' => ['S4']]]);
        $this->assertArrayNotHasKey('products_pricing/invented-price', array_column($view['number_warnings'], 'numbers', 'finding'));
    }

    public function test_number_trace_reads_collected_data_through_the_findings_it_builds_on(): void
    {
        $f = static fn (string $key, string $text, array $refs): array => ['key' => $key, 'claim_type' => 'inference', 'statement' => $text, 'evidence_refs' => $refs];
        $sections = ['a' => ['findings' => [
            $f('gsc', 'CTR 12,68% với 5.400 hiển thị.', ['SYS-GSC-1']),
            $f('chain', 'Giữ mức 5.400 hiển thị.', ['a/gsc']),
            $f('other', 'Đạt 5.400 hiển thị.', ['S1']),
            $f('loop', 'Có 77 mẫu.', ['a/loop2']), $f('loop2', 'Không số.', ['a/loop']),
        ]]];
        $this->assertSame([['finding' => 'a/other', 'numbers' => ['5.400']], ['finding' => 'a/loop', 'numbers' => ['77']]], \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchNumberTrace::check($sections, ['SYS-GSC-1' => ['ctr' => 0.1268, 'impressions' => 5400], 'S1' => 'không có số']));
    }

    public function test_a_summary_leaves_out_a_finding_the_agent_withdrew_before_the_owner_rules_on_it(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $trend = $review['result']['sections']['market_trends']['findings'][0];
        $v = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $trend['id'], 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Trong mẫu đã đọc có 37 mẫu balo nhẹ.', 'claim_type' => 'inference', 'confidence' => 'low', 'evidence_refs' => $trend['evidence_refs']]]);
        $key = 'market_trends/'.$trend['key'];
        $sync = fn (array $view, array $input): array => $svc->syncSummary($ref, self::OWNER, $scope, self::OWNER, ['draft_hash' => $view['actions']['draft_hash']] + $input);
        $refused = function (array $view, array $input, string $code) use ($sync): void {
            try {
                $sync($view, $input);
                $this->fail($code);
            } catch (MarketResearchException $e) {
                $this->assertSame($code, $e->errorCode());
            }
        };
        $with = ['summary' => 'Có 37 mẫu balo nhẹ.', 'sections' => ['market_trends' => 'Có 37 mẫu balo nhẹ.']];
        $refused($v, ['without' => [$key]] + $with, 'market_research_summary_invalid'); // its figure is no longer stated
        $refused($v, ['without' => ['market_trends/khong-co']] + $with, 'market_research_summary_invalid');
        $v = $sync($v, $with);
        $this->assertSame(['overall' => 'current', 'stale' => [], 'without' => []], $v['result']['summary_state']);
        $refused($v, $with, 'market_research_summary_current');

        // Withdrawn by the Agent, not yet ruled on: the finding stays in the draft, the texts no longer tell it.
        $v = $sync($v, ['rewrite' => ['market_trends'], 'without' => [$key], 'summary' => 'Chưa đủ căn cứ về xu hướng.', 'sections' => ['market_trends' => null]]);
        $this->assertSame(['overall' => 'current', 'stale' => [], 'without' => [$key]], $v['result']['summary_state']);
        $this->assertSame([$key, null, 'Chưa đủ căn cứ về xu hướng.'], ['market_trends/'.$v['result']['sections']['market_trends']['findings'][0]['key'], $v['result']['sections']['market_trends']['summary'], $v['result']['summary']]);
        $this->assertSame($review['result']['sections']['competitors']['summary'], $v['result']['sections']['competitors']['summary']);

        // The Owner keeps it: the section is written again with it.
        $v = $sync($v, ['rewrite' => ['market_trends'], 'without' => []] + $with);
        $this->assertSame([[], 'Có 37 mẫu balo nhẹ.'], [$v['result']['summary_state']['without'], $v['result']['sections']['market_trends']['summary']]);
    }

    public function test_a_changed_finding_outdates_its_summary_until_it_is_rewritten_from_the_current_findings(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $review = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $this->assertSame(['overall' => 'current', 'stale' => [], 'without' => []], $review['result']['summary_state']);
        $first = $review['result']['summary'];
        $this->assertNotEmpty($first);

        $trend = $review['result']['sections']['market_trends']['findings'][0];
        $edited = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, ['finding_id' => $trend['id'], 'expected_revision' => 1, 'verdict' => 'revised', 'revised' => ['statement' => 'Trong mẫu đã đọc có 37 mẫu balo nhẹ.', 'claim_type' => 'inference', 'confidence' => 'low', 'evidence_refs' => $trend['evidence_refs']]]);
        $this->assertSame(['overall' => 'stale', 'stale' => ['market_trends'], 'without' => []], $edited['result']['summary_state']);
        $this->assertNull($edited['result']['summary'], 'an outdated summary is not shown as the current one');
        $this->assertNull($edited['result']['sections']['market_trends']['summary']);
        $this->assertSame($review['result']['sections']['competitors']['summary'], $edited['result']['sections']['competitors']['summary'], 'other sections keep theirs');

        $hash = $edited['actions']['draft_hash'];
        $refused = function (array $input, string $code) use ($svc, $ref, $scope): void {
            try {
                $svc->syncSummary($ref, self::OWNER, $scope, self::OWNER, $input);
                $this->fail($code);
            } catch (MarketResearchException $e) {
                $this->assertSame($code, $e->errorCode());
            }
        };
        $refused(['draft_hash' => $review['actions']['draft_hash'], 'summary' => 'x'], 'market_research_draft_changed');
        $refused(['draft_hash' => $hash, 'summary' => 'Có 38 mẫu balo nhẹ.'], 'market_research_summary_invalid');
        $refused(['draft_hash' => $hash, 'summary' => 'Có mẫu balo nhẹ.', 'sections' => ['market_trends' => 'Có 3 mẫu.']], 'market_research_summary_invalid');

        $synced = $svc->syncSummary($ref, self::OWNER, $scope, self::OWNER, ['draft_hash' => $hash, 'summary' => 'Mẫu đã đọc có 37 mẫu balo nhẹ.', 'sections' => ['market_trends' => 'Có 37 mẫu balo nhẹ trong mẫu đã đọc.', 'competitors' => 'Không được nhận: mục này không cũ.']]);
        $this->assertSame('Mẫu đã đọc có 37 mẫu balo nhẹ.', $synced['result']['summary']);
        $this->assertSame('Có 37 mẫu balo nhẹ trong mẫu đã đọc.', $synced['result']['sections']['market_trends']['summary']);
        $this->assertSame($review['result']['sections']['competitors']['summary'], $synced['result']['sections']['competitors']['summary']);
        $this->assertSame('current', $synced['result']['summary_state']['overall']);
        $this->assertNotSame($hash, $synced['actions']['draft_hash'], 'the Owner approves the version with this summary');
        $refused(['draft_hash' => $synced['actions']['draft_hash'], 'summary' => 'x'], 'market_research_summary_current');
        $db = DB::connection('omi_seo_ai');
        $this->assertSame($first, json_decode($db->table('seo_market_research_decisions')->where('decision', 'summary_revised')->value('context'), true)['replaced']['summary'], 'the replaced text stays in the history');

        // The approved document, what later steps read, and a new draft all carry the rewritten text.
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $synced['actions']['draft_hash']);
        $snap = $db->table('seo_market_research_snapshots')->where('ref', $approved['snapshot']['snapshot_ref'])->first();
        $this->assertSame('Mẫu đã đọc có 37 mẫu balo nhẹ.', $svc->compactContent($snap)['summary']);
        $draft = $svc->openRevision($snap->ref, self::OWNER, $scope, self::OWNER);
        $this->assertSame(['Mẫu đã đọc có 37 mẫu balo nhẹ.', 'current'], [$draft['result']['summary'], $draft['result']['summary_state']['overall']]);

        // Approved without a rewrite: later steps get the findings and no outdated summary.
        $f = $draft['result']['sections']['market_trends']['findings'][0];
        $v2 = $svc->applyAudit($draft['session']['session_ref'], self::OWNER, $scope, self::OWNER, ['finding_id' => $f['id'], 'expected_revision' => 1, 'verdict' => 'withdrawn']);
        $a2 = $svc->approve($draft['session']['session_ref'], self::OWNER, $scope, self::OWNER, [], null, $v2['actions']['draft_hash']);
        $snap2 = $db->table('seo_market_research_snapshots')->where('ref', $a2['snapshot']['snapshot_ref'])->first();
        $compact = $svc->compactContent($snap2);
        $this->assertNull($compact['summary']);
        $this->assertNull($compact['sections']['market_trends']['summary']);
        $this->assertSame($synced['result']['sections']['competitors']['summary'], $compact['sections']['competitors']['summary']);

        // A document approved before summaries were tracked is judged by its finding history; it is never edited.
        $doc = json_decode($snap2->content, true);
        unset($doc['summary_state']);
        $doc['summary'] = 'Kết luận cũ.';
        $doc['provenance']['derived_from_snapshot_ref'] = null;
        $old = clone $snap2;
        $old->content = json_encode($doc);
        $this->assertNull($svc->compactContent($old)['summary']);
        $doc['finding_revisions'] = array_map(static fn (array $r): array => ['last_event' => 'created'] + $r, $doc['finding_revisions']);
        $old->content = json_encode($doc);
        $this->assertSame('Kết luận cũ.', $svc->compactContent($old)['summary']);
    }

    /**
     * The last canary draft (49 findings, anonymised) corrected through the normal revision path, approved here, and
     * read the way Website Direction reads it. MR_HANDOFF_OUT=<file> writes that payload for the Desktop fixture.
     */
    public function test_a_corrected_draft_is_approved_and_handed_to_website_direction_as_one_version(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/market-research/handoff-canary.json'), true, 64, JSON_THROW_ON_ERROR);
        $svc = $this->svc();
        $db = DB::connection('omi_seo_ai');

        // An approved report already in use: nothing below may change it.
        $before = $this->approveCycle($svc, [9101, 9102], $this->agentOutput('__', '__'));
        $old = $db->table('seo_market_research_snapshots')->where('ref', $before)->first();

        $scope = range(1, 6);
        foreach ($scope as $id) {
            $this->siteMap[$id] = ['owner_id' => self::OWNER, 'domain' => "site{$id}.test", 'industry_context_key' => self::KEY, 'industry_name' => 'Balo demo', 'core_revision_id' => 5, 'step0_ready' => true];
        }
        unset($this->siteMap[9101], $this->siteMap[9102]);

        // The canary draft as it was saved: same findings, revisions, sources and summaries.
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 1, null, [], true)['session']['session_ref'];
        $sid = (int) $db->table('seo_market_research_sessions')->where('ref', $ref)->value('id');
        $db->table('seo_market_research_sources')->where('session_id', $sid)->delete();
        foreach (array_column(array_reverse($fixture['result']['sources']), null, 'ref') as $src) {
            (new \ReflectionMethod($svc, 'insertSource'))->invoke($svc, $sid, $src);
        }
        $position = 0;
        $output = ['research_date' => $fixture['result']['research_date'], 'summary' => $fixture['result']['summary'], 'sections' => []];
        foreach ($fixture['result']['sections'] as $section => $data) {
            $output['sections'][$section] = ['summary' => $data['summary']];
            foreach ($data['findings'] as $f) {
                $db->table('seo_market_research_findings')->insert(['session_id' => $sid, 'section' => $section, 'finding_key' => $f['key'], 'claim_type' => $f['claim_type'], 'evidence_basis' => $f['evidence_basis'] ?? null, 'confidence' => $f['confidence'] ?? null,
                    'statement' => $f['statement'], 'evidence_refs' => json_encode($f['evidence_refs'] ?? []), 'site_ids' => json_encode($f['site_ids'] ?? []), 'data' => json_encode(array_filter(['missing' => $f['missing'] ?? null, 'data' => $f['data'] ?? null])),
                    'position' => $position++, 'revision' => $f['revision'], 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $db->table('seo_market_research_sessions')->where('id', $sid)->update(['status' => 'review', 'attempt' => 1, 'agent_output' => json_encode($output, JSON_UNESCAPED_UNICODE)]);
        $view = $svc->show($ref, self::OWNER, $scope);
        $this->assertSame('current', $view['result']['summary_state']['overall'], '"current" says in step, not correct: this text still had the errors');
        $ids = $db->table('seo_market_research_findings')->where('session_id', $sid)->pluck('id', 'finding_key')->all();

        // Corrections: same ids, next revision, history kept, and the summaries of those sections fall out of step.
        foreach ($fixture['corrections']['audits'] as $audit) {
            [, $key] = explode('/', $audit['finding']);
            $done = $svc->applyAudit($ref, self::OWNER, $scope, self::OWNER, $audit + ['finding_id' => $ids[$key], 'decision_source' => 'owner']);
            $this->assertSame(['verdict' => 'revised', 'finding_id' => (int) $ids[$key], 'revision' => $audit['expected_revision'] + 1, 'status' => 'active'], $done['applied']);
        }
        $changed = array_map(static fn (array $a): string => explode('/', $a['finding'])[0], $fixture['corrections']['audits']);
        $this->assertEqualsCanonicalizing($changed, $done['result']['summary_state']['stale']);
        $this->assertNull($done['result']['summary']);
        $synced = $svc->syncSummary($ref, self::OWNER, $scope, self::OWNER, ['draft_hash' => $done['actions']['draft_hash']] + $fixture['corrections']);
        $this->assertSame(['overall' => 'current', 'stale' => [], 'without' => []], $synced['result']['summary_state']);

        // The Owner can only approve the version that carries both the corrected findings and their summaries.
        try {
            $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], null, $done['actions']['draft_hash']);
            $this->fail('approved a version without its summaries');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_draft_changed', $e->errorCode());
        }
        $approved = $svc->approve($ref, self::OWNER, $scope, self::OWNER, [], 'isolated test', $synced['actions']['draft_hash']);
        $snap = $db->table('seo_market_research_snapshots')->where('ref', $approved['snapshot']['snapshot_ref'])->first();
        $doc = json_decode($snap->content, true);
        $this->assertSame($synced['actions']['draft_hash'], $doc['approval']['draft_hash']);
        $kept = $db->table('seo_market_research_snapshots')->where('id', $old->id)->first();
        $this->assertSame([$old->content, $old->content_hash], [$kept->content, $kept->content_hash], 'the approved report is never edited');
        $this->assertSame((int) $snap->id, (int) $kept->superseded_by_snapshot_id);

        // What Website Direction receives (IndustryContextNativeService::directionContext takes exactly this).
        $payload = $this->app->make(MarketResearchReadiness::class)->compactForCluster(self::OWNER, self::KEY, 1);
        $this->assertTrue($payload['available']);
        $this->assertSame([$snap->ref, $snap->content_hash, false], [$payload['snapshot_ref'], $payload['content_hash'], $payload['superseded']]);
        $sent = [];
        foreach ($payload['sections'] as $section => $data) {
            $this->assertSame($data['finding_count'], count($data['findings']), 'nothing cut off');
            $this->assertSame($synced['result']['sections'][$section]['summary'], $data['summary']);
            foreach ($data['findings'] as $f) {
                $sent[$section.'/'.$f['key']] = $f;
            }
        }
        $expected = $gaps = [];
        foreach ($synced['result']['sections'] as $section => $data) {
            foreach ($data['findings'] as $f) {
                if ($f['claim_type'] === 'missing_evidence') {
                    $gaps[] = $section.'/'.$f['key'];
                } else {
                    $expected[$section.'/'.$f['key']] = [$f['statement'], $f['claim_type'], $f['confidence'], $f['evidence_refs']];
                }
            }
        }
        $this->assertCount(43, $sent);
        $this->assertEquals($expected, array_map(static fn (array $f): array => [$f['statement'], $f['claim_type'], $f['confidence'] ?? null, $f['evidence_refs'] ?? []], $sent));
        $this->assertCount(6, $gaps);
        $this->assertEqualsCanonicalizing($gaps, array_column($payload['evidence_gaps']['items'], 'id'));
        $this->assertSame($fixture['corrections']['summary'], $payload['summary']);
        foreach ($fixture['corrections']['audits'] as $audit) {
            $this->assertSame($audit['revised']['statement'], $sent[$audit['finding']]['statement']);
            $history = $db->table('seo_market_research_finding_revisions')->where('finding_id', $ids[explode('/', $audit['finding'])[1]])->orderByDesc('id')->first();
            $this->assertSame([$audit['expected_revision'] + 1, 'reaudit_revised'], [(int) $history->revision, $history->event]);
        }
        if (($out = getenv('MR_HANDOFF_OUT')) !== false && $out !== '') {
            file_put_contents($out, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");
        }
    }

    public function test_resubmission_keeps_finding_ids_and_withdraws_dropped_keys(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $first = $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $ids = [];
        foreach ($first['result']['sections'] as $section => $data) {
            foreach ($data['findings'] as $f) {
                $ids[$section.'/'.$f['key']] = $f['id'];
            }
        }
        $svc->requestChanges($ref, self::OWNER, $scope, self::OWNER, 'Chỉnh xu hướng.');
        $out = $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope));
        $out['sections']['customer_segments']['findings'][1]['statement'] = 'Học sinh THPT tự chọn mẫu.';
        array_pop($out['sections']['market_demand']['findings']);
        $out['sections']['market_trends']['findings'][] = ['key' => 'eco-fabric', 'statement' => 'Vải tái chế được nhắc nhiều hơn.', 'claim_type' => 'assumption'];
        $again = $svc->submit($ref, self::OWNER, $scope, $out, self::OWNER);
        $now = [];
        foreach ($again['result']['sections'] as $section => $data) {
            foreach ($data['findings'] as $f) {
                $now[$section.'/'.$f['key']] = $f;
            }
        }
        $this->assertSame($ids['customer_segments/parents-primary'], $now['customer_segments/parents-primary']['id']);
        $this->assertSame(1, $now['customer_segments/parents-primary']['revision'], 'unchanged finding keeps revision 1');
        $this->assertSame([$ids['customer_segments/teen-self-buyers'], 2, 'agent_resubmit'], [$now['customer_segments/teen-self-buyers']['id'], $now['customer_segments/teen-self-buyers']['revision'], $now['customer_segments/teen-self-buyers']['last_event']]);
        $this->assertArrayNotHasKey('market_demand/demand-growth', $now);
        $this->assertSame(['market_demand', 'demand-growth', 'agent_dropped'], [$again['result']['withdrawn'][0]['section'], $again['result']['withdrawn'][0]['key'], $again['result']['withdrawn'][0]['last_event']]);
        $this->assertSame(1, $now['market_trends/eco-fabric']['revision']);
        $this->assertSame(1, $again['draft']['draft_revision']);
        $this->assertSame(['created', 'agent_dropped'], array_column($svc->findingHistory($ref, self::OWNER, $scope, $ids['market_demand/demand-growth'])['revisions'], 'event'));
    }

    public function test_existing_findings_and_v1_snapshots_stay_readable_after_the_migration(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $db = DB::connection('omi_seo_ai');
        // Production state before the migration: findings without revision rows, a v1 snapshot approved with per-gap acks.
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $db->table('seo_market_research_finding_revisions')->delete();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090000_market_research_finding_revisions.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090000_market_research_finding_revisions.php')->up();
        $findings = $db->table('seo_market_research_findings')->count();
        $this->assertSame($findings, $db->table('seo_market_research_finding_revisions')->count(), 'backfill: one revision per finding, idempotent');
        $one = $db->table('seo_market_research_findings')->first();
        $this->assertSame([[1, 'created']], array_map(static fn (array $r): array => [$r['revision'], $r['event']], $svc->findingHistory($ref, self::OWNER, $scope, (int) $one->id)['revisions']));
        // The open session is still in review: nothing about it was approved by the migration.
        $this->assertSame('review', $svc->show($ref, self::OWNER, $scope)['session']['status']);

        // A v1 snapshot (old Desktop, every gap acknowledged one by one) is read as is; consumers still drop its gaps.
        $doc = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/market-research/agent-output.valid.json'), true);
        $v1 = ['contract' => MarketResearchContract::SNAPSHOT, 'snapshot_ref' => 'mrs_legacy', 'version' => 1, 'research_date' => '2026-12-15', 'acknowledged_gaps' => ['competitors/competitor-traffic-share', 'capability:competitor_traffic_tool'], 'summary' => 'legacy', 'sections' => $doc['sections'], 'sources' => [], 'claim_counts' => ['verified_fact' => 7, 'inference' => 4, 'assumption' => 1, 'missing_evidence' => 1]];
        $json = json_encode($v1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db->table('seo_market_research_snapshots')->insert(['ref' => 'mrs_legacy', 'session_id' => 999999, 'owner_user_id' => self::OWNER, 'industry_context_key' => 'legacy-key', 'version' => 1, 'site_ids' => '[9101]', 'schema_version' => MarketResearchContract::SNAPSHOT, 'content' => $json, 'content_hash' => hash('sha256', $json), 'approved_by' => self::OWNER, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $row = $db->table('seo_market_research_snapshots')->where('ref', 'mrs_legacy')->first();
        $this->assertSame('ok', $svc->presentSnapshot($row, false)['integrity']);
        $compact = $svc->compactContent($row);
        $this->assertSame(MarketResearchContract::SNAPSHOT, $compact['snapshot_contract']);
        $this->assertSame([], array_values(array_filter(array_merge(...array_map(static fn (array $s): array => array_column($s['findings'], 'claim_type'), array_values($compact['sections']))), static fn (string $c): bool => $c === 'missing_evidence')));
        $this->assertSame(1, $compact['evidence_gaps']['count']);
        $this->assertSame(['competitor_traffic_tool'], $compact['evidence_gaps']['capabilities'], 'v1 capability gaps come from acknowledged_gaps');
        $this->assertSame(1, $svc->compactContent($row, 'research')['sections']['competitors']['finding_count'] - 1, 'the research consumer still sees gaps');
    }

    // ------------------------------------------------------------ helpers

    protected function svc(): MarketResearchService
    {
        return $this->app->make(MarketResearchService::class);
    }

    protected function workflow(): MarketResearchWorkflow
    {
        return $this->app->make(MarketResearchWorkflow::class);
    }

    /** @param list<int> $scope */
    protected function actor(array $scope): ExternalAgentManagerActor
    {
        return new ExternalAgentManagerActor(self::OWNER, 1, $scope, 'owner', self::OWNER);
    }

    /** @return array<string, mixed> */
    protected function agentOutput(string $ref, string $token): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__).'/Fixtures/market-research/agent-output.valid.json');
        $out = json_decode($raw, true);
        $out['session_ref'] = $ref;
        $out['lease_token'] = $token;

        return $out;
    }

    /**
     * start → submit → approve with all gaps acknowledged. Returns the snapshot ref.
     *
     * @param  list<int>  $scope
     * @param  array<string, mixed>  $template
     */
    protected function approveCycle(MarketResearchService $svc, array $scope, array $template, bool $refresh = false): string
    {
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, $scope[0], null, [], $refresh)['session']['session_ref'];
        $template['session_ref'] = $ref;
        $template['lease_token'] = $this->claimProbed($svc, $ref, $scope);
        $review = $svc->submit($ref, self::OWNER, $scope, $template, self::OWNER);

        return $svc->approve($ref, self::OWNER, $scope, self::OWNER, $review['actions']['approve_requires_ack'])['snapshot']['snapshot_ref'];
    }

    /** Hook for the real-database lanes (PostgreSQL production engine, MySQL local engine). sqlite by default. */
    protected function configureDatabase(): void {}

    /** @param list<int> $scope */
    protected function claimProbed(MarketResearchService $svc, string $ref, array $scope): string
    {
        return $svc->claim($ref, self::OWNER, $scope, 'desktop-agent', $this->probe())['lease_token'];
    }

    /** @return list<array<string, mixed>> agent capability probe (synthetic test calls) */
    protected function probe(): array
    {
        $at = now()->toIso8601String();

        return [
            ['capability' => 'web_search', 'status' => 'verified', 'checked_at' => $at, 'tool_id' => 'web.search', 'evidence' => 'test query returned 10 results'],
            ['capability' => 'web_fetch', 'status' => 'verified', 'checked_at' => $at, 'tool_id' => 'web.fetch', 'evidence' => 'fetched https://example.org (200)'],
            ['capability' => 'serp_snapshot', 'status' => 'verified', 'checked_at' => $at, 'tool_id' => 'serp.snapshot', 'evidence' => 'SERP for test query captured'],
            ['capability' => 'trend_tool', 'status' => 'verified', 'checked_at' => $at, 'tool_id' => 'trends.explore', 'evidence' => '5-year series returned'],
            ['capability' => 'keyword_volume_tool', 'status' => 'unavailable', 'checked_at' => $at, 'evidence' => 'no API key configured'],
        ];
    }

    /** @return array<string, mixed> Desktop seo-data dataset envelope (synthetic) */
    protected function dataset(): array
    {
        return [
            'contract' => MarketResearchContract::DATASET,
            'dataset' => [
                'id' => 'ds_01JFSYNTH', 'vendor' => 'semrush', 'vendor_name' => 'Semrush', 'tool_id' => 'import.semrush',
                'dataset_type' => 'competitors', 'dataset_label' => 'Đối thủ tự nhiên (synthetic)', 'site_id' => 9101, 'domain' => 'balo-a.test',
                'subject' => 'competitor', 'collected_at' => '2026-12-14', 'imported_at' => '2026-12-15T08:00:00+07:00',
                'file_name' => 'competitors.csv', 'file_hash' => 'sha256-synthetic-1', 'format' => 'csv', 'rows' => 180, 'mode' => 'snapshot',
                'status' => 'active', 'capabilities' => ['competitor.discovery'], 'market' => 'VN',
            ],
            'rows' => [
                ['domain' => 'shop-a.test', 'organic_traffic' => 12000, 'common_keywords' => 340],
                ['domain' => 'shop-b.test', 'organic_traffic' => 8000, 'common_keywords' => 210],
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function fireRace(): array
    {
        if ($this->race !== null) {
            $race = $this->race;
            $this->race = null;
            $race();
        }

        return [];
    }

    /**
     * @param  list<int>  $scope
     * @return list<array<string, mixed>>
     */
    protected function scan(MarketResearchNoticeService $notices, array $scope): array
    {
        $notices->scan(self::OWNER, $scope);

        return $notices->forOwner(self::OWNER, $scope);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    protected function kinds(array $rows): array
    {
        $k = array_values(array_unique(array_column($rows, 'kind')));
        sort($k);

        return $k;
    }

    protected function registerContentProjectsAddon(): void
    {
        $manifests = $this->app->make(AddonDiscovery::class)->discover(config('addons.discovery_roots', ['addons']), []);
        $manifest = collect($manifests)->first(static fn ($m): bool => $m->slug === 'content-projects');
        $this->assertNotNull($manifest, 'content-projects manifest discovered');
        $this->assertTrue($this->app->make(AddonReadinessValidator::class)->validateManifest($manifest)->isReady());
        foreach ($manifest->allProviderClasses() as $providerClass) {
            $this->app->register($providerClass);
        }
    }

    protected function seedGsc(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        // Real schema where it exists (PostgreSQL baseline / search-intelligence migration); minimal table on sqlite.
        if (! $schema->hasTable('seo_gsc_site_daily_performance')) {
            (require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_17_220000_create_gsc_collection_tables.php')->up();
        }
        if (! $schema->hasTable('seo_gsc_daily_metrics')) {
            $schema->create('seo_gsc_daily_metrics', function ($t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->unsignedBigInteger('property_id')->nullable();
                $t->date('metric_date');
                $t->string('search_type', 32)->default('web');
                $t->string('query', 500)->nullable();
                $t->string('page', 1000)->nullable();
                $t->unsignedInteger('clicks');
                $t->unsignedInteger('impressions');
                $t->decimal('ctr', 8, 4)->nullable();
                $t->decimal('position', 8, 2)->nullable();
                $t->char('data_hash', 64)->nullable();
            });
        }
        foreach (['seo_gsc_site_daily_performance', 'seo_gsc_daily_metrics'] as $table) {
            DB::connection('omi_seo_ai')->table($table)->whereIn('site_id', [9101, 9102])->delete();
        }
        $extra = static fn (array $row): array => $row + ['property_id' => 91010, 'data_hash' => hash('sha256', json_encode($row) ?: '')];
        $db = DB::connection('omi_seo_ai');
        $rows = [];
        $end = \Illuminate\Support\Carbon::parse('2026-11-30');
        $first = $end->copy()->subDays(364);
        for ($d = $first->copy(); $d->lte($end); $d->addDay()) {
            // Peak in July/August, steady growth over the year.
            $season = in_array($d->month, [7, 8], true) ? 3.0 : 1.0;
            $growth = 1 + $first->diffInDays($d) / 365;
            $impr = (int) round(400 * $season * $growth);
            $rows[] = ['site_id' => 9101, 'property_id' => 91010, 'metric_date' => $d->toDateString(), 'search_type' => 'web', 'clicks' => intdiv($impr, 20), 'impressions' => $impr, 'position' => 12.5];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            $db->table('seo_gsc_site_daily_performance')->insert($chunk);
        }
        $q = [];
        for ($i = 1; $i <= 119; $i++) {
            // previous 28 days (2026-10-20) vs last 28 days (2026-11-20)
            $q[] = ['site_id' => 9101, 'metric_date' => '2026-10-20', 'search_type' => 'web', 'query' => 'balo q'.$i, 'clicks' => 1, 'impressions' => 10 + $i, 'position' => 3 + ($i % 15)];
            $q[] = ['site_id' => 9101, 'metric_date' => '2026-11-20', 'search_type' => 'web', 'query' => 'balo q'.$i, 'clicks' => 1, 'impressions' => $i === 1 ? 400 : 10 + $i, 'position' => 3 + ($i % 15)];
        }
        $q[] = ['site_id' => 9101, 'metric_date' => '2026-11-25', 'search_type' => 'web', 'query' => 'balo mới 2027', 'clicks' => 2, 'impressions' => 90, 'position' => 9];
        foreach (array_chunk(array_map($extra, $q), 100) as $chunk) {
            $db->table('seo_gsc_daily_metrics')->insert($chunk);
        }
    }

    /** @return array<string, mixed> SiteFoundationService::status() shape, every base Prepare step ready */
    protected function readyPrepareStatus(): array
    {
        return [
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-15 09:00:00', 'verified_at' => '2026-12-15 09:00:00',
            'run_ref' => 'fr_1', 'legacy_execution' => false, 'requires_reinit' => false, 'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [],
            'strategy' => ['active_version' => 2, 'active_legacy' => false],
            'industry_init' => ['state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true, 'direction_confirmed_at' => $this->directionAt, 'industry_context_key' => self::KEY, 'core_revision_id' => 5, 'reasons' => []],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 2, 'confirmed_at' => $this->strategyAt],
        ];
    }

    protected function fakeDrive(bool $available): object
    {
        return new class($available) implements GoogleDriveStorage
        {
            /** @var array<string, string> */
            public array $files = [];

            /** @var list<string> */
            public array $folders = [];

            public function __construct(private readonly bool $available) {}

            public function status(int $ownerId): array
            {
                return ['available' => $this->available, 'status' => $this->available ? 'connected' : 'not_connected', 'connection_id' => $this->available ? 1 : null, 'root_folder_id' => 'root', 'root_folder_name' => 'SEO', 'account_email' => null];
            }

            public function ensureFolderPath(int $ownerId, string|array $path, ?string $parentId = null): array
            {
                $p = is_array($path) ? implode('/', $path) : $path;
                $this->folders[] = $p;

                return ['folder_id' => 'f_'.md5($p), 'path' => $p, 'created' => []];
            }

            public function putDocument(int $ownerId, ?string $folderId, string $name, string $content, ?string $mimeType = null): array
            {
                $this->files[$name] = $content;

                return ['id' => 'file_'.md5($folderId.$name), 'name' => $name, 'version' => 1, 'md5_checksum' => md5($content), 'web_view_link' => 'https://drive.example/'.$name, 'operation' => 'created'];
            }

            public function listFolder(int $ownerId, ?string $folderId = null): array
            {
                return [];
            }

            public function getFile(int $ownerId, string $fileId): array
            {
                return [];
            }

            public function readDocument(int $ownerId, string $fileId): array
            {
                return ['file' => [], 'content' => ''];
            }

            public function download(int $ownerId, string $fileId): array
            {
                return ['file' => [], 'content' => ''];
            }

            public function detectUpdate(int $ownerId, string $fileId, ?int $knownVersion, ?string $knownMd5 = null): array
            {
                return ['changed' => false, 'file' => []];
            }

            public function syncChanges(int $ownerId): array
            {
                return ['mode' => 'none', 'changed' => [], 'removed' => [], 'scanned' => 0, 'truncated' => false];
            }
        };
    }
}
