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
 * Native Manager V0.3 — Content Planning, shared Quarantine, Internal Link Pool and Embed Links.
 * In-memory sqlite only (hand-built schema + the real V0.3 migration); no real storage, no provider calls.
 */
final class NativeManagerContentPlanningWorkflowTest extends TestCase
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
        // V0.6: these suites predate the Keyword Foundation gate (D-127); covered in NativeManagerFoundationWorkflowTest.
        config(['seo-ops.foundation_gate' => false]);
        $this->withoutMiddleware(EnsureApplicationInstalled::class);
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
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class, new class
        {
            public function baseQuery(?int $siteId, ?array $languageVariants = null): \Illuminate\Database\Eloquent\Builder
            {
                return Keyword::query()->where('keywords.inventory_site_id', $siteId);
            }
        });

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
        $this->clusterPrepare();
    }

    // ---------------------------------------------------------------- Manager API boundary

    public function test_workflow_endpoint_is_desktop_manager_only_and_site_scoped(): void
    {
        $managerKey = $this->desktopKey($this->manager, [self::OTHER_SITE]);

        $this->api($managerKey)->getJson($this->url('content-plans', 'stats', ['site_id' => 'site:'.self::SITE]))->assertOk()
            ->assertJsonPath('stats.site_ref', 'site:'.self::SITE);
        $this->api($managerKey)->getJson($this->url('content-plans', 'stats', ['site_id' => self::OTHER_SITE]))->assertStatus(403)
            ->assertJsonPath('error.code', 'external_agent_site_scope_denied');
        $this->api($managerKey)->getJson($this->url('content-plans', 'stats', ['site_id' => self::FOREIGN_SITE]))->assertStatus(403);
        $this->api($managerKey)->getJson($this->url('content-plans', 'nope'))->assertStatus(404)->assertJsonPath('error.code', 'unknown_action');
        $this->api($managerKey)->getJson($this->url('content-plans', 'create', ['site_id' => self::SITE]))->assertStatus(405);
        $this->api($managerKey)->getJson($this->url('unknown-workflow', 'list'))->assertStatus(404)->assertJsonPath('error.code', 'workflow_unavailable');

        // A plain (non Desktop Manager) External Agent key never reaches the workflows.
        $external = app(ExternalAgentConnectionManager::class)->create('Ext', ExternalAgentScopeCatalog::defaultScopes(), (int) $this->owner->id, (int) $this->owner->id)['raw_key'];
        $this->api($external)->getJson($this->url('content-plans', 'stats', ['site_id' => self::SITE]))->assertStatus(403)
            ->assertJsonPath('error.code', 'desktop_manager_required');

        // Losing Manager rank revokes access on the next request (re-verified every call).
        $this->ranks[(int) $this->manager->id] = User::SEO_ROLE_PLANNER;
        $this->api($managerKey)->getJson($this->url('content-plans', 'stats', ['site_id' => self::SITE]))->assertStatus(403);
    }

    // ---------------------------------------------------------------- Step 1

    public function test_step1_scope_modes_and_exclusions_are_backend_authoritative(): void
    {
        $outside = $this->article('Outside A');
        // B-57: production stores WordPress-published articles as status "publish"; both spellings are published.
        $outsideB = $this->article('Outside B', status: 'publish');
        $inArchived = $this->article('In archived project');
        $inActiveDone = $this->article('In active project, completed');
        $inDraftOpen = $this->article('Open in shared draft');
        $quarantined = $this->article('Quarantined');
        $this->article('Draft status', status: 'draft');
        $this->article('English', language: 'en');
        $this->article('Other site', site: self::OTHER_SITE);

        $archived = $this->project('archived', archived: true);
        $this->task($archived, $inArchived, status: SeoProjectTask::STATUS_COMPLETED);
        $active = $this->project('active');
        $this->task($active, $inActiveDone, status: SeoProjectTask::STATUS_COMPLETED);
        $draft = $this->project(SeoProject::STATUS_DRAFT);
        $this->task($draft, $inDraftOpen, status: 'pending');
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'article', [$quarantined], 'thin product', (int) $this->manager->id);

        $c = app(ContentPlanCandidateService::class);
        $out = $c->stats(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE);
        self::assertSame(2, $out['rewrite']['eligible'], 'outside = never in a real Content Project, minus quarantine / open work');
        self::assertSame(1, $out['rewrite']['quarantined']);
        self::assertSame(1, $out['rewrite']['in_planning_work']);
        self::assertSame(2, $c->stats(self::SITE, 'vi', SeoContentPlan::SCOPE_INSIDE)['rewrite']['eligible'], 'inside = active AND archived projects');
        self::assertSame(4, $c->stats(self::SITE, 'vi', SeoContentPlan::SCOPE_ALL)['rewrite']['eligible']);
        self::assertSame(5, $c->stats(self::SITE, null, SeoContentPlan::SCOPE_ALL)['rewrite']['eligible'], 'all languages adds the English article');

        $ids = array_column($c->rewriteCandidates(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE, 50), 'object_id');
        sort($ids);
        self::assertSame([$outside, $outsideB], $ids);
        self::assertSame(SeoContentPlan::SCOPE_OUTSIDE, $c->scope('garbage'), 'unknown scope falls back to the default');
    }

    /** B-89: WordPress pages (WooCommerce system pages, business pages) never enter rewrite batches; nothing is quarantined. */
    public function test_rewrite_candidates_exclude_wordpress_pages_by_synced_post_type_not_title(): void
    {
        $post = $this->article('Hướng dẫn chọn balo', meta: ['content_type' => 'post', 'wp_post_type' => 'post']);
        $product = $this->article('Balo laptop', meta: ['content_type' => 'product', 'wp_post_type' => 'product']);
        $category = $this->article('Danh mục balo', meta: ['content_type' => 'post', 'wp_is_term' => '1']);
        $legacy = $this->article('Legacy without type meta');
        $cart = $this->article('Shopping area', meta: ['content_type' => 'page', 'wp_post_type' => 'page']);
        $about = $this->article('Company story', meta: ['content_type' => 'page']);
        $account = $this->article('Members', meta: ['wp_post_type' => 'page']);

        $c = app(ContentPlanCandidateService::class);
        $ids = array_column($c->rewriteCandidates(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE, 50), 'object_id');
        sort($ids);
        self::assertSame([$post, $product, $category, $legacy], $ids, 'posts, products, category terms and untyped legacy rows stay eligible');
        $stats = $c->stats(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE);
        self::assertSame(4, $stats['rewrite']['eligible']);
        self::assertSame(3, $stats['rewrite']['wordpress_pages_excluded']);
        self::assertFalse($c->isEligible(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE, 'article', $cart));
        self::assertNull($c->candidateRow(self::SITE, 'vi', SeoContentPlan::SCOPE_OUTSIDE, 'article', $about), 'explicit Agent refs to a page are rejected, never substituted');
        self::assertSame('wordpress_page_not_in_rewrite_batches', $c->ineligibilityReason(self::SITE, 'vi', 'article', $account));
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_content_quarantines')->count(), 'pages are excluded from selection, not quarantined');
        self::assertSame(7, DB::connection('omi_seo_ai')->table('articles')->where('site_id', self::SITE)->count(), 'no article is deleted');
    }

    public function test_new_content_candidates_exclude_focus_hidden_quarantined_and_open_keywords(): void
    {
        $focusArticle = $this->article('Focus article');
        $kFree = $this->keyword('may hop phat qua');
        $kVolume = $this->keyword('may hop phat gia re', volume: 900);
        $kFocus = $this->keyword('may co focus');
        $kHidden = $this->keyword('tu khoa an');
        $kQuarantine = $this->keyword('tu khoa cach ly');
        $kOpen = $this->keyword('tu khoa dang viet');
        $kMcpExcluded = $this->keyword('tu khoa mcp excluded');
        $this->keywordMeta($kFocus, 'site.'.self::SITE.'.main_article_id', (string) $focusArticle);
        $this->keywordMeta($kHidden, 'seo_keyword_hidden', '1');
        $this->keywordMeta($kMcpExcluded, 'mcp_keyword_excluded', '1');
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$kQuarantine], null, (int) $this->manager->id);
        $this->task($this->project(SeoProject::STATUS_DRAFT), null, status: 'pending', keyword: 'Tu khoa dang viet ');

        $rows = app(ContentPlanCandidateService::class)->newCandidates(self::SITE, null, 50);
        self::assertSame([$kVolume, $kFree, $kMcpExcluded], array_column($rows, 'object_id'), 'volume first; MCP-excluded stays SEO-eligible');
    }

    public function test_create_reports_shortage_without_changing_ratio_and_reservations_block_other_plans(): void
    {
        foreach (range(1, 3) as $i) {
            $this->article('Rewrite '.$i);
        }
        $this->keyword('tu khoa moi mot');
        $key = $this->desktopKey($this->manager);

        $short = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 10, 'rewrite_percent' => 50]);
        $short->assertStatus(409)->assertJsonPath('error.code', 'candidate_shortage')
            ->assertJsonPath('allocation.rewrite_wanted', 5)->assertJsonPath('allocation.new_wanted', 5)
            ->assertJsonPath('allocation.shortage.rewrite', 2)->assertJsonPath('allocation.shortage.new', 4);
        self::assertSame(0, SeoContentPlan::query()->count(), 'nothing is reserved on shortage');

        $plan = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 10, 'rewrite_percent' => 50, 'accept_shortage' => true])
            ->assertStatus(201)->json('plan');
        self::assertSame(50, $plan['rewrite_percent'], 'ratio is never silently changed');
        self::assertSame(['rewrite' => 3, 'new' => 1], $plan['reserved']);
        self::assertSame(1, $plan['step']);

        $stats = app(ContentPlanCandidateService::class)->stats(self::SITE, null, SeoContentPlan::SCOPE_OUTSIDE);
        self::assertSame(0, $stats['rewrite']['eligible']);
        self::assertSame(3, $stats['rewrite']['reserved']);
        self::assertSame(0, $stats['new']['eligible']);

        $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 2, 'rewrite_percent' => 100])
            ->assertStatus(409)->assertJsonPath('allocation.rewrite_available', 0);
    }

    public function test_plan_writes_need_prepare_of_the_whole_cluster_not_only_this_website(): void
    {
        $a = $this->article('Bai mot');
        $this->article('Bai hai');
        $key = $this->desktopKey($this->manager);
        $create = ['site_id' => self::SITE, 'count' => 1, 'rewrite_percent' => 100];
        $ref = $this->api($key)->postJson($this->url('content-plans', 'create'), $create)->assertStatus(201)->json('plan.plan_ref');
        $before = [SeoContentPlan::query()->get()->toArray(), \Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem::query()->get()->toArray()];

        // This website is ready, another website of the cluster is not.
        $this->clusterPrepare([self::OTHER_SITE => ['unlocked' => false, 'unlocked_at' => null, 'state' => 'review', 'reasons' => ['foundation_locked']]]);
        foreach ([
            ['create', $create], ['create', ['site_id' => self::SITE, 'candidates' => [['ref' => 'article:'.$a, 'treatment' => 'rewrite']]]],
            ['ideas', ['plan_ref' => $ref, 'ideas' => [['ref' => 'article:'.$a, 'title' => 'x']]]], ['edit', ['plan_ref' => $ref, 'ref' => 'article:'.$a, 'fields' => ['title' => 'x']]],
            ['include', ['plan_ref' => $ref, 'refs' => ['article:'.$a]]], ['publish', ['plan_ref' => $ref, 'month' => '2027-01', 'writer_ids' => [1]]],
        ] as [$action, $input]) {
            $this->api($key)->postJson($this->url('content-plans', $action), $input)->assertStatus(423)
                ->assertJsonPath('error.code', 'planning_prepare_required')->assertJsonPath('prepare.ready', false);
        }
        self::assertSame($before, [SeoContentPlan::query()->get()->toArray(), \Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem::query()->get()->toArray()], 'nothing written while blocked');
        // History stays readable and an old plan can still be closed.
        $this->api($key)->getJson($this->url('content-plans', 'list', ['site_id' => self::SITE]))->assertOk();
        $this->api($key)->postJson($this->url('content-plans', 'cancel'), ['plan_ref' => $ref])->assertOk();
    }

    /** Prepare of the whole cluster (PlanningPrepareGate): every website complete, except the overrides. */
    private function clusterPrepare(array $blocked = []): void
    {
        $gate = new \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
        $gate->setStatusProvider(static fn (int $siteId): array => array_replace_recursive([
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-15 09:00:00', 'verified_at' => '2026-12-15 09:00:00',
            'run_ref' => 'fr_1', 'legacy_execution' => false, 'requires_reinit' => false, 'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [],
            'strategy' => ['active_version' => 2, 'draft_version' => null, 'draft_legacy' => false, 'active_legacy' => false],
            'industry_init' => ['state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true,
                'cluster_direction_total_sites' => 2, 'cluster_direction_confirmed_count' => 2, 'direction_confirmed_at' => '2026-12-10 10:00:00',
                'industry_context_key' => 'balo', 'core_revision_id' => 5, 'confirmed_at' => '2026-12-01 10:00:00', 'reasons' => []],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 2, 'confirmed_at' => '2026-12-12 10:00:00', 'audit_strategy_version' => 2],
        ], $blocked[$siteId] ?? []));
        $this->app->instance(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate::class, $gate);
    }

    // ---------------------------------------------------------------- Step 2

    public function test_step2_ideas_regen_exclude_quarantine_and_cancel(): void
    {
        $a1 = $this->article('Bai mot', meta: ['focus_keyword' => 'may mot']);
        $a2 = $this->article('Bai hai', meta: ['focus_keyword' => 'may hai']);
        $a3 = $this->article('Bai ba');
        $key = $this->desktopKey($this->manager);
        $ref = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 3, 'rewrite_percent' => 100])->assertStatus(201)->json('plan.plan_ref');

        $ideas = [
            ['ref' => 'article:'.$a1, 'title' => 'Tieu de moi 1', 'description' => 'Huong 1', 'reason' => 'thin', 'urgency' => 5],
            ['ref' => 'article:'.$a2, 'primary_keyword' => 'may hai moi', 'title' => 'Tieu de moi 2', 'urgency' => 2],
            ['ref' => 'article:'.$a3, 'title' => 'Tieu de 3', 'recommendation' => 'skip', 'reason' => 'already strong'],
            ['ref' => 'article:999999', 'title' => 'Injected'],
        ];
        $res = $this->api($key)->postJson($this->url('content-plans', 'ideas'), ['plan_ref' => $ref, 'ideas' => $ideas, 'skill_versions' => [['skill' => 'article-improvement', 'version' => 2]]]);
        $res->assertStatus(207)->assertJsonPath('updated', 3)->assertJsonPath('errors.0.ref', 'article:999999');
        $items = collect($res->json('plan.items'))->keyBy('ref');
        self::assertSame('may mot', $items['article:'.$a1]['proposal']['primary_keyword'], 'keyword kept when the Agent proposes none');
        self::assertSame('may hai moi', $items['article:'.$a2]['proposal']['primary_keyword']);
        self::assertSame('excluded', $items['article:'.$a3]['state'], 'skip recommendation becomes a revertible Exclude');
        self::assertTrue($items['article:'.$a3]['reserved'], 'Exclude keeps the reservation');
        self::assertSame(2, $res->json('plan.step'));
        self::assertSame([['skill' => 'article-improvement', 'version' => 2]], $res->json('plan.skill_versions'));

        // Manual edit, then bulk Regen of one selected item: identities and unselected Ideas stay.
        $this->api($key)->postJson($this->url('content-plans', 'edit'), ['plan_ref' => $ref, 'ref' => 'article:'.$a2, 'fields' => ['title' => 'Sua tay', 'instruction' => 'Them bang gia']])
            ->assertOk()->assertJsonPath('item.proposal.manually_edited', true)->assertJsonPath('item.instruction', 'Them bang gia');
        $regen = $this->api($key)->postJson($this->url('content-plans', 'ideas'), ['plan_ref' => $ref, 'regen' => true, 'ideas' => [['ref' => 'article:'.$a1, 'title' => 'Regen 1']]])->assertOk();
        $items = collect($regen->json('plan.items'))->keyBy('ref');
        self::assertSame('Regen 1', $items['article:'.$a1]['proposal']['title']);
        self::assertSame(1, $items['article:'.$a1]['regen_count']);
        self::assertSame('Sua tay', $items['article:'.$a2]['proposal']['title'], 'unselected Idea untouched');
        self::assertSame(3, count($items));

        // Quarantine is persistent and survives Cancel; Cancel releases temporary reservations.
        $this->api($key)->postJson($this->url('content-plans', 'quarantine'), ['plan_ref' => $ref, 'refs' => ['article:'.$a2], 'reason' => 'san pham ngung ban'])->assertOk()->assertJsonPath('quarantined', 1);
        // B-58: Quarantine releases the plan reservation immediately (D-63), before Cancel / completion.
        self::assertNull(SeoContentPlanItem::query()->where('object_id', $a2)->value('reservation_key'));
        $this->api($key)->postJson($this->url('content-plans', 'cancel'), ['plan_ref' => $ref])->assertOk()->assertJsonPath('plan.status', 'cancelled');
        self::assertSame(0, SeoContentPlanItem::query()->whereNotNull('reservation_key')->count());
        $q = SeoContentQuarantine::query()->where('object_id', $a2)->first();
        self::assertNotNull($q);
        self::assertSame('san pham ngung ban', $q->reason);
        self::assertSame((int) $this->manager->id, (int) $q->created_by);
        $stats = app(ContentPlanCandidateService::class)->stats(self::SITE, null, SeoContentPlan::SCOPE_OUTSIDE);
        self::assertSame(2, $stats['rewrite']['eligible'], 'a1/a3 eligible again; a2 stays quarantined');
        $this->api($key)->postJson($this->url('content-plans', 'cancel'), ['plan_ref' => $ref])->assertStatus(409);
    }

    // ---------------------------------------------------------------- Quarantine store

    public function test_quarantine_migration_copies_legacy_decisions_and_list_restore_work(): void
    {
        $a = $this->article('Legacy dismissed');
        $b = $this->article('Legacy other site', site: self::OTHER_SITE);
        Schema::connection('omi_seo_ai')->drop('seo_content_quarantines'); // first deploy: store does not exist yet
        DB::connection('omi_seo_ai')->table('seo_content_project_suggestion_decisions')->insert([
            ['project_id' => 9, 'site_id' => self::SITE, 'source_type' => 'seo_audit', 'decision' => 'dismissed', 'article_id' => $a, 'source_fingerprint' => null, 'created_by' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => 9, 'site_id' => self::SITE, 'source_type' => 'seo_audit', 'decision' => 'dismissed', 'article_id' => $b, 'source_fingerprint' => null, 'created_by' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => 9, 'site_id' => self::SITE, 'source_type' => 'seo_audit', 'decision' => 'accepted', 'article_id' => null, 'source_fingerprint' => 'fp1', 'created_by' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->runMigration();
        $this->runMigration(); // idempotent

        $rows = SeoContentQuarantine::query()->orderBy('object_id')->get(['site_id', 'object_id', 'source']);
        self::assertSame([[self::SITE, $a], [self::OTHER_SITE, $b]], $rows->map(static fn ($r): array => [(int) $r->site_id, (int) $r->object_id])->all(), "the article's own website wins");
        self::assertSame(3, DB::connection('omi_seo_ai')->table('seo_content_project_suggestion_decisions')->count(), 'legacy rows (and the accepted fingerprint) are kept for rollback');

        $key = $this->desktopKey($this->manager);
        $list = $this->api($key)->getJson($this->url('quarantine', 'list', ['site_id' => self::SITE]))->assertOk();
        self::assertSame(1, $list->json('total'));
        self::assertSame('article:'.$a, $list->json('items.0.ref'));
        $this->api($key)->postJson($this->url('quarantine', 'restore'), ['site_id' => self::SITE, 'ids' => [$a]])->assertOk();
        self::assertSame(0, SeoContentQuarantine::query()->where('site_id', self::SITE)->count());
    }

    // ---------------------------------------------------------------- Internal Link Pool

    public function test_link_pool_replenishes_by_batch_of_100_on_top_of_existing_waiting_entries(): void
    {
        $ids = [];
        for ($i = 1; $i <= 200; $i++) {
            $ids[] = $this->article('Orphan '.$i, meta: ['wp_permalink' => 'https://shop.test/orphan-'.$i.'/']);
        }
        $linked = $this->article('Has inbound', meta: ['wp_permalink' => 'https://shop.test/has-inbound/']);
        // Graph evidence: one internal link to "Has inbound" (URL-only row, resolved by permalink).
        $this->linkMap($ids[0], null, 'https://shop.test/has-inbound');

        $pool = app(InternalLinkPoolService::class);
        $cands = $pool->candidates(self::SITE, null, 1000);
        self::assertSame('ok', $cands['status']);
        self::assertNotContains($linked, array_column($cands['candidates'], 'article_id'), 'articles with inbound sources are not needs');
        self::assertCount(200, $cands['candidates']);

        $first = $pool->replenish(self::SITE, null, array_map(static fn (int $id): array => ['article_id' => $id], array_slice($ids, 0, 70)), (int) $this->manager->id);
        self::assertSame(70, $first['body']['added']);
        $key = $this->desktopKey($this->manager);
        // Scenario F: 70 waiting + explicit replenishment of 100 → 170 (100 is a batch size, not a capacity).
        $second = $this->api($key)->postJson($this->url('link-pool', 'replenish'), [
            'site_id' => self::SITE,
            'entries' => array_map(static fn (int $id): array => ['ref' => 'article:'.$id, 'reason' => 'no inbound'], array_slice($ids, 70, 100)),
        ])->assertOk();
        self::assertSame(100, $second->json('added'));
        self::assertSame(170, $second->json('pool.waiting'));
        // Over-long batch is capped at 100 entries and duplicates are skipped, never double-counted.
        $third = $this->api($key)->postJson($this->url('link-pool', 'replenish'), [
            'site_id' => self::SITE,
            'entries' => array_map(static fn (int $id): array => ['article_id' => $id], array_merge(array_slice($ids, 0, 5), array_slice($ids, 170, 30), array_fill(0, 80, $ids[199]))),
        ])->assertOk();
        self::assertSame(30, $third->json('added'));
        self::assertSame(70, count($third->json('skipped')), 'only the first 100 entries are read: 5 waiting + 65 repeats skipped');
        self::assertSame(200, $third->json('pool.waiting'));
        self::assertSame(200, SeoInternalLinkRequirement::query()->distinct()->count('target_article_id'));

        DB::connection('omi_seo_ai')->table('seo_link_maps')->delete();
        self::assertSame('link_map_unavailable', $pool->candidates(self::SITE, null)['status'], 'no reliable evidence → no needs are invented');
    }

    // ---------------------------------------------------------------- Publish + Embed Links + fulfilment

    public function test_agent_plan_publish_embeds_links_into_generation_input_and_fulfils_only_on_verified_link(): void
    {
        $rewrite = $this->article('Rewrite me', meta: ['focus_keyword' => 'rewrite kw']);
        $target = $this->article('Target page', meta: ['wp_permalink' => 'https://shop.test/target/', 'focus_keyword' => 'target kw']);
        $this->linkMap($target, null, 'https://shop.test/elsewhere');
        $kw = $this->keyword('tu khoa bai moi');
        $req = app(InternalLinkPoolService::class)->replenish(self::SITE, null, [['article_id' => $target, 'anchor_hint' => 'trang dich']], (int) $this->manager->id);
        self::assertSame(1, $req['body']['added']);
        $reqId = (int) SeoInternalLinkRequirement::query()->value('id');

        $key = $this->desktopKey($this->manager);
        $ref = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 2, 'rewrite_percent' => 50, 'article_scope' => 'outside_projects'])->assertStatus(201)->json('plan.plan_ref');
        $items = collect(SeoContentPlan::query()->where('plan_ref', $ref)->first()->items()->get())->keyBy(static fn ($i): string => $i->ref());
        self::assertTrue($items->has('article:'.$rewrite) && $items->has('keyword:'.$kw));
        $this->api($key)->postJson($this->url('content-plans', 'ideas'), ['plan_ref' => $ref, 'ideas' => [
            ['ref' => 'article:'.$rewrite, 'title' => 'Rewrite title', 'description' => 'Brief R', 'writing_direction' => 'So sanh'],
            ['ref' => 'keyword:'.$kw, 'title' => 'New title', 'description' => 'Brief N'],
        ]])->assertOk();

        // Matching: a self link and an unknown requirement are refused; the valid one embeds the link.
        $match = $this->api($key)->postJson($this->url('link-pool', 'match-plan'), ['plan_ref' => $ref, 'matches' => [
            ['item_ref' => 'keyword:'.$kw, 'requirement_id' => $reqId, 'anchor' => 'xem trang dich'],
            ['item_ref' => 'article:'.$rewrite, 'requirement_id' => 424242],
        ]])->assertOk();
        self::assertSame(1, $match->json('matched'));
        self::assertSame(1, $match->json('pool.matched'));
        self::assertSame(SeoInternalLinkRequirement::STATUS_MATCHED, SeoInternalLinkRequirement::query()->find($reqId)->status, 'matched is not fulfilled');

        // Publish → Plan-specific Draft → existing Split. The Shared Draft never sees the plan draft.
        $writer = $this->user('Writer', User::ROLE_STAFF, (int) $this->owner->id);
        $pub = $this->api($key)->postJson($this->url('content-plans', 'publish'), ['plan_ref' => $ref, 'month' => '2026-12', 'writer_ids' => [(int) $writer->id]]);
        $pub->assertOk();
        $plan = SeoContentPlan::query()->where('plan_ref', $ref)->first();
        self::assertSame(SeoContentPlan::STATUS_COMPLETED, $plan->status, json_encode($pub->json()));
        self::assertSame(0, $plan->items()->whereNotNull('reservation_key')->count(), 'Step 4 releases reservations');
        $planDraft = SeoProject::query()->find((int) $plan->draft_project_id);
        self::assertSame(SeoProject::KIND_AGENT_PLAN, $planDraft->kind);
        self::assertNull(app(PlanningDraftResolver::class)->findCanonicalSharedDraft(), 'plan draft is never the Shared Draft');

        $tasks = SeoProjectTask::query()->whereIn('id', $plan->items()->pluck('task_id'))->get()->keyBy(static fn ($t): string => $t->article_id ? 'article' : 'keyword');
        self::assertCount(2, $tasks);
        self::assertNotSame((int) $planDraft->id, (int) $tasks['keyword']->project_id, 'tasks moved to an execution Content Project');
        self::assertSame(2, SeoContentProjectItemOrigin::query()->where('source_type', SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN)->count());
        self::assertSame('https://shop.test/target/', $tasks['keyword']->embed_links[0]['target_url']);
        self::assertSame((int) $tasks['keyword']->id, (int) SeoInternalLinkRequirement::query()->find($reqId)->matched_task_id);

        // Re-running Publish is idempotent.
        $this->api($key)->postJson($this->url('content-plans', 'publish'), ['plan_ref' => $ref, 'month' => '2026-12', 'writer_ids' => [(int) $writer->id]])->assertStatus(409);
        self::assertSame(2, SeoProjectTask::query()->count());

        // Embed Links reach both generation inputs (Outline/Vocabulary {{input}} and paid writing input).
        $links = ContentProjectTaskCanonicalInputBuilder::embedLinks($tasks['keyword']->fresh());
        self::assertSame([['url' => 'https://shop.test/target/', 'anchor' => 'xem trang dich', 'target_ref' => 'article:'.$target]], $links);
        $stamped = ContentProjectTaskCanonicalInputBuilder::stamp(['input' => 'X', 'keyword' => 'tu khoa bai moi'], (string) $tasks['keyword']->type, $tasks['keyword']->fresh());
        self::assertStringContainsString('https://shop.test/target/', (string) $stamped['input']);
        self::assertSame($links, $stamped['embed_links']);
        $formatted = (new ArticleWritingInputFormatter)->format(new ArticleWritingInput(ArticleWritingSourceType::Brief, 'brief', 'New title', 'tu khoa bai moi', '', embedLinks: $links));
        self::assertStringContainsString("- https://shop.test/target/ — anchor gợi ý: xem trang dich", $formatted);
        self::assertSame([], ContentProjectTaskCanonicalInputBuilder::embedLinks($tasks['article']->fresh()));

        // Failed generation never fulfils: the requirement returns to waiting.
        $tasks['keyword']->forceFill(['status' => SeoProjectTask::STATUS_FAILED])->save();
        $this->api($key)->postJson($this->url('link-pool', 'verify'), ['site_id' => self::SITE])->assertOk()->assertJsonPath('released', 1);
        self::assertSame(SeoInternalLinkRequirement::STATUS_WAITING, SeoInternalLinkRequirement::query()->find($reqId)->status);

        // Generated article that really contains the link → fulfilled.
        $generated = $this->article('Generated', body: '<p>Xem <a href="https://shop.test/target">trang dich</a></p>');
        $tasks['keyword']->forceFill(['status' => SeoProjectTask::STATUS_COMPLETED, 'article_id' => $generated])->save();
        app(InternalLinkPoolService::class)->matchTasks(self::SITE, []);
        SeoInternalLinkRequirement::query()->whereKey($reqId)->update(['status' => SeoInternalLinkRequirement::STATUS_MATCHED, 'matched_task_id' => $tasks['keyword']->id]);
        $this->api($key)->postJson($this->url('link-pool', 'verify'), ['site_id' => self::SITE])->assertOk()->assertJsonPath('fulfilled', 1);
        $done = SeoInternalLinkRequirement::query()->find($reqId);
        self::assertSame(SeoInternalLinkRequirement::STATUS_FULFILLED, $done->status);
        self::assertSame($generated, (int) $done->fulfilled_article_id);
        self::assertFalse(InternalLinkPoolService::containsLink('<p>https://shop.test/target</p>', 'https://shop.test/target/'), 'plain text URL is not a link');
    }

    public function test_cancel_is_refused_after_publish_started_and_excluded_items_never_transfer(): void
    {
        $a = $this->article('A');
        $b = $this->article('B');
        $key = $this->desktopKey($this->manager);
        $ref = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'count' => 2, 'rewrite_percent' => 100])->json('plan.plan_ref');
        $this->api($key)->postJson($this->url('content-plans', 'ideas'), ['plan_ref' => $ref, 'ideas' => [['ref' => 'article:'.$a, 'title' => 'A2'], ['ref' => 'article:'.$b, 'title' => 'B2']]])->assertOk();
        $this->api($key)->postJson($this->url('content-plans', 'exclude'), ['plan_ref' => $ref, 'refs' => ['article:'.$b]])->assertOk()->assertJsonPath('changed', 1);
        $plan = SeoContentPlan::query()->where('plan_ref', $ref)->first();
        $plan->forceFill(['status' => SeoContentPlan::STATUS_PUBLISHING])->save();
        $this->api($key)->postJson($this->url('content-plans', 'cancel'), ['plan_ref' => $ref])->assertStatus(409)->assertJsonPath('error.code', 'cancel_not_allowed');
        $this->api($key)->postJson($this->url('content-plans', 'exclude'), ['plan_ref' => $ref, 'refs' => ['article:'.$a]])->assertStatus(409);

        $writer = $this->user('Writer2', User::ROLE_STAFF, (int) $this->owner->id);
        $this->api($key)->postJson($this->url('content-plans', 'publish'), ['plan_ref' => $ref, 'month' => '2026-12', 'writer_ids' => [(int) $writer->id]])->assertOk();
        self::assertSame(1, SeoProjectTask::query()->count(), 'excluded idea is not transferred');
        self::assertSame(SeoContentPlanItem::STATE_EXCLUDED, $plan->items()->where('object_id', $b)->value('state'));
        self::assertSame(1, app(ContentPlanCandidateService::class)->stats(self::SITE, null, SeoContentPlan::SCOPE_OUTSIDE)['rewrite']['eligible'], 'excluded object eligible after completion');
    }

    public function test_web_dismiss_and_desktop_quarantine_share_one_store(): void
    {
        $a = $this->article('Dismissed on Web');
        $draft = $this->project(SeoProject::STATUS_DRAFT);
        $decisions = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\SeoAuditSuggestionDecisionService::class);
        $decisions->dismissArticles($draft, [$a], (int) $this->owner->id, reason: 'Web dismiss');

        $key = $this->desktopKey($this->manager);
        $this->api($key)->getJson($this->url('quarantine', 'list', ['site_id' => self::SITE]))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('items.0.reason', 'Web dismiss');
        self::assertSame(0, app(ContentPlanCandidateService::class)->stats(self::SITE, null, SeoContentPlan::SCOPE_ALL)['rewrite']['eligible']);

        // Restored on Desktop → no longer dismissed for the Web workflow either (independent of any Project).
        $this->api($key)->postJson($this->url('quarantine', 'restore'), ['site_id' => self::SITE, 'ids' => [$a]])->assertOk();
        self::assertSame([], $decisions->dismissedArticleIds($this->project(SeoProject::STATUS_DRAFT), siteId: self::SITE));
        self::assertSame(1, app(ContentPlanCandidateService::class)->stats(self::SITE, null, SeoContentPlan::SCOPE_ALL)['rewrite']['eligible']);
    }

    public function test_seo_audit_menu_lists_only_the_shared_draft_in_scope_and_publishes_with_existing_split(): void
    {
        $shared = new SeoProject;
        $shared->forceFill(['user_id' => $this->owner->id, 'site_id' => null, 'name' => 'Draft', 'status' => SeoProject::STATUS_DRAFT, 'month' => '2026-12-01'])->save();
        $mine = $this->article('Manual rewrite');
        $foreign = $this->article('Excluded site', site: self::OTHER_SITE);
        $row = static fn (int $site, int $article, string $key): array => ['project_id' => $shared->id, 'site_id' => $site, 'article_id' => $article, 'type' => 'rewrite', 'status' => 'pending', 'keyword' => 'kw '.$key, 'source_key' => $key, 'planning_reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        $t1 = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId($row(self::SITE, $mine, 'm1'));
        $t2 = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId($row(self::OTHER_SITE, $foreign, 'm2'));

        $key = $this->desktopKey($this->manager, [self::OTHER_SITE]);
        $rows = $this->api($key)->getJson($this->url('seo-audit', 'drafts'))->assertOk()->json('rows');
        self::assertSame([$t1], array_map(static fn ($r): int => (int) ($r['id'] ?? $r['task_id']), $rows), 'excluded website never listed');
        self::assertSame('manual_plan', $rows[0]['planning_source']);

        $writer = $this->user('Writer3', User::ROLE_STAFF, (int) $this->owner->id);
        $this->api($key)->postJson($this->url('seo-audit', 'publish'), ['task_ids' => [$t2], 'writer_ids' => [(int) $writer->id], 'month' => '2026-12'])->assertStatus(404);
        $res = $this->api($key)->postJson($this->url('seo-audit', 'publish'), ['task_ids' => [$t1], 'writer_ids' => [(int) $writer->id], 'month' => '2026-12']);
        $res->assertOk();
        self::assertNotSame((int) $shared->id, (int) SeoProjectTask::query()->find($t1)->project_id, json_encode($res->json()));
        self::assertSame((int) $shared->id, (int) SeoProjectTask::query()->find($t2)->project_id);
    }

    public function test_seo_audit_drafts_are_server_paginated_filtered_and_label_provenance_once(): void
    {
        $shared = new SeoProject;
        $shared->forceFill(['user_id' => $this->owner->id, 'site_id' => null, 'name' => 'Draft', 'status' => SeoProject::STATUS_DRAFT, 'month' => '2026-12-01'])->save();
        $db = DB::connection('omi_seo_ai');
        for ($i = 1; $i <= 60; $i++) {
            $tid = (int) $db->table('seo_project_tasks')->insertGetId([
                'project_id' => $shared->id, 'site_id' => $i <= 55 ? self::SITE : self::OTHER_SITE, 'article_id' => null, 'type' => $i % 3 === 0 ? 'rewrite' : 'create',
                'status' => 'pending', 'keyword' => 'kw '.$i, 'source_key' => 'p'.$i, 'planning_reviewed_at' => $i % 2 === 0 ? now() : null,
                'created_at' => now(), 'updated_at' => now()->subSeconds($i),
            ]);
            $db->table('seo_content_project_item_origins')->insert(['project_id' => $shared->id, 'project_task_id' => $tid,
                'source_type' => $i <= 10 ? SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN : SeoContentProjectItemOrigin::SOURCE_MANUAL, 'created_at' => now()]);
        }
        $db->table('seo_project_tasks')->insert(['project_id' => $shared->id, 'site_id' => null, 'type' => 'create', 'status' => 'pending', 'keyword' => 'no domain', 'source_key' => 'nd', 'created_at' => now(), 'updated_at' => now()]);

        $key = $this->desktopKey($this->manager, [self::OTHER_SITE]);
        $p1 = $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['per_page' => 25]))->assertOk();
        $p1->assertJsonPath('total', 55)->assertJsonPath('last_page', 3)->assertJsonPath('page', 1)->assertJsonPath('counts.all', 55)
            ->assertJsonPath('unassigned', 1)->assertJsonPath('source_counts.agent_plan', 10)->assertJsonPath('source_counts.manual_plan', 45);
        self::assertCount(25, $p1->json('rows'));
        self::assertSame([self::SITE => 'shop.test'], array_map('strval', $p1->json('sites')), 'domain filter options stay inside the connection scope');
        $p3 = $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['per_page' => 25, 'page' => 3]))->assertOk();
        self::assertCount(5, $p3->json('rows'));
        self::assertSame(51, $p3->json('rows.0.stt'));
        $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['per_page' => 25, 'page' => 99]))->assertJsonPath('page', 3);

        $agent = $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['source' => 'agent_plan']))->assertOk();
        $agent->assertJsonPath('total', 10);
        foreach ($agent->json('rows') as $r) {
            self::assertSame('agent_plan', $r['planning_source']);
        }
        $reviewed = $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['review' => 'reviewed', 'type' => 'rewrite']))->assertOk();
        self::assertSame(27, $reviewed->json('counts.reviewed'), 'tab counts ignore the review/type filters (Web behaviour)');
        foreach ($reviewed->json('rows') as $r) {
            self::assertTrue($r['planning_reviewed']);
            self::assertSame('rewrite', $r['type']);
        }
        $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['domain' => (string) self::OTHER_SITE]))->assertJsonPath('total', 0);
    }

    /**
     * V0.5 WP2: removing 50+ selected Draft proposals (old rewrites without description, creates, and rows that were
     * already archived by status but never stamped) removes all of them from the list in one Manager action, through
     * the shared Web archive handler. Articles are never deleted; nothing outside the selection changes.
     */
    public function test_v05_bulk_draft_removal_clears_previously_archived_rows_and_keeps_articles(): void
    {
        $shared = new SeoProject;
        $shared->forceFill(['user_id' => $this->owner->id, 'site_id' => null, 'name' => 'Draft', 'status' => SeoProject::STATUS_DRAFT, 'month' => '2026-12-01'])->save();
        $db = DB::connection('omi_seo_ai');
        $ids = [];
        $articles = [];
        for ($i = 1; $i <= 52; $i++) {
            $article = $i % 4 === 0 ? $this->article('Rewrite source '.$i) : null;
            if ($article) {
                $articles[] = $article;
            }
            $ids[] = (int) $db->table('seo_project_tasks')->insertGetId([
                'project_id' => $shared->id, 'site_id' => self::SITE, 'article_id' => $article, 'type' => $article ? 'rewrite' : 'create',
                'status' => $i <= 7 ? 'archived' : 'pending', 'description' => null, 'keyword' => 'kw '.$i, 'source_key' => 'w'.$i,
                'created_at' => now(), 'updated_at' => now()->subSeconds($i),
            ]);
        }
        $keep = (int) $db->table('seo_project_tasks')->insertGetId(['project_id' => $shared->id, 'site_id' => self::SITE, 'type' => 'create', 'status' => 'pending', 'keyword' => 'not selected', 'source_key' => 'keep', 'created_at' => now(), 'updated_at' => now()]);

        $key = $this->desktopKey($this->manager, [self::OTHER_SITE]);
        $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['per_page' => 100]))->assertOk()->assertJsonPath('total', 53);
        $res = $this->api($key)->postJson($this->url('seo-audit', 'remove'), ['task_ids' => $ids]);
        self::assertSame(200, $res->status(), json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        self::assertSame(52, $res->json('removed'), json_encode($res->json()));
        self::assertSame([], $res->json('skipped'));
        $after = $this->api($key)->getJson($this->url('seo-audit', 'drafts', ['per_page' => 100]))->assertOk();
        $after->assertJsonPath('total', 1)->assertJsonPath('counts.all', 1);
        self::assertSame($keep, (int) $after->json('rows.0.id'));
        self::assertSame(52, (int) $db->table('seo_project_tasks')->whereIn('id', $ids)->whereNotNull('archived_at')->count());
        self::assertSame('archived', (string) $db->table('seo_project_tasks')->where('id', $ids[0])->value('status'), 'previously archived row keeps its status');
        foreach ($articles as $a) {
            self::assertNotNull($db->table('articles')->where('id', $a)->whereNull('deleted_at')->first(), 'underlying article kept');
        }
        // Retry is harmless: nothing left to remove in the selection.
        $this->api($key)->postJson($this->url('seo-audit', 'remove'), ['task_ids' => array_slice($ids, 0, 3)])->assertStatus(404);
    }

    public function test_v05_native_generation_queue_states_and_submit_never_regenerates_or_leaves_the_website(): void
    {
        $project = new SeoProject;
        $project->forceFill(['user_id' => $this->owner->id, 'site_id' => self::SITE, 'name' => 'CP 2026-12', 'status' => 'active', 'month' => now()->startOfMonth()->toDateString()])->save();
        $db = DB::connection('omi_seo_ai');
        $pending = (int) $db->table('seo_project_tasks')->insertGetId(['project_id' => $project->id, 'site_id' => self::SITE, 'type' => 'create', 'status' => 'pending', 'keyword' => 'may balo', 'source_key' => 'g1', 'created_at' => now(), 'updated_at' => now()]);
        $done = (int) $db->table('seo_project_tasks')->insertGetId(['project_id' => $project->id, 'site_id' => self::SITE, 'article_id' => $this->article('Bài đã viết'), 'type' => 'rewrite', 'status' => 'completed', 'keyword' => 'balo', 'source_key' => 'g2', 'created_at' => now(), 'updated_at' => now()]);
        $failed = (int) $db->table('seo_project_tasks')->insertGetId(['project_id' => $project->id, 'site_id' => self::SITE, 'type' => 'create', 'status' => 'failed', 'keyword' => 'x', 'source_key' => 'g3', 'created_at' => now(), 'updated_at' => now()]);
        $other = new SeoProject;
        $other->forceFill(['user_id' => $this->owner->id, 'site_id' => self::OTHER_SITE, 'name' => 'Other', 'status' => 'active', 'month' => now()->startOfMonth()->toDateString()])->save();
        $foreign = (int) $db->table('seo_project_tasks')->insertGetId(['project_id' => $other->id, 'site_id' => self::OTHER_SITE, 'type' => 'create', 'status' => 'pending', 'keyword' => 'y', 'source_key' => 'g4', 'created_at' => now(), 'updated_at' => now()]);

        $key = $this->desktopKey($this->manager);
        $q = $this->api($key)->getJson($this->url('generation', 'queue', ['site_id' => self::SITE]));
        self::assertSame(200, $q->status(), json_encode($q->json(), JSON_UNESCAPED_UNICODE));
        $states = collect($q->json('items'))->pluck('state', 'task_id')->all();
        self::assertSame('awaiting', $states[$pending]);
        self::assertSame('ready_for_review', $states[$done]);
        self::assertSame('failed', $states[$failed]);
        self::assertArrayNotHasKey($foreign, $states, 'other website never listed');

        $item = $this->api($key)->getJson($this->url('generation', 'item', ['site_id' => self::SITE, 'task_id' => $pending]))->assertOk();
        self::assertSame('eligible', $item->json('eligibility.state'));
        self::assertArrayHasKey('specialized_features', $item->json());
        self::assertSame(['domain', 'direction', 'strategy'], array_keys($item->json('website')), 'the Agent is told which website it writes for');
        self::assertNotEmpty($item->json('website.domain'));
        $this->api($key)->getJson($this->url('generation', 'item', ['site_id' => self::SITE, 'task_id' => $foreign]))->assertStatus(403);
        $body = ['site_id' => self::SITE, 'outline' => '# O', 'vocabulary' => 'v', 'article_body' => '# Body', 'request_id' => 'nm-test-0001'];
        // already generated → refused, nothing rewritten (no regenerate path for the Native Manager)
        $r = $this->api($key)->postJson($this->url('generation', 'submit', ['site_id' => self::SITE]), $body + ['task_id' => $done]);
        self::assertSame(409, $r->status(), json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        self::assertSame('item_already_generated', $r->json('error.code'));
        // task of another website (even one in the connection scope) → refused for the selected website
        $this->api($key)->postJson($this->url('generation', 'submit', ['site_id' => self::SITE]), $body + ['task_id' => $foreign])->assertStatus(403);
        // unknown step → validation error, no compile
        $this->api($key)->postJson($this->url('generation', 'step-input', ['site_id' => self::SITE]), ['site_id' => self::SITE, 'task_id' => $pending, 'step' => 'publish'])->assertStatus(422);
        // GET is read-only: submit via GET refused
        $this->api($key)->getJson($this->url('generation', 'submit', ['site_id' => self::SITE, 'task_id' => $pending]))->assertStatus(405);
        self::assertSame('completed', (string) $db->table('seo_project_tasks')->where('id', $done)->value('status'));
    }

    public function test_rewrite_item_carries_the_existing_article_and_regenerate_is_explicit_and_guarded(): void
    {
        $project = new SeoProject;
        $project->forceFill(['user_id' => $this->owner->id, 'site_id' => self::SITE, 'name' => 'CP', 'status' => 'active', 'month' => now()->startOfMonth()->toDateString()])->save();
        $db = DB::connection('omi_seo_ai');
        $domain = (string) DB::table('sites')->where('id', self::SITE)->value('domain');
        $base = 'https://'.preg_replace('#^https?://#', '', $domain);
        $this->article('Giặt balo', meta: ['wp_permalink' => $base.'/giat-balo/']);
        $body = '<h2>Tẩy mực</h2><p>Xưởng ở <a href="'.$base.'/giat-balo">cách giặt balo</a>, <a href="'.$base.'/bai-da-xoa/">bài đã xóa</a> và <a href="'.$base.'/tay-muc/#muc-1">mục 1</a>.</p>'
            .'<img src="x.jpg"><figure><img class="wp-image-7" src="'.$base.'/wp-content/con.jpg" alt="Cồn 70"></figure><ul><li>Cồn 70 độ</li></ul><table><tr><td>Vải</td><td>Dùng cồn</td></tr></table><script>bad()</script>';
        $old = $this->article('Mẹo tẩy vết mực', meta: ['wp_permalink' => $base.'/tay-muc/', 'seo_focus_keyword' => 'tẩy vết mực', 'meta_description' => 'Meta cũ'], body: $body);
        $task = fn (array $v): int => (int) $db->table('seo_project_tasks')->insertGetId($v + ['project_id' => $project->id, 'site_id' => self::SITE, 'keyword' => 'tẩy vết mực', 'source_key' => uniqid('r', true), 'created_at' => now(), 'updated_at' => now()]);
        $rewrite = $task(['type' => 'rewrite', 'status' => 'pending', 'article_id' => $old, 'rewrite_notes' => 'Thiếu H2, chưa có liên kết nội bộ']);
        $key = $this->desktopKey($this->manager);
        $read = fn (int $id, array $q = []) => $this->api($key)->getJson($this->url('generation', 'item', ['site_id' => self::SITE, 'task_id' => $id] + $q));

        $src = $read($rewrite)->assertOk()->json('rewrite_source');
        self::assertSame(['Mẹo tẩy vết mực', $base.'/tay-muc/', 'tẩy vết mực', 'Meta cũ', 'Thiếu H2, chưa có liên kết nội bộ', false],
            [$src['title'], $src['url'], $src['focus_keyword'], $src['meta_description'], $src['reason'], $src['content_truncated']]);
        self::assertSame("## Tẩy mực\n\nXưởng ở [cách giặt balo]({$base}/giat-balo), [bài đã xóa]({$base}/bai-da-xoa/) và mục 1.\n\n![Cồn 70]({$base}/wp-content/con.jpg)\n\n- Cồn 70 độ\n\nVải | Dùng cồn", $src['content']);
        self::assertSame([$base.'/bai-da-xoa/'], $src['unverified_links'], 'only the page SEO-OPS does not know');

        // A new article has no source; a long body is cut once and still names its later sections.
        self::assertNull($read($task(['type' => 'create', 'status' => 'pending']))->assertOk()->json('rewrite_source'));
        $long = $this->article('Dài', body: str_repeat('<p>'.str_repeat('nội dung ', 100).'</p>', 60).'<h2>Phần cuối</h2><p>hết</p>');
        $src = $read($task(['type' => 'rewrite', 'status' => 'pending', 'article_id' => $long]))->assertOk()->json('rewrite_source');
        self::assertTrue($src['content_truncated']);
        self::assertLessThan(31000, mb_strlen($src['content']));
        self::assertStringEndsWith('## Phần cuối', $src['content']);

        // Writing again: only on explicit request, and never over a person's review.
        $mine = $this->article('Sai chủ đề', status: 'draft');
        $db->table('articles')->where('id', $mine)->update(['review_status' => 'draft']);
        $done = $task(['type' => 'create', 'status' => 'completed', 'article_id' => $mine]);
        self::assertSame('generated', $read($done)->assertOk()->json('eligibility.state'));
        $again = $read($done, ['regenerate_existing' => 1])->assertOk();
        self::assertSame('eligible', $again->json('eligibility.state'));
        self::assertNull($again->json('rewrite_source'), 'the wrong article is not offered as a source');
        foreach (['pending_review', 'approved'] as $review) {
            $db->table('articles')->where('id', $mine)->update(['review_status' => $review]);
            self::assertSame('regenerate_not_allowed', $read($done, ['regenerate_existing' => 1])->assertStatus(409)->json('error.code'));
            $r = $this->api($key)->postJson($this->url('generation', 'submit', ['site_id' => self::SITE]), ['site_id' => self::SITE, 'task_id' => $done, 'regenerate_existing' => true, 'outline' => '# O', 'vocabulary' => 'v', 'article_body' => '# B', 'request_id' => 'nm-test-0009']);
            self::assertSame([409, 'regenerate_not_allowed'], [$r->status(), $r->json('error.code')]);
        }
    }

    public function test_seo_audit_publish_preview_follows_smart_publish_and_publish_moves_exactly_the_plan(): void
    {
        $shared = new SeoProject;
        $shared->forceFill(['user_id' => $this->owner->id, 'site_id' => null, 'name' => 'Draft', 'status' => SeoProject::STATUS_DRAFT, 'month' => '2026-12-01'])->save();
        $ids = [];
        foreach ([[self::SITE, 3], [self::OTHER_SITE, 1]] as [$site, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $ids[$site][] = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId(['project_id' => $shared->id, 'site_id' => $site,
                    'article_id' => $this->article('Src '.$site.'-'.$i, site: $site), 'type' => 'rewrite', 'status' => 'pending', 'keyword' => 'kw', 'source_key' => 's'.$site.$i,
                    'planning_reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $writer = $this->user('Writer9', User::ROLE_STAFF, (int) $this->owner->id);
        // Writer listing = Spatie role seo.content_manager (same source as the Web modal's writer selector).
        Schema::create('roles', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('guard_name')->default('web');
            $t->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $t): void {
            $t->unsignedBigInteger('role_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });
        $roleId = (int) DB::table('roles')->insertGetId(['name' => 'seo.content_manager', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => User::class, 'model_id' => $writer->id]);
        Schema::table('users', function (Blueprint $t): void {
            $t->boolean('is_system')->nullable();
        });
        $key = $this->desktopKey($this->manager);
        $this->api($key)->getJson($this->url('seo-audit', 'publish-preview', ['month' => 'bad']))->assertStatus(422);

        $preview = $this->api($key)->getJson($this->url('seo-audit', 'publish-preview', ['month' => '2027-01', 'limit' => 2]))->assertOk();
        $preview->assertJsonPath('limit', 2)->assertJsonPath('is_custom', true)->assertJsonPath('smart_publish.total_publish', 3)
            ->assertJsonPath('smart_publish.total_kept', 1)->assertJsonPath('selected', 3)->assertJsonPath('domain_count', 2);
        $rows = collect($preview->json('smart_publish.rows'))->keyBy('site_id');
        self::assertSame(['existing' => 0, 'limit' => 2, 'publish_count' => 2, 'kept_in_draft' => 1], array_intersect_key($rows[self::SITE], array_flip(['existing', 'limit', 'publish_count', 'kept_in_draft'])));
        $w = collect($preview->json('writers'))->firstWhere('id', (int) $writer->id);
        self::assertNotNull($w, json_encode($preview->json('writers')).' '.$writer->id);
        self::assertTrue($w['included'], 'capacity > 0 writers are included by default, like the Web modal');
        self::assertSame(3, array_sum(array_column(array_filter($preview->json('writers'), static fn ($r) => $r['included']), 'new_allocation')), 'allocations cover exactly the planned items');
        self::assertSame($w['current'] + $w['new_allocation'], $w['resulting']);

        $body = ['month' => '2027-01', 'limit' => 2, 'writer_ids' => [(int) $writer->id]];
        $this->api($key)->postJson($this->url('seo-audit', 'publish'), $body + ['preview_hash' => 'stale'])->assertStatus(409)->assertJsonPath('error.code', 'stale_preview');
        self::assertSame((int) $shared->id, (int) SeoProjectTask::query()->find($ids[self::SITE][0])->project_id, 'stale preview publishes nothing');

        $hash = $this->api($key)->getJson($this->url('seo-audit', 'publish-preview', ['month' => '2027-01', 'limit' => 2, 'writer_ids' => [(int) $writer->id]]))->json('preview_hash');
        $this->api($key)->postJson($this->url('seo-audit', 'publish'), $body + ['preview_hash' => $hash])->assertOk();
        $moved = SeoProjectTask::query()->whereIn('id', array_merge(...array_values($ids)))->where('project_id', '!=', $shared->id)->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();
        self::assertSame([$ids[self::SITE][0], $ids[self::SITE][1], $ids[self::OTHER_SITE][0]], $moved, 'only the per-domain plan moved; the item over the limit stays in Draft');
    }

    public function test_manual_plan_link_matching_rejects_improve_items_whose_input_cannot_carry_links(): void
    {
        $shared = new SeoProject;
        $shared->forceFill(['user_id' => $this->owner->id, 'site_id' => null, 'name' => 'Draft', 'status' => SeoProject::STATUS_DRAFT, 'month' => '2026-12-01'])->save();
        $target = $this->article('Link target', meta: ['wp_permalink' => 'https://shop.test/link-target/']);
        $pool = app(InternalLinkPoolService::class);
        $reqId = (int) DB::connection('omi_seo_ai')->table('seo_internal_link_requirements')->insertGetId([
            'site_id' => self::SITE, 'target_article_id' => $target, 'target_url' => 'https://shop.test/link-target/',
            'active_key' => self::SITE.':'.$target, 'status' => SeoInternalLinkRequirement::STATUS_WAITING, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = fn (string $type, string $key): array => ['project_id' => $shared->id, 'site_id' => self::SITE, 'article_id' => $this->article('Src '.$key), 'type' => $type, 'status' => 'pending', 'keyword' => 'kw '.$key, 'source_key' => $key, 'created_at' => now(), 'updated_at' => now()];
        $improve = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId($row('improve', 'i1'));
        $rewrite = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId($row('rewrite', 'r1'));

        // B-60: canonical stamp() never adds Embed Links to Improve input, so the link would silently be lost.
        $res = $pool->matchTasks(self::SITE, [['task_id' => $improve, 'requirement_id' => $reqId, 'anchor' => 'xem']])['body'];
        self::assertSame(0, $res['matched']);
        self::assertSame('improve_task_not_supported', $res['rejected'][0]['reason']);
        self::assertSame(SeoInternalLinkRequirement::STATUS_WAITING, SeoInternalLinkRequirement::query()->find($reqId)->status);
        self::assertSame([], ContentProjectTaskCanonicalInputBuilder::embedLinks(SeoProjectTask::query()->find($improve)));

        $ok = $pool->matchTasks(self::SITE, [['task_id' => $rewrite, 'requirement_id' => $reqId, 'anchor' => 'xem']])['body'];
        self::assertSame(1, $ok['matched']);
        self::assertSame('https://shop.test/link-target/', ContentProjectTaskCanonicalInputBuilder::embedLinks(SeoProjectTask::query()->find($rewrite))[0]['url']);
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
        Schema::connection('omi_seo_ai')->hasColumn('seo_content_plan_items', 'evidence') || Schema::connection('omi_seo_ai')->table('seo_content_plan_items', fn (Blueprint $t) => $t->json('evidence')->nullable()); // Planning V2 migration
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
            $t->string('review_status', 32)->nullable();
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
            $t->string('link_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamps();
        });
        $s->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('observed_permalink', 2000)->nullable();
            $t->string('sync_status', 32)->nullable();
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
            $t->string('status_before_archive')->nullable();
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
        $s->create('seo_project_task_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('run_id')->nullable();
            $t->string('event', 64);
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32)->nullable();
            $t->json('payload')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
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
    }
}
