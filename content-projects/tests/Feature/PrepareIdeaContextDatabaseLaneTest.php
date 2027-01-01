<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Models\Site;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareIdeaContextService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * The approved Prepare reaches the Ideas of a plan, and its versions stay with the Idea, the Content Project item and
 * the article record. The layers are given through PrepareLayerReader::withSource; everything else is the database.
 * Lane databases are *_test (TestDatabaseGuard); every row is rolled back.
 */
#[Group('pgsql')]
final class PrepareIdeaContextDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const OWNER = 1;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $env = static fn (string $k, string $d = ''): string => (string) (getenv('PG_LANE_'.$k) ?: $d);
        $base = ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer'];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1') {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    public function test_the_complete_prepare_reaches_the_items_with_refs(): void
    {
        $a = $this->site('lane-a.test');
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'túi canvas in logo', 'signals' => ['strategy_match' => ['direction_id' => 'dir_01mb5r2kay0tq67m0gbr9qvy51', 'name' => 'Tên cũ', 'by' => 'hint']]]);
        $this->item($plan, $a, 'article', 82, ['title' => 'Balo laptop chống nước']);
        $this->item($plan, $a, 'keyword', 83, ['phrase' => 'xyz', 'signals' => ['strategy_match' => ['direction_id' => 'dir_01mb5r2kay0tq67m0gbr9qvy52', 'name' => 'Tạm dừng']]]);
        $this->layers($this->prepare($a));

        $r = $this->context($plan, $a, ['keyword:81', 'article:82', 'keyword:83']);
        $this->assertSame([[], [], $a], [$r['missing'], $r['read_errors'], $r['site_id']]);
        $this->assertSame(PrepareLayerReader::basisRef(array_map(static fn (array $l): ?string => $l['ref'], $r['layers'])), $r['basis_ref']);
        $this->assertSame(['Chuyên túi vải cho doanh nghiệp', ['Quà tặng cuối năm']], [$r['layers']['website_direction']['direction'], $r['layers']['website_direction']['period_priorities']]);

        $first = $r['items']['keyword:81'];
        $this->assertSame(['Túi canvas', "ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy51", 'plan'], [$first['topic'], $first['topic_ref'], $first['topic_by']], 'the topic of the plan, by its name of today');
        $this->assertSame(["mr:$a:mrs_1:customer_segments/f1"], $first['findings']);
        $this->assertSame(['Balo laptop', 'strategy_words'], [$r['items']['article:82']['topic'], $r['items']['article:82']['topic_by']]);
        $this->assertNull($r['items']['keyword:83']['topic'], 'a paused topic is not approved for new articles');

        $strategy = $r['layers']['master_strategy'];
        $this->assertSame(['Balo laptop', 'Túi canvas'], array_column($strategy['topics'], 'name'));
        $this->assertSame(['Cửa hàng và doanh nghiệp đặt số lượng', 'Không viết về túi da'], [$strategy['topics'][1]['audience'], $strategy['topics'][1]['limits']]);
        // Another website's finding and a gap of the research are not something to write from.
        $this->assertSame(['f1', 'f2'], array_map(static fn (array $f): string => explode('/', $f['ref'])[1], $r['layers']['market_research']['findings']));
        $this->assertSame([['ref' => "bf:$a:hop-phat@3:kinh-nghiem", 'name' => \Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts::KINDS['experience']['label'], 'value' => 'hơn 20 năm']], $r['layers']['business_facts']['facts']);
        foreach (["wd:$a:2", "ms:$a:4", "ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy51", "mr:$a:mrs_1:customer_segments/f1", "bf:$a:hop-phat@3:kinh-nghiem", "kf:$a:run_1"] as $ref) {
            $this->assertContains($ref, $r['cite']);
        }
        $this->assertNotContains("ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy52", $r['cite']);
        $this->assertStringNotContainsString('evidence_refs', (string) json_encode($r), 'never the raw research');
    }

    public function test_a_keyword_without_a_topic_in_the_plan_gets_the_one_of_the_keyword_store(): void
    {
        $a = $this->site('lane-a.test');
        $prepare = $this->prepare($a);
        DB::connection(self::SEO)->table('seo_master_strategies')->insert(['site_id' => $a, 'version' => 4, 'status' => 'active', 'body' => json_encode($prepare['master_strategy']['body']), 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'túi canvas in logo']);
        $this->layers($prepare);
        $item = $this->context($plan, $a, ['keyword:81'])['items']['keyword:81'];
        $this->assertSame(["ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy51", 'keyword_foundation'], [$item['topic_ref'], $item['topic_by']]);
    }

    public function test_long_layers_are_cut_and_what_an_item_needs_is_kept(): void
    {
        $a = $this->site('lane-a.test');
        $prepare = $this->prepare($a);
        for ($n = 1; $n <= 40; $n++) {
            $prepare['master_strategy']['body']['directions'][] = ['id' => 'd'.$n, 'name' => 'Chủ đề '.$n, 'status' => 'active', 'goal' => str_repeat('mục tiêu ', 200)];
            $prepare['market_research']['sections']['opportunities']['findings'][] = ['key' => 'm'.$n, 'statement' => str_repeat('nhận định ', 100), 'claim_type' => 'inference', 'site_ids' => []];
        }
        $prepare['market_research']['sections']['opportunities']['findings'][] = ['key' => 'cuoi', 'statement' => 'Khách cần ví dây rút cho sự kiện', 'claim_type' => 'inference', 'site_ids' => []];
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'ví dây rút', 'signals' => ['strategy_match' => ['direction_id' => 'd40']]]);
        $this->layers($prepare);
        $r = $this->context($plan, $a, ['keyword:81']);
        $limits = PrepareIdeaContextService::LIMITS;
        $topics = $r['layers']['master_strategy']['topics'];
        $this->assertSame([$limits['topics'], 42, 'Chủ đề 40'], [count($topics), $r['layers']['master_strategy']['topics_total'], $topics[0]['name']]);
        $this->assertSame([true, false], [isset($topics[0]['goal']), isset($topics[$limits['topics_full']]['goal'])]);
        $this->assertSame([$limits['findings'], 43, "mr:$a:mrs_1:opportunities/cuoi"], [count($r['layers']['market_research']['findings']), $r['layers']['market_research']['findings_total'], $r['layers']['market_research']['findings'][0]['ref']]);
        $this->assertLessThan(60000, strlen((string) json_encode($r, JSON_UNESCAPED_UNICODE)));
    }

    public function test_missing_and_unreadable_layers_are_told_apart(): void
    {
        $a = $this->site('lane-a.test');
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'túi canvas in logo']);
        $prepare = $this->prepare($a);
        $prepare['business_facts']['facts'] = [];
        $this->layers(['market_research' => null] + $prepare);
        $r = $this->context($plan, $a, ['keyword:81']);
        $this->assertSame([], $r['read_errors']);
        $this->assertEqualsCanonicalizing(['market_research', 'business_facts'], $r['missing'], 'a business without one confirmed value has no facts');
        $this->assertNotNull($r['basis_ref']);
        $this->assertSame(['missing', 'missing'], [$r['layers']['market_research']['status'], $r['layers']['business_facts']['status']]);

        $this->layers($this->prepare($a), 'website_direction');
        $r = $this->context($plan, $a, ['keyword:81']);
        $this->assertSame([['website_direction'], [], null, 'unreadable'], [$r['read_errors'], $r['missing'], $r['basis_ref'], $r['layers']['website_direction']['status']]);
        $this->assertNotContains("wd:$a:2", $r['cite']);
    }

    public function test_only_items_of_an_allowed_website_and_plan(): void
    {
        [$a, $b] = [$this->site('lane-a.test'), $this->site('lane-b.test')];
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'x']);
        $this->item($plan, $b, 'keyword', 82, ['phrase' => 'y']);
        $this->layers($this->prepare($a));
        $svc = app(PrepareIdeaContextService::class);
        $ask = static fn (array $sites, int $site, array $refs, ?string $ref = null, int $owner = self::OWNER): array => $svc->forItems($owner, $sites, ['plan_ref' => $ref ?? $plan->plan_ref, 'site_id' => $site, 'refs' => $refs]);
        foreach ([
            'website outside the connection' => static fn () => $ask([$a], $b, ['keyword:82']),
            'item of another website' => static fn () => $ask([$a, $b], $a, ['keyword:82']),
            'unknown plan' => static fn () => $ask([$a, $b], $a, ['keyword:81'], 'cp_khong_co'),
            'plan of another owner' => static fn () => $ask([$a, $b], $a, ['keyword:81'], null, 999),
            'no items' => static fn () => $ask([$a, $b], $a, []),
        ] as $case => $call) {
            try {
                $call();
                $this->fail($case);
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $case);
            }
        }
        $this->assertArrayHasKey('keyword:81', $ask([$a, $b], $a, ['keyword:81'])['items']);
    }

    public function test_the_agent_goes_through_the_same_checks_over_the_workflow_api(): void
    {
        Config::set('seo-content-ai.planning_v2.enabled', true);
        [$a, $b] = [$this->site('lane-a.test'), $this->site('lane-b.test')];
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'túi canvas in logo', 'signals' => ['strategy_match' => ['direction_id' => 'dir_01mb5r2kay0tq67m0gbr9qvy51']]]);
        $this->layers($this->prepare($a));
        // Prepare of the website is finished: saving Ideas is refused before that, by its own gate.
        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(static fn (int $id): array => [
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-24 09:00:00', 'verified_at' => '2026-12-24 09:00:00',
            'run_ref' => 'run_1', 'legacy_execution' => false, 'requires_reinit' => false, 'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [],
            'strategy' => ['active_version' => 4, 'active_legacy' => false],
            'industry_init' => ['state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true, 'direction_confirmed_at' => '2026-12-23 08:00:00', 'industry_context_key' => 'balo-tui', 'core_revision_id' => 11, 'confirmed_at' => '2026-12-01 10:00:00', 'reasons' => []],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 4, 'confirmed_at' => '2026-12-24 08:00:00', 'audit_strategy_version' => 4],
        ]);
        $this->app->instance(PlanningPrepareGate::class, $gate);
        $actor = new ExternalAgentManagerActor(self::OWNER, 1, [$a], 'owner', self::OWNER);
        $call = static fn (string $workflow, string $action, array $input): array => app(ContentPlanningWorkflowProvider::class)->handle($workflow, $action, 'POST', ['plan_ref' => $plan->plan_ref] + $input, $actor);
        $refused = $call('planning', 'idea-context', ['site_id' => $b, 'refs' => ['keyword:81']]);
        $this->assertSame([403, 'external_agent_site_scope_denied'], [$refused['status'], $refused['body']['error']['code']]);
        $this->assertSame(422, $call('planning', 'idea-context', ['site_id' => $a, 'refs' => ['keyword:99']])['status']);
        $read = $call('planning', 'idea-context', ['site_id' => $a, 'refs' => ['keyword:81']]);
        $this->assertSame([200, 'Túi canvas'], [$read['status'], $read['body']['items']['keyword:81']['topic']]);

        $saved = $call('content-plans', 'ideas', ['site_id' => $a, 'ideas' => [['ref' => 'keyword:81', 'title' => 'Mẫu', 'sources' => ["wd:$a:2", "wd:$b:2"]]], 'context' => ['basis_ref' => $read['body']['basis_ref']]]);
        $this->assertSame([200, 'current'], [$saved['status'], $saved['body']['prepare_state'] ?? $saved['body']['error'] ?? null]);
        $this->assertSame(["wd:$a:2"], array_column($this->row($plan, 81)->proposal['prepare']['sources'], 'ref'));
    }

    public function test_versions_and_sources_stay_with_the_idea_and_follow_both_hand_over_paths(): void
    {
        $a = $this->site('lane-a.test');
        $plan = $this->plan($a);
        foreach ([81, 82] as $id) {
            $this->item($plan, $a, 'keyword', $id, ['phrase' => 'túi canvas mẫu '.$id, 'signals' => ['strategy_match' => ['direction_id' => 'dir_01mb5r2kay0tq67m0gbr9qvy51']]]);
        }
        $this->layers($this->prepare($a));
        $basis = $this->context($plan, $a, ['keyword:81', 'keyword:82'])['basis_ref'];
        $sources = ["mr:$a:mrs_1:customer_segments/f1", "bf:$a:hop-phat@3:kinh-nghiem", "mr:$a:bia:x/y", "ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy52", 7];
        $idea = static fn (string $ref): array => ['ref' => $ref, 'title' => 'Mẫu '.$ref, 'description' => 'Bài về túi', 'sources' => $sources, 'prepare' => ['basis_ref' => 'bas_gia'], 'proposal' => null];
        $plans = app(ContentPlanService::class);
        $saved = $plans->saveIdeas($plan->fresh(), [$idea('keyword:81'), $idea('keyword:82')], false, [], $a, null, ['basis_ref' => $basis]);
        $this->assertSame([2, 'current'], [$saved['body']['updated'], $saved['body']['prepare_state']]);
        $kept = $this->row($plan, 81)->proposal['prepare'];
        $this->assertSame(['current', $basis, "wd:$a:2", 'Túi canvas'], [$kept['state'], $kept['basis_ref'], $kept['refs']['website_direction'], $kept['topic']['name']]);
        $this->assertSame([$sources[0], $sources[1]], array_column($kept['sources'], 'ref'), 'an invented or paused source is dropped');
        $this->assertStringContainsString('Nghiên cứu thị trường', $kept['sources'][0]['label']);

        // Neither the Idea editor nor the plan screen can lose or forge it.
        $plans->editItem($plan->fresh(), 'keyword:81', ['title' => 'Tên mới'], $a);
        app(PlanningContentService::class)->saveProposal(self::OWNER, $plan->plan_ref, [$a], 'keyword:81', ['title' => 'Tên khác', 'prepare' => ['basis_ref' => 'bas_gia']]);
        $this->assertSame(['Tên khác', $basis], [$this->row($plan, 81)->proposal['title'], $this->row($plan, 81)->proposal['prepare']['basis_ref']]);

        $project = SeoProject::query()->create(['site_id' => $a, 'user_id' => 1, 'name' => 'Lane', 'status' => 'draft', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $execution = app(PlanningExecutionService::class);
        $staff = (int) DB::connection('mysql')->table('sites')->where('id', $a)->value('user_id');
        $monthly = (new \ReflectionMethod($execution, 'openExecutionProject'))->invoke($execution, $staff, now()->format('Y-m'), 2, 1);
        (new \ReflectionMethod(ContentPlanPublisher::class, 'stage'))->invoke(app(ContentPlanPublisher::class), $plan->fresh(), $project, $this->row($plan, 81), 1);
        (new \ReflectionMethod($execution, 'assignItem'))->invoke($execution, $plan->fresh(), $monthly, ['item_id' => $this->row($plan, 82)->id], now()->format('Y-m'), 1, 'h');
        foreach ([81 => ContentPlanPublisher::class, 82 => PlanningExecutionService::class] as $id => $path) {
            $task = SeoProjectTask::query()->findOrFail($this->row($plan, $id)->task_id);
            $codes = SeoContentProjectItemOrigin::query()->where('project_task_id', $task->id)->firstOrFail()->reason_codes;
            $this->assertContains('prepare_basis:'.$basis, $codes, $path);
            $brief = (string) $task->secondary_description;
            $this->assertStringContainsString('Chủ đề đã duyệt: Túi canvas. Dành cho: Cửa hàng và doanh nghiệp đặt số lượng. Giới hạn: Không viết về túi da.', $brief, $path);
            $this->assertStringContainsString('Căn cứ của ý tưởng: ', $brief, $path);
            $this->assertDoesNotMatchRegularExpression('/bas_|\b(ms|mr|bf|wd):\d/', $brief, 'words for people, never codes: '.$path);

            $item = app(NativeManagerGenerationService::class)->item($a, (int) $task->id);
            $this->assertSame([$basis, "ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy51", [$sources[0], $sources[1]]], [$item['prepare']['basis_ref'], $item['prepare']['topic']['ref'], array_column($item['prepare']['sources'], 'ref')], $path);
            $record = (new \ReflectionMethod(ExternalAgentResultWriteService::class, 'prepareOf'))->invoke(null, $task);
            $this->assertSame([$basis, "ms:$a:4:dir:dir_01mb5r2kay0tq67m0gbr9qvy51"], [$record['prepare']['basis_ref'], $record['prepare']['topic_ref']], 'what the article record keeps: '.$path);
        }
        $queue = app(NativeManagerGenerationService::class)->queue($a, now()->format('Y-m'))['items'];
        $this->assertNotSame([], $queue);
        $this->assertArrayNotHasKey('prepare', $queue[0]);
    }

    public function test_regenerating_replaces_the_source_and_a_changed_prepare_is_not_claimed(): void
    {
        $a = $this->site('lane-a.test');
        $plan = $this->plan($a);
        $this->item($plan, $a, 'keyword', 81, ['phrase' => 'túi canvas in logo', 'signals' => ['strategy_match' => ['direction_id' => 'dir_01mb5r2kay0tq67m0gbr9qvy51']]]);
        $old = $this->prepare($a);
        $this->layers($old);
        $first = $this->context($plan, $a, ['keyword:81'])['basis_ref'];
        $save = fn (?array $context, array $sources, bool $regen = true): array => app(ContentPlanService::class)->saveIdeas($plan->fresh(), [['ref' => 'keyword:81', 'title' => 'Mẫu', 'sources' => $sources]], $regen, [], $a, null, $context)['body'];
        $save(['basis_ref' => $first], ["wd:$a:2"], false);
        $this->assertSame([$first, ["wd:$a:2"]], [$this->row($plan, 81)->proposal['prepare']['basis_ref'], array_column($this->row($plan, 81)->proposal['prepare']['sources'], 'ref')]);

        // The strategy was approved again while the Agent wrote with the old one.
        $new = $old;
        $new['master_strategy']['version'] = 5;
        $this->layers($new);
        $this->assertSame('changed', $save(['basis_ref' => $first], ["wd:$a:2", "ms:$a:4"])['prepare_state']);
        $kept = $this->row($plan, 81)->proposal['prepare'];
        $this->assertSame(['changed', null, [], null, ["wd:$a:2"]], [$kept['state'], $kept['basis_ref'], $kept['refs'], $kept['topic'], array_column($kept['sources'], 'ref')]);

        $second = $this->context($plan, $a, ['keyword:81'])['basis_ref'];
        $save(['basis_ref' => $second], ["ms:$a:5"]);
        $kept = $this->row($plan, 81)->proposal['prepare'];
        $this->assertSame(['current', $second, "ms:$a:5", ["ms:$a:5"]], [$kept['state'], $kept['basis_ref'], $kept['refs']['master_strategy'], array_column($kept['sources'], 'ref')]);
        $this->assertNotSame($first, $second);

        // The Ideas are paid for: a layer that cannot be read while saving does not lose them.
        $this->layers($new, 'master_strategy');
        $body = $save(['basis_ref' => $second], ["ms:$a:5"]);
        $this->assertSame([1, 'unreadable', []], [$body['updated'], $body['prepare_state'], $this->row($plan, 81)->proposal['prepare']['sources']]);

        // An older Desktop says nothing: nothing is claimed, and the old source does not stay on the new Idea.
        $body = $save(null, []);
        $this->assertArrayNotHasKey('prepare_state', $body);
        $this->assertArrayNotHasKey('prepare', $this->row($plan, 81)->proposal);
        $this->assertStringNotContainsString('Chủ đề đã duyệt', ContentPlanPublisher::brief($this->row($plan, 81)));
    }

    public function test_the_writer_is_told_whether_facts_are_absent_or_unreadable(): void
    {
        $a = $this->site('lane-a.test');
        $project = SeoProject::query()->create(['site_id' => $a, 'user_id' => 1, 'name' => 'Lane', 'status' => 'draft', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $a, 'status' => 'pending', 'type' => 'create', 'post_type' => 'post', 'target_date' => now()->startOfMonth()->format('Y-m-d'), 'rewrite_mode' => 'keyword', 'source_key' => uniqid(), 'keyword' => 'túi canvas', 'source_content' => 'túi canvas']);
        $state = fn (): array => array_intersect_key(app(NativeManagerGenerationService::class)->item($a, (int) $task->id), ['business_facts' => 1, 'business_facts_state' => 1, 'prepare' => 1]);
        $this->layers(['business_facts' => null] + $this->prepare($a));
        $this->assertEquals(['business_facts' => null, 'business_facts_state' => 'none', 'prepare' => null], $state());
        // The state and the version come from the one read that the prompts use, not from a second reader.
        $owner = (int) Site::query()->findOrFail($a)->user_id;
        $seo = DB::connection(self::SEO);
        $seo->table('seo_business_fact_sites')->insert(['site_id' => $a, 'account_owner_id' => $owner, 'business_key' => 'bf_lane']);
        $seo->table('seo_business_fact_versions')->insert(['account_owner_id' => $owner, 'business_key' => 'bf_lane', 'name' => 'Lane', 'version' => 3, 'status' => 'active', 'site_ids' => json_encode([$a]), 'confirmed_by' => 1, 'confirmed_at' => now(),
            'facts' => json_encode([['id' => 'f1', 'kind' => 'forbidden', 'value' => 'rẻ nhất', 'condition' => '', 'site_ids' => [], 'status' => 'confirmed']])]);
        $this->assertSame(['bf_lane@3', 'ok'], [$state()['business_facts'], $state()['business_facts_state']]);
        $seo->table('seo_business_fact_versions')->where('business_key', 'bf_lane')->update(['facts' => '["hỏng"]']);
        $this->assertSame([null, 'unreadable'], [$state()['business_facts'], $state()['business_facts_state']]);
    }

    /** @return array<string, array<string, mixed>|null> the raw layers of a website whose Prepare is complete */
    private function prepare(int $site): array
    {
        $finding = static fn (string $key, string $text, string $type, array $sites): array => ['key' => $key, 'statement' => $text, 'claim_type' => $type, 'confidence' => 'high', 'site_ids' => $sites, 'evidence_refs' => ['ev_1']];

        return [
            'industry_context' => ['available' => true, 'industry_context_key' => 'balo-tui', 'name' => 'Balo và túi', 'core_revision_id' => 11],
            'market_research' => ['available' => true, 'snapshot_ref' => 'mrs_1', 'approved_at' => '2026-12-23 08:00:00', 'readiness' => ['state' => 'ready'], 'sections' => [
                'customer_segments' => ['label' => 'Phân khúc khách hàng', 'findings' => [$finding('f1', 'Doanh nghiệp đặt túi canvas làm quà tặng', 'verified_fact', [$site])]],
                'opportunities' => ['label' => 'Cơ hội', 'findings' => [$finding('f2', 'Nhu cầu quà tặng tăng cuối năm', 'inference', []), $finding('f3', 'Của website khác', 'verified_fact', [$site + 1]), $finding('f4', 'Thiếu số liệu', 'missing_evidence', [])]],
            ]],
            'website_direction' => ['version' => 2, 'direction' => 'Chuyên túi vải cho doanh nghiệp', 'period_priorities' => ['Quà tặng cuối năm'], 'confirmed_at' => '2026-12-23 08:00:00'],
            'master_strategy' => ['version' => 4, 'approved_at' => '2026-12-24 08:00:00', 'body' => ['goals' => 'Tăng đơn đặt may', 'restrictions' => 'Không bán lẻ', 'core_topics' => [], 'directions' => [
                ['id' => 'balo-laptop', 'name' => 'Balo laptop', 'status' => 'active', 'keywords_hint' => ['balo laptop']],
                ['id' => 'dir_01mb5r2kay0tq67m0gbr9qvy51', 'name' => 'Túi canvas', 'status' => 'active', 'goal' => 'Nhận đơn túi canvas', 'audience' => 'Cửa hàng và doanh nghiệp đặt số lượng', 'content_scope' => 'Túi canvas in ấn', 'limits' => 'Không viết về túi da', 'keywords_hint' => ['túi canvas']],
                ['id' => 'dir_01mb5r2kay0tq67m0gbr9qvy52', 'name' => 'Tạm dừng', 'status' => 'paused', 'keywords_hint' => ['xyz']],
            ]]],
            'keyword_foundation' => ['unlocked' => true, 'run_ref' => 'run_1'],
            'business_facts' => ['ref' => 'hop-phat@3', 'version' => 3, 'facts' => [
                ['id' => 'kinh-nghiem', 'kind' => 'experience', 'value' => 'hơn 20 năm', 'condition' => null, 'status' => 'confirmed'],
                ['id' => 'cho-duyet', 'kind' => 'experience', 'value' => '30 năm', 'condition' => null, 'status' => 'pending'],
            ]],
        ];
    }

    /** @param array<string, array<string, mixed>|null> $raw */
    private function layers(array $raw, ?string $broken = null): void
    {
        $this->app->instance(PrepareLayerReader::class, (new PrepareLayerReader)->withSource(static function (string $layer, int $site) use ($raw, $broken): ?array {
            if ($layer === $broken) {
                throw new \RuntimeException('connection lost');
            }

            return $raw[$layer] ?? null;
        }));
    }

    /** @param list<string> $refs @return array<string, mixed> */
    private function context(SeoContentPlan $plan, int $site, array $refs): array
    {
        return app(PrepareIdeaContextService::class)->forItems(self::OWNER, [$site], ['plan_ref' => $plan->plan_ref, 'site_id' => $site, 'refs' => $refs]);
    }

    private function site(string $domain): int
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function plan(int $site): SeoContentPlan
    {
        return SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $site, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new',
            'requested_count' => 3, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => self::OWNER, 'owner_user_id' => self::OWNER, 'meta' => []]);
    }

    /** @param array<string, mixed> $original */
    private function item(SeoContentPlan $plan, int $site, string $type, int $id, array $original): void
    {
        SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $site, 'kind' => $type === 'article' ? 'rewrite' : 'new', 'object_type' => $type, 'object_id' => $id,
            'reservation_key' => SeoContentPlanItem::reservationKey($site, $type, $id), 'state' => SeoContentPlanItem::STATE_CANDIDATE, 'original' => $original]);
    }

    private function row(SeoContentPlan $plan, int $objectId): SeoContentPlanItem
    {
        return SeoContentPlanItem::query()->where('plan_id', $plan->id)->where('object_id', $objectId)->firstOrFail();
    }
}
