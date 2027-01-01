<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Tests\Unit\PlanningV2ImplementationTest;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;

require_once dirname(__DIR__).'/Unit/PlanningV2ImplementationTest.php';

/**
 * The hand-over scenarios of {@see PlanningV2ImplementationTest} on the real schema of both engines (PostgreSQL =
 * production, MySQL = local). Lane databases are *_test (TestDatabaseGuard); every row written here is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PlanningHandoffDatabaseLaneTest extends PlanningV2ImplementationTest
{
    private const SCENARIOS = [
        'test_part_of_the_month_is_handed_over_per_employee_without_duplicates_or_plan_changes',
        'test_web_manager_plans_and_hands_over_through_the_panel_session',
        'test_keyword_with_a_live_web_task_is_left_out_and_cancelling_frees_it',
        'test_articles_handed_over_outside_the_month_plan_are_never_handed_over_again',
        'test_counting_a_standalone_lot_lowers_what_the_month_still_needs_and_changes_no_work_or_kpi',
        'test_automation_workflow_agent_child_plans_adjust_and_deploy_twice_without_duplicates',
        'test_month_deploy_only_from_frozen_owner_reviewed_work_plan_and_legacy_paths_closed',
        'test_a_replaced_plan_gives_back_its_keywords_and_leaves_the_assigned_work',
        'test_cancelling_a_draft_plan_is_all_or_nothing_and_may_be_repeated',
        'test_a_new_plan_frees_the_keywords_of_months_that_are_over',
    ];

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        if (! in_array($this->name(), self::SCENARIOS, true)) {
            $this->markTestSkipped('Covered on sqlite by PlanningV2ImplementationTest.');
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            foreach (['omi_seo_ai', 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    protected function bootSchema(): void
    {
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.omi_seo_ai', $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', 'omi_seo_ai']);
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection('omi_seo_ai')->getDriverName());
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_task_keyword_claims')) {
            (require dirname(__DIR__, 2).'/database/migrations/2026_12_26_100000_wave3_prepare_planning_guards.php')->up();
        }
        DB::connection('mysql')->beginTransaction();
        DB::connection('omi_seo_ai')->beginTransaction();
    }
}
