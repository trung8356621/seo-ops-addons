<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchIntelligence\Tests\Unit\ApiEvidenceTest;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;

require_once dirname(__DIR__).'/Unit/ApiEvidenceTest.php';

/**
 * Shared API Capability and Evidence layer on real engines, reusing the existing throwaway lanes:
 *
 *   docker/lab/scripts/pg-lane.sh    --filter ApiEvidenceDatabaseLaneTest   (PostgreSQL 16 = production engine)
 *   docker/lab/scripts/mysql-lane.sh --filter ApiEvidenceDatabaseLaneTest   (MySQL = local development engine)
 *
 * Every ApiEvidenceTest case runs again on the lane engine: migration DDL, insertOrIgnore on the unique indexes
 * (ON CONFLICT / INSERT IGNORE), JSON/longText payloads, Unicode queries, timestamp comparisons and SUM grouping.
 * Lane databases must end in _test (TestDatabaseGuard).
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class ApiEvidenceDatabaseLaneTest extends ApiEvidenceTest
{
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
        Config::set('database.connections.omi_seo_ai', $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', 'omi_seo_ai']);
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection('omi_seo_ai')->getDriverName());
    }
}
