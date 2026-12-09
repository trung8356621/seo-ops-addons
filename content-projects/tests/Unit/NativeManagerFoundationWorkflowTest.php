<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Api\ExternalAgent\ExternalAgentConnectionManager;
use App\Api\ExternalAgent\ExternalAgentScopeCatalog;
use App\Core\Permissions\SeoRoleAssignment;
use App\Http\Middleware\EnsureApplicationInstalled;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Services\ArticleWritingInputFormatter;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\Content\Support\ArticleWritingInput;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkPoolService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftResolver;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Tests\TestCase;

/**
 * Native Manager V0.6 — Keyword Foundation (Coverage Ledger, decisions, idempotent apply, unlock gate), Growth scope
 * (quarantine-derived isolation at query level) and Master Strategy revisions. Harness copied from the V0.4 test:
 * Native Manager V0.4 — Plan V2 backend: bindings + retrieval ledger, system hydration (published_at, Index
 * Health, impact), registry apply (website-scoped exclusion, topic membership, enrichment), explicit-candidate
 * Content Plan (no substitution) and Quick Fix batches. Harness copied from the V0.3 workflow test.
 * In-memory sqlite only (hand-built schema + the real V0.3/V0.4 migrations); no real storage, no provider calls.
 */
final class NativeManagerFoundationWorkflowTest extends TestCase
{
    private const SITE = 501;

    private const OTHER_SITE = 502;

    private const FOREIGN_SITE = 601;

    private User $owner;

    private User $manager;

    private User $planner;

