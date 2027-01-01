<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchException;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService;
use Omnichannel\Addons\ContentProjects\Tests\Unit\MarketResearchTest;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;

require_once dirname(__DIR__).'/Unit/MarketResearchTest.php';

/**
 * Market Research (Prepare Step 1.5) on real database engines, reusing the existing throwaway lanes:
 *
 *   docker/lab/scripts/pg-lane.sh    --filter MarketResearchDatabaseLaneTest   (PostgreSQL 16 = production engine)
 *   docker/lab/scripts/mysql-lane.sh --filter MarketResearchDatabaseLaneTest   (MySQL = local development engine)
 *
 * Every MarketResearchTest case runs again on the lane engine (migration DDL, grouped GSC aggregation, LIKE,
 * JSON/text columns, transactions, unique open lock, savepoint recovery), plus cross-connection cases that need a
 * real server: row locks between two sessions and a committed competing start from another connection.
 * Lane databases are *_test (TestDatabaseGuard); the Market Research tables are dropped and re-created per test.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class MarketResearchDatabaseLaneTest extends MarketResearchTest
{
    private const SEO = 'omi_seo_ai';

    private const OTHER = 'omi_seo_ai_lane_b';

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1 inside the lane container).');
        }
        parent::setUp();
    }

    protected function configureDatabase(): void
    {
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.connections.'.self::OTHER, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        DB::purge(self::OTHER);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO, self::OTHER]);
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection(self::SEO)->getDriverName());
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            try {
                while (DB::connection(self::OTHER)->transactionLevel() > 0) {
                    DB::connection(self::OTHER)->rollBack();
                }
            } catch (\Throwable) {
            }
            DB::disconnect(self::OTHER);
        }
        parent::tearDown();
    }

    public function test_lane_row_lock_blocks_a_second_session_until_released(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];

        // Request B (another connection) holds the session row lock, as claim/submit/approve do inside their transaction.
        $b = DB::connection(self::OTHER);
        $b->beginTransaction();
        $b->table('seo_market_research_sessions')->where('ref', $ref)->lockForUpdate()->first();

        $this->shortLockTimeout();
        try {
            $svc->claim($ref, self::OWNER, $scope, 'agent-a', $this->probe());
            $this->fail('claim must wait for the row lock held by the other session');
        } catch (QueryException) {
            // lock wait timeout: the lease cannot be taken twice concurrently
        }
        $this->assertSame(0, DB::connection(self::SEO)->transactionLevel(), 'failed claim transaction fully rolled back');
        $this->assertSame('awaiting_agent', DB::connection(self::SEO)->table('seo_market_research_sessions')->where('ref', $ref)->value('status'));

        $b->rollBack();
        $claim = $svc->claim($ref, self::OWNER, $scope, 'agent-a', $this->probe());
        $this->assertNotEmpty($claim['lease_token'], 'claim succeeds once the other session released the lock');
    }

    public function test_lane_two_computers_cannot_write_an_opinion_at_the_same_time(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $ref = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'];
        $svc->submit($ref, self::OWNER, $scope, $this->agentOutput($ref, $this->claimProbed($svc, $ref, $scope)), self::OWNER);
        $input = ['op' => 'save', 'finding' => 'products_pricing/mid-price-band', 'expected_revision' => 1];
        $events = static fn (): int => DB::connection(self::SEO)->table('seo_market_research_finding_revisions')->where('event', 'opinion_saved')->count();

        // The other computer is writing to this report.
        $b = DB::connection(self::OTHER);
        $b->beginTransaction();
        $b->table('seo_market_research_sessions')->where('ref', $ref)->lockForUpdate()->first();
        $this->shortLockTimeout();
        try {
            $svc->opinion($ref, self::OWNER, $scope, self::OWNER, $input + ['text' => 'Giá tham khảo đã cũ, cần xem lại.']);
            $this->fail('an opinion must wait for the row lock held by the other session');
        } catch (QueryException) {
            // lock wait timeout
        }
        $this->assertSame([0, 0], [DB::connection(self::SEO)->transactionLevel(), $events()], 'nothing of the waiting write is left');
        $b->rollBack();

        $first = $svc->opinion($ref, self::OWNER, $scope, self::OWNER, $input + ['text' => 'Giá tham khảo đã cũ, cần xem lại.'])['opinion'];
        try {
            $svc->opinion($ref, self::OWNER, $scope, self::OWNER, $input + ['text' => 'Ý kiến của máy thứ hai, chưa đọc ý kiến kia.']);
            $this->fail('the second computer has not seen the first opinion');
        } catch (MarketResearchException $e) {
            $this->assertSame('market_research_opinion_stale', $e->errorCode());
        }
        $this->assertSame(1, $events());
        $second = $svc->opinion($ref, self::OWNER, $scope, self::OWNER, $input + ['opinion_ref' => $first['opinion_ref'], 'expected_version' => 1, 'text' => 'Ý kiến của máy thứ hai, sau khi đã đọc.'])['opinion'];
        $this->assertSame([$first['opinion_ref'], 2], [$second['opinion_ref'], $second['version']]);
    }

    public function test_lane_committed_competing_start_from_another_connection_is_reused(): void
    {
        $svc = $this->svc();
        $scope = [9101, 9102];
        $this->race = function (): void {
            // Separate connection = separate request; autocommit makes the row visible immediately.
            DB::connection(self::OTHER)->table('seo_market_research_sessions')->insert([
                'ref' => 'mr_lane_b', 'owner_user_id' => self::OWNER, 'industry_context_key' => self::KEY, 'site_ids' => '[9101,9102]',
                'status' => 'awaiting_agent', 'open_lock' => MarketResearchService::openLock(self::OWNER, self::KEY), 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $started = $svc->start(self::OWNER, self::OWNER, $scope, 9101, null);
        $this->assertTrue($started['reused']);
        $this->assertSame('mr_lane_b', $started['session']['session_ref']);
        $this->assertSame(0, DB::connection(self::SEO)->transactionLevel(), 'unique violation rolled back cleanly (PostgreSQL aborts the failed transaction)');
        $this->assertSame(1, DB::connection(self::SEO)->table('seo_market_research_sessions')->count());
        $this->assertSame(0, DB::connection(self::SEO)->table('seo_market_research_sources')->count(), 'no orphan sources from the losing start');

        // The connection is usable afterwards and the cluster continues normally.
        $claim = $svc->claim('mr_lane_b', self::OWNER, $scope, 'agent-a', $this->probe());
        $this->assertNotEmpty($claim['lease_token']);
        $this->assertSame('mr_lane_b', $svc->start(self::OWNER, self::OWNER, $scope, 9101, null)['session']['session_ref'], 'still one open session per cluster');
    }

    public function test_lane_duplicate_insert_in_savepoint_keeps_the_outer_transaction_usable(): void
    {
        // The pattern MarketResearchNoticeService::upsert relies on: a duplicate-key insert wrapped in a nested
        // transaction (savepoint) must not abort an enclosing PostgreSQL transaction.
        $db = DB::connection(self::SEO);
        $row = ['owner_user_id' => self::OWNER, 'industry_context_key' => self::KEY, 'kind' => 'research_missing', 'dedupe_key' => hash('sha256', 'lane'), 'severity' => 'info', 'message' => 'x', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()];
        $db->beginTransaction();
        try {
            $db->table('seo_market_research_notices')->insert($row);
            $failed = false;
            try {
                $db->transaction(fn () => $db->table('seo_market_research_notices')->insert($row));
            } catch (QueryException) {
                $failed = true;
            }
            $this->assertTrue($failed, 'unique dedupe key enforced');
            $this->assertSame(1, $db->table('seo_market_research_notices')->count(), 'outer transaction still usable after the duplicate');
        } finally {
            $db->rollBack();
        }
    }

    private function shortLockTimeout(): void
    {
        $db = DB::connection(self::SEO);
        $db->getDriverName() === 'pgsql'
            ? $db->statement("SET lock_timeout = '1500ms'")
            : $db->statement('SET SESSION innodb_lock_wait_timeout = 2');
    }
}
