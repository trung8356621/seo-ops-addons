<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Content Ideas of a plan that covers several websites, on real engines (PostgreSQL = production, MySQL = local):
 * Ideas, exclusion and approval touch only the website asked for, a regenerated Idea needs a new approval, and an
 * excluded item is never approved. Lane databases are *_test (TestDatabaseGuard); every row is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class ContentPlanIdeasDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection(self::SEO)->getDriverName());
        DB::connection(self::SEO)->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            while (DB::connection(self::SEO)->transactionLevel() > 0) {
                DB::connection(self::SEO)->rollBack();
            }
        }
        parent::tearDown();
    }

    public function test_ideas_and_approval_stay_on_one_website_and_regeneration_needs_a_new_approval(): void
    {
        [$a, $b, $owner] = [990501, 990502, 990777];
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $a, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2',
            'title' => 'Lane', 'owner_user_id' => $owner, 'plan_group' => 'new', 'requested_count' => 3, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => $owner, 'meta' => ['planning_v2' => true]]);
        foreach ([[$a, 72], [$b, 71], [$a, 73]] as [$site, $kw]) {
            SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $site, 'kind' => 'new', 'object_type' => 'keyword', 'object_id' => $kw,
                'reservation_key' => SeoContentPlanItem::reservationKey($site, 'keyword', $kw), 'state' => SeoContentPlanItem::STATE_CANDIDATE, 'original' => ['phrase' => 'balo laptop '.$kw]]);
        }
        $ideas = app(ContentPlanService::class);
        $plans = app(PlanningContentService::class);
        $row = static fn (int $site, int $kw): SeoContentPlanItem => SeoContentPlanItem::query()->where('plan_id', $plan->id)->where('site_id', $site)->where('object_id', $kw)->firstOrFail();

        $r = $ideas->saveIdeas($plan->fresh(), [['ref' => 'keyword:71', 'title' => 'Idea của website B']], false, [], $b);
        $this->assertSame(1, $r['body']['updated']);
        $this->assertSame([SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA], [$row($a, 72)->state, $row($b, 71)->state]);
        $this->assertSame(207, $ideas->saveIdeas($plan->fresh(), [['ref' => 'keyword:72', 'title' => 'x']], false, [], $b)['status'], 'an item of another website is unknown');
        try {
            $plans->approveBulk($owner, (string) $plan->plan_ref, [$a, $b], ['keyword:71', 'keyword:72'], $owner, $b);
            $this->fail('An item of another website refuses the whole call.');
        } catch (\InvalidArgumentException) {
            $this->assertNull($row($b, 71)->approved_at);
        }

        $done = $plans->approveBulk($owner, (string) $plan->plan_ref, [$a, $b], ['keyword:71'], $owner, $b);
        $this->assertSame([1, []], [$done['approved'], $done['skipped']]);
        $this->assertNotNull($row($b, 71)->approved_at);
        $this->assertNull($row($a, 72)->approved_at);

        $ideas->saveIdeas($plan->fresh(), [['ref' => 'keyword:71', 'title' => 'Idea mới']], true, [], $b);
        $this->assertNull($row($b, 71)->approved_at, 'a regenerated Idea was not seen by the Owner yet');
        $this->assertSame(1, (int) $row($b, 71)->regen_count);

        $plans->approveBulk($owner, (string) $plan->plan_ref, [$a, $b], ['keyword:71'], $owner, $b);
        $ideas->setExcluded($plan->fresh(), ['keyword:71'], true, $b);
        $this->assertNull($row($b, 71)->approved_at);
        $done = $plans->approveBulk($owner, (string) $plan->plan_ref, [$a, $b], ['keyword:71'], $owner, $b);
        $this->assertSame([0, 'keyword:71'], [$done['approved'], $done['skipped'][0]['ref']]);
        $this->assertSame(SeoContentPlanItem::STATE_EXCLUDED, $row($b, 71)->state);

        $shown = $plans->detail($owner, (string) $plan->plan_ref, [$a, $b]);
        $this->assertSame([$a, $b, $a], array_column($shown['items'], 'site_id'));
        $this->assertSame(['balo laptop', 'balo laptop', 'balo laptop'], array_column($shown['items'], 'cluster'));

        $plan->fresh()->forceFill(['status' => SeoContentPlan::STATUS_CANCELLED])->save();
        $done = $plans->approveBulk($owner, (string) $plan->plan_ref, [$a, $b], ['keyword:72'], $owner);
        $this->assertSame(0, $done['approved'], 'a cancelled plan is read only');
    }
}
