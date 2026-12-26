<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationStructureGuardService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroup;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroupKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\Contracts\TopicGroupingProvider;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicFromKeywordGroupMaterializer;
use Omnichannel\Addons\SearchIntelligence\Enums\Topic\TopicGroupingRebuildMode;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Keyword Foundation protection on the real schema of both engines: Full Reset of the Topic structure through the real
 * materializer, the survey prompt of a run, and the wave 3 migration both ways. Lane databases are *_test.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class FoundationStructureDatabaseLaneTest extends TestCase
{
    public const SITE = 990501;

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
        Config::set('database.connections.omi_seo_ai', $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', 'omi_seo_ai']);
        // The migration runs outside the transaction (MySQL commits DDL): down, up, and up again changes nothing.
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_26_100000_wave3_prepare_planning_guards.php';
        $migration->up();
        $migration->down();
        $has = static fn (): array => [DB::connection('omi_seo_ai')->getSchemaBuilder()->hasTable('seo_task_keyword_claims'), in_array('survey_prompt', DB::connection('omi_seo_ai')->getSchemaBuilder()->getColumnListing('seo_site_foundations'), true)];
        $this->assertSame([false, false], $has());
        $migration->up();
        $migration->up();
        $this->assertSame([true, true], $has());
        DB::connection('omi_seo_ai')->beginTransaction();
        $this->app->singleton(FoundationStructureGuard::class, FoundationStructureGuardService::class);
        // Rebuilding from Keyword Groups never calls the grouping provider.
        $this->app->instance(TopicGroupingProvider::class, $this->createStub(TopicGroupingProvider::class));
    }

    protected function tearDown(): void
    {
        if ($this->app !== null && (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1')) {
            while (DB::connection('omi_seo_ai')->transactionLevel() > 0) {
                DB::connection('omi_seo_ai')->rollBack();
            }
        }
        parent::tearDown();
    }

    private function foundation(array $row): void
    {
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->insert($row + ['site_id' => self::SITE, 'state' => 'unlocked', 'run_ref' => 'run-lane', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_full_reset_of_a_confirmed_foundation_is_refused_until_a_manager_accepts_it(): void
    {
        $db = DB::connection('omi_seo_ai');
        $this->foundation(['verified_at' => now(), 'unlocked_at' => now(), 'unlocked_by' => 5, 'survey_prompt' => 'kf-survey.v6']);
        $kid = (int) Keyword::query()->create(['phrase' => 'balo lane '.uniqid(), 'type' => 'normal', 'review_status' => 'active'])->id;
        $group = SeoKeywordGroup::query()->create(['site_id' => self::SITE, 'name' => 'Balo lane', 'source' => 'semantic', 'representative_keyword_id' => $kid, 'is_locked' => false]);
        SeoKeywordGroupKeyword::query()->create(['site_id' => self::SITE, 'group_id' => $group->id, 'keyword_id' => $kid, 'source' => 'semantic', 'is_topic_candidate' => true, 'topic_candidate_override' => true]);
        $old = (int) $db->table('seo_topics')->insertGetId(['site_id' => self::SITE, 'name' => 'Topic confirmed', 'source' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
        $run = fn (string $mode, ?int $by = null) => app(TopicFromKeywordGroupMaterializer::class)->materialize(self::SITE, $mode, $by);

        $refused = $run(TopicGroupingRebuildMode::FULL_RESET);
        $this->assertFalse($refused->ok, 'refused without an accepting Manager');
        $this->assertTrue($db->table('seo_topics')->where('id', $old)->exists(), 'the confirmed structure is untouched');
        $this->assertNotNull($db->table('seo_site_foundations')->where('site_id', self::SITE)->value('verified_at'));

        $done = $run(TopicGroupingRebuildMode::FULL_RESET, 5);
        $this->assertTrue($done->ok, json_encode($done));
        $row = $db->table('seo_site_foundations')->where('site_id', self::SITE)->first();
        $this->assertSame(['review', null, 'kf-survey.v6'], [$row->state, $row->verified_at, $row->survey_prompt]);
        $this->assertSame(5, json_decode((string) $row->apply_report, true)['structure_resets'][0]['by']);
    }

    public function test_the_first_batch_fixes_the_prompt_of_an_older_run_and_another_version_is_refused(): void
    {
        $this->foundation(['state' => 'surveying', 'survey_prompt' => null]);
        $check = \Closure::bind(fn (?string $sent) => $this->assertSurveyPrompt(FoundationStructureDatabaseLaneTest::SITE, $sent), app(SiteFoundationService::class), SiteFoundationService::class);
        $check('kf-survey.v5.2');
        $this->assertSame('kf-survey.v5.2', DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->value('survey_prompt'));
        $check('kf-survey.v5.2');
        foreach (['kf-survey.v6', null] as $other) {
            try {
                $check($other);
                $this->fail('another version must be refused');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('KF_PROMPT_MISMATCH', $e->getMessage());
            }
        }
    }
}
