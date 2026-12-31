<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\TopicSwapChecks;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAgentContextService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Topics that exchange websites, on the production engine: all websites or none, a changed strategy refuses the whole
 * request, and nothing but the strategy revisions is written. Every row is rolled back.
 */
#[Group('pgsql')]
final class StrategySwapDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    /** @var array<string, int> */
    private array $site = [];

    private int $owner;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $env = static fn (string $k, string $d = ''): string => (string) (getenv('PG_LANE_'.$k) ?: $d);
        $base = ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable'];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.default', 'mysql');
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        foreach (['mysql', self::SEO] as $c) {
            DB::connection($c)->beginTransaction();
        }
        $core = DB::connection('mysql');
        $at = ['created_at' => now(), 'updated_at' => now()];
        $this->owner = (int) $core->table('users')->insertGetId(['name' => 'Chủ Lane', 'email' => uniqid('swap').'@example.test', 'password' => 'x'] + $at);
        $directions = [
            'a' => 'Phụ trách balo quà tặng doanh nghiệp. Không viết về túi canvas.',
            'b' => 'Phụ trách túi canvas và vải canvas, túi vải không dệt cho hội nghị.',
            'c' => 'Phụ trách balo học sinh.',
        ];
        foreach ($directions as $k => $text) {
            $this->site[$k] = (int) $core->table('sites')->insertGetId(['user_id' => $this->owner, 'domain' => "{$k}-lane.test"] + $at);
            DB::connection(self::SEO)->table('seo_site_foundations')->insert(['site_id' => $this->site[$k], 'state' => 'ready', 'industry_context_key' => 'lane-bags', 'group_direction' => $text, 'group_direction_confirmed_at' => now()] + $at);
        }
        $this->strategy('a', [$this->topic('a1', 'Balo quà tặng cuối năm', ['n1']), $this->topic('a2', 'Túi canvas in logo', ['n2', 'n9']), $this->topic('a3', 'Balo cũ', ['n1'], 'paused')], ['n1', 'n2', 'n9'], 70);
        $this->strategy('b', [$this->topic('b1', 'Túi canvas dày mỏng', ['n2']), $this->topic('b2', 'Quà tặng hội nghị', ['n3'])], ['n2', 'n3']);
        $this->strategy('c', [$this->topic('c1', 'Balo học sinh tiểu học', ['n4']), $this->topic('c2', 'Bảo quản balo học sinh', ['n4'])], []);
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1') {
            foreach (['mysql', self::SEO] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    private function topic(string $id, string $name, array $nodes, string $status = 'active'): array
    {
        return ['id' => 'dir_swaptest'.$id, 'name' => $name, 'goal' => 'Mục tiêu '.$name, 'status' => $status, 'origin' => 'generated', 'created_in' => 1, 'skill_node_ids' => $nodes, 'content_ideas' => ['Một ví dụ'], 'keywords_hint' => []];
    }

    private function strategy(string $k, array $directions, array $nodes, ?int $ratio = null, int $version = 1, string $status = 'active', string $source = 'strategy_orientation_confirm'): void
    {
        DB::connection(self::SEO)->table('seo_master_strategies')->insert(['site_id' => $this->site[$k], 'version' => $version, 'status' => $status, 'new_article_ratio' => $ratio,
            'body' => json_encode(['business_profile' => 'Xưởng may', 'goals' => 'GEO', 'skill_node_ids' => $nodes, 'directions' => $directions], JSON_UNESCAPED_UNICODE),
            'provenance' => json_encode(['source' => $source]), 'created_by' => $this->owner, 'approved_by' => $this->owner, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{site_a: int, topic_a: string, site_b: int, topic_b: string} */
    private function pair(string $a, string $topicA, string $b, string $topicB): array
    {
        return ['site_a' => $this->site[$a], 'topic_a' => 'dir_swaptest'.$topicA, 'site_b' => $this->site[$b], 'topic_b' => 'dir_swaptest'.$topicB];
    }

    private function send(string $action, array $swaps, array $versions = ['a' => 1, 'b' => 1, 'c' => 1], ?array $scope = null): array
    {
        $input = ['swaps' => $swaps, 'versions' => array_map(fn (string $k, int $v): array => ['site_id' => $this->site[$k], 'version' => $v], array_keys($versions), $versions)];

        return app(ContentPlanningWorkflowProvider::class)->handle('foundation', $action, 'POST', $input, new ExternalAgentManagerActor($this->owner, 1, $scope ?? array_values($this->site), 'manager', $this->owner));
    }

    /** Topics of the active revision, in order: "a1 b2 (a3)" with the paused ones in brackets. */
    private function topics(string $k): string
    {
        return implode(' ', array_map(static fn (array $d): string => $d['status'] === 'active' ? substr($d['id'], 12) : '('.substr($d['id'], 12).')', app(MasterStrategyService::class)->active($this->site[$k])['body']['directions']));
    }

    private function versions(): array
    {
        return array_map(fn (int $id): array => DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', $id)->orderBy('version')->pluck('status', 'version')->all(), $this->site);
    }

    /** A fingerprint of every row of every table except the strategy revisions. */
    private function everythingElse(): array
    {
        $out = [];
        foreach (['mysql', self::SEO] as $c) {
            foreach (DB::connection($c)->select("select table_name as t from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE' order by 1") as $row) {
                if ($row->t !== 'seo_master_strategies') {
                    $out[$c.'.'.$row->t] = DB::connection($c)->selectOne("select count(*) || ':' || md5(coalesce(string_agg(x::text, '|' order by x::text), '')) as h from \"{$row->t}\" x")->h;
                }
            }
        }

        return $out;
    }

    public function test_topics_change_places_in_one_go_and_nothing_else_is_written(): void
    {
        $db = DB::connection(self::SEO);
        $at = ['created_at' => now(), 'updated_at' => now()];
        // Work already handed over for the topic that leaves, and the keyword links the Keyword Foundation made.
        $project = $db->table('seo_projects')->insertGetId(['site_id' => $this->site['a'], 'user_id' => $this->owner, 'name' => 'Tháng 1', 'status' => 'pending', 'month' => '2027-01-01'] + $at);
        $article = $db->table('articles')->insertGetId(['site_id' => $this->site['a'], 'user_id' => $this->owner, 'title' => 'Túi canvas in logo giá xưởng', 'slug' => 'tui-canvas', 'status' => 'draft', 'body' => '<p>Bài</p>'] + $at);
        $db->table('seo_project_tasks')->insert(['project_id' => $project, 'site_id' => $this->site['a'], 'type' => 'create', 'post_type' => 'post', 'status' => 'completed', 'title' => 'Bài', 'keyword' => 'túi canvas', 'source_content' => 'túi canvas', 'article_id' => $article, 'target_date' => '2027-01-05'] + $at);
        $db->table('seo_object_assessments')->insert(['site_id' => $this->site['a'], 'object_type' => 'keyword', 'object_id' => 770001, 'field' => 'strategy_directions', 'value' => json_encode(['dir_swaptesta2']), 'source' => 'native_manager_plan'] + $at);
        $else = $this->everythingElse();
        self::assertGreaterThan(50, count($else));
        $old = array_map(fn (int $id): array => (array) $db->table('seo_master_strategies')->where('site_id', $id)->first(), $this->site);

        $swaps = [$this->pair('a', 'a2', 'b', 'b2'), $this->pair('a', 'a1', 'c', 'c2')];
        $preview = $this->send('strategy-swap-preview', $swaps);
        self::assertSame(200, $preview['status'], json_encode($preview['body']));
        self::assertSame(['a' => [1 => 'active'], 'b' => [1 => 'active'], 'c' => [1 => 'active']], $this->versions(), 'the check writes nothing');

        $r = $this->send('strategy-swap', $swaps);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(['c2 b2 (a3)', 'b1 a2', 'c1 a1'], [$this->topics('a'), $this->topics('b'), $this->topics('c')], 'each topic takes the place of the other; nothing copied or dropped');
        self::assertSame(array_fill_keys(['a', 'b', 'c'], [1 => 'superseded', 2 => 'active']), $this->versions());
        self::assertSame($else, $this->everythingElse(), 'articles, Content Projects, keywords and every other table are the same rows');

        // The content of a topic travels with it; the website keeps its own settings and its groups follow its topics.
        $s = app(MasterStrategyService::class);
        [$a, $b, $c] = [$s->active($this->site['a']), $s->active($this->site['b']), $s->active($this->site['c'])];
        self::assertSame(['Mục tiêu Túi canvas in logo', 'generated', 2], [$b['body']['directions'][1]['goal'], $b['body']['directions'][1]['origin'], $b['body']['directions'][1]['created_in']]);
        self::assertSame([70, 'Xưởng may', 'GEO'], [$a['new_article_ratio'], $a['body']['business_profile'], $a['body']['goals']]);
        self::assertEqualsCanonicalizing(['n1', 'n3', 'n4'], $a['body']['skill_node_ids'], 'n1 stays because of the paused topic; n2 and n9 left');
        self::assertEqualsCanonicalizing(['n2', 'n9'], $b['body']['skill_node_ids']);
        self::assertSame([], $c['body']['skill_node_ids'], 'a website without a limit keeps none');
        self::assertSame(['topic_swap', $r['body']['ref'], $r['body']['ref']], [$a['provenance']['source'], $a['provenance']['swap']['ref'], $c['provenance']['swap']['ref']]);
        self::assertStringContainsString('nhận “Bảo quản balo học sinh”, “Quà tặng hội nghị”', $a['change_note']);
        // The earlier revision is the same row, except for its status.
        foreach ($this->site as $k => $id) {
            $row = (array) $db->table('seo_master_strategies')->where('site_id', $id)->where('version', 1)->first();
            self::assertSame(array_diff_key($old[$k], array_flip(['status', 'updated_at'])), array_diff_key($row, array_flip(['status', 'updated_at'])));
        }
        // The next Planning reads the new strategy.
        $next = json_encode(app(PlanningAgentContextService::class)->cluster($this->owner, [$this->site['b']]), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('dir_swaptesta2', $next);
        self::assertStringNotContainsString('dir_swaptestb2', $next);
    }

    public function test_when_one_website_cannot_be_saved_none_is(): void
    {
        $db = DB::connection(self::SEO);
        // The database itself refuses the second (last written) website, after the first one was written.
        $last = max($this->site['a'], $this->site['b']);
        $db->statement("alter table seo_master_strategies add constraint swap_lane_refuse check (site_id <> {$last} or version < 2) not valid");
        $before = $db->table('seo_master_strategies')->orderBy('id')->get()->toArray();
        $error = null;
        try {
            app(MasterStrategyService::class)->swapTopics([$this->pair('a', 'a2', 'b', 'b2')], [$this->site['a'] => 1, $this->site['b'] => 1], $this->owner);
        } catch (\Illuminate\Database\QueryException $e) {
            $error = $e->getMessage();
        }
        self::assertStringContainsString('swap_lane_refuse', (string) $error);
        self::assertStringContainsString('insert into', (string) $error);
        self::assertEquals($before, $db->table('seo_master_strategies')->orderBy('id')->get()->toArray(), 'the website written first is back as it was');
        self::assertSame(['a1 a2 (a3)', 'b1 b2'], [$this->topics('a'), $this->topics('b')]);
    }

    public function test_a_strategy_changed_meanwhile_refuses_the_whole_request(): void
    {
        app(MasterStrategyService::class)->setRatio($this->site['c'], 50, $this->owner); // someone else, just now
        $was = $this->versions();
        foreach (['strategy-swap-preview', 'strategy-swap'] as $action) {
            $r = $this->send($action, [$this->pair('a', 'a1', 'b', 'b1'), $this->pair('a', 'a2', 'c', 'c1')]);
            self::assertSame([409, 'strategy_changed'], [$r['status'], $r['body']['error']['code']]);
            self::assertStringContainsString('c-lane.test', $r['body']['error']['message']);
        }
        self::assertSame($was, $this->versions(), 'a and b are not saved either');
        self::assertSame(409, $this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1')], ['a' => 1])['status'], 'a version that was not sent counts as unknown');
    }

    public function test_what_is_refused_before_anything_is_written(): void
    {
        $was = $this->versions();
        $code = fn (array $r): array => [$r['status'], $r['body']['error']['code'] ?? null];
        self::assertSame([403, 'external_agent_site_scope_denied'], $code($this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1')], scope: [$this->site['a']])));
        self::assertSame([422, 'strategy_swap_invalid'], $code($this->send('strategy-swap', [$this->pair('a', 'a1', 'a', 'a2')])));
        self::assertSame([422, 'strategy_swap_invalid'], $code($this->send('strategy-swap', [])));
        self::assertSame([422, 'direction_not_found'], $code($this->send('strategy-swap', [$this->pair('a', 'a3', 'b', 'b1')])), 'a paused topic is not in use');
        self::assertSame([422, 'direction_not_found'], $code($this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1'), $this->pair('a', 'a1', 'b', 'b2')])), 'a1 is no longer on a');
        self::assertSame($was, $this->versions());

        // One name twice on a website: reading the revision would drop one of the two topics.
        $this->strategy('c', [$this->topic('c1', 'Balo học sinh tiểu học', []), $this->topic('c9', 'balo  CŨ', [])], [], null, 2);
        DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', $this->site['c'])->where('version', 1)->update(['status' => 'superseded']);
        self::assertSame([422, 'direction_duplicate'], $code($this->send('strategy-swap', [$this->pair('a', 'a1', 'c', 'c9')], ['a' => 1, 'c' => 2])));

        // An open draft would bring the old topics back when it is approved.
        $this->strategy('b', [$this->topic('b1', 'Vải canvas', ['n2'])], ['n2'], null, 2, 'draft', 'manual');
        self::assertSame([409, 'strategy_swap_draft_open'], $code($this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1')])));
        DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', $this->site['b'])->where('version', 2)->update(['provenance' => json_encode(['source' => 'agent_initialization'])]);
        self::assertSame(200, $this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1')])['status'], 'a draft of the earlier method can never be approved, so it holds nothing up');
    }

    public function test_a_topic_can_move_on_and_come_back(): void
    {
        $r = $this->send('strategy-swap', [$this->pair('a', 'a1', 'b', 'b1'), $this->pair('b', 'a1', 'c', 'c1')]);
        self::assertSame(200, $r['status'], json_encode($r['body']));
        self::assertSame(['b1 a2 (a3)', 'c1 b2', 'a1 c2'], [$this->topics('a'), $this->topics('b'), $this->topics('c')]);

        $same = $this->send('strategy-swap', [$this->pair('a', 'b1', 'b', 'b2'), $this->pair('a', 'b2', 'b', 'b1')], ['a' => 2, 'b' => 2]);
        self::assertSame([200, true, []], [$same['status'], $same['body']['unchanged'], $same['body']['moves']]);
        self::assertSame([1 => 'superseded', 2 => 'active'], $this->versions()['a'], 'exchanged back in the same request: no new revision');

        // Only the websites that end up different get a revision.
        $one = $this->send('strategy-swap', [$this->pair('a', 'b1', 'b', 'b2'), $this->pair('a', 'b2', 'c', 'c2'), $this->pair('c', 'b2', 'a', 'c2'), $this->pair('a', 'b2', 'b', 'b1'), $this->pair('b', 'c1', 'c', 'c2')], ['a' => 2, 'b' => 2, 'c' => 2]);
        self::assertSame([2, 3, 3], [array_key_last($this->versions()['a']), array_key_last($this->versions()['b']), array_key_last($this->versions()['c'])], json_encode($one['body']));
    }

    public function test_a_draft_cannot_put_a_topic_on_two_websites(): void
    {
        $s = app(MasterStrategyService::class);
        $form = $s->active($this->site['a'])['body']; // opened for editing before the exchange
        self::assertSame(200, $this->send('strategy-swap', [$this->pair('a', 'a2', 'b', 'b2')])['status']);
        $draft = $s->saveDraftIfChanged($this->site['a'], ['body' => $form], $this->owner)['draft'];
        try {
            $s->activate($this->site['a'], $draft['version'], $this->owner);
            self::fail('approved');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('STRATEGY_TOPIC_MOVED: chủ đề “Túi canvas in logo” đã được chuyển sang b-lane.test', $e->getMessage());
        }
        // The same draft without it is approved as before.
        $form['directions'] = array_values(array_filter($form['directions'], static fn (array $d): bool => $d['id'] !== 'dir_swaptesta2'));
        $draft = $s->saveDraftIfChanged($this->site['a'], ['body' => $form], $this->owner)['draft'];
        self::assertSame('active', $s->activate($this->site['a'], $draft['version'], $this->owner)['status']);
    }

    public function test_warnings_name_the_direction_and_the_keywords_that_stay(): void
    {
        foreach ([[770001, null], [770002, null], [770003, now()]] as [$id, $superseded]) {
            DB::connection(self::SEO)->table('seo_object_assessments')->insert(['site_id' => $this->site['a'], 'object_type' => 'keyword', 'object_id' => $id, 'field' => 'strategy_directions', 'value' => json_encode(['dir_swaptesta2', 'dir_other']), 'source' => 'native_manager_plan', 'superseded_at' => $superseded, 'created_at' => now(), 'updated_at' => now()]);
        }
        $codes = function (array $swaps): array {
            $r = $this->send('strategy-swap-preview', $swaps);
            self::assertSame(200, $r['status'], json_encode($r['body']));

            return array_map(static fn (array $m): array => array_column($m['warnings'], 'code'), array_column($r['body']['moves'], null, 'topic_id'));
        };
        // a refuses canvas in so many words; b is about canvas and mentions hội nghị; "không dệt" is no refusal.
        $x = $codes([$this->pair('a', 'a2', 'b', 'b1')]);
        self::assertSame(['dir_swaptestb1' => ['direction_refuses'], 'dir_swaptesta2' => ['keywords_stay']], $x);
        $y = $codes([$this->pair('b', 'b2', 'c', 'c1')]);
        self::assertSame(['direction_silent'], $y['dir_swaptestb2'], 'c is about school backpacks');
        self::assertSame(['direction_silent'], $y['dir_swaptestc1']);

        $body = $this->send('strategy-swap-preview', [$this->pair('a', 'a2', 'b', 'b1')])['body'];
        self::assertSame('2 từ khóa đang gắn với chủ đề này ở lại a-lane.test.', $body['moves'][1]['warnings'][0]['message']);
        self::assertSame([[2, 2], [2, 2]], array_map(static fn (array $s): array => [$s['topics_before'], $s['topics_after']], $body['sites']));

        DB::connection(self::SEO)->table('seo_site_foundations')->where('site_id', $this->site['b'])->update(['group_direction_confirmed_at' => null, 'industry_context_key' => 'khac']);
        self::assertSame(['direction_missing', 'keywords_stay', 'other_industry'], $codes([$this->pair('a', 'a2', 'b', 'b1')])['dir_swaptesta2']);

        // Long restrictions also hold the words the website lives on: those refuse nothing, the ones of the others still do.
        $long = 'Không giành mảng túi vải không dệt; không giành duyệt mẫu giáo dục hay vật liệu học đường';
        self::assertTrue(TopicSwapChecks::mentions($long, ['Chuẩn hóa vật liệu và duyệt mẫu']));
        self::assertFalse(TopicSwapChecks::mentions($long, ['Chuẩn hóa vật liệu và duyệt mẫu'], 'Chọn vật liệu | Duyệt mẫu trước khi may'));
        self::assertTrue(TopicSwapChecks::mentions($long, ['Vật liệu túi vải không dệt'], 'Chọn vật liệu | Duyệt mẫu trước khi may'));

        self::assertTrue(TopicSwapChecks::mentions('Túi vải không dệt cho siêu thị', ['Túi vải không dệt in logo']));
        self::assertFalse(TopicSwapChecks::mentions('Xưởng may balo theo yêu cầu', ['May balo laptop']), 'general words are no match');
        self::assertTrue(TopicSwapChecks::mentions('Kể đúng quy trình của xưởng', ['Quy trình may balo theo yêu cầu']), 'a name of general words only is compared as it is');
    }
}
