<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAutomationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCapacityService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningSimulationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareAuditService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareImpactService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * The three reads of the Native Agent on the real schema: trial plan, Prepare check and impact of a change. Each of
 * them must leave the database exactly as it was, and a failed read must never look like something missing. Also the
 * real plan build, which must not call an unreadable website short of articles. Every row written here is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PlanningAgentReadsDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const A = 990101;

    private const B = 990102;

    private const D = 990103;

    private const SITES = [self::A, self::B, self::D];

    /** Tables a read must not touch (acceptance A1 and B6). */
    private const TABLES = ['seo_planning_sessions', 'seo_planning_session_revisions', 'seo_content_plans', 'seo_content_plan_items', 'seo_projects', 'seo_project_tasks', 'seo_planning_settings', 'seo_planning_gsc_sync_runs', 'seo_planning_gsc_sync_batches', 'seo_gsc_sync_runs'];

    private int $owner = 0;

    /** @var list<int> */
    private array $writers = [];

    /** @var array<int, array<string, mixed>> website => overrides of its Prepare status */
    private array $status = [];

    /** @var array<string, mixed> "layer:site" => raw answer, or a Throwable to raise */
    private array $layer = [];

    /** @var array<string, int|\Throwable> "site:kind" => number of candidates, or the read error */
    private array $pool = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        Config::set('database.default', 'mysql');
        Config::set('seo-content-ai.planning_v2.enabled', true);
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection('mysql')->beginTransaction();
        DB::connection(self::SEO)->beginTransaction();
        $this->travelTo('2026-12-31 10:00:00');
        $this->fixture();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- trial plan

    public function test_trial_plan_uses_the_asked_month_and_level_and_writes_nothing(): void
    {
        // A draft of another month is open, somebody already has 4 articles in February, one writer has a level of 5.
        $draft = $this->planSession('2027-01', 'draft', ['title' => 'Nháp tháng 1']);
        $plan = $this->plan($draft['id'], self::B);
        $this->item($plan, self::B, 700001, ['phrase' => 'balo đang giữ']);
        app(ContentProjectWriterCapacitySettingsService::class)->setUserOverride($this->writers[1], 5);
        $project = $this->project($this->writers[0], '2027-02');
        for ($i = 0; $i < 4; $i++) {
            $this->task($project, self::A, 'bài đã giao '.$i);
        }

        $first = $this->unchanged(fn (): array => app(PlanningSimulationService::class)->simulate($this->owner, self::SITES, ['month' => '2027-02', 'articles_per_writer' => 30]));
        $again = app(PlanningSimulationService::class)->simulate($this->owner, self::SITES, ['month' => '2027-02', 'articles_per_writer' => 30]);

        $this->assertSame($first, $again, 'the same question gives the same answer');
        $this->assertTrue($first['simulated']);
        $this->assertSame('2027-02', $first['month']);
        $this->assertStringNotContainsString($draft['ref'], (string) json_encode($first), 'the open draft is not handed back');
        $this->assertSame(['articles_per_writer' => 30, 'source' => 'input'], array_intersect_key($first['capacity'], ['articles_per_writer' => 1, 'source' => 1]));
        $writers = array_column($first['capacity']['writers'], null, 'id');
        $this->assertSame([30, 4, 26], [$writers[$this->writers[0]]['capacity'], $writers[$this->writers[0]]['used'], $writers[$this->writers[0]]['remaining']]);
        $this->assertSame(30, $writers[$this->writers[1]]['remaining'], 'the personal level is replaced for the trial');
        $this->assertFalse($writers[$this->writers[2]]['counted'], 'level 0 = taken out on purpose');
        $this->assertSame(56, $first['capacity']['total']);
        $this->assertSame(['new' => 45, 'rewrite' => 11], $first['mix']['target'], '80/20 of 56');
        $this->assertSame([1, 2, 3], array_column($first['sites'], 'order'));
        $this->assertSame(self::SITES, array_column($first['sites'], 'site_id'));
        $this->assertSame(56, $first['totals']['target']);
        $this->assertSame('equal', $first['weights']['source']);
        foreach ($first['sites'] as $row) {
            $this->assertSame($row['target'], $row['planned'] + $row['held_duplicate'] + $row['unplaced'] + $row['shortage']);
            $this->assertNotNull($row['basis_ref']);
            $this->assertStringStartsWith('ms:'.$row['site_id'].':', $row['versions']['master_strategy']);
        }
        $this->assertSame([['kind' => 'new', 'count' => 1, 'plan' => 'Nháp tháng 1', 'month' => '2027-01']], $first['sites'][1]['held_by_plans']);
        $this->assertStringContainsString('không có định hướng của Agent', implode(' ', $first['notes']));
        $this->assertSame(5, app(ContentProjectWriterCapacitySettingsService::class)->overrideForUserId($this->writers[1]), 'Settings stay');
    }

    public function test_unreadable_candidates_are_never_called_a_shortage(): void
    {
        $this->pool[self::B.':new'] = 2;
        $this->pool[self::D.':new'] = new \RuntimeException('connection lost');
        $res = $this->simulate();
        [$ok, $short, $unread] = $res['sites'];

        $this->assertSame('ok', $ok['status']);
        $this->assertSame('short', $short['status']);
        $this->assertGreaterThan(0, $short['shortage']);
        $this->assertContains('too_few_candidates', array_column($short['reasons'], 'code'));
        $this->assertSame('unreadable', $unread['status']);
        $this->assertSame([null, null, null], [$unread['shortage'], $unread['planned'], $unread['available']]);
        $this->assertSame(['unreadable'], array_column($unread['reasons'], 'code'));
        $this->assertStringContainsString('Chưa đọc được', $unread['reasons'][0]['message']);
        $this->assertSame($short['shortage'], $res['totals']['shortage'], 'the unread website adds nothing');
    }

    public function test_a_page_of_the_inventory_that_fails_half_way_is_unreadable_too(): void
    {
        // The real inventory read: the pool catches the error itself and answers read_failed.
        $this->app->instance(PlanningCandidatePoolService::class, new PlanningCandidatePoolService);
        DB::connection(self::SEO)->beforeExecuting(function (string $sql, array $bindings): void {
            if (str_contains($sql, 'keywords') && str_contains($sql, 'limit 500') && in_array(self::B, $bindings, true)) {
                throw new \RuntimeException('lane: page lost');
            }
        });
        $res = $this->simulate();
        $this->assertSame(['short', 'unreadable', 'short'], array_column($res['sites'], 'status'));
        $this->assertNull($res['sites'][1]['shortage']);
    }

    public function test_an_unreadable_part_of_prepare_gives_no_basis_and_ranks_nothing_on_guesses(): void
    {
        $this->layer['master_strategy:'.self::A] = new \RuntimeException('x');
        $this->layer['market_research:'.self::B] = new \RuntimeException('x');
        [$a, $b, $d] = $this->simulate()['sites'];
        $this->assertSame(['unreadable', null, null], [$a['status'], $a['basis_ref'], $a['shortage']], 'candidates are ranked with the strategy');
        $this->assertSame(['ok', null], [$b['status'], $b['basis_ref']]);
        $this->assertSame(['market_research'], array_column($b['read_errors'], 'source'));
        $this->assertNotNull($d['basis_ref']);
        $basis = [self::B => 'bas_old', self::D => $d['basis_ref']];
        $again = $this->simulate(['basis' => $basis])['sites'];
        $this->assertNull($again[1]['basis_changed'], 'unread: not known, not "changed"');
        $this->assertFalse($again[2]['basis_changed']);
        $this->assertArrayNotHasKey('basis_changed', $again[0]);
    }

    public function test_incomplete_prepare_still_gives_a_trial_and_the_month_rules_are_those_of_the_real_plan(): void
    {
        $this->status[self::B] = ['strategy_init' => ['state' => 'pending', 'confirmed_version' => null]];
        $res = $this->simulate();
        $this->assertFalse($res['prepare']['ready']);
        $this->assertSame(2, $res['prepare']['ready_site_count']);
        $this->assertFalse($res['sites'][1]['prepare']['ready']);
        $this->assertContains('Master Strategy chưa được xác nhận.', $res['sites'][1]['prepare']['reasons']);
        $this->assertGreaterThan(0, $res['sites'][1]['planned']);
        $this->assertStringContainsString('Prepare chưa hoàn tất (2/3 website)', implode(' ', $res['notes']));

        $this->assertSame('2026-12', app(PlanningSimulationService::class)->simulate($this->owner, self::SITES, [])['month'], 'no month: the current one, as the real plan');
        foreach (['2026-11' => 'đã kết thúc', '2027-08' => 'tối đa 6 tháng', '2027-13' => 'YYYY-MM'] as $month => $text) {
            $this->refused(fn () => app(PlanningSimulationService::class)->simulate($this->owner, self::SITES, ['month' => $month]), $text);
        }
        $this->refused(fn () => $this->simulate(['articles_per_writer' => 0]), 'từ 1 đến');
    }

    public function test_the_share_comes_from_the_input_then_settings_then_the_last_plan(): void
    {
        $res = $this->simulate(['site_weights' => [self::A => 80, self::B => 20]]);
        $this->assertSame('input', $res['weights']['source']);
        $this->assertSame([80.0, 20.0, 0.0], array_column($res['sites'], 'weight'));
        $this->assertSame('no_share', $res['sites'][2]['status']);
        $this->assertContains('low_share', array_column($res['sites'][1]['reasons'], 'code'), 'few articles because of the share, not a fault');
        $this->refused(fn () => $this->simulate(['site_weights' => [self::A => 80]]), 'phải bằng 100%');
        $this->refused(fn () => $this->simulate(['site_ids' => [self::A], 'site_weights' => [self::B => 100]]), 'ngoài lượt lập thử');

        $this->planSession('2027-01', 'approved', ['weights' => [self::A => 60, self::B => 30, self::D => 10]]);
        $res = $this->simulate();
        $this->assertSame(['last_approved_session', [60.0, 30.0, 10.0]], [$res['weights']['source'], array_column($res['sites'], 'weight')]);

        app(PlanningCapacityService::class)->saveOwnerSettings($this->owner, ['projects_per_writer_month' => 0, 'new_percent' => 80, 'rewrite_percent' => 20, 'site_weights' => [self::A => 50, self::B => 25, self::D => 25]], $this->owner);
        $this->assertSame('settings', $this->simulate()['weights']['source']);
        $part = $this->simulate(['site_ids' => [self::D, self::A]]);
        $this->assertSame([self::D, self::A], array_column($part['sites'], 'site_id'), 'the order the caller shows');
        $this->assertEqualsWithDelta(33.33, $part['sites'][0]['weight'], 0.01);

        // A8: one website again after the whole cluster gets the number it had there, not every free place of the writers.
        $whole = array_column($this->simulate()['sites'], null, 'site_id')[self::D];
        $again = $this->unchanged(fn (): array => $this->simulate(['site_ids' => [self::D], 'share_scope' => 'cluster']));
        $this->assertSame([[self::D, 25.0, $whole['target']]], array_map(static fn (array $s): array => [$s['site_id'], $s['weight'], $s['target']], $again['sites']));
        $this->assertSame($whole['target'], array_sum($again['mix']['target']));
        $this->assertStringContainsString('phần chia của các website này trong cả cụm', implode(' ', $again['notes']));
        $this->assertGreaterThan($whole['target'], $this->simulate(['site_ids' => [self::D]])['sites'][0]['target']);
    }

    public function test_an_approved_plan_of_the_month_and_a_single_plan_are_respected_and_explained(): void
    {
        $approved = $this->planSession('2027-02', 'approved', ['weights' => [self::A => 100], 'target' => 9]);
        $single = $this->plan(null, self::A);
        $this->item($single, self::A, 700010, ['phrase' => 'balo laptop loại '.self::A.' số 1']);
        $this->pool[self::A.':new'] = 6;
        $res = $this->simulate(['site_weights' => [self::A => 100]]);
        $this->assertSame(9, $res['capacity']['reserved_by_approved_plan']);
        $this->assertSame(60, $res['capacity']['total'], 'a new plan replaces the approved one, as in the real flow');
        $this->assertStringContainsString('còn 9 bài chưa giao', implode(' ', $res['notes']));
        $a = $res['sites'][0];
        $this->assertGreaterThanOrEqual(1, $a['excluded']['held_by_single_plan']);
        $this->assertSame(['too_few_candidates', 'held_by_other_plan'], array_values(array_intersect(array_column($a['reasons'], 'code'), ['too_few_candidates', 'held_by_other_plan'])));
        $this->assertNotEmpty($approved);
    }

    // ---------------------------------------------------------------- Prepare check

    public function test_prepare_check_tells_missing_unreadable_and_mismatch_apart(): void
    {
        $this->status[self::A] = ['strategy' => ['active_version' => 3]]; // confirmed and audited on version 2, and nothing says who put version 3 in effect
        $this->layer['master_strategy:'.self::A] = ['version' => 3];
        $this->status[self::B] = ['unlocked' => false, 'unlocked_at' => null];
        $this->layer['keyword_foundation:'.self::B] = ['unlocked' => false];
        $this->status[self::D] = ['industry_init' => ['website_direction_confirmed' => false]]; // the gate read nothing
        $this->layer['website_direction:'.self::D] = new \RuntimeException('x');
        $audit = app(PrepareAuditService::class);
        $audit->setFactsProvider(static fn (): array => [['key' => 'biz', 'facts' => [['kind' => 'moq', 'status' => 'pending', 'site_ids' => []], ['kind' => 'warranty', 'status' => 'pending', 'site_ids' => [self::B]]]]]);
        $res = $this->unchanged(fn (): array => $audit->audit($this->owner, self::SITES, []));
        [$a, $b, $d] = $res['sites'];
        $codes = static fn (array $site, string $severity): array => array_values(array_map(static fn (array $i): string => $i['layer'].':'.$i['code'], array_filter($site['issues'], static fn (array $i): bool => $i['severity'] === $severity)));

        $this->assertSame(['ready', 'incomplete', 'unreadable'], array_column($res['sites'], 'state'));
        $this->assertSame([], $codes($a, 'blocking'));
        $this->assertContains('master_strategy:strategy_version_mismatch', $codes($a, 'warning'));
        $this->assertContains('keyword_foundation:foundation_strategy_mismatch', $codes($a, 'warning'));
        $this->assertStringStartsWith('1 dữ kiện', collect($a['issues'])->firstWhere('code', 'facts_pending')['message'], 'the other one is for website B only');
        $this->assertStringStartsWith('2 dữ kiện', collect($b['issues'])->firstWhere('code', 'facts_pending')['message']);
        $this->assertSame(['keyword_foundation:foundation_locked'], $codes($b, 'blocking'));
        $fix = collect($b['issues'])->firstWhere('code', 'foundation_locked')['fix'];
        $this->assertSame(['prepare', 'foundation', self::B], [$fix['view'], $fix['step'], $fix['site_id']]);
        $this->assertContains('website_direction:unreadable', $codes($d, 'warning'));
        $this->assertNotContains('website_direction:website_direction_required', $codes($d, 'blocking'), 'a failed read is never "missing"');
        $this->assertNull($d['basis_ref']);
        $this->assertArrayNotHasKey('data', $a['layers']['master_strategy']);
        $this->assertSame(['total' => 3, 'ready' => 1, 'incomplete' => 1, 'unreadable' => 1], array_diff_key($res['summary'], ['issues' => 1, 'message' => 1]));
        $this->assertSame([self::D], array_column($audit->audit($this->owner, self::SITES, ['site_ids' => [self::D]])['sites'], 'site_id'));
    }

    public function test_a_newer_strategy_asks_for_a_survey_only_when_its_topics_changed(): void
    {
        $audit = app(PrepareAuditService::class);
        $audit->setFactsProvider(static fn (): array => []);
        $next = function (int $site, array $topics): void {
            DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', $site)->update(['status' => 'superseded']);
            $this->strategy($site, 3, 'active', $topics);
            $this->status[$site] = ['strategy' => ['active_version' => 3]]; // confirmed and audited on version 2
        };
        $next(self::A, [['dir_topic01', 'Balo quà tặng', 'a'], ['dir_topic02', 'Túi vải canvas', 'b']]);
        DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', self::A)->where('version', 3)->update(['body' => str_replace('"goal":"a"', '"goal":"a","skill_node_ids":["node-1"]', self::body([['dir_topic01', 'Balo quà tặng', 'a'], ['dir_topic02', 'Túi vải canvas', 'b']]))]);
        $next(self::B, [['dir_topic01', 'Balo quà tặng', 'mục tiêu khác'], ['dir_topic03', 'Balo chào mừng nhân sự', 'c']]);
        [$a, $b] = $this->unchanged(fn (): array => $audit->audit($this->owner, self::SITES, []))['sites'];
        $codes = static fn (array $site): array => array_column($site['issues'], 'message', 'code');

        $this->assertArrayNotHasKey('strategy_version_mismatch', $codes($a), 'the Manager approved version 3 when it came into effect');
        $this->assertArrayNotHasKey('foundation_strategy_mismatch', $codes($a), 'a knowledge group added to a topic asks for no new survey');
        $this->assertArrayNotHasKey('strategy_version_mismatch', $codes($b));
        $this->assertStringContainsString('1 chủ đề mới, 1 chủ đề đổi nội dung, 1 chủ đề không còn dùng', $codes($b)['foundation_strategy_mismatch']);
        $this->assertSame(['ready', 'ready'], [$a['state'], $b['state']], 'never blocks a plan');
    }

    public function test_the_three_reads_on_the_real_services_write_nothing(): void
    {
        // No stand-in: the gate, every Prepare read, the candidate queries and the business facts are the real ones.
        foreach ([PlanningPrepareGate::class, PrepareLayerReader::class, PlanningCandidatePoolService::class] as $class) {
            $this->app->forgetInstance($class);
        }
        $trial = $this->unchanged(fn (): array => $this->simulate());
        $this->assertSame(['short', 'short', 'short'], array_column($trial['sites'], 'status'), 'nothing to write yet, and it was read');
        $this->assertSame([[], [], []], array_column($trial['sites'], 'read_errors'));
        $audit = $this->unchanged(fn (): array => app(PrepareAuditService::class)->audit($this->owner, self::SITES, []));
        $this->assertSame(['incomplete', 'incomplete', 'incomplete'], array_column($audit['sites'], 'state'));
        $this->assertSame(['missing', 'ok'], [$audit['sites'][0]['layers']['industry_context']['status'], $audit['sites'][0]['layers']['master_strategy']['status']]);
        foreach (array_keys(PrepareAuditService::LAYERS) as $layer) {
            foreach (['draft', 'version'] as $kind) {
                $res = $this->unchanged(fn (): array => $this->impact($kind, [], $layer));
                $this->assertSame([], $res['read_errors'], $layer.' '.$kind);
                $this->assertContains($res['impact'], ['none'], $layer.' '.$kind);
            }
        }
    }

    public function test_a_website_outside_the_permission_is_refused_everywhere(): void
    {
        $lost = 990999;
        $this->refused(fn () => $this->simulate(['site_ids' => [self::A, $lost]]), 'ngoài phạm vi');
        $this->refused(fn () => app(PrepareAuditService::class)->audit($this->owner, self::SITES, ['site_ids' => [$lost]]), 'ngoài phạm vi');
        $this->refused(fn () => $this->impact('topic', ['topic_ids' => ['dir_topic01']], 'master_strategy', $lost), 'ngoài phạm vi');
        $this->refused(fn () => app(PlanningSimulationService::class)->simulate($this->owner, [], ['month' => '2027-02']), 'Chưa có website');
    }

    // ---------------------------------------------------------------- impact

    public function test_b1_b5_a_topic_change_touches_only_its_website_and_warns_about_the_rest_of_the_month(): void
    {
        $s = $this->planSession('2027-01', 'approved', ['title' => 'Tháng 1', 'gate' => self::SITES, 'sources' => [self::A => ['ms:'.self::A.':2', 'ms:'.self::A.':2:dir:dir_topic01']]]);
        $a = $this->plan($s['id'], self::A);
        $b = $this->plan($s['id'], self::B);
        $hit = $this->item($a, self::A, 710001, ['phrase' => 'balo quà tặng', 'signals' => ['strategy_match' => ['direction_id' => 'dir_topic01', 'name' => 'Balo quà tặng'], 'strategy_topics' => ['dir_topic01']]]);
        $this->item($a, self::A, 710002, ['phrase' => 'túi vải canvas', 'signals' => ['strategy_match' => ['direction_id' => 'dir_topic02', 'name' => 'Túi vải canvas'], 'strategy_topics' => ['dir_topic02']]]);
        $this->item($b, self::B, 710003, ['phrase' => 'balo quà tặng', 'signals' => ['strategy_match' => ['direction_id' => 'dir_topic01', 'name' => 'Balo quà tặng']]]);
        $only = $this->planSession('2027-02', 'draft', ['gate' => [self::B]]);

        $res = $this->unchanged(fn (): array => $this->impact('topic', ['topic_ids' => ['dir_topic01']]));
        $this->assertSame('affected', $res['impact']);
        $this->assertSame([[$s['ref'], 'certain', [self::A], '2']], array_map(static fn (array $r): array => [$r['session_ref'], $r['certainty'], $r['site_ids'], $r['built_on']], $res['sessions']));
        $this->assertStringNotContainsString($only['ref'], (string) json_encode($res));
        $this->assertSame([[$hit, 'possible']], array_map(static fn (array $r): array => [$r['item_id'], $r['certainty']], $res['items']), 'joined by topic, so possible and not certain');
        $this->assertSame([self::A], array_values(array_unique(array_column($res['items'], 'site_id'))));
        $this->assertSame(1, count($res['plans']));
        $this->assertTrue($res['blocks_handoff']['will_block']);
        $this->assertSame([[$s['ref'], 3, 'certain']], array_map(static fn (array $r): array => [$r['session_ref'], $r['waiting'], $r['certainty']], $res['blocks_handoff']['sessions']), 'the articles of the other website wait too');
        $this->assertContains('replace_or_keep', array_column($res['suggestions'], 'code'));
    }

    public function test_b2_a_planned_keyword_finds_its_item_and_task_and_a_made_up_id_proves_nothing(): void
    {
        $now = now();
        foreach ([[720001, 'balo du lịch cỡ lớn'], [720002, 'túi giữ nhiệt văn phòng']] as [$id, $phrase]) {
            DB::connection(self::SEO)->table('keywords')->insert(['id' => $id, 'phrase' => $phrase, 'created_at' => $now, 'updated_at' => $now]);
        }
        $s = $this->planSession('2027-01', 'approved', ['gate' => self::SITES]);
        $plan = $this->plan($s['id'], self::A);
        $task = $this->task($this->project($this->writers[0], '2027-01'), self::A, 'balo du lịch cỡ lớn', 'writing');
        $planned = $this->item($plan, self::A, 720001, ['phrase' => 'balo du lịch cỡ lớn'], $task);
        $idea = $this->item($this->plan(null, self::A), self::A, 720002, ['source' => 'idea_warehouse', 'phrase' => 'một ý tưởng khác hẳn']);
        $this->item($plan, self::A, 720003, ['phrase' => 'không liên quan']);

        $res = $this->unchanged(fn (): array => $this->impact('keyword', ['keyword_ids' => [720001, 720002]], 'keyword_foundation'));
        $items = array_column($res['items'], 'certainty', 'item_id');
        $this->assertSame([$planned => 'certain', $idea => 'possible'], $items);
        $this->assertSame([[$task, 'writing', 'certain']], array_map(static fn (array $t): array => [$t['task_id'], $t['stage'], $t['certainty']], $res['tasks']));
        $this->assertSame([[$s['ref'], 'certain']], array_map(static fn (array $r): array => [$r['session_ref'], $r['certainty']], $res['sessions']));
        $this->assertSame('possible', $res['blocks_handoff']['certainty'], 'only when the foundation is verified again');
        $this->assertContains('note_for_review', array_column($res['suggestions'], 'code'));
    }

    public function test_b3_a_draft_without_a_change_touches_nothing_and_a_real_one_names_its_topics(): void
    {
        $s = $this->planSession('2027-01', 'draft', ['gate' => self::SITES]);
        $this->item($this->plan($s['id'], self::A), self::A, 730001, ['phrase' => 'balo quà tặng', 'signals' => ['strategy_match' => ['direction_id' => 'dir_topic01', 'name' => 'Balo quà tặng']]]);
        $this->strategy(self::A, 3, 'draft', [['dir_topic01', 'Balo quà tặng', 'a'], ['dir_topic02', 'Túi vải canvas', 'b']]);
        $res = $this->impact('draft');
        $this->assertSame(['none', false, [], []], [$res['impact'], $res['change']['has_change'], $res['sessions'], $res['suggestions']]);
        $this->assertFalse($res['blocks_handoff']['will_block']);
        $this->assertStringStartsWith('Không ảnh hưởng', $res['message']);
        $this->assertSame('none', $this->impact('draft', [], 'master_strategy', self::B)['impact'], 'no draft at all');

        DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', self::A)->where('status', 'draft')->update(['body' => self::body([['dir_topic01', 'Balo quà tặng', 'mục tiêu khác'], ['dir_topic02', 'Túi vải canvas', 'b'], ['dir_topic03', 'Vali kéo', 'c']])]);
        $res = $this->unchanged(fn (): array => $this->impact('draft'));
        $this->assertSame([['id' => 'dir_topic01', 'name' => 'Balo quà tặng', 'change' => 'changed']], $res['change']['topics']);
        $this->assertSame([1, 1], [count($res['sessions']), count($res['items'])]);
        $this->assertFalse($res['blocks_handoff']['will_block'], 'a draft plan has nothing to hand over yet');
        $this->assertContains('reanalyze_draft', array_column($res['suggestions'], 'code'));
    }

    public function test_b4_a_plan_that_records_nothing_is_unknown_and_never_unaffected(): void
    {
        $s = $this->planSession('2027-01', 'approved', []);
        $this->item($this->plan($s['id'], self::A), self::A, 740001, ['phrase' => 'một bài cũ']);
        foreach ([['topic', ['topic_ids' => ['dir_topic01']]], ['version', []]] as [$kind, $more]) {
            $res = $this->impact($kind, $more);
            $this->assertSame('unknown', $res['impact'], $kind);
            $this->assertSame([[$s['ref'], 'unknown']], array_map(static fn (array $r): array => [$r['session_ref'], $r['certainty']], $res['sessions']));
            $this->assertSame(['unknown'], array_values(array_unique(array_column($res['items'], 'certainty'))));
            $this->assertStringContainsString('không xác định', $res['message']);
        }
        // Built on version 1 while version 2 is in effect: certain, and the hand-over is already stopped.
        $old = $this->planSession('2027-02', 'approved', ['gate' => self::SITES, 'sources' => [self::A => ['ms:'.self::A.':1']]]);
        $this->item($this->plan($old['id'], self::A), self::A, 740002, ['phrase' => 'bài tháng 2']);
        $new = $this->planSession('2027-03', 'approved', ['gate' => self::SITES]);
        $res = $this->impact('version');
        $by = array_column($res['sessions'], 'certainty', 'session_ref');
        $this->assertSame('certain', $by[$old['ref']]);
        $this->assertArrayNotHasKey($new['ref'], $by, 'built on what is in effect');
    }

    public function test_an_unreadable_part_makes_the_impact_unknown(): void
    {
        $s = $this->planSession('2027-01', 'approved', ['gate' => self::SITES]);
        $this->layer['website_direction:'.self::A] = new \RuntimeException('x');
        $res = $this->impact('version', [], 'website_direction');
        $this->assertSame('unknown', $res['impact']);
        $this->assertNotEmpty($res['read_errors']);
        $this->assertSame([[$s['ref'], 'unknown']], array_map(static fn (array $r): array => [$r['session_ref'], $r['certainty']], $res['sessions']));
        $facts = $this->impact('version', [], 'business_facts');
        $this->assertSame(['none', [], false], [$facts['impact'], $facts['sessions'], $facts['blocks_handoff']['will_block']]);
        DB::connection(self::SEO)->table('seo_planning_session_revisions')->where('session_id', $s['id'])->update(['agent_proposal' => json_encode(['sites' => [['site_id' => self::A, 'sources' => ['mr:'.self::A.':mrs_1']]]])]);
        $research = $this->impact('version', ['version' => 'mrs_new'], 'market_research');
        $this->assertSame(self::SITES, $research['site_ids'], 'one report for every website of the industry');
        $this->assertSame('certain', $research['sessions'][0]['certainty']);
        $this->assertContains('review_direction', array_column($research['suggestions'], 'code'));
    }

    // ---------------------------------------------------------------- the real plan build (L-25)

    public function test_the_real_plan_build_stops_when_a_website_cannot_be_read_and_can_be_tried_again(): void
    {
        $s = $this->planSession('2027-01', 'draft', ['gate' => self::SITES, 'weights' => [self::A => 50, self::B => 50], 'target' => 6, 'workflow' => true]);
        $this->pool[self::B.':new'] = new \RuntimeException('connection lost');
        $auto = fn (): PlanningAutomationService => app(PlanningAutomationService::class);
        $auto()->advance($this->owner, self::SITES, $s['ref'], $this->owner);
        $failed = $this->step($s['id']);
        $this->assertSame('failed', $failed['status'], (string) ($failed['message'] ?? ''));
        $this->assertStringContainsString('Chưa đọc được từ khóa của website lane-b.test', $failed['message']);
        $this->assertStringNotContainsString('Thiếu', $failed['message']);
        $this->assertSame(0, DB::connection(self::SEO)->table('seo_content_plans')->where('planning_session_id', $s['id'])->count(), 'nothing written');

        unset($this->pool[self::B.':new']);
        $auto()->retryStep($this->owner, self::SITES, $s['ref'], $this->owner);
        $done = $this->step($s['id']);
        $this->assertSame('done', $done['status'], (string) $done['message']);
        $this->assertSame(6, DB::connection(self::SEO)->table('seo_content_plan_items as i')->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')->where('p.planning_session_id', $s['id'])->count());
    }

    public function test_a_rebuild_that_cannot_read_leaves_the_previous_child_plans_in_place(): void
    {
        $s = $this->planSession('2027-01', 'draft', ['gate' => self::SITES, 'weights' => [self::A => 50, self::B => 50], 'target' => 6, 'workflow' => true]);
        $old = $this->plan($s['id'], self::A);
        DB::connection(self::SEO)->table('seo_content_plans')->where('id', $old)->update(['planning_revision' => 0]);
        $this->item($old, self::A, 700001, ['phrase' => 'balo của bản trước']);
        $kept = static fn (): int => DB::connection(self::SEO)->table('seo_content_plan_items')->where('plan_id', $old)->whereNotNull('reservation_key')->count();

        $this->pool[self::B.':new'] = new \RuntimeException('connection lost');
        app(PlanningAutomationService::class)->advance($this->owner, self::SITES, $s['ref'], $this->owner);
        $this->assertSame('failed', $this->step($s['id'])['status']);
        $this->assertSame(1, $kept(), 'the previous plan and its keyword stay until the new one can be built');

        unset($this->pool[self::B.':new']);
        app(PlanningAutomationService::class)->retryStep($this->owner, self::SITES, $s['ref'], $this->owner);
        $this->assertSame('done', $this->step($s['id'])['status']);
        $this->assertSame(0, $kept());
    }

    // ---------------------------------------------------------------- the door the Desktop uses

    /**
     * The three reads and Prepare for Ideas through the real controller with the prohibitions of a Run. A hand-over sent
     * the same way is refused before it reaches Planning. AGENT_RUN_FIXTURE=<file> keeps the answers for the Desktop test.
     */
    public function test_the_reads_pass_the_door_of_the_manager_api_and_a_hand_over_does_not(): void
    {
        // The bindings of the addon itself: the workflows and the effects table have to be found by the controller.
        $fakes = [PlanningPrepareGate::class, PrepareLayerReader::class, PlanningCandidatePoolService::class];
        $kept = array_map(fn (string $c): object => $this->app->make($c), array_combine($fakes, $fakes));
        $this->app->register(\Omnichannel\Addons\ContentProjects\ContentProjectsServiceProvider::class, true);
        array_walk($kept, fn (object $o, string $c) => $this->app->instance($c, $o));
        $this->pool[self::B.':new'] = 2;
        $this->pool[self::D.':new'] = new \RuntimeException('connection lost');
        $this->layer['business_facts:'.self::B] = new \RuntimeException('connection lost');
        $draft = $this->planSession('2027-01', 'draft', ['title' => 'Nháp tháng 1']);
        $this->item($this->plan($draft['id'], self::A), self::A, 700001, ['phrase' => 'balo quà tặng']);

        $out = $this->unchanged(fn (): array => [
            'plan-simulate' => $this->door('plan-simulate', ['month' => '2027-02', 'articles_per_writer' => 30, 'site_ids' => self::SITES]),
            'prepare-audit' => $this->door('prepare-audit', ['site_ids' => self::SITES]),
            'prepare-impact' => $this->door('prepare-impact', ['site_id' => self::A, 'layer' => 'master_strategy', 'change' => ['kind' => 'topic', 'topic_ids' => ['dir_topic01']]]),
        ]);
        foreach ($out as $action => $res) {
            $this->assertSame(200, $res['status'], $action.' '.json_encode($res['body'], JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(['ok', 'short', 'unreadable'], array_column($out['plan-simulate']['body']['sites'], 'status'));
        $this->assertSame('unreadable', array_column($out['prepare-audit']['body']['sites'], 'state', 'site_id')[self::B]);

        $refused = $this->unchanged(fn (): array => $this->door('session-handoff', ['session_ref' => $draft['ref'], 'month' => '2027-01', 'selection' => [], 'batch_hash' => str_repeat('a', 64)]));
        $this->assertSame([409, 'run_constraint'], [$refused['status'], $refused['body']['error']['code']]);
        // A9: the same refusal for every way to hand over or publish, for a caller that skips the checks of the Desktop.
        foreach ([['planning', 'standalone-deploy'], ['seo-audit', 'publish']] as [$workflow, $action]) {
            $res = $this->unchanged(fn (): array => $this->door($action, [], $workflow));
            $this->assertSame([409, 'run_constraint'], [$res['status'], $res['body']['error']['code']], $workflow.'.'.$action);
        }
        $outside = $this->door('plan-simulate', ['month' => '2027-02', 'site_ids' => [self::A, 999]]);
        $this->assertSame(403, $outside['status'], (string) json_encode($outside['body']));

        $file = (string) getenv('AGENT_RUN_FIXTURE');
        if ($file !== '') {
            file_put_contents($file, json_encode(['sites' => array_map(static fn (int $id): array => ['site_id' => $id, 'domain' => [self::A => 'lane-a.test', self::B => 'lane-b.test', self::D => 'lane-d.test'][$id]], self::SITES), 'answers' => array_map(static fn (array $r): array => $r['body'], $out)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }

    /**
     * P17A, design section 11 test 10: the reads open to a run (13, with P11 14) answer the same with the Manager key and with the token of a run on
     * the same websites. On fewer websites they still answer, and nothing of the left-out website comes back.
     */
    public function test_the_reads_of_a_run_answer_the_same_with_the_token_of_a_run(): void
    {
        $fakes = [PlanningPrepareGate::class, PrepareLayerReader::class, PlanningCandidatePoolService::class];
        $kept = array_map(fn (string $c): object => $this->app->make($c), array_combine($fakes, $fakes));
        $this->app->register(\Omnichannel\Addons\ContentProjects\ContentProjectsServiceProvider::class, true);
        array_walk($kept, fn (object $o, string $c) => $this->app->instance($c, $o));
        Config::set(['external_agent.agent_runs.enabled' => true, 'external_agent.agent_runs.max_level' => 0]);
        $key = app(\App\Api\ExternalAgent\ExternalAgentConnectionManager::class)->createDesktopManager('Desk', $this->owner)['raw_key'];
        $call = fn (string $method, string $path, array $input, string $token): \Illuminate\Testing\TestResponse => $this->json($method, '/api/v1/external-agent/manager/'.$path.($method === 'GET' && $input !== [] ? '?'.http_build_query($input) : ''), $method === 'GET' ? [] : $input, ['Authorization' => 'Bearer '.$token]);
        $start = function (string $id, array $sites) use ($call, $key): string {
            $res = $call('POST', 'runs', ['client_run_id' => $id, 'site_ids' => $sites, 'constraints' => ['simulate_only', 'no_assign']], $key);
            $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());

            return $res->json('token');
        };
        // Data of every website, and one plan that covers all three.
        $session = $this->planSession('2027-01', 'draft', ['gate' => self::SITES, 'weights' => [self::A => 40, self::B => 30, self::D => 30], 'target' => 10, 'workflow' => true]);
        foreach (self::SITES as $i => $site) {
            $this->item($this->plan($session['id'], $site), $site, 700001 + $i, ['phrase' => 'balo số '.$i]);
            app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningIdeaBridge::class)->addManual($site, [['seed_text' => 'Idea của '.$site]], $this->owner);
            DB::connection(self::SEO)->table('seo_project_tasks')->where('id', $this->task($this->project($this->writers[0], '2027-01'), $site, 'bài của '.$site))->update(['status' => 'pending']);
        }
        $asks = [
            'planning/prepare-audit' => ['site_ids' => [self::A, self::B]], 'planning/prepare-readiness' => [], 'planning/prepare-impact' => ['site_id' => self::A, 'layer' => 'master_strategy', 'change' => ['kind' => 'topic', 'topic_ids' => ['dir_topic01']]],
            'planning/plan-simulate' => ['month' => '2027-02', 'articles_per_writer' => 30, 'site_ids' => [self::A, self::B]], 'planning/ideas' => [], 'planning/idea-basis' => ['site_id' => self::A], 'planning/session-board' => [], 'planning/settings' => ['month' => '2027-01'],
            'keyword-store/overview' => [], 'keyword-store/site' => ['site_id' => self::A], 'keyword-store/search' => ['page' => 1, 'per_page' => 50], 'foundation/strategy' => ['site_id' => self::A], 'seo-audit/drafts' => ['per_page' => 50], 'generation/queue' => ['site_id' => self::A],
        ];
        $policy = \Omnichannel\Addons\ContentProjects\Services\AgentRun\AgentRunPolicy::READS;
        $this->assertEqualsCanonicalizing(array_keys($policy), array_map(static fn (string $p): string => str_replace('/', '.', $p), array_keys($asks)));
        $same = $start('run_same000001', self::SITES);
        $less = $start('run_less000001', [self::A, self::B]);
        $held = [];
        foreach ($asks as $path => $input) {
            $method = $policy[str_replace('/', '.', $path)];
            $byKey = $call($method, 'workflows/'.$path, $input, $key);
            $this->assertSame(200, $byKey->getStatusCode(), $path.' '.mb_substr((string) $byKey->getContent(), 0, 400));
            $byRun = $call($method, 'workflows/'.$path, $input, $same);
            $this->assertSame(200, $byRun->getStatusCode(), $path.' '.$byRun->getContent());
            $want = $byKey->json();
            if ($path === 'planning/settings') {
                $this->assertSame(array_column($want['capacity']['writers'], 'remaining', 'id'), array_column($byRun->json('capacity.writers'), 'remaining', 'id'));
                $this->assertSame($want['capacity']['team_remaining'], $byRun->json('capacity.team_remaining'));
            } else {
                $this->assertSame($want, $byRun->json(), $path);
            }
            $narrow = $call($method, 'workflows/'.$path, $input, $less);
            if ($narrow->getStatusCode() !== 200) {
                $held[] = $path.' '.$narrow->json('error.code');
            }
            foreach (['lane-d.test', (string) self::D, 'Idea của '.self::D, 'bài của '.self::D] as $secret) {
                $this->assertStringNotContainsString($secret, (string) json_encode($narrow->json(), JSON_UNESCAPED_UNICODE), $path);
            }
        }
        // The month plan is one record for its three websites: half of it cannot be shown, so nothing of it is.
        $this->assertSame(['planning/session-board run_scope'], $held);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function door(string $action, array $input, string $workflow = 'planning'): array
    {
        $connection = (new \App\Models\ExternalAgentConnection)->forceFill([
            'id' => 1, 'name' => 'Desk', 'user_id' => $this->owner, 'account_owner_id' => $this->owner, 'scopes' => [],
            'audience' => \App\Models\ExternalAgentConnection::AUDIENCE_DESKTOP_MANAGER, 'site_mode' => \App\Models\ExternalAgentConnection::SITE_MODE_EXCLUDE,
        ]);
        $request = \Illuminate\Http\Request::create('/api/v1/external-agent/manager/workflows/'.$workflow.'/'.$action, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($input));
        $request->headers->set('X-Agent-Run', 'run_lane00000001');
        $request->headers->set('X-Agent-Constraints', 'simulate_only,no_assign');
        $request->attributes->set(\App\Api\ExternalAgent\Middleware\AuthenticateExternalAgent::REQUEST_CONTEXT_KEY, new \App\Api\ExternalAgent\ExternalAgentContext($connection));
        $res = app(\App\Api\ExternalAgent\ExternalAgentManagerController::class)->workflow($request, $workflow, $action);

        return ['status' => $res->getStatusCode(), 'body' => (array) $res->getData(true)];
    }

    public function test_link_validate_answers_only_for_work_of_this_owner_on_the_websites_of_the_caller(): void
    {
        $project = $this->project($this->writers[0], '2027-01');
        $work = function (int $site, int $owner) use ($project): int {
            $task = $this->task($project, $site, 'bài có link '.(++$this->seq));
            $plan = $this->plan(null, $site);
            $item = $this->item($plan, $site, 800000 + $this->seq, ['phrase' => 'balo'], $task);
            DB::connection(self::SEO)->table('seo_content_plan_items')->where('id', $item)->update(['required_links' => json_encode([['target_url' => 'https://bi-mat.test/'.$site, 'required' => true]])]);
            DB::connection(self::SEO)->table('seo_planning_execution_records')->insert(['owner_user_id' => $owner, 'plan_id' => $plan, 'plan_item_id' => $item, 'task_id' => $task, 'project_id' => $project, 'site_id' => $site, 'kind' => 'new', 'month' => '2027-01', 'created_at' => now(), 'updated_at' => now()]);

            return $task;
        };
        $ask = fn (int $task, array $sites): array => app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow::class)
            ->handle('link-validate', 'GET', ['task_id' => $task], new \App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor($this->owner, 1, $sites, 'manager', $this->owner));
        $mine = $work(self::A, $this->owner);
        $other = $work(self::B, $this->owner);
        $foreign = $work(self::A, $this->owner + 1);

        $ok = $ask($mine, [self::A]);
        $this->assertSame([200, 1, false], [$ok['status'], $ok['body']['required'], $ok['body']['ok']]);
        $this->assertSame(200, $ask($this->task($project, self::A, 'bài không qua Planning'), [self::A])['status'], 'work handed over outside Planning has nothing to check');
        $answers = [];
        foreach (['website ngoài phạm vi' => $other, 'của Owner khác' => $foreign, 'không có' => 999999999] as $case => $task) {
            $r = $ask($task, [self::A]);
            $this->assertSame(422, $r['status'], $case);
            $this->assertStringNotContainsString('bi-mat', (string) json_encode($r));
            $answers[] = $r;
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[1], $answers[2], 'the answer does not tell whether the work exists');
        $this->assertSame(200, $ask($other, [self::A, self::B])['status']);
    }

    // ---------------------------------------------------------------- helpers

    private function simulate(array $input = []): array
    {
        return app(PlanningSimulationService::class)->simulate($this->owner, self::SITES, $input + ['month' => '2027-02', 'articles_per_writer' => 30]);
    }

    private function impact(string $kind, array $more = [], string $layer = 'master_strategy', int $site = self::A): array
    {
        return app(PrepareImpactService::class)->analyze($this->owner, self::SITES, ['site_id' => $site, 'layer' => $layer, 'change' => ['kind' => $kind] + $more]);
    }

    private function refused(callable $call, string $text): void
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($text, $e->getMessage());

            return;
        }
        $this->fail('Must be refused: '.$text);
    }

    /** Runs a read, proves no write statement was sent and no row of the planning tables changed. */
    private function unchanged(callable $read): array
    {
        $state = static function (): array {
            $out = [];
            foreach (self::TABLES as $t) {
                $out[$t] = hash('sha256', (string) DB::connection(self::SEO)->table($t)->orderBy('id')->get()->toJson()).':'.DB::connection(self::SEO)->table($t)->count();
            }

            return $out;
        };
        $before = $state();
        $writes = [];
        $on = true;
        DB::listen(static function ($q) use (&$writes, &$on): void {
            if ($on && preg_match('/^\s*(insert|update|delete|merge|truncate|alter|create|drop)\b/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });
        $result = $read();
        $on = false;
        $this->assertSame([], $writes, 'a read sends no write');
        $this->assertSame($before, $state());

        return $result;
    }

    private function step(int $sessionId): array
    {
        return (array) (json_decode((string) DB::connection(self::SEO)->table('seo_planning_sessions')->where('id', $sessionId)->value('meta'), true)['workflow']['steps']['child_plans'] ?? []);
    }

    /** @param array{title?: string, gate?: list<int>, sources?: array<int, list<string>>, weights?: array<int, int>, target?: int, workflow?: bool} $o @return array{id: int, ref: string} */
    private function planSession(string $month, string $status, array $o): array
    {
        $ref = 'ps_lane_'.(++$this->seq);
        $target = (int) ($o['target'] ?? 0);
        $meta = ['new_percent' => 100, 'rewrite_percent' => 0];
        if (isset($o['gate'])) {
            $gate = app(PlanningPrepareGate::class);
            $meta['prepare_gate'] = $gate->provenance($gate->evaluate($this->owner, $o['gate']));
        }
        if ($o['workflow'] ?? false) {
            $steps = [];
            foreach (array_keys(PlanningAutomationService::STEPS) as $key) {
                $steps[$key] = ['status' => in_array($key, ['child_plans', 'schedule'], true) ? 'pending' : 'done', 'message' => null, 'updated_at' => null];
            }
            $meta['workflow'] = ['version' => 1, 'duration_months' => 1, 'start_date' => $month.'-01', 'timezone' => 'UTC', 'steps' => $steps, 'complete' => false];
        }
        $weights = $o['weights'] ?? [];
        $allocations = [];
        foreach ($weights as $site => $w) {
            $n = intdiv($target * $w, 100);
            $allocations[] = ['site_id' => $site, 'month' => $month, 'weight' => $w, 'target' => $n, 'new' => $n, 'rewrite' => 0];
        }
        $db = DB::connection(self::SEO);
        $id = (int) $db->table('seo_planning_sessions')->insertGetId([
            'session_ref' => $ref, 'owner_user_id' => $this->owner, 'title' => $o['title'] ?? 'Kế hoạch '.$month, 'period_start' => $month, 'period_end' => $month, 'status' => $status, 'current_revision' => 1,
            'approved_at' => $status === 'approved' ? now() : null, 'created_by' => $this->owner, 'meta' => json_encode($meta), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $proposal = ['sites' => array_map(static fn (int $site, array $refs): array => ['site_id' => $site, 'sources' => $refs], array_keys($o['sources'] ?? []), $o['sources'] ?? [])];
        $db->table('seo_planning_session_revisions')->insert(['session_id' => $id, 'revision' => 1, 'status' => $status, 'allocations' => json_encode($allocations), 'capacity_snapshot' => '{}', 'agent_proposal' => json_encode($proposal), 'created_by' => $this->owner, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'ref' => $ref];
    }

    private function plan(?int $session, int $site): int
    {
        return (int) DB::connection(self::SEO)->table('seo_content_plans')->insertGetId([
            'plan_ref' => 'cp_lane_'.(++$this->seq), 'site_id' => $site, 'status' => 'candidates', 'source' => 'planning_v2', 'requested_count' => 1, 'title' => 'Kế hoạch con '.$this->seq, 'owner_user_id' => $this->owner,
            'planning_session_id' => $session, 'planning_revision' => $session !== null ? 1 : null, 'plan_group' => 'new', 'meta' => json_encode(['planning_v2' => true, 'child_plan' => $session !== null, 'site_ids' => [$site]]),
            'created_by' => $this->owner, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function item(int $plan, int $site, int $keyword, array $original, ?int $task = null): int
    {
        return (int) DB::connection(self::SEO)->table('seo_content_plan_items')->insertGetId([
            'plan_id' => $plan, 'site_id' => $site, 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $keyword, 'reservation_key' => $task === null ? $site.':keyword:'.$keyword : null, 'state' => $task === null ? 'candidate' : 'transferred',
            'original' => json_encode($original), 'proposal' => json_encode(['title' => $original['phrase'], 'primary_keyword' => $original['phrase']]), 'task_id' => $task, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function project(int $writer, string $month): int
    {
        return (int) DB::connection(self::SEO)->table('seo_projects')->insertGetId(['name' => 'Lane '.$month, 'user_id' => $writer, 'month' => $month.'-01', 'status' => 'active', 'kind' => 'monthly', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function task(int $project, int $site, string $keyword, string $status = 'pending'): int
    {
        return (int) DB::connection(self::SEO)->table('seo_project_tasks')->insertGetId(['project_id' => $project, 'site_id' => $site, 'type' => 'create', 'source_content' => $keyword, 'keyword' => $keyword, 'title' => $keyword, 'target_date' => '2027-01-15', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param list<array{0: string, 1: string, 2: string}> $topics */
    private static function body(array $topics): string
    {
        return (string) json_encode(['directions' => array_map(static fn (array $t): array => ['id' => $t[0], 'name' => $t[1], 'goal' => $t[2], 'status' => 'active'], $topics)], JSON_UNESCAPED_UNICODE);
    }

    private function strategy(int $site, int $version, string $status, array $topics): void
    {
        DB::connection(self::SEO)->table('seo_master_strategies')->insert(['site_id' => $site, 'version' => $version, 'status' => $status, 'body' => self::body($topics), 'created_by' => $this->owner, 'approved_at' => $status === 'active' ? '2026-12-12 10:00:00' : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fixture(): void
    {
        $user = fn (string $name, string $role, ?int $parent): int => (int) User::query()->create(['name' => $name, 'email' => str_replace(' ', '', strtolower($name)).'-ag02a@test.local', 'password' => 'x', 'role' => $role, 'status' => User::STATUS_NORMAL, 'parent_id' => $parent])->id;
        $this->owner = $user('Lane Owner', User::ROLE_OWNER, null);
        foreach (['lane-a.test' => self::A, 'lane-b.test' => self::B, 'lane-d.test' => self::D] as $domain => $id) {
            DB::connection('mysql')->table('sites')->insert(['id' => $id, 'user_id' => $this->owner, 'domain' => $domain, 'status' => 'active', 'ssl' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->strategy($id, 1, 'superseded', [['dir_topic01', 'Balo quà tặng', 'cũ'], ['dir_topic02', 'Túi vải canvas', 'b']]);
            $this->strategy($id, 2, 'active', [['dir_topic01', 'Balo quà tặng', 'a'], ['dir_topic02', 'Túi vải canvas', 'b']]);
        }
        $roles = app(\App\Core\Permissions\SeoRoleAssignment::class);
        foreach (['Writer One', 'Writer Two', 'Writer Zero'] as $name) {
            $this->writers[] = $id = $user($name, User::ROLE_STAFF, $this->owner);
            $roles->assign(User::query()->findOrFail($id), User::SEO_ROLE_CONTENT_MANAGER);
        }
        app(ContentProjectWriterCapacitySettingsService::class)->setUserOverride($this->writers[2], 0);

        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(fn (int $id): array => array_replace_recursive([
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-15 09:00:00', 'verified_at' => '2026-12-15 09:00:00',
            'run_ref' => 'fr_'.$id, 'legacy_execution' => false, 'requires_reinit' => false, 'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [],
            'strategy' => ['active_version' => 2, 'active_legacy' => false],
            'industry_init' => ['state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true, 'direction_confirmed_at' => '2026-12-10 10:00:00', 'industry_context_key' => 'balo', 'core_revision_id' => 5, 'confirmed_at' => '2026-12-01 10:00:00', 'reasons' => []],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 2, 'confirmed_at' => '2026-12-12 10:00:00', 'audit_strategy_version' => 2],
        ], $this->status[$id] ?? []));
        $this->app->instance(PlanningPrepareGate::class, $gate);

        $this->app->instance(PrepareLayerReader::class, (new PrepareLayerReader)->withSource(function (string $layer, int $id): mixed {
            $value = $this->layer[$layer.':'.$id] ?? match ($layer) {
                'industry_context' => ['industry_context_key' => 'balo', 'core_revision_id' => 5],
                'market_research' => ['available' => true, 'snapshot_ref' => 'mrs_1', 'approved_at' => '2026-12-05'],
                'website_direction' => ['version' => 3, 'confirmed_at' => '2026-12-10 10:00:00'],
                'master_strategy' => app(MasterStrategyService::class)->active($id),
                'keyword_foundation' => ['unlocked' => true, 'run_ref' => 'fr_'.$id, 'verified_at' => '2026-12-15 09:00:00'],
                'business_facts' => ['ref' => 'biz@1', 'key' => 'biz', 'facts' => [['kind' => 'experience', 'status' => 'confirmed']]],
            };

            return $value instanceof \Throwable ? throw $value : $value;
        }));

        $this->app->instance(PlanningCandidatePoolService::class, (new PlanningCandidatePoolService)->withInventory(function (int $id, string $kind): array {
            $n = $this->pool[$id.':'.$kind] ?? 40;
            if ($n instanceof \Throwable) {
                throw $n;
            }
            $rows = [];
            for ($i = 1; $i <= $n; $i++) {
                $object = ($id - 990000) * 1000 + $i + ($kind === 'rewrite' ? 500 : 0);
                $rows[] = $kind === 'rewrite'
                    ? ['ref' => 'article:'.$object, 'object_type' => 'article', 'object_id' => $object, 'title' => 'Bài cũ '.$object, 'seo_score' => 40]
                    : ['ref' => 'keyword:'.$object, 'object_type' => 'keyword', 'object_id' => $object, 'phrase' => 'balo laptop loại '.$id.' số '.$i, 'search_volume' => null];
            }

            return $rows;
        }));
    }
}