    /** @var array<int, string|null> */
    private array $ranks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureApplicationInstalled::class);
        \Illuminate\Support\Facades\Config::set('database.core_connection', config('database.default'));
        $this->bootCoreSchema();
        $this->bootSeoSchema();

        $ranks = &$this->ranks;
        $this->app->instance(SeoRoleAssignment::class, new class($ranks) extends SeoRoleAssignment
        {
            /** @param array<int, string|null> $ranks */
            public function __construct(private array &$ranks) {}

            public function resolveShortRank(User $user): ?string
            {
                return $this->ranks[(int) $user->id] ?? null;
            }
        });
        // PHPUnit never boots DB-gated addon business providers; bind the provider exactly as ContentProjectsServiceProvider does.
        $this->app->bind(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class, \Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider::class);
        $this->app->forgetInstance(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus::class);
        $this->app->singleton(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus::class, function ($app) {
            $bus = new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus(
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectIdempotencyStore::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessAuditor::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectOperationLogger::class),
            );
            $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBusRegistrar::class)->register($bus);

            return $bus;
        });
        // Keyword inventory itself is covered by search-intelligence tests; here every keyword row is the inventory.
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class, $this->dictionaryInventoryStub(static fn (): \Illuminate\Database\Eloquent\Builder => Keyword::query()->where('keywords.inventory_site_id', self::SITE)));

        $this->owner = $this->user('Owner', User::ROLE_OWNER);
        $this->manager = $this->user('Manager', User::ROLE_STAFF, (int) $this->owner->id);
        $this->planner = $this->user('Planner', User::ROLE_STAFF, (int) $this->owner->id);
        $this->ranks[(int) $this->manager->id] = User::SEO_ROLE_MANAGER;
        $this->ranks[(int) $this->planner->id] = User::SEO_ROLE_PLANNER;
        $foreignOwner = $this->user('Foreign', User::ROLE_OWNER);
        DB::table('sites')->insert([
            ['id' => self::SITE, 'user_id' => $this->owner->id, 'domain' => 'shop.test', 'status' => 'active', 'ssl' => 1],
            ['id' => self::OTHER_SITE, 'user_id' => $this->owner->id, 'domain' => 'blog.test', 'status' => 'active', 'ssl' => 1],
            ['id' => self::FOREIGN_SITE, 'user_id' => $foreignOwner->id, 'domain' => 'foreign.test', 'status' => 'active', 'ssl' => 1],
        ]);
    }

    // ---------------------------------------------------------------- WP1 Coverage Ledger

    public function test_survey_hands_out_the_whole_inventory_never_skips_and_resume_is_idempotent(): void
    {
        $ids = [];
        foreach (['balo laptop', 'balo du lịch', 'túi xách nữ', 'vali kéo', 'ví da', 'mua balo ở đâu', 'xyz rác'] as $p) {
            $ids[] = $this->keyword($p);
        }
        $this->keyword('site khác', site: self::OTHER_SITE);
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])
            ->assertStatus(423);
        $this->confirmOrientations($key);
        $st = $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertOk();
        $run = (string) $st->json('run_ref');
        self::assertStringStartsWith('fnd_', $run);
        $st->assertJsonPath('unlocked', false)->assertJsonPath('coverage.inventory_total', 7);

        // Interrupted batch (no proposal): the same keywords are handed out again — never skipped.
        $b1 = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->assertOk()->json('items');
        $again = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->json('items');
        self::assertSame(array_column($b1, 'ref'), array_column($again, 'ref'));

        // A keyword never handed out cannot be placed.
        $unread = 'keyword:'.$ids[6];
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [['ref' => $unread, 'decision' => 'quarantine']]])
            ->assertJsonPath('results.0.reason', 'not_retrieved_in_run');

        $seen = [];
        for ($guard = 0; $guard < 10; $guard++) {
            $batch = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->json();
            if ($batch['items'] === []) {
                break;
            }
            $items = [];
            foreach ($batch['items'] as $it) {
                $seen[] = $it['ref'];
                $items[] = ['ref' => $it['ref'], 'decision' => $it['phrase'] === 'xyz rác' ? 'quarantine' : 'keep', 'reason' => 'test', 'semantic_tags' => $it['phrase'] === 'xyz rác' ? [] : ['balo']];
            }
            $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk();
        }
        sort($seen);
        $expected = array_map(static fn (int $id): string => 'keyword:'.$id, $ids);
        sort($expected);
        self::assertSame($expected, $seen, 'every inventory keyword evaluated exactly once, other website never included');
        $cov = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->json('coverage');
        self::assertSame([7, 7, 0], [$cov['inventory_total'], $cov['evaluated'], $cov['pending']]);

        // Resume (start without restart) keeps the same run and ledger.
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertJsonPath('run_ref', $run);
        self::assertSame(7, DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->count());
        // Review summary by category.
        $rev = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'quarantine']))->assertOk();
        self::assertSame(1, $rev->json('total'));
    }

    // ---------------------------------------------------------------- WP3 + Unlock gate

    public function test_gate_blocks_growth_until_verified_then_quarantine_isolates_growth_scope_immediately(): void
    {
        $junk = $this->keyword('quần áo trẻ em giá rẻ');
        $good = $this->keyword('balo laptop');
        $other = $this->keyword('túi chống sốc');
        $focusArticle = $this->article('Quần áo trẻ em', meta: ['wp_permalink' => 'https://shop.test/quan-ao/']);
        $this->keywordMeta($junk, 'site.'.self::SITE.'.main_article_id', (string) $focusArticle);
        $metaFocus = $this->article('Bài focus meta', meta: ['seo_focus_keyword' => 'Quần áo trẻ em giá rẻ']);
        $anchorOnly = $this->article('Balo laptop tốt nhất');
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $anchorOnly, 'target_article_id' => $focusArticle, 'keyword_id' => $junk, 'anchor_text' => 'quần áo trẻ em', 'link_type' => 'internal', 'status' => 'active']);
        $this->article('Bài khác');
        $key = $this->desktopKey($this->manager);

        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->assertOk(); // overview/stats stay readable

        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $items = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertCount(3, $items);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$junk, 'decision' => 'quarantine', 'reason' => 'Ngoài ngành'],
            ['ref' => 'keyword:'.$good, 'decision' => 'keep', 'semantic_tags' => ['balo', 'laptop']],
            ['ref' => 'keyword:'.$other, 'decision' => 'keep'],
        ]])->assertJsonPath('counts.proposed', 1)->assertJsonPath('counts.evaluated', 2);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'quarantine', 'approve' => true])->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$good], 'approve' => true])->assertJsonPath('changed', 1);

        // Two-stage: Step 1 already activated Strategy — apply runs verify and unlocks Growth when checks pass.
        $a = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $a->assertJsonPath('verification.ok', true)->assertJsonPath('verification.checks.strategy_active', true)->assertJsonPath('status.unlocked', true);
        self::assertSame(SeoContentQuarantine::SOURCE_FOUNDATION, SeoContentQuarantine::query()->where('object_id', $junk)->where('object_type', 'keyword')->value('source'));
        $scope = $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->json();
        self::assertSame(['keywords' => 3, 'articles' => 4], $scope['admin'], 'administrative totals unchanged');
        self::assertSame(['keywords' => 2, 'articles' => 2], $scope['growth'], 'quarantined keyword + both focus articles left growth; anchor-only article stays');
        self::assertSame(1, $scope['quarantine']['anchor_links_backlog']);
        $rem = $this->api($key)->getJson($this->url('foundation', 'remediation', ['site_id' => self::SITE]))->json();
        self::assertEqualsCanonicalizing(['article:'.$focusArticle, 'article:'.$metaFocus], array_column($rem['articles']['items'], 'ref'));
        $rem['anchor_links']['items'][0]['source_in_growth'] === true || self::fail('anchor-only source article must stay in growth');

        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $v->assertJsonPath('ok', true);
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', true)->assertJsonPath('state', 'ready');
        $b = $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertOk()->json('bindings');
        self::assertSame([2, 2], [$b['keywords.all']['total'], $b['articles.all']['total']], 'Agent populations = growth scope');
        $refs = array_column(app(ContentPlanCandidateService::class)->newCandidates(self::SITE, null, 50), 'ref');
        self::assertNotContains('keyword:'.$junk, $refs);
        $rewrite = array_column(app(ContentPlanCandidateService::class)->rewriteCandidates(self::SITE, null, 'all', 50), 'ref');
        self::assertNotContains('article:'.$metaFocus, $rewrite, 'focus keyword quarantined ⇒ not a growth rewrite candidate');

        // Restore from Quarantine brings it back to growth at once.
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$junk]);
        self::assertSame(3, $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->json('growth.keywords'));
    }

    public function test_apply_is_idempotent_detects_drift_and_retry_requeues(): void
    {
        $a = $this->keyword('balo cũ');
        $b = $this->keyword('balo mới');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'quarantine'], ['ref' => 'keyword:'.$b, 'decision' => 'quarantine']]]);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'quarantine']);
        DB::connection('omi_seo_ai')->table('keywords')->where('id', $b)->update(['phrase' => 'balo mới 2027']); // changed during the audit

        $r = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertSame(1, $r['counts']['applied']);
        self::assertSame(1, $r['counts']['stale']);
        self::assertSame(0, $r['counts']['failed']);
        self::assertFalse(SeoContentQuarantine::query()->where('object_id', $b)->exists(), 'drifted keyword never applied');
        $again = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertSame(0, $again['counts']['applied'], 'idempotent');
        self::assertSame(0, $again['counts']['stale']);
        self::assertSame(0, $again['counts']['failed']);
        self::assertSame(1, SeoContentQuarantine::query()->where('object_type', 'keyword')->count());
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', false);

        $this->api($key)->postJson($this->url('foundation', 'retry'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('stale_resurvey', 1);
        $next = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertSame(['keyword:'.$b], array_column($next, 'ref'), 'stale keyword is surveyed again with its new phrase');
        // Wrong run is refused.
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => 'fnd_other'])->assertStatus(409);
    }

    public function test_reopen_review_restores_manager_review_keeps_survey_and_history(): void
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_keyword_quality_tags')) {
            (require __DIR__.'/../../../search-intelligence/database/migrations/2026_10_15_120000_create_seo_keyword_quality_tables.php')->up();
        }
        $restored = $this->keyword('Nhận tư vấn ngay', 10); // site meta ⇒ keyword belongs to the website for Keyword Quality
        $stillQuarantined = $this->keyword('Andy Warhol');
        $rejected = $this->keyword('balo laptop');
        $key = $this->desktopKey($this->manager);
        // Another website with its own approved strategy must stay untouched.
        $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::OTHER_SITE, 'body' => ['business_profile' => 'Blog', 'directions' => [['name' => 'Blog', 'goal' => 'Traffic']]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::OTHER_SITE, 'version' => 1])->assertOk();

        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$restored, 'decision' => 'quarantine', 'reason' => 'CTA', 'quality_tags' => ['CTA_ANCHOR']],
            ['ref' => 'keyword:'.$stillQuarantined, 'decision' => 'quarantine', 'reason' => 'Tên người'],
            ['ref' => 'keyword:'.$rejected, 'decision' => 'keep', 'semantic_tags' => ['balo']],
        ]])->assertJsonPath('counts.proposed', 2);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'quarantine', 'approve' => true])->assertJsonPath('changed', 2);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$rejected], 'approve' => false])->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('counts.applied', 2)->assertJsonPath('status.unlocked', true);
        self::assertSame(1, DB::connection('omi_seo_ai')->table('seo_keyword_quality_tags')->where('keyword_id', $restored)->count());
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$restored]); // acceptance restored one, the other stays quarantined

        $r = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->reopenReview(self::SITE, 'acceptance cleanup');

        self::assertSame(['reopened' => 2, 'kept_applied' => 1], $r['ledger'], 'rejected + applied-but-restored reopened; live quarantine kept');
        self::assertSame(['withdrawn' => [1], 'draft_version' => 2], $r['strategy']);
        self::assertSame(2, $r['withdrawn_assessments'], 'decision + quality_tags assessments of the restored keyword');
        self::assertSame(1, $r['removed_quality_tags']);
        self::assertGreaterThan(0, $r['removed_suppressions']);
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_keyword_quality_tags')->where('keyword_id', $restored)->count());
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', false)->assertJsonPath('state', 'review');
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $ledger = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->pluck('state', 'keyword_id')->all();
        self::assertSame(['proposed', 'applied', 'proposed'], [$ledger[$restored], $ledger[$stillQuarantined], $ledger[$rejected]]);
        $row = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $restored)->first();
        $hist = json_decode((string) $row->result, true)['decision_history'];
        self::assertSame('applied', $hist[0]['state']);
        self::assertNotNull(json_decode((string) $row->proposal, true), 'proposal reused (no provider call)');
        self::assertNull($row->decided_at);
        self::assertSame(3, $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run]))->json('coverage.inventory_total'));
        // Strategy: approved revision withdrawn (kept), new unapproved draft; no active strategy.
        $s = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json();
        self::assertNull($s['active']);
        self::assertSame(2, $s['draft']['version']);
        self::assertSame('withdrawn', DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::SITE)->where('version', 1)->value('status'));
        self::assertNotNull(json_decode((string) DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->value('apply_report'), true)['reopen_history'][0]['previous']['unlocked_at']);
        self::assertSame('active', DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::OTHER_SITE)->value('status'), 'other website untouched');
        // Idempotent: a second reopen changes nothing in the ledger and creates no second draft.
        $again = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->reopenReview(self::SITE, 'again');
        self::assertSame(['reopened' => 0, 'kept_applied' => 1], $again['ledger']);
        self::assertSame(['withdrawn' => [], 'draft_version' => null], $again['strategy']);
    }

    // ---------------------------------------------------------------- WP2 / WP6 Master Strategy

    public function test_master_strategy_revisions_directions_ratio_and_website_isolation(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => ['business_profile' => '', 'directions' => []]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => 1])->assertStatus(422)->assertJsonPath('error.code', 'strategy_incomplete');
        $d = $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => [
            'business_profile' => 'Xưởng may Hợp Phát', 'goals' => 'GEO + traffic',
            'directions' => [['name' => 'Kỹ thuật & sản xuất', 'goal' => 'GEO'], ['name' => 'Thời trang', 'goal' => 'Traffic'], ['name' => 'thời trang', 'goal' => 'dup']],
        ]])->assertOk()->json('draft');
        self::assertSame(1, $d['version']);
        self::assertCount(2, $d['body']['directions'], 'duplicate direction name dropped');
        self::assertNull($d['new_article_ratio'], 'ratio not configured by default');
        $act = $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => 1])->assertOk()->json('active');
        $fashion = $act['body']['directions'][1]['id'];

        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'THỜI TRANG']])->assertStatus(422)->assertJsonPath('error.code', 'direction_duplicate');
        $v2 = $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Case Study B2B', 'goal' => 'Uy tín', 'origin' => 'generated'],
            'provenance' => ['source' => 'generate_direction', 'research' => [['source' => 'https://example.test/trend', 'at' => '2026-12-08']]]])->assertOk()->json('active');
        self::assertSame(2, $v2['version']);
        self::assertSame($fashion, $v2['body']['directions'][1]['id'], 'direction ids stable across revisions');
        $v3 = $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'pause', 'direction' => ['id' => $fashion]])->json('active');
        self::assertSame('paused', $v3['body']['directions'][1]['status']);
        $v4 = $this->api($key)->postJson($this->url('foundation', 'ratio'), ['site_id' => self::SITE, 'new_article_ratio' => 70])->json('active');
        self::assertSame([4, 70], [$v4['version'], $v4['new_article_ratio']]);

        $s = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json();
        self::assertSame([4, 3, 2, 1], array_column($s['history'], 'version'));
        self::assertSame(['active', 'superseded', 'superseded', 'superseded'], array_column($s['history'], 'status'), 'exactly one active revision');
        $ctx = $this->api($key)->getJson($this->url('foundation', 'agent-context', ['site_id' => self::SITE, 'direction_id' => $fashion]))->json('strategy');
        self::assertSame([4, 'paused'], [$ctx['strategy_version'], $ctx['selected_direction_status']]);
        self::assertCount(2, $ctx['directions'], 'only active directions in the compact context');

        // Another website has no strategy; a foreign website is refused.
        self::assertNull($this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::OTHER_SITE]))->json('active'));
        $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::FOREIGN_SITE]))->assertStatus(403);
    }


    private function topic(string $name, array $keywordIds, bool $locked = false): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId(['site_id' => self::SITE, 'name' => $name, 'source' => 'manual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($keywordIds as $kw) {
            DB::connection('omi_seo_ai')->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $id, 'keyword_id' => $kw, 'source' => 'manual', 'is_locked' => $locked, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    // ---------------------------------------------------------------- helpers

    private function api(string $key): self
    {
        return $this->withHeader('Authorization', 'Bearer '.$key);
    }

    /** @param array<string, mixed> $query */
    private function url(string $workflow, string $action, array $query = []): string
    {
        return '/api/v1/external-agent/manager/workflows/'.$workflow.'/'.$action.($query !== [] ? '?'.http_build_query($query) : '');
    }

    /** @param list<int> $excluded */
    private function desktopKey(User $user, array $excluded = []): string
    {
        return app(ExternalAgentConnectionManager::class)->createDesktopManager('Desk '.uniqid(), (int) $user->id, excludedSiteIds: $excluded)['raw_key'];
    }

    /** @param array<string, string> $meta */
    private function article(string $title, int $site = self::SITE, string $status = 'published', string $language = 'vi', array $meta = [], string $body = '<p>body</p>'): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('articles')->insertGetId([
            'site_id' => $site, 'title' => $title, 'slug' => \Illuminate\Support\Str::slug($title), 'body' => $body, 'status' => $status,
            'language' => $language, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($meta as $k => $v) {
            DB::connection('omi_seo_ai')->table('article_meta')->insert(['article_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }

        return $id;
    }

    private function keyword(string $phrase, ?int $volume = null, int $site = self::SITE): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => $phrase, 'type' => 'keyword', 'inventory_site_id' => $site, 'created_at' => now(), 'updated_at' => now()]);
        if ($volume !== null) {
            $this->keywordMeta($id, 'site.'.$site.'.search_volume', (string) $volume);
        }

        return $id;
    }

    private function keywordMeta(int $keywordId, string $key, string $value): void
    {
        DB::connection('omi_seo_ai')->table('keyword_meta')->insert(['keyword_id' => $keywordId, 'meta_key' => $key, 'meta_value' => $value]);
    }

    private function linkMap(int $sourceId, ?int $targetId, ?string $url): void
    {
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $sourceId, 'target_article_id' => $targetId, 'target_external_url' => $url, 'link_type' => 'internal', 'status' => 'active']);
    }

    private function project(string $status, bool $archived = false): SeoProject
    {
        $p = new SeoProject;
        $p->forceFill(['user_id' => $this->owner->id, 'name' => 'P '.$status, 'status' => $status, 'month' => '2026-11-01', 'archived_at' => $archived ? now() : null, 'kind' => $archived ? SeoProject::KIND_ARCHIVE : null])->save();

        return $p;
    }

    private function task(SeoProject $project, ?int $articleId, string $status, ?string $keyword = null): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            'project_id' => $project->id, 'site_id' => self::SITE, 'article_id' => $articleId, 'type' => $articleId ? 'rewrite' : 'create',
            'status' => $status, 'keyword' => $keyword, 'source_key' => uniqid('t', true), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $name, string $role, ?int $parentId = null): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => strtolower($name).'-'.uniqid('', true).'@example.test',
            'password' => Hash::make('password'),
            'role' => $role,
            'status' => User::STATUS_NORMAL,
            'parent_id' => $parentId,
        ]);
    }

    private function runMigration(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_07_100000_create_native_manager_content_planning_tables.php')->up();
    }

    private function bootCoreSchema(): void
    {
        foreach (['external_agent_connections', 'sites', 'users'] as $t) {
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
            $table->text('settings')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::dropIfExists('user_meta');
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
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('domain');
            $table->string('status')->default('active');
            $table->boolean('ssl')->default(true);
            $table->boolean('h1_is_anchor')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::dropIfExists('site_meta');
        Schema::create('site_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
        Schema::dropIfExists('industry_context_profiles');
        Schema::create('industry_context_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->index();
            $table->unsignedBigInteger('account_owner_id')->nullable()->index();
            $table->string('name');
            $table->string('type', 16)->default('core');
            $table->string('schema_version', 16)->default('1.0');
            $table->json('context_json');
            $table->unsignedBigInteger('source_core_id')->nullable();
            $table->char('source_core_hash', 64)->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('external_agent_connections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('account_owner_id')->nullable();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('name', 120);
            $table->string('key_prefix', 64)->nullable();
            $table->string('key_hash', 128)->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 32)->default('active');
            $table->timestamp('key_revoked_at')->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_06_100000_add_manager_scope_to_external_agent_connections.php'))->up();
    }

    private function bootSeoSchema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        foreach (['seo_internal_link_requirements', 'seo_content_plan_items', 'seo_content_plans', 'seo_content_quarantines', 'seo_content_project_suggestion_decisions',
            'seo_content_project_item_origins', 'seo_content_project_planner_runs', 'seo_project_archive_items', 'seo_project_archives', 'seo_project_run_items', 'seo_project_tasks', 'seo_projects', 'seo_link_maps', 'keyword_meta', 'keywords',
            'seo_article_profiles', 'article_meta', 'articles'] as $t) {
            $s->dropIfExists($t);
        }
        $s->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->longText('body')->nullable();
            $t->string('status', 32)->nullable();
            $t->string('language', 16)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $s->create('seo_article_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->decimal('seo_score', 5, 2)->nullable();
            $t->integer('internal_link_count')->nullable();
            $t->timestamps();
        });
        $s->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->string('phrase');
            $t->string('type', 32)->nullable();
            $t->unsignedBigInteger('inventory_site_id')->nullable(); // test-only inventory marker (see stub)
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('keyword_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('keyword_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $s->create('seo_link_maps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->unsignedBigInteger('target_article_id')->nullable();
            $t->string('target_external_url', 2000)->nullable();
            $t->unsignedBigInteger('keyword_id')->nullable();
            $t->string('anchor_text', 500)->nullable();
            $t->string('link_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamps();
        });
        $s->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->string('kind', 32)->nullable();
            $t->text('description')->nullable();
            $t->date('month')->nullable();
            $t->integer('total_tasks')->default(0);
            $t->unsignedBigInteger('source_draft_project_id')->nullable();
            $t->text('meta')->nullable();
            $t->text('settings')->nullable();
            $t->boolean('auto_generate')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by')->nullable();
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
            $t->string('post_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->text('description')->nullable();
            $t->text('secondary_description')->nullable();
            $t->string('rewrite_mode', 32)->nullable();
            $t->text('rewrite_notes')->nullable();
            $t->string('loai_san_pham', 500)->nullable();
            $t->integer('sort_order')->nullable();
            $t->date('target_date')->nullable();
            $t->date('planning_month')->nullable();
            $t->timestamp('planning_reviewed_at')->nullable();
            $t->unsignedBigInteger('planning_reviewed_by')->nullable();
            $t->unsignedBigInteger('archived_from_project_id')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->text('meta')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_content_project_item_origins', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('planner_run_id')->nullable();
            $t->unsignedBigInteger('project_task_id');
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->text('source_finding_ids')->nullable();
            $t->text('reason_codes')->nullable();
            $t->string('source_fingerprint', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('seo_content_project_planner_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source_type', 64);
            $t->unsignedInteger('requested_quantity')->default(0);
            $t->text('configuration_snapshot')->nullable();
            $t->text('result_summary')->nullable();
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->string('execution_ref', 191)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        foreach (['2026_07_13_100000_create_seo_project_archives_tables.php', '2026_07_24_140000_extend_seo_project_archives_for_project_unit.php'] as $m) {
            (require dirname(__DIR__, 2).'/database/migrations/'.$m)->up();
        }
        $s->create('seo_project_run_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id');
        });
        $s->create('seo_content_project_suggestion_decisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source_type', 64);
            $t->string('decision', 32);
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('source_fingerprint', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        $this->runMigration();
        $this->bootPlanV2Schema();
    }

    private function bootPlanV2Schema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        foreach (['seo_quick_fix_items', 'seo_quick_fix_runs', 'seo_object_assessments', 'seo_topics', 'seo_topic_keywords', 'seo_keyword_groups', 'seo_keyword_group_keywords',
            'publishing_article_states', 'seo_article_index_health', 'seo_faqs'] as $t) {
            $s->dropIfExists($t);
        }
        $s->table('keywords', function (Blueprint $t): void {
            $t->string('source', 32)->nullable();
            $t->string('review_status', 32)->nullable();
        });
        $s->create('seo_topics', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name');
            $t->string('source', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->boolean('is_locked')->default(false);
            $t->boolean('mcp_excluded')->default(false);
            $t->unsignedBigInteger('keyword_group_id')->nullable();
            $t->timestamps();
        });
        $s->create('seo_topic_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('topic_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('source', 32)->nullable();
            $t->boolean('is_seed')->default(false);
            $t->boolean('is_locked')->default(false);
            $t->decimal('confidence', 5, 2)->nullable();
            $t->timestamps();
        });
        $s->create('seo_keyword_groups', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name');
            $t->string('source', 32)->nullable();
            $t->unsignedBigInteger('representative_keyword_id')->nullable();
            $t->boolean('is_locked')->default(false);
            $t->timestamps();
        });
        $s->create('seo_keyword_group_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('source', 32)->nullable();
            $t->string('language', 16)->nullable();
            $t->timestamps();
        });
        $s->create('publishing_article_states', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('platform', 32)->nullable();
            $t->string('publication_status', 32)->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        $s->create('seo_article_index_health', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('site_id');
            $t->string('current_status', 32)->nullable();
            $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('last_indexed_at')->nullable();
            $t->timestamps();
        });
        $s->create('seo_faqs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->text('question')->nullable();
            $t->timestamps();
        });
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_08_100000_create_native_manager_plan_v2_tables.php')->up();
        foreach (['seo_master_strategies', 'seo_foundation_ledger', 'seo_site_foundations'] as $t) {
            $s->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_100000_create_native_manager_foundation_tables.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_08_200000_foundation_rc2_methodology.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_080000_foundation_two_stage.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_120000_foundation_industry_step0.php')->up();
        Schema::connection('omi_seo_ai')->dropIfExists('seo_industry_skill_catalogs');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_180000_industry_skill_catalog.php')->up();
    }

    /** Step 0: bind + 4 branches + semantic Catalog active + Manager confirm before Strategy orientations. */
    private function confirmIndustry(string $apiKey, int $siteId = self::SITE, string $industryKey = 'bags'): void
    {
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        if (! \App\Models\IndustryContextProfile::query()->where('key', $industryKey)->where('account_owner_id', $ownerId)->where('type', 'core')->where('is_active', true)->exists()) {
            $mgr->createInitial($industryKey, 'Bags Industry', $context, null, $ownerId);
        }
        $this->ensureAuxiliaryActive($industryKey, $ownerId);
        $this->ensureSemanticCatalogActive($industryKey, $ownerId);
        $this->api($apiKey)->postJson($this->url('industry', 'bind-site'), [
            'site_id' => $siteId,
            'key' => $industryKey,
        ])->assertOk();
        $this->api($apiKey)->postJson($this->url('industry', 'confirm-site'), [
            'site_id' => $siteId,
        ])->assertOk()->assertJsonPath('ready', true)->assertJsonPath('step0_ready', true);
    }

    private function ensureSemanticCatalogActive(string $industryKey, int $ownerId, int $actorId = 1): void
    {
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class);
        if ($svc->active($industryKey, $ownerId) !== null && $svc->isSemanticCatalog($svc->active($industryKey, $ownerId))) {
            return;
        }
        $draft = $svc->saveDraft($industryKey, $ownerId, [
            'schema_version' => \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [[
                'id' => 'node_fixture',
                'name' => 'Fixture territory',
                'description' => 'Semantic fixture for Step 0',
                'topics' => [],
                'provenance' => ['sources' => ['core'], 'classification' => ['core']],
            ]],
        ], $actorId, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $svc->activate($industryKey, (int) $draft['catalog_revision'], $ownerId, $actorId);
    }

    private function ensureAuxiliaryActive(string $industryKey, int $ownerId): void
    {
        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $discovery = [
            'schema_version' => '1.0',
            'items' => [[
                'id' => 'd1',
                'topic' => 'Fixture discovery',
                'keywords' => ['balo'],
                'attention_reason' => 'fixture',
                'bridge' => ['refs' => ['identity.context_name']],
            ]],
        ];
        $breakout = [
            'schema_version' => '1.0',
            'items' => [[
                'id' => 'b1',
                'topic' => 'Fixture breakout',
                'attention_angle' => 'fixture',
                'possible_bridges' => [['refs' => ['offerings.product_families']]],
                'keywords' => ['balo'],
            ]],
        ];
        $match = \App\IndustryContext\IndustryAuxiliarySchema::template('match');
        $match['taxonomy']['products'] = [['canonical' => 'balo', 'aliases' => ['backpack'], 'match_mode' => 'phrase']];
        foreach ([
            'discovery' => $discovery,
            'breakout' => $breakout,
            'match' => $match,
        ] as $type => $payload) {
            if ($mgr->active($industryKey, $type, $ownerId) !== null) {
                continue;
            }
            $rev = $mgr->createAuxiliaryRevision($industryKey, $type, $payload, null, $ownerId);
            $mgr->activate($rev);
        }
    }

    /** Step 1 gate: confirm orientations (activates Master Strategy) before Keyword Audit start. */
    private function confirmOrientations(string $key, int $siteId = self::SITE): void
    {
        $this->confirmIndustry($key, $siteId);
        $ideas = ['Idea 1', 'Idea 2', 'Idea 3', 'Idea 4', 'Idea 5'];
        $directions = [
            ['name' => 'Sản phẩm', 'goal' => 'Traffic', 'objective' => 'Traffic', 'audience' => 'B2C', 'content_scope' => 'SP', 'reason' => 'core', 'content_ideas' => $ideas, 'selected' => true],
            ['name' => 'B2B', 'goal' => 'Conversion', 'objective' => 'Conversion', 'audience' => 'Doanh nghiệp', 'content_scope' => 'Sỉ', 'reason' => 'fit', 'content_ideas' => $ideas, 'selected' => true],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => $siteId,
            'directions' => $directions,
        ])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), [
            'site_id' => $siteId,
            'directions' => $directions,
        ])->assertOk()->assertJsonPath('strategy_init.state', 'confirmed')->assertJsonPath('strategy_init.can_start_keyword_audit', true);
    }

    public function test_rc2_focus_only_keyword_without_link_maps_is_in_foundation_batch(): void
    {
        $this->app->instance(
            \Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class,
            $this->dictionaryInventoryStub(static fn (): \Illuminate\Database\Eloquent\Builder => Keyword::query()
                ->where('keywords.inventory_site_id', self::SITE)
                ->whereHas('linkMaps', static fn ($q) => $q->whereNotNull('source_article_id'))),
        );
        $linked = $this->keyword('balo có link');
        $source = $this->article('Nguồn link');
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $source, 'keyword_id' => $linked, 'link_type' => 'internal', 'status' => 'active']);
        $focusOnly = $this->keyword('focus không link');
        $focusArticle = $this->article('Trang focus');
        $this->keywordMeta($focusOnly, 'site.'.self::SITE.'.main_article_id', (string) $focusArticle);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $refs = array_column($this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 10])->json('items'), 'ref');
        self::assertContains('keyword:'.$focusOnly, $refs);
        self::assertContains('keyword:'.$linked, $refs);
    }

    public function test_rc2_tag_only_keep_is_evaluated_and_does_not_block_verify_decisions(): void
    {
        $kw = $this->keyword('balo tag only');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'semantic_tags' => ['balo']],
        ]])->assertJsonPath('results.0.state', 'evaluated');
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertTrue($v['checks']['decisions_made']);
    }

    public function test_rc2_directions_only_do_not_create_actionable_proposed_blocker(): void
    {
        $kw = $this->keyword('kw hướng');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $dir = (string) $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active.body.directions.0.id');
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'directions' => [$dir]],
        ]])->assertJsonPath('results.0.state', 'evaluated');
        self::assertSame(0, app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->status(self::SITE)['coverage']['by_state']['proposed'] ?? 0);
    }

    public function test_rc2_new_topic_apply_creates_topic_via_manual_create(): void
    {
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicManualCreateService::class, new class
        {
            public function create(int $siteId, string $phrase): array
            {
                $name = \Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicNaming::canonicalName($phrase);
                $existing = DB::connection('omi_seo_ai')->table('seo_topics')->where('site_id', $siteId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
                if ($existing) {
                    return ['ok' => true, 'topic_id' => (int) $existing, 'topic_name' => $name, 'reused' => true, 'reconcile' => null, 'error' => null];
                }
                $id = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId([
                    'site_id' => $siteId, 'name' => $name, 'source' => 'manual', 'status' => 'active', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return ['ok' => true, 'topic_id' => $id, 'topic_name' => $name, 'reused' => false, 'reconcile' => null, 'error' => null];
            }
        });
        $kw = $this->keyword('từ khóa chủ đề mới');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'new_topic' => 'Balo du lịch'],
        ]])->assertJsonPath('results.0.state', 'proposed');
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'new_topic', 'approve' => true]);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $topicName = \Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicNaming::canonicalName('Balo du lịch');
        $topicId = DB::connection('omi_seo_ai')->table('seo_topics')->where('site_id', self::SITE)->where('name', $topicName)->value('id');
        self::assertNotNull($topicId);
        self::assertSame((int) $topicId, (int) DB::connection('omi_seo_ai')->table('seo_topic_keywords')->where('keyword_id', $kw)->value('topic_id'));
    }

    public function test_step0_blocks_orientation_until_industry_confirmed(): void
    {
        $key = $this->desktopKey($this->manager);
        $ideas = ['Idea 1', 'Idea 2', 'Idea 3', 'Idea 4', 'Idea 5'];
        $directions = [
            ['name' => 'Sản phẩm', 'goal' => 'Traffic', 'objective' => 'Traffic', 'audience' => 'B2C', 'content_scope' => 'SP', 'reason' => 'core', 'content_ideas' => $ideas, 'selected' => true],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => self::SITE,
            'directions' => $directions,
        ])->assertStatus(423)->assertJsonPath('error.code', 'industry_step_zero_required');

        $this->confirmIndustry($key);
        $st = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($st->json('industry_init.ready'));
        self::assertTrue($st->json('industry_init.step0_ready'));
        self::assertTrue($st->json('industry_init.catalog_ready'));
        self::assertTrue($st->json('strategy_init.can_start_orientations'));
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => self::SITE,
            'directions' => $directions,
        ])->assertOk();
    }

    public function test_auto_group_proposal_does_not_bind_until_confirm_and_supports_multi_site_reuse(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('bags', 'Bags Industry', $context, null, (int) $this->owner->id);

        $saved = $this->api($key)->postJson($this->url('industry', 'group-proposal-save'), [
            'proposal' => [
                'groups' => [[
                    'name' => 'Bags',
                    'key' => 'bags',
                    'key_action' => 'reuse',
                    'site_ids' => [self::SITE, self::OTHER_SITE],
                    'reasons' => ['Same product family'],
                    'differences' => ['Different brands'],
                ]],
            ],
        ])->assertOk();
        self::assertFalse($saved->json('bound'));
        self::assertSame('', (string) (\App\Models\Site::query()->find(self::SITE)?->getMeta('seo_industry_context_key') ?? ''));

        $confirmed = $this->api($key)->postJson($this->url('industry', 'group-proposal-confirm'), [
            'proposal_id' => (int) $saved->json('proposal_id'),
        ])->assertOk();
        self::assertCount(2, $confirmed->json('bound'));
        self::assertSame('bags', (string) \App\Models\Site::query()->find(self::SITE)->getMeta('seo_industry_context_key'));
        self::assertSame('bags', (string) \App\Models\Site::query()->find(self::OTHER_SITE)->getMeta('seo_industry_context_key'));
        self::assertFalse($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->json('ready'));

        // Core alone is not enough for Step 0 confirm.
        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'industry_incomplete');

        $this->ensureAuxiliaryActive('bags', (int) $this->owner->id);
        $preCatalog = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($preCatalog->json('knowledge_complete'));
        self::assertTrue($preCatalog->json('can_generate_catalog'));
        self::assertFalse($preCatalog->json('catalog_ready'));
        self::assertFalse($preCatalog->json('can_confirm_site'));
        self::assertFalse($preCatalog->json('step0_ready'));
        // Confirm site hard-requires semantic Catalog — no circular Step0 gate for Generate Catalog.
        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertStatus(423)
            ->assertJsonPath('error.code', 'skill_catalog_semantic_required');

        $this->ensureSemanticCatalogActive('bags', (int) $this->owner->id, (int) $this->manager->id);
        $withCatalog = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($withCatalog->json('catalog_ready'));
        self::assertTrue($withCatalog->json('can_confirm_site'));
        self::assertFalse($withCatalog->json('step0_ready'));

        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('step0_ready', true)
            ->assertJsonPath('can_start_strategy', true);
        $status = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($status->json('completeness.complete'));
        self::assertTrue($status->json('step0_ready'));
        $payload = $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($payload->json('available'));
        self::assertSame('bags', $payload->json('industry_context_key'));
        self::assertIsArray($payload->json('core'));

        $ov = $this->api($key)->getJson($this->url('industry', 'overview'))->assertOk();
        self::assertGreaterThanOrEqual(1, (int) $ov->json('bound_count'));
        self::assertArrayHasKey('step0_ready_count', $ov->json());
        self::assertArrayHasKey('bound_unconfirmed_count', $ov->json());
        // OTHER_SITE is bound but not Manager-confirmed → not Step 0 ready.
        $other = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::OTHER_SITE]))->assertOk();
        self::assertFalse($other->json('ready'));
        self::assertFalse($other->json('step0_ready'));
        self::assertTrue($other->json('catalog_ready'));
        self::assertTrue($other->json('can_confirm_site'));
    }

    public function test_industry_persist_rejects_invalid_native_payload_and_prepare_seed_keeps_core_groups(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'invalid-core',
            'name' => 'Invalid',
            'context' => ['schema_version' => '1.0', 'identity' => []],
            'activate' => false,
        ])->assertStatus(422);

        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'discovery',
            'key' => 'no-core-yet',
            'name' => 'No Core',
            'context' => ['schema_version' => '1.0', 'items' => []],
            'activate' => false,
        ])->assertStatus(422);

        $validCore = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $validCore['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $validCore[$field] = ['fixture' => null];
        }
        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'seed-bags',
            'name' => 'Seed Bags',
            'context' => $validCore,
            'activate' => true,
        ])->assertOk();

        $seed = $this->api($key)->getJson($this->url('industry', 'prepare-seed', [
            'key' => 'seed-bags',
            'name' => 'Seed Bags',
            'site_ids' => [self::SITE],
        ]))->assertOk();
        self::assertSame('seed-bags', $seed->json('key'));
        self::assertFalse((bool) $seed->json('invented'));
        self::assertNotSame('', (string) $seed->json('notes'));

        $ws = $this->api($key)->getJson($this->url('industry', 'workspace', ['key' => 'seed-bags']))->assertOk();
        self::assertSame(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, $ws->json('core_groups'));
        self::assertCount(15, $ws->json('core_groups'));
        self::assertFalse($ws->json('ready_for_step0_confirm'));
        self::assertSame('active', $ws->json('branches.core.status'));
        self::assertSame('not_generated', $ws->json('branches.discovery.status'));
    }

    public function test_confirmed_pending_create_allows_workspace_bootstrap_without_profile(): void
    {
        $key = $this->desktopKey($this->manager);
        $saved = $this->api($key)->postJson($this->url('industry', 'group-proposal-save'), [
            'proposal' => [
                'groups' => [[
                    'name' => 'Sản xuất Balo',
                    'key' => 'b2b-bag-backpack-manufacturing',
                    'key_action' => 'create',
                    'site_ids' => [self::SITE, self::OTHER_SITE],
                    'scope_notes' => 'OEM bags',
                    'reasons' => ['same industry'],
                ]],
            ],
        ])->assertOk();
        $this->api($key)->postJson($this->url('industry', 'group-proposal-confirm'), [
            'proposal_id' => (int) $saved->json('proposal_id'),
        ])->assertOk()->assertJsonPath('pending_create.0.key', 'b2b-bag-backpack-manufacturing');

        $ws = $this->api($key)->getJson($this->url('industry', 'workspace', [
            'key' => 'b2b-bag-backpack-manufacturing',
        ]))->assertOk();
        self::assertSame('Sản xuất Balo', $ws->json('name'));
        self::assertTrue((bool) $ws->json('pending_create'));
        self::assertFalse((bool) $ws->json('exists'));
        self::assertSame('not_generated', $ws->json('branches.core.status'));
        self::assertNotSame('', (string) $ws->json('generation_seed.notes'));

        $seed = $this->api($key)->getJson($this->url('industry', 'prepare-seed', [
            'key' => 'b2b-bag-backpack-manufacturing',
            'name' => 'Sản xuất Balo',
            'site_ids' => [self::SITE, self::OTHER_SITE],
        ]))->assertOk();
        self::assertSame('b2b-bag-backpack-manufacturing', $seed->json('key'));
        self::assertSame('Sản xuất Balo', $seed->json('name'));
    }

    public function test_industry_persist_and_activate_keeps_revision_lifecycle(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $draftFirst = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile-draft',
            'name' => 'Textile Draft',
            'context' => $context,
            'activate' => false,
        ])->assertOk();
        self::assertFalse((bool) $draftFirst->json('is_active'), 'First Core persist with activate=false must stay draft');

        $created = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile',
            'name' => 'Textile',
            'context' => $context,
            'activate' => true,
        ])->assertOk();
        self::assertTrue($created->json('is_active'));
        self::assertSame((int) $this->owner->id, (int) $created->json('account_owner_id'));
        $revId = (int) $created->json('revision_id');

        $context['identity'] = ['fixture' => 'updated'];
        $rev2 = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile',
            'name' => 'Textile',
            'context' => $context,
            'activate' => false,
        ])->assertOk();
        self::assertFalse($rev2->json('is_active'));
        $this->api($key)->postJson($this->url('industry', 'activate'), [
            'revision_id' => (int) $rev2->json('revision_id'),
        ])->assertOk()->assertJsonPath('is_active', true);
        self::assertFalse((bool) \App\Models\IndustryContextProfile::query()->find($revId)?->is_active);
    }

    public function test_confirm_industry_setup_confirms_all_member_sites_after_catalog(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('setup-bags', 'Setup Bags', $context, null, $ownerId);
        $this->ensureAuxiliaryActive('setup-bags', $ownerId);
        $this->api($key)->postJson($this->url('industry', 'bind-site'), ['site_id' => self::SITE, 'key' => 'setup-bags'])->assertOk();
        $this->api($key)->postJson($this->url('industry', 'bind-site'), ['site_id' => self::OTHER_SITE, 'key' => 'setup-bags'])->assertOk();

        $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])
            ->assertStatus(423);

        $this->ensureSemanticCatalogActive('setup-bags', $ownerId, (int) $this->manager->id);
        $out = $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])->assertOk();
        self::assertSame(2, (int) $out->json('confirmed_count') + (int) $out->json('already_ready_count'));
        self::assertSame(0, (int) $out->json('failed_count'));
        self::assertTrue((bool) $out->json('group_complete'));
        self::assertSame(2, (int) $out->json('membership_count'));
        self::assertSame(2, (int) $out->json('step0_ready_count'));
        self::assertIsArray($out->json('sites'));
        self::assertTrue($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->json('step0_ready'));
        self::assertTrue($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::OTHER_SITE]))->json('step0_ready'));

        // Idempotent second call.
        $again = $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])->assertOk();
        self::assertGreaterThanOrEqual(2, (int) $again->json('already_ready_count'));
        self::assertSame(0, (int) $again->json('failed_count'));
        self::assertTrue((bool) $again->json('group_complete'));
    }

    public function test_skill_catalog_compile_prompt_accepts_post_and_requires_branches(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('industry', 'skill-catalog-compile-prompt'), [
            'key' => 'no-branches-yet',
        ])->assertStatus(422);

        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('compile-bags', 'Compile Bags', $context, null, $ownerId);
        $this->ensureAuxiliaryActive('compile-bags', $ownerId);

        $compiled = $this->api($key)->postJson($this->url('industry', 'skill-catalog-compile-prompt'), [
            'key' => 'compile-bags',
            'language' => 'vi',
        ])->assertOk();
        self::assertSame('semantic', $compiled->json('synthesis_mode'));
        self::assertStringContainsString('industry.skill_catalog.semantic', (string) $compiled->json('prompt'));
        // GET must stay method-not-allowed (Desktop uses POST).
        $this->api($key)->getJson($this->url('industry', 'skill-catalog-compile-prompt', ['key' => 'compile-bags']))
            ->assertStatus(405);
    }

    public function test_industry_catalog_is_isolated_between_two_owners_with_same_key(): void
    {
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $foreignOwner = User::query()->where('name', 'Foreign')->first() ?? $this->user('Foreign2', User::ROLE_OWNER);
        $foreignManager = $this->user('ForeignMgr', User::ROLE_STAFF, (int) $foreignOwner->id);
        $this->ranks[(int) $foreignManager->id] = User::SEO_ROLE_MANAGER;

        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $profileA = $mgr->createInitial('shared-bags', 'Owner A Bags', $context + ['identity' => ['owner' => 'A']], null, (int) $this->owner->id);
        $profileB = $mgr->createInitial('shared-bags', 'Owner B Bags', $context + ['identity' => ['owner' => 'B']], null, (int) $foreignOwner->id);
        self::assertNotSame($profileA->id, $profileB->id);

        $keyA = $this->desktopKey($this->manager);
        $ovA = $this->api($keyA)->getJson($this->url('industry', 'overview'))->assertOk();
        $rowA = collect($ovA->json('industries') ?? [])->firstWhere('key', 'shared-bags');
        self::assertNotNull($rowA);
        self::assertSame('Owner A Bags', $rowA['name'] ?? null);
        self::assertSame((int) $profileA->id, (int) ($rowA['core_revision_id'] ?? 0));

        $wsA = $this->api($keyA)->getJson($this->url('industry', 'workspace', ['key' => 'shared-bags']))->assertOk();
        self::assertSame('Owner A Bags', $wsA->json('name'));
        self::assertSame((int) $this->owner->id, (int) $wsA->json('account_owner_id'));

        $keyB = $this->desktopKey($foreignManager);
        $ovB = $this->api($keyB)->getJson($this->url('industry', 'overview'))->assertOk();
        $namesB = collect($ovB->json('industries') ?? [])->pluck('name')->all();
        self::assertContains('Owner B Bags', $namesB);
        self::assertNotContains('Owner A Bags', $namesB);

        $wsB = $this->api($keyB)->getJson($this->url('industry', 'workspace', ['key' => 'shared-bags']))->assertOk();
        self::assertSame('Owner B Bags', $wsB->json('name'));
        self::assertSame((int) $foreignOwner->id, (int) $wsB->json('account_owner_id'));

        // Owner B cannot activate Owner A's revision id.
        $this->api($keyB)->postJson($this->url('industry', 'activate'), [
            'revision_id' => (int) $profileA->id,
        ])->assertStatus(403);

        // Payload for Owner A site must never return Owner B context.
        \App\Models\Site::query()->find(self::SITE)?->metas()->updateOrCreate(
            ['meta_key' => 'seo_industry_context_key'],
            ['meta_value' => 'shared-bags'],
        );
        $payload = $this->api($keyA)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($payload->json('available'));
        self::assertSame('Owner A Bags', $payload->json('name'));
        self::assertSame((int) $profileA->id, (int) $payload->json('core_revision_id'));
    }

    public function test_dictionary_keyword_ui_inventory_query_file_unchanged_smoke(): void
    {
        $src = (string) (new \ReflectionClass(\Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class))->getFileName();
        self::assertStringContainsString('KeywordUiInventoryQuery.php', $src);
        self::assertStringContainsString('applyMinimumKeywordWordCount', file_get_contents($src) ?: '');
        self::assertStringNotContainsString('FoundationInventoryQuery', file_get_contents($src) ?: '');
    }

    /** @param  callable(): \Illuminate\Database\Eloquent\Builder  $base */
    private function dictionaryInventoryStub(callable $base): object
    {
        return new class($base)
        {
            /** @param callable(): \Illuminate\Database\Eloquent\Builder $base */
            public function __construct(private $base) {}

            public function baseQuery(?int $siteId, ?array $languageVariants = null): \Illuminate\Database\Eloquent\Builder
            {
                return ($this->base)()->where('keywords.inventory_site_id', $siteId);
            }

            public function keywordIds(?int $siteId, ?array $languageVariants = null): array
            {
                if ($siteId === null || $siteId <= 0) {
                    return [];
                }

                return $this->baseQuery($siteId, $languageVariants)->pluck('keywords.id')->map(static fn ($id): int => (int) $id)->all();
            }

            public function count(?int $siteId, ?array $languageVariants = null): int
            {
                if ($siteId === null || $siteId <= 0) {
                    return 0;
                }

                return (int) $this->baseQuery($siteId, $languageVariants)->count();
            }
        };
    }
}
