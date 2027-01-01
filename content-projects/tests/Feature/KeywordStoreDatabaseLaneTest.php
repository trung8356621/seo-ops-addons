<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStoreService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * The keyword store on PostgreSQL: every keyword at one stage, the numbers Planning picks from, reasons that last as
 * long as they are true, and nothing written by a read. Every row is rolled back.
 */
#[Group('pgsql')]
final class KeywordStoreDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private int $owner;

    private int $site;

    private int $other;

    /** @var array<string, int> phrase => id */
    private array $kw = [];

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
        Config::set('cache.default', 'array');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        foreach (['mysql', self::SEO] as $c) {
            DB::connection($c)->beginTransaction();
        }
        $core = DB::connection('mysql');
        $at = ['created_at' => now(), 'updated_at' => now()];
        $this->owner = (int) $core->table('users')->insertGetId(['name' => 'Chủ Lane', 'email' => uniqid('kw').'@example.test', 'password' => 'x'] + $at);
        $this->site = (int) $core->table('sites')->insertGetId(['user_id' => $this->owner, 'domain' => 'kw-a.test'] + $at);
        $this->other = (int) $core->table('sites')->insertGetId(['user_id' => $this->owner, 'domain' => 'kw-b.test'] + $at);
        $this->strategy(1, 'Sản xuất túi giữ nhiệt', 'archived');
        $this->strategy(2, 'Sản xuất túi giữ nhiệt', 'active');
        foreach (['túi giữ nhiệt văn phòng' => 'core', 'balo laptop chống sốc' => 'core', 'phối đồ mùa đông' => 'off_strategy', 'vali kéo du lịch' => null, 'túi giữ nhiệt cho bé' => 'core', 'túi giữ nhiệt hai lớp' => 'core', 'áo mưa trẻ em' => 'junk'] as $phrase => $relevance) {
            $this->keyword($phrase, $relevance);
        }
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

    private function strategy(int $version, string $name, string $status, array $groups = ['n_cool'], string $goal = 'Đặt may'): void
    {
        $db = DB::connection(self::SEO);
        if ($status === 'active') {
            $db->table('seo_master_strategies')->where('site_id', $this->site)->update(['status' => 'archived']);
        }
        $db->table('seo_master_strategies')->insert(['site_id' => $this->site, 'version' => $version, 'status' => $status, 'body' => json_encode(['business_profile' => 'Xưởng', 'skill_node_ids' => $groups,
            'directions' => [['id' => 'dir_kwstore1', 'name' => $name, 'goal' => $goal, 'status' => 'active', 'skill_node_ids' => $groups]]], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner, 'approved_by' => $this->owner, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function article(string $title, array $more = []): int
    {
        return (int) DB::connection(self::SEO)->table('articles')->insertGetId($more + ['site_id' => $this->site, 'title' => $title, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function keyword(string $phrase, ?string $relevance): void
    {
        $db = DB::connection(self::SEO);
        $at = ['created_at' => now(), 'updated_at' => now()];
        $id = $this->kw[$phrase] = (int) $db->table('keywords')->insertGetId(['phrase' => $phrase] + $at);
        $db->table('seo_link_maps')->insert(['source_article_id' => $this->article('Trang chứa liên kết '.$id), 'keyword_id' => $id, 'anchor_text' => $phrase] + $at);
        if ($relevance !== null) {
            // "keep": the Agent left the keyword as it was, so no assessment was written. The ledger still knows.
            $db->table('seo_foundation_ledger')->insert(['run_ref' => 'fnd_lane', 'site_id' => $this->site, 'keyword_id' => $id, 'phrase_hash' => SiteFoundationService::phraseHash($phrase), 'state' => 'evaluated', 'evaluated_at' => now(),
                'proposal' => json_encode(['action' => 'keep', 'relevance' => $relevance, 'skill_mapping' => ['skill_node_id' => 'n_cool'], 'classification_policy' => SiteFoundationService::CLASSIFICATION_POLICY])] + $at);
        }
    }

    private function ask(string $action, array $input = []): array
    {
        return app()->make(ContentPlanningWorkflowProvider::class)->handle('keyword-store', $action, 'GET', $input, new ExternalAgentManagerActor($this->owner, 1, [$this->site, $this->other], 'manager', $this->owner));
    }

    /** @return array<string, array{0: string, 1: ?string, 2: string}> phrase => stage, reason, state */
    private function stages(): array
    {
        $this->travel(10)->seconds();
        $out = [];
        foreach ($this->ask('search', ['site_id' => $this->site, 'per_page' => 100])['body']['items'] as $i) {
            $out[$i['phrase']] = [$i['stage'], $i['reason'], $i['state']];
        }

        return $out;
    }

    private function plan(string $phrase, ?array $reason): SeoContentPlan
    {
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_kw_'.uniqid(), 'site_id' => $this->site, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2', 'title' => 'Tháng 1', 'owner_user_id' => $this->owner,
            'plan_group' => 'new', 'requested_count' => 1, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => $this->owner, 'meta' => ['planning_v2' => true]]);
        SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $this->site, 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $this->kw[$phrase],
            'reservation_key' => SeoContentPlanItem::reservationKey($this->site, 'keyword', $this->kw[$phrase]), 'state' => SeoContentPlanItem::STATE_CANDIDATE, 'original' => ['phrase' => $phrase]]);
        $this->assertSame(1, app(ContentPlanService::class)->setExcluded($plan, ['keyword:'.$this->kw[$phrase]], true, null, $reason, $this->owner)['body']['changed']);

        return $plan;
    }

    /** The period is over: the plan gives its reservations back. */
    private function end(SeoContentPlan $plan): void
    {
        SeoContentPlanItem::query()->where('plan_id', $plan->id)->update(['reservation_key' => null]);
    }

    public function test_every_keyword_has_one_stage_and_the_numbers_are_plannings_own(): void
    {
        $first = $this->ask('overview')['body'];
        $this->assertSame([[], [$this->site, $this->other]], [$first['sites'], $first['pending']], 'nothing is worked out while the page opens');
        DB::connection(self::SEO)->enableQueryLog();
        $site = $this->ask('site', ['site_id' => $this->site])['body'];
        $this->assertSame([], array_values(array_filter(array_column(DB::connection(self::SEO)->getQueryLog(), 'query'), static fn (string $q): bool => preg_match('/^\s*(insert|update|delete)/i', $q) === 1)), 'reading writes nothing');

        $this->assertSame(7, $site['counts']['total']);
        $this->assertSame(7, array_sum($site['stages']));
        $pool = app(PlanningCandidatePoolService::class)->pool($this->site, 'new', 'kw-a.test');
        $this->assertSame([$pool['eligible'], $pool['scanned']], [$site['counts']['selectable'], $site['counts']['unwritten']]);
        $this->assertArrayNotHasKey('dropped', $pool, 'Planning keeps no list of thousands in its plan');

        $s = $this->stages();
        $this->assertSame(['priority', null, 'fit'], $s['túi giữ nhiệt văn phòng'], 'kept by the Agent, tied by the name of the topic');
        $this->assertSame(['open', null, 'unknown'], $s['balo laptop chống sốc'], 'the group alone is no fit');
        $this->assertSame(['filtered', 'kf_off_strategy', 'off_strategy'], $s['phối đồ mùa đông']);
        $this->assertSame('kf_junk', $s['áo mưa trẻ em'][1]);
        $this->assertSame('not_surveyed', $s['vali kéo du lịch'][2]);

        $topic = $site['topics'][0];
        $this->assertSame($site['counts']['priority'], $topic['priority']);
        $this->assertSame($topic['priority'], $this->ask('search', ['site_id' => $this->site, 'topic' => 'dir_kwstore1', 'bucket' => 'priority'])['body']['total']);
        foreach ([...$site['topics'], ['id' => 'several'] + $site['without_topic']['several'], ['id' => 'none'] + $site['without_topic']['none']] as $t) {
            foreach (KeywordStoreService::BUCKETS as $bucket) {
                $this->assertSame($t[$bucket], $this->ask('search', ['site_id' => $this->site, 'topic' => $t['id'], 'bucket' => $bucket])['body']['total'], $t['id'].' '.$bucket.': a number opens exactly its keywords');
            }
        }
        $this->assertSame(2, $this->ask('search', ['site_id' => $this->site, 'stage' => 'filtered', 'reason' => 'kf_junk,kf_off_strategy'])['body']['total']);
        $toSurvey = array_filter($s, static fn (array $r): bool => in_array($r[2], ['recheck', 'not_surveyed'], true) && ! in_array($r[0], ['quarantine', 'blocked'], true));
        $this->assertSame(count($toSurvey), $site['counts']['to_survey']);
        $page = $this->ask('search', ['q' => 'tui giu nhiet', 'per_page' => 2])['body'];
        $this->assertSame([3, 2], [$page['total'], count($page['items'])], 'no accents needed, and the total counts what the page leaves out');
        $again = $this->ask('overview')['body'];
        $this->assertNotContains($this->site, $again['pending']);
        $this->assertSame(7, $again['counts']['total']);
        $this->travel(10)->seconds();
        $this->keyword('túi giữ nhiệt mini', 'core');
        $late = $this->ask('overview')['body'];
        $this->assertContains($this->site, $late['pending']);
        $this->assertSame([true, 7], [$late['sites'][0]['stale'], $late['sites'][0]['counts']['total']], 'the last numbers stay on screen, marked as old');
        $this->assertSame(404, $this->ask('show', ['site_id' => $this->site, 'keyword_id' => 2000000000])['status']);
        $this->assertSame(403, app(ContentPlanningWorkflowProvider::class)->handle('keyword-store', 'site', 'GET', ['site_id' => $this->site], new ExternalAgentManagerActor($this->owner, 1, [$this->other], 'manager', $this->owner))['status']);
    }

    public function test_a_reason_lasts_as_long_as_it_is_true(): void
    {
        $period = $this->plan('túi giữ nhiệt văn phòng', null);
        $this->assertSame(['held', 'plan_excluded'], array_slice($this->stages()['túi giữ nhiệt văn phòng'], 0, 2));
        $this->end($period);
        $this->assertSame('priority', $this->stages()['túi giữ nhiệt văn phòng'][0], 'not for this period: back in the store');

        $article = $this->article('Hướng dẫn chọn hộp cơm giữ ấm');
        $this->end($this->plan('túi giữ nhiệt cho bé', ['code' => 'duplicate', 'article_id' => $article]));
        $this->assertSame(['filtered', 'plan_duplicate'], array_slice($this->stages()['túi giữ nhiệt cho bé'], 0, 2));
        DB::connection(self::SEO)->table('articles')->where('id', $article)->update(['title' => 'Bài đã đổi chủ đề', 'updated_at' => now()]);
        $this->assertNotSame('plan_duplicate', $this->stages()['túi giữ nhiệt cho bé'][1], 'the article is about something else now');

        $this->end($this->plan('balo laptop chống sốc', ['code' => 'off_strategy']));
        $this->assertSame('plan_off_strategy', $this->stages()['balo laptop chống sốc'][1]);
        $this->strategy(3, 'Sản xuất túi giữ nhiệt', 'active', ['n_cool', 'n_more']);
        $this->assertSame('plan_off_strategy', $this->stages()['balo laptop chống sốc'][1], 'groups alone change nothing');
        $this->strategy(4, 'Sản xuất túi giữ nhiệt', 'active', ['n_cool'], 'Mục tiêu khác');
        $this->assertNotSame('plan_off_strategy', $this->stages()['balo laptop chống sốc'][1], 'the topic of its group changed');

        $blocked = $this->plan('vali kéo du lịch', ['code' => 'block', 'note' => 'Không làm vali']);
        $this->assertSame('blocked', $this->stages()['vali kéo du lịch'][0]);
        $this->assertSame(SeoContentQuarantine::SOURCE_MANAGER_BLOCK, SeoContentQuarantine::query()->where('site_id', $this->site)->where('object_id', $this->kw['vali kéo du lịch'])->value('source'));
        $show = $this->ask('show', ['site_id' => $this->site, 'keyword_id' => $this->kw['vali kéo du lịch']])['body'];
        $this->assertSame(['Không làm vali', 'block', 'manager'], [$show['quarantine']['reason'], $show['plans'][0]['decisions'][0]['code'], $show['plans'][0]['decisions'][0]['by']]);
        $this->assertFalse($show['plans'][0]['agent_skipped'], 'left out by a person, not by the Agent');
        $this->assertSame(422, app(ContentPlanService::class)->setExcluded($blocked->fresh(), ['keyword:1'], true, null, ['code' => 'nope'])['status']);
    }
}
