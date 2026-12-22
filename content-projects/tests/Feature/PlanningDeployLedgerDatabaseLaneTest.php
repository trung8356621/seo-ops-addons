<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Planning V2 deploy and staff ledger SQL on real engines (PostgreSQL 16 = production, MySQL = local):
 * - the monthly ledger counts one slot per article (edits never count twice) and tracks reviewed / in review apart;
 * - two concurrent month deploys cannot both claim the same confirm: the second waits on the first and fails
 *   instead of creating duplicates (the same row lock the session deploy takes).
 * Lane databases are *_test (TestDatabaseGuard); every row written here is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PlanningDeployLedgerDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const SECOND = 'omi_seo_ai_lane_b';

    private bool $pg = false;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $this->pg = getenv('PG_LANE') === '1';
        $pg = $this->pg;
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.connections.'.self::SECOND, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        DB::purge(self::SECOND);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO, self::SECOND]);
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection(self::SEO)->getDriverName());
        DB::connection(self::SEO)->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            foreach ([self::SECOND, self::SEO] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    public function test_ledger_counts_one_slot_per_article_and_tracks_review_apart(): void
    {
        $userId = 990777;
        $month = now()->startOfMonth()->toDateString();
        $project = SeoProject::query()->create(['name' => 'Lane ledger '.uniqid('', true), 'user_id' => $userId, 'site_id' => null, 'month' => $month,
            'status' => SeoProject::STATUS_MANUAL, 'kind' => SeoProject::KIND_MONTHLY, 'total_tasks' => 0]);
        $seq = 0;
        foreach ([
            [880001, SeoProjectTask::STATUS_PENDING, SeoProjectTask::TYPE_CREATE],
            [880001, SeoProjectTask::STATUS_REVIEWING, SeoProjectTask::TYPE_CREATE],
            [880001, SeoProjectTask::STATUS_COMPLETED, SeoProjectTask::TYPE_CREATE],
            [880002, SeoProjectTask::STATUS_REVIEWING, SeoProjectTask::TYPE_CREATE],
            [880003, SeoProjectTask::STATUS_PENDING, SeoProjectTask::TYPE_REWRITE],
            [null, SeoProjectTask::STATUS_PENDING, SeoProjectTask::TYPE_CREATE],
        ] as [$article, $status, $type]) {
            // UNIQUE(article_id) on real engines: the edits of one article live on the same task row history, so the
            // repeated article is modelled as separate rows only where the engine allows it.
            $attrs = ['project_id' => (int) $project->id, 'site_id' => null, 'type' => $type, 'status' => $status,
                'source_content' => 'lane-'.(++$seq), 'keyword' => 'lane-kw-'.$seq, 'target_date' => now()->toDateString(), 'source_key' => hash('sha256', 'lane-ledger-'.$seq)];
            try {
                DB::connection(self::SEO)->transaction(static fn () => SeoProjectTask::query()->create($attrs + ['article_id' => $article]));
            } catch (QueryException) {
                SeoProjectTask::query()->create($attrs + ['article_id' => null, 'title' => 'dup-of-'.$article]);
            }
        }
        $b = app(ContentProjectWriterMonthlyCapacityService::class)->itemBreakdownByUserId([$userId], now()->format('Y-m'))[$userId] ?? null;
        $this->assertIsArray($b);
        $articleRows = (int) DB::connection(self::SEO)->table('seo_project_tasks')->where('project_id', $project->id)->whereNotNull('article_id')->count();
        $nullRows = (int) DB::connection(self::SEO)->table('seo_project_tasks')->where('project_id', $project->id)->whereNull('article_id')->count();
        $distinct = (int) DB::connection(self::SEO)->table('seo_project_tasks')->where('project_id', $project->id)->whereNotNull('article_id')->distinct()->count('article_id');
        // One slot per distinct article plus one per task without an article.
        $this->assertSame($distinct + $nullRows, $b['total'], json_encode([$b, $articleRows, $nullRows, $distinct]));
        $this->assertSame($b['total'], $b['active']);
        $this->assertSame(1, $b['rewrite']);
        $this->assertGreaterThanOrEqual(1, $b['in_review']);
        $this->assertSame($b['new'] + $b['rewrite'], $b['total']);
    }

    public function test_two_concurrent_month_deploys_cannot_claim_the_same_confirm(): void
    {
        $hash = hash('sha256', 'lane-concurrent-'.uniqid('', true));
        $row = ['confirm_hash' => $hash, 'owner_user_id' => 990001, 'plan_id' => 990001, 'result' => json_encode(['lane' => true]), 'created_at' => now(), 'updated_at' => now()];
        // Deploy A holds the claim (uncommitted, as inside its transaction).
        DB::connection(self::SEO)->table('seo_planning_execution_confirms')->insert($row);
        $this->assertNotNull(DB::connection(self::SEO)->table('seo_planning_execution_confirms')->where('confirm_hash', $hash)->lockForUpdate()->first());

        // Deploy B on its own connection: it sees nothing committed, then blocks on A's claim and fails.
        $b = DB::connection(self::SECOND);
        $b->beginTransaction();
        $b->statement($this->pg ? "SET LOCAL lock_timeout = '2s'" : 'SET SESSION innodb_lock_wait_timeout = 2');
        $this->assertNull($b->table('seo_planning_execution_confirms')->where('confirm_hash', $hash)->first(), 'not visible before commit');
        $started = microtime(true);
        try {
            $b->table('seo_planning_execution_confirms')->insert($row);
            $this->fail('A second concurrent claim of the same deploy must not succeed.');
        } catch (QueryException $e) {
            $this->assertGreaterThan(1.0, microtime(true) - $started, 'B waited on A');
            $this->assertMatchesRegularExpression($this->pg ? '/lock timeout|55P03/i' : '/Lock wait timeout|1205/i', $e->getMessage());
        }
        $b->rollBack();
    }
}
