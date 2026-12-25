<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ListSeoProjects;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectTypeCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBusRegistrar;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectCompactSuccessPlanner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectExecutionPackingService;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningStandaloneService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * project_type (monthly / standalone) on real engines: default and backfill of the migration, hand-over by plan source,
 * a type change that moves no work, and single plans compared with the overview plan. Every row is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class ProjectTypeDatabaseLaneTest extends TestCase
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
        DB::connection('mysql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    private function site(string $domain): int
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function plan(int $site, ?int $session, string $status = SeoContentPlan::STATUS_IDEAS): SeoContentPlan
    {
        return SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $site, 'status' => $status, 'source' => 'planning_v2', 'title' => $session ? 'Child' : 'Lẻ', 'plan_group' => 'new',
            'requested_count' => 1, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => 1, 'owner_user_id' => 1, 'planning_session_id' => $session, 'meta' => $session ? ['child_plan' => true] : []]);
    }

    /** Hands one item over the way confirm() does. */
    private function handOver(SeoContentPlan $plan, int $staff, int $site, int $keyword): SeoProjectTask
    {
        $this->item($plan, $site, 'keyword', $keyword);
        $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => (int) $i->object_id === $keyword);
        $svc = app(PlanningExecutionService::class);
        $project = (new \ReflectionMethod($svc, 'openExecutionProject'))->invoke($svc, $staff, now()->format('Y-m'), 1, 1, PlanningContentService::projectType($plan));
        (new \ReflectionMethod($svc, 'assignItem'))->invoke($svc, $plan->fresh(), $project, ['item_id' => $item->id], now()->format('Y-m'), 1, 'h');

        return SeoProjectTask::query()->findOrFail($item->fresh()->task_id);
    }

    private function staff(int $site): int
    {
        return (int) DB::connection('mysql')->table('sites')->where('id', $site)->value('user_id');
    }

    public function test_hand_over_sets_the_type_and_never_mixes_two_sources(): void
    {
        $a = $this->site('lane-a.test');
        $staff = $this->staff($a);
        // A project that existed before: unknown source, so standalone; single plans keep filling it.
        $old = SeoProject::query()->create(['user_id' => $staff, 'site_id' => null, 'name' => 'Cũ', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d'), 'meta' => ['planning_source' => 'planning_v2']]);
        $this->assertSame('standalone', $old->fresh()->project_type);

        $overview = $this->plan($a, 5);
        $single = $this->plan($a, null);
        $m1 = $this->handOver($overview, $staff, $a, 101);
        $s1 = $this->handOver($single, $staff, $a, 102);
        $m2 = $this->handOver($overview, $staff, $a, 103);
        $this->assertSame((int) $m1->project_id, (int) $m2->project_id);
        $this->assertNotSame((int) $m1->project_id, (int) $s1->project_id);
        $this->assertSame(['monthly', 'standalone'], [SeoProject::query()->find($m1->project_id)->project_type, SeoProject::query()->find($s1->project_id)->project_type]);
    }

    public function test_migration_backfills_only_projects_fully_from_the_overview_plan(): void
    {
        if (DB::connection(self::SEO)->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('MySQL commits on DDL: the round trip runs on PostgreSQL only.');
        }
        $a = $this->site('lane-a.test');
        $staff = $this->staff($a);
        $overview = $this->plan($a, 5);
        $monthly = (int) $this->handOver($overview, $staff, $a, 111)->project_id;
        $single = (int) $this->handOver($this->plan($a, null), $staff, $a, 112)->project_id;
        $mixedTask = $this->handOver($overview, $staff, $a, 113);
        $mixed = SeoProject::query()->create(['user_id' => $staff, 'name' => 'Trộn', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $mixedTask->forceFill(['project_id' => $mixed->id])->save();
        DB::connection(self::SEO)->table('seo_planning_execution_records')->where('task_id', $mixedTask->id)->update(['project_id' => $mixed->id]);
        SeoProjectTask::query()->create(['project_id' => $mixed->id, 'site_id' => $a, 'type' => 'create', 'status' => 'pending', 'source_content' => 'x', 'keyword' => 'tay', 'target_date' => now()->toDateString(), 'source_key' => hash('sha256', uniqid())]);
        $tasks = SeoProjectTask::query()->orderBy('id')->get()->toArray();

        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_24_170000_add_project_type_to_seo_projects_table.php';
        $migration->down();
        $this->assertFalse(DB::connection(self::SEO)->getSchemaBuilder()->hasColumn('seo_projects', 'project_type'));
        $migration->up();
        $migration->up();
        $types = SeoProject::query()->whereIn('id', [$monthly, $single, $mixed->id])->pluck('project_type', 'id')->all();
        $this->assertSame(['monthly', 'standalone', 'standalone'], [$types[$monthly], $types[$single], $types[$mixed->id]]);
        $this->assertSame($tasks, SeoProjectTask::query()->orderBy('id')->get()->toArray(), 'no task is touched');
    }

    public function test_web_list_filters_by_plan_source(): void
    {
        $a = $this->site('lane-a.test');
        $staff = $this->staff($a);
        $monthly = (int) $this->handOver($this->plan($a, 5), $staff, $a, 141)->project_id;
        $single = (int) $this->handOver($this->plan($a, null), $staff, $a, 142)->project_id;
        $this->contentManager($staff);
        $list = static function (mixed $type): array {
            $page = new ListSeoProjects;
            $page->planningMonth = now()->format('Y-m');
            $page->projectType = 'all';
            $page->planType = $type;

            return (new \ReflectionMethod($page, 'getTableQuery'))->invoke($page)->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
        };
        $this->assertSame([$monthly, $single], $list('all'));
        $this->assertSame([$monthly], $list('monthly'));
        $this->assertSame([$single], $list('standalone'));
        $this->assertSame('all', ListSeoProjects::normalizePlanType(['x']));
    }

    public function test_plan_source_and_archive_bucket_are_independent(): void
    {
        $staff = $this->staff($this->site('lane-a.test'));
        $id = [];
        foreach (['monthly', 'standalone'] as $type) {
            foreach (['project' => null, 'archived' => now()] as $bucket => $at) {
                $id[$type][$bucket] = (int) SeoProject::query()->create(['user_id' => $staff, 'name' => $type.$bucket, 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d'), 'project_type' => $type, 'archived_at' => $at])->id;
            }
        }
        $this->contentManager($staff);
        foreach (['all' => ['project', 'archived'], 'project' => ['project'], 'archived' => ['archived']] as $bucket => $buckets) {
            foreach (['all' => ['monthly', 'standalone'], 'monthly' => ['monthly'], 'standalone' => ['standalone']] as $type => $types) {
                $page = new ListSeoProjects;
                $page->planningMonth = now()->format('Y-m');
                $page->projectType = $bucket;
                $page->planType = $type;
                $got = (new \ReflectionMethod($page, 'getTableQuery'))->invoke($page)->pluck('id')->map(static fn ($v): int => (int) $v)->sort()->values()->all();
                $want = [];
                foreach ($types as $t) {
                    foreach ($buckets as $b) {
                        $want[] = $id[$t][$b];
                    }
                }
                sort($want);
                $this->assertSame($want, $got, $bucket.' x '.$type);
            }
        }
        $project = SeoProject::query()->findOrFail($id['monthly']['project']);
        $project->forceFill(['archived_at' => now()])->save();
        $project->forceFill(['archived_at' => null])->save();
        $this->assertSame('monthly', $project->fresh()->project_type);
    }

    public function test_type_change_moves_no_work_and_counts_capacity_once(): void
    {
        $a = $this->site('lane-a.test');
        $staff = $this->staff($a);
        $task = $this->handOver($this->plan($a, null), $staff, $a, 121);
        $this->handOver($this->plan($a, 5), $staff, $a, 122);
        $used = static fn (): array => app(ContentProjectWriterMonthlyCapacityService::class)->itemBreakdownByUserId([$staff], now()->format('Y-m'))[$staff];
        $before = [$used(), $task->fresh()->toArray(), SeoProject::query()->find($task->project_id)->makeHidden(['project_type', 'updated_at'])->toArray()];
        $this->assertSame(2, $before[0]['total']);
        $bus = app(ContentProjectCommandBus::class);
        app(ContentProjectCommandBusRegistrar::class)->register($bus);
        $change = static fn (string $type) => $bus->dispatch(new ChangeContentProjectTypeCommand((int) $task->project_id, $type), ActorContext::user((int) auth()->id(), null));

        $this->contentManager($staff);
        $this->assertTrue($change('monthly')->success);
        $this->assertSame('monthly', SeoProject::query()->find($task->project_id)->project_type);
        $this->assertSame($before, [$used(), $task->fresh()->toArray(), SeoProject::query()->find($task->project_id)->makeHidden(['project_type', 'updated_at'])->toArray()]);
        $this->assertFalse($change('page')->success);

        // Somebody else's project stays closed for a Content Manager.
        $this->contentManager($this->staff($this->site('lane-b.test')));
        $this->assertFalse($change('standalone')->success);
        $this->assertSame('monthly', SeoProject::query()->find($task->project_id)->project_type);
    }

    public function test_single_plans_are_listed_apart_and_compared_with_the_overview_plan(): void
    {
        $a = $this->site('lane-a.test');
        $b = $this->site('lane-b.test');
        $child = $this->plan($a, 5);
        $this->item($child, $a, 'keyword', 131);
        $single = $this->plan($a, null);
        $this->item($single, $a, 'keyword', 132);
        $this->item($single, $a, 'keyword', 133);
        $single->items()->where('object_id', 132)->first()->forceFill(['proposal' => ['title' => 'x', 'primary_keyword' => 'balo vải canvas 131']])->save();
        $done = $this->plan($a, null, SeoContentPlan::STATUS_COMPLETED);
        $this->item($done, $a, 'keyword', 134);
        $other = $this->plan($b, null);
        $this->item($other, $b, 'keyword', 135);

        $svc = app(PlanningStandaloneService::class);
        $r = $svc->compare(1, [$a], [$child], 1);
        $this->assertSame([$single->plan_ref], array_column($r['plans'], 'plan_ref'));
        $this->assertSame([2, ['free' => 1, 'over' => 1], 1], [$r['waiting'], $r['capacity'], $r['duplicate_count']]);
        $this->assertSame('balo vải canvas 131', $r['duplicates'][0]['overview']);
        $this->assertNull($svc->compare(1, [$a], [$child], null)['capacity']['over'], 'unknown capacity is not zero');
        $this->assertSame(0, $svc->compare(2, [$a], [$child], 1)['total'], 'plans of another Owner stay out');
        $this->assertCount(2, $svc->heldIntents(1, $a));
        $this->assertSame([], $svc->heldIntents(1, $this->site('lane-c.test')));
    }

    public function test_repack_and_compact_stay_inside_one_type(): void
    {
        $a = $this->site('lane-a.test');
        $staff = $this->staff($a);
        $month = now()->startOfMonth()->format('Y-m-d');
        $typeOf = [];
        foreach (['monthly', 'standalone', 'monthly', 'standalone'] as $n => $type) {
            $project = SeoProject::query()->create(['user_id' => $staff, 'name' => 'P'.$n, 'status' => 'pending', 'month' => $month, 'project_type' => $type]);
            $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $a, 'type' => 'create', 'status' => 'pending', 'source_content' => 'x', 'keyword' => 'k'.$n, 'target_date' => now()->toDateString(), 'source_key' => hash('sha256', uniqid('', true))]);
            $typeOf[(int) $task->id] = $type;
        }
        $plan = app(ContentProjectExecutionPackingService::class)->planRepack($staff, $month);
        $this->assertSame([4, 2, 2], [$plan['task_count'], count($plan['bins']), count($plan['empty_project_ids'])]);
        foreach ($plan['bins'] as $bin) {
            $this->assertSame([$bin['project_type'], $bin['project_type']], array_map(static fn (int $id): string => $typeOf[$id], $bin['task_ids']));
        }

        $item = static fn (int $id, bool $done): array => ['task_id' => $id, 'site_id' => $a, 'kind' => 'x', 'generator_done' => $done, 'movable' => true, 'skip_reason' => null];
        $compact = static fn (string $second): array => (new ContentProjectCompactSuccessPlanner)->plan(['site_id' => $a, 'month' => $month, 'projects' => [
            ['project_id' => 1, 'name' => 'A', 'writer_id' => 1, 'writer_name' => '', 'archived' => false, 'project_type' => 'monthly', 'items' => [$item(1, true), $item(2, false)]],
            ['project_id' => 2, 'name' => 'B', 'writer_id' => 1, 'writer_name' => '', 'archived' => false, 'project_type' => $second, 'items' => [$item(3, true), $item(4, false)]],
        ]]);
        $this->assertNotSame([], $compact('monthly')['moves']);
        $this->assertSame([], $compact('standalone')['moves']);
    }

    /** An ordinary staff account: a Content Manager in the SEO panel. */
    private function contentManager(int $id): User
    {
        $user = User::query()->findOrFail($id);
        $this->actingAs($user);
        $this->assertTrue(SeoAccessControl::isContentManager());

        return $user;
    }

    private function item(SeoContentPlan $plan, int $site, string $type, int $id): void
    {
        SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $site, 'kind' => $type === 'article' ? 'rewrite' : 'new', 'object_type' => $type, 'object_id' => $id,
            'reservation_key' => SeoContentPlanItem::reservationKey($site, $type, $id), 'state' => SeoContentPlanItem::STATE_IDEA, 'original' => ['phrase' => 'balo vải canvas '.$id], 'proposal' => ['title' => 'Bài '.$id, 'primary_keyword' => 'balo vải canvas '.$id]]);
    }
}
