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
 * Native Manager V0.4 — Plan V2 backend: bindings + retrieval ledger, system hydration (published_at, Index
 * Health, impact), registry apply (website-scoped exclusion, topic membership, enrichment), explicit-candidate
 * Content Plan (no substitution) and Quick Fix batches. Harness copied from the V0.3 workflow test.
 * In-memory sqlite only (hand-built schema + the real V0.3/V0.4 migrations); no real storage, no provider calls.
 */
final class NativeManagerPlanV2WorkflowTest extends TestCase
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

    // ---------------------------------------------------------------- WP3 bindings + ledger

    public function test_context_returns_population_bindings_semantic_catalog_and_the_connection_ledger(): void
    {
        $this->keyword('balo laptop');
        $this->keyword('balo du lịch');
        $this->keyword('khác site', site: self::OTHER_SITE);
        $this->article('Bài A');
        $this->article('Nháp', status: 'draft');
        $topic = $this->topic('Balo', [$this->keyword('balo nữ')]);
        $key = $this->desktopKey($this->manager);
        $connectionId = (int) DB::table('external_agent_connections')->orderByDesc('id')->value('id');

        $ledger = app(\App\Api\ExternalAgent\ExternalAgentReadLedger::class);
        $ledger->record($connectionId, 'conv-ledger-0001', self::SITE, 'keyword', ['keyword:1', 'keyword:2', 'keyword:2', 'topic:9'], 'keywords.all', ['resource' => 'keyword_inventory', 'page' => 2], 3);
        $ledger->record($connectionId + 999, 'conv-ledger-0001', self::SITE, 'keyword', ['keyword:3']); // another connection: never visible

        $r = $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE, 'ledger_key' => 'conv-ledger-0001']))->assertOk();
        $b = $r->json('bindings');
        self::assertSame([3, 1, 1], [$b['keywords.all']['total'], $b['articles.all']['total'], $b['topics.all']['total']]);
        self::assertSame('keyword', $b['content_plan.new_eligible']['item_type']);
        $r->assertJsonPath('semantic.topics.0.ref', 'topic:'.$topic)
            ->assertJsonPath('ledger.types.keyword.refs', ['keyword:1', 'keyword:2'])
            ->assertJsonPath('ledger.types.keyword.next', ['resource' => 'keyword_inventory', 'page' => 2]);
        $this->api($key)->postJson($this->url('plan-v2', 'context'), ['site_id' => self::SITE])->assertStatus(405);
    }

    // ---------------------------------------------------------------- WP4 hydration

    public function test_hydration_uses_published_at_stored_index_health_and_inspectable_impact(): void
    {
        $a = $this->article('Bài gốc', meta: ['wp_permalink' => 'https://shop.test/bai-goc/', 'seo_focus_keyword' => 'balo', 'focus_keyword' => 'cũ', 'seo_meta_description' => 'Mô tả chuẩn', 'meta_description' => 'Mô tả cũ']);
        $src = $this->article('Bài nguồn');
        DB::connection('omi_seo_ai')->table('articles')->where('id', $a)->update(['created_at' => '2020-01-01 00:00:00']);
        DB::connection('omi_seo_ai')->table('publishing_article_states')->insert(['article_id' => $a, 'platform' => 'wordpress', 'published_at' => '2025-03-04 10:00:00']);
        DB::connection('omi_seo_ai')->table('seo_article_index_health')->insert(['article_id' => $a, 'site_id' => self::SITE, 'current_status' => 'not_indexed', 'last_checked_at' => '2026-11-30 08:00:00']);
        $this->linkMap($src, $a, null);
        $kw = $this->keyword('balo laptop');
        $this->keywordMeta($kw, 'site.'.self::SITE.'.main_article_id', (string) $a);
        $topic = $this->topic('Balo', [$kw]);
        $foreign = $this->article('Khác site', site: self::OTHER_SITE);

        $r = $this->api($this->desktopKey($this->manager))->postJson($this->url('plan-v2', 'hydrate'), [
            'site_id' => self::SITE, 'refs' => ['article:'.$a, 'keyword:'.$kw, 'topic:'.$topic, 'article:'.$foreign, 'bogus'],
        ])->assertOk();
        $art = $r->json('records')['article:'.$a];
        self::assertSame('https://shop.test/bai-goc/', $art['original']['url']);
        self::assertStringStartsWith('2025-03-04', $art['original']['published_at'], 'published_at, never created_at');
        self::assertSame(['status' => 'not_indexed', 'observed_at' => '2026-11-30 08:00:00', 'last_indexed_at' => null, 'source' => 'gsc_url_inspection'], $art['original']['index_health']);
        self::assertSame('balo', $art['original']['focus_keyword'], 'B-71: canonical seo_focus_keyword');
        self::assertSame('Mô tả chuẩn', $art['original']['meta_description'], 'B-71: canonical seo_meta_description');
        self::assertSame(1, $art['original']['inbound_sources']);
        self::assertSame('focus_keyword', $art['impact']['direct'][0]['kind']);
        self::assertSame(['keyword:'.$kw], $art['impact']['direct'][0]['refs']);
        $k = $r->json('records')['keyword:'.$kw];
        self::assertSame('article:'.$a, $k['original']['focus_article_ref']);
        self::assertSame('topic:'.$topic, $k['original']['topic']['ref']);
        self::assertSame(1, $r->json('records')['topic:'.$topic]['original']['keyword_count']);
        $missing = collect($r->json('unavailable'))->keyBy('ref');
        self::assertSame('not_found_in_website', $missing['article:'.$foreign]['reason'], 'website boundary');
        self::assertSame('invalid_ref', $missing['bogus']['reason']);
    }

    /**
     * V0.5 WP7: a Topic with zero directly linked articles still reports the article and internal-link dependencies
     * of its member keywords (owner "May ba lô" case). Deduplicated, website-scoped, operation effects separate what
     * changes from what is preserved; the complete list is available through plan-v2.dependencies.
     */
    public function test_v05_dependency_analysis_walks_member_keywords_and_never_reports_unknown_as_zero(): void
    {
        $k1 = $this->keyword('may ba lô');
        $k2 = $this->keyword('may ba lô giá rẻ');
        $k3 = $this->keyword('xưởng may ba lô');
        $topic = $this->topic('May ba lô', [$k1, $k2]);
        DB::connection('omi_seo_ai')->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $topic, 'keyword_id' => $k3, 'source' => 'semantic', 'is_locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $focus = $this->article('Bài trọng tâm', meta: ['wp_permalink' => 'https://shop.test/a/']);
        $this->keywordMeta($k1, 'site.'.self::SITE.'.main_article_id', (string) $focus);
        $byPhrase = $this->article('Bài dùng từ khóa', meta: ['seo_focus_keyword' => 'May Ba Lô Giá Rẻ']);
        $linker = $this->article('Bài có link');
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert([
            ['source_article_id' => $linker, 'target_article_id' => $focus, 'keyword_id' => $k1, 'anchor_text' => 'may ba lô', 'link_type' => 'internal', 'created_at' => now(), 'updated_at' => now()],
            ['source_article_id' => $linker, 'target_article_id' => $byPhrase, 'keyword_id' => $k3, 'anchor_text' => 'xưởng may ba lô', 'link_type' => 'internal', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::connection('omi_seo_ai')->table('seo_article_profiles')->insert(['article_id' => $byPhrase, 'seo_score' => 41.5, 'created_at' => now(), 'updated_at' => now()]);
        $foreign = $this->article('Khác site', site: self::OTHER_SITE, meta: ['seo_focus_keyword' => 'may ba lô']);

        $key = $this->desktopKey($this->manager);
        $r = $this->api($key)->postJson($this->url('plan-v2', 'hydrate'), ['site_id' => self::SITE, 'refs' => ['topic:'.$topic, 'keyword:'.$k1]])->assertOk();
        $t = $r->json('records')['topic:'.$topic];
        self::assertSame(1, $t['original']['article_count'], 'legacy count only sees the focus article');
        $d = $t['dependencies'];
        self::assertSame('complete', $d['status'], json_encode($d['unknown']));
        self::assertSame(3, $d['counts']['keywords']);
        self::assertSame(3, $d['counts']['articles'], 'focus + focus-keyword match + link source, foreign site excluded');
        self::assertSame(2, $d['counts']['internal_links_anchor']);
        self::assertSame(1, $d['counts']['locked_memberships']);
        self::assertSame(1, $d['counts']['articles_with_score']);
        $refs = array_column($d['articles'], 'ref');
        self::assertNotContains('article:'.$foreign, $refs);
        $rel = collect($d['articles'])->keyBy('ref');
        self::assertContains('focus_keyword_match', $rel['article:'.$byPhrase]['relations']);
        self::assertContains('link_target', $rel['article:'.$byPhrase]['relations']);
        self::assertSame(41.5, $rel['article:'.$byPhrase]['seo_score']);
        self::assertNull($rel['article:'.$linker]['seo_score'], 'missing score stays null (unavailable), never 0');
        self::assertFalse($d['operation_effects']['topic.exclude']['content_change']);
        self::assertSame(3, $d['operation_effects']['topic.normalize_content']['changes']['articles_needing_content_review']);
        $k = $r->json('records')['keyword:'.$k1]['dependencies'];
        self::assertSame(2, $k['counts']['articles']);
        self::assertSame('topic:'.$topic, $k['keywords'][0]['membership']['topic_ref']);

        $full = $this->api($key)->getJson($this->url('plan-v2', 'dependencies', ['site_id' => self::SITE, 'refs' => ['topic:'.$topic]]))->assertOk();
        self::assertCount(3, $full->json('records')['topic:'.$topic]['articles']);
    }

    // ---------------------------------------------------------------- WP7 + WP8 apply

    public function test_keyword_exclusion_is_website_scoped_preserves_identity_and_is_not_enriched(): void
    {
        $kw = $this->keyword('máy ảnh', 1000);
        $this->keyword('máy ảnh', 10, site: self::OTHER_SITE);
        $key = $this->desktopKey($this->manager);

        $r = $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.exclude', 'plan_ref' => 'pv2_1', 'group_key' => 'off-topic',
            'items' => [['ref' => 'keyword:'.$kw, 'relevance' => 'irrelevant', 'reason' => 'Ngoài ngành', 'enrichment' => ['industry' => 'camera']]]])->assertOk();
        $r->assertJsonPath('status', 'applied')->assertJsonPath('results.0.state', 'applied');
        $q = SeoContentQuarantine::query()->where('object_type', 'keyword')->where('object_id', $kw);
        self::assertSame([self::SITE], $q->pluck('site_id')->map(static fn ($v): int => (int) $v)->all(), 'only this website');
        self::assertSame(SeoContentQuarantine::SOURCE_NATIVE_PLAN, $q->value('source'));
        self::assertTrue(DB::connection('omi_seo_ai')->table('keywords')->where('id', $kw)->exists(), 'keyword identity kept');
        $fields = DB::connection('omi_seo_ai')->table('seo_object_assessments')->where('object_id', $kw)->pluck('field')->all();
        self::assertSame(['decision'], $fields, 'excluded records are not enriched; only the decision is kept');
        $refs = array_column(app(ContentPlanCandidateService::class)->newCandidates(self::SITE, null, 50), 'ref');
        self::assertNotContains('keyword:'.$kw, $refs, 'excluded from the website candidate pool');

        // Idempotent re-apply; restorable through Quarantine (exclusion is not deletion).
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.exclude', 'items' => [['ref' => 'keyword:'.$kw]]])
            ->assertJsonPath('results.0.state', 'unchanged');
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$kw]);
        self::assertContains('keyword:'.$kw, array_column(app(ContentPlanCandidateService::class)->newCandidates(self::SITE, null, 50), 'ref'));

        // merge is not a capability; unknown actions never execute.
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.merge_into', 'items' => [['ref' => 'keyword:'.$kw]]])
            ->assertStatus(422)->assertJsonPath('error.code', 'capability_required');
    }

    public function test_enrichment_is_recorded_on_approval_idempotent_and_never_overrides_manual_values(): void
    {
        $kw = $this->keyword('khăn choàng');
        DB::connection('omi_seo_ai')->table('seo_object_assessments')->insert(['site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => $kw, 'field' => 'industry',
            'value' => json_encode('thời trang'), 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $key = $this->desktopKey($this->manager);
        $item = ['ref' => 'keyword:'.$kw, 'relevance' => 'limited', 'priority' => 2, 'reason' => 'Phụ kiện', 'enrichment' => ['industry' => 'balo', 'search_intent' => 'commercial', 'semantic_tags' => ['phụ kiện']]];

        $first = $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.limit', 'plan_ref' => 'pv2_2', 'group_key' => 'limited', 'items' => [$item]])->assertOk();
        self::assertSame(['industry'], $first->json('results.0.enrichment.kept_manual'));
        self::assertEqualsCanonicalizing(['relevance', 'priority', 'semantic_tags', 'search_intent', 'decision'], $first->json('results.0.enrichment.written'));

        $item['priority'] = 2;
        $second = $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.limit', 'plan_ref' => 'pv2_2', 'group_key' => 'limited', 'items' => [$item]])->assertOk();
        self::assertContains('relevance', $second->json('results.0.enrichment.unchanged'));
        self::assertSame(1, DB::connection('omi_seo_ai')->table('seo_object_assessments')->where('object_id', $kw)->where('field', 'relevance')->count(), 'no duplicate row');

        $hydrated = $this->api($key)->postJson($this->url('plan-v2', 'hydrate'), ['site_id' => self::SITE, 'refs' => ['keyword:'.$kw]])->assertOk();
        self::assertSame('limited', $hydrated->json('records')['keyword:'.$kw]['assessment']['relevance']['value'], 'readable by later reads');
        self::assertSame('thời trang', $hydrated->json('records')['keyword:'.$kw]['assessment']['industry']['value']);
    }

    public function test_approved_assessments_reach_agent_reads_reassessment_supersedes_and_manual_values_stay(): void
    {
        $kw = $this->keyword('phối đồ đi học');
        $other = $this->keyword('không đánh giá');
        $key = $this->desktopKey($this->manager);
        DB::connection('omi_seo_ai')->table('seo_object_assessments')->insert(['site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => $kw, 'field' => 'audience',
            'value' => json_encode('học sinh'), 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        $item = ['ref' => 'keyword:'.$kw, 'relevance' => 'limited', 'priority' => 3, 'reason' => 'Lân cận', 'enrichment' => ['audience' => 'sinh viên', 'search_intent' => 'informational']];
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.limit', 'plan_ref' => 'pv2_fb', 'group_key' => 'g1', 'items' => [$item]])->assertOk();

        // The agent read path (seo.data_read / seo.context_prepare) attaches the approved values per delivered ref.
        // Bound as ContentProjectsServiceProvider does (DB-gated providers are not booted under PHPUnit).
        $this->app->bind(\Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader::class, \Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ApprovedAssessmentReader::class);
        $service = (new \ReflectionClass(\Omnichannel\Addons\AgentRuntime\ExternalAgent\ExternalAgentSeoAnalysisService::class))->newInstanceWithoutConstructor();
        $attach = (new \ReflectionMethod($service, 'approvedAssessments'))->getClosure($service);
        $data = ['rows' => [['ref' => 'keyword:'.$kw, 'phrase' => 'phối đồ đi học'], ['ref' => 'keyword:'.$other]]];
        $out = $attach(self::SITE, ['keyword'], $data)['approved_assessments']['records'];
        self::assertSame('limited', $out['keyword:'.$kw]['relevance']);
        self::assertSame('học sinh', $out['keyword:'.$kw]['audience'], 'manual value kept, agent value not applied');
        self::assertSame(['pv2_fb'], $out['keyword:'.$kw]['_plan_ref']);
        self::assertArrayNotHasKey('keyword:'.$other, $out, 'records without approved assessments carry nothing');
        self::assertSame([], $attach(self::OTHER_SITE, ['keyword'], $data), 'website-scoped');

        // Reassessment: a later approved value supersedes the earlier agent value (history kept).
        $item['relevance'] = 'adjacent';
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.keep', 'plan_ref' => 'pv2_fb2', 'group_key' => 'g1', 'items' => [$item]])->assertOk();
        self::assertSame('adjacent', $attach(self::SITE, ['keyword'], $data)['approved_assessments']['records']['keyword:'.$kw]['relevance']);
        self::assertSame(2, DB::connection('omi_seo_ai')->table('seo_object_assessments')->where('object_id', $kw)->where('field', 'relevance')->count());
        self::assertSame(1, DB::connection('omi_seo_ai')->table('seo_object_assessments')->where('object_id', $kw)->where('field', 'relevance')->whereNotNull('superseded_at')->count());
    }

    public function test_topic_membership_respects_locks_and_runs_through_the_existing_move_service(): void
    {
        $kw = $this->keyword('balo nữ');
        $from = $this->topic('Thời trang', [$kw], locked: true);
        $to = $this->topic('Balo', []);
        $key = $this->desktopKey($this->manager);

        // Real TopicMoveKeywordService: a locked membership is refused, nothing changes.
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.assign_topic', 'items' => [['ref' => 'keyword:'.$kw, 'relevance' => 'direct', 'proposed' => ['topic_ref' => 'topic:'.$to]]]])
            ->assertOk()->assertJsonPath('results.0.state', 'rejected')->assertJsonPath('results.0.reason', 'membership_locked')->assertJsonPath('status', 'failed');
        self::assertSame($from, (int) DB::connection('omi_seo_ai')->table('seo_topic_keywords')->where('keyword_id', $kw)->value('topic_id'));

        $calls = [];
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicMoveKeywordService::class, new class($calls)
        {
            public function __construct(private array &$calls) {}

            public function move(int $siteId, int $keywordId, int $toTopicId): array
            {
                $this->calls[] = [$siteId, $keywordId, $toTopicId, DB::connection('omi_seo_ai')->transactionLevel()];

                return ['ok' => true, 'error' => null];
            }
        });
        DB::connection('omi_seo_ai')->table('seo_topic_keywords')->where('keyword_id', $kw)->update(['is_locked' => false]);
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.assign_topic', 'items' => [['ref' => 'keyword:'.$kw, 'relevance' => 'direct', 'proposed' => ['topic_ref' => 'topic:'.$to]]]])
            ->assertOk()->assertJsonPath('results.0.state', 'applied');
        self::assertSame(self::SITE, $calls[0][0]);
        self::assertGreaterThanOrEqual(1, $calls[0][3], 'move runs inside a transaction with the membership row locked');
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

    // ---------------------------------------------------------------- WP6 explicit Content Plan

    public function test_explicit_candidates_are_revalidated_preserved_and_never_substituted(): void
    {
        $ok = $this->article('Bài viết lại', meta: ['focus_keyword' => 'balo cũ']);
        $full = $this->article('Bài viết lại toàn bộ');
        $quarantined = $this->article('Bài cách ly');
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'article', [$quarantined], 'x', (int) $this->owner->id);
        $spare = $this->article('Bài dự phòng không được chọn');
        $kw = $this->keyword('balo chống nước', 500);
        $key = $this->desktopKey($this->manager);

        $r = $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'title' => 'Plan V2 handoff', 'candidates' => [
            ['ref' => 'article:'.$ok, 'treatment' => 'rewrite', 'urgency' => 4, 'proposal' => ['title' => 'Balo cũ — cập nhật 2026', 'description' => 'Giữ hướng nội dung', 'writing_direction' => 'Bổ sung bảng so sánh']],
            ['ref' => 'article:'.$full, 'treatment' => 'full_rewrite', 'proposal' => ['title' => 'Hướng mới', 'primary_keyword' => 'balo du lịch', 'description' => 'Nội dung mới', 'writing_direction' => 'Viết theo nhu cầu du lịch']],
            ['ref' => 'article:'.$quarantined, 'treatment' => 'rewrite', 'proposal' => ['title' => 'x', 'description' => 'x']],
            ['ref' => 'keyword:'.$kw, 'treatment' => 'new', 'proposal' => ['title' => 'Balo chống nước tốt nhất', 'description' => 'Bài mới']],
            ['ref' => 'keyword:'.$kw, 'treatment' => 'rewrite'],
        ]])->assertStatus(201);
        $items = collect($r->json('plan.items'))->keyBy('ref');
        self::assertEqualsCanonicalizing(['article:'.$ok, 'article:'.$full, 'keyword:'.$kw], $items->keys()->all(), 'exact approved records only');
        self::assertArrayNotHasKey('article:'.$spare, $items->all(), 'no substitution');
        $rejected = collect($r->json('rejected'))->keyBy('ref');
        self::assertSame('quarantined_or_excluded', $rejected['article:'.$quarantined]['reason']);
        $item = SeoContentPlanItem::query()->where('object_id', $ok)->first();
        self::assertSame('Balo cũ — cập nhật 2026', $item->proposal['title']);
        self::assertSame('balo cũ', $item->proposal['primary_keyword'], 'original keyword kept when not proposed');
        self::assertSame('content', $item->proposal['rewrite_mode']);
        self::assertSame('Bài viết lại', $item->original['title'], 'original preserved');
        self::assertSame(4, (int) $item->urgency);
        $fullItem = SeoContentPlanItem::query()->where('object_id', $full)->first();
        self::assertSame(['full_rewrite', 'keyword', 'balo du lịch'], [$fullItem->proposal['treatment'], $fullItem->proposal['rewrite_mode'], $fullItem->proposal['primary_keyword']]);
        self::assertSame(SeoContentPlan::STATUS_IDEAS, SeoContentPlan::query()->where('plan_ref', $r->json('plan.plan_ref'))->value('status'));
    }

    // ---------------------------------------------------------------- WP9 Quick Fix

    public function test_quick_fix_batch_validates_blocks_duplicates_and_never_regenerates_existing_parts(): void
    {
        $marker = \Omnichannel\Addons\Content\Support\FeaturedSnippetBodyPlacement::MARKER;
        $a = $this->article('Có snippet', body: '<p>x</p><section '.$marker.'><p>snippet</p></section>');
        $foreign = $this->article('Khác site', site: self::OTHER_SITE);
        \Illuminate\Support\Facades\Bus::fake();
        $key = $this->desktopKey($this->manager);

        $r = $this->api($key)->postJson($this->url('plan-v2', 'quick-fix-start'), ['site_id' => self::SITE, 'plan_ref' => 'pv2_3', 'group_key' => 'qf', 'items' => [
            ['ref' => 'article:'.$a, 'fixes' => ['featured_snippet', 'meta', 'bogus']],
            ['ref' => 'article:'.$foreign, 'fixes' => ['faq']],
        ]])->assertStatus(202);
        $byOp = collect($r->json('items'))->keyBy(static fn (array $i): string => $i['ref'].'/'.$i['operation']);
        self::assertSame('queued', $byOp['article:'.$a.'/featured_snippet']['state']);
        self::assertSame(['blocked', 'meta_values_required'], [$byOp['article:'.$a.'/meta']['state'], $byOp['article:'.$a.'/meta']['error_code']]);
        self::assertSame(['blocked', 'article_not_in_website'], [$byOp['article:'.$foreign.'/faq']['state'], $byOp['article:'.$foreign.'/faq']['error_code']]);
        self::assertCount(3, $byOp, 'unknown operations are ignored');
        \Illuminate\Support\Facades\Bus::assertDispatched(\Omnichannel\Addons\ContentProjects\Jobs\RunQuickFixItemJob::class);

        // A second batch for the same article + operation while the first is queued: duplicate protection.
        $dup = $this->api($key)->postJson($this->url('plan-v2', 'quick-fix-start'), ['site_id' => self::SITE, 'items' => [['ref' => 'article:'.$a, 'fixes' => ['featured_snippet']]]])->assertStatus(202);
        $dup->assertJsonPath('items.0.state', 'blocked')->assertJsonPath('items.0.error_code', 'already_running_elsewhere');

        // Processing: the article already has a Featured Snippet → noop, no generation call (no provider).
        $runRef = $r->json('run.run_ref');
        app(\Omnichannel\Addons\ContentProjects\Services\PlanV2\QuickFixBatchService::class)->processNext($runRef);
        $status = $this->api($key)->getJson($this->url('plan-v2', 'quick-fix-status', ['run_ref' => $runRef]))->assertOk();
        $status->assertJsonPath('run.status', 'completed_with_errors');
        $fs = collect($status->json('items'))->firstWhere('operation', 'featured_snippet');
        self::assertSame(['noop', 'already_has_featured_snippet'], [$fs['state'], $fs['result']['reason']]);
        self::assertStringContainsString($marker, (string) DB::connection('omi_seo_ai')->table('articles')->where('id', $a)->value('body'));

        // Another Manager without the website cannot read the batch.
        $this->api($this->desktopKey($this->manager, [self::SITE]))->getJson($this->url('plan-v2', 'quick-fix-status', ['run_ref' => $runRef]))->assertStatus(404);
    }

    /** @param list<int> $keywordIds */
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
    }
}
