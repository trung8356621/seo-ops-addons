<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAgentContextService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Planning candidate pool SQL on real engines (PostgreSQL 16 = production, MySQL = local):
 * keyset pages of the full keyword / article range, Keyword Foundation assessments, site keyword classes and
 * the grouped GSC query aggregate. Lane databases are *_test (TestDatabaseGuard), schema from the baseline plus
 * seo-ops:pg-migrate; every row written here is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PlanningCandidatePoolDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const SITE = 990001;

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

    public function test_full_range_pages_and_signals_compile_and_rank_on_the_lane_engine(): void
    {
        $db = DB::connection(self::SEO);
        $now = now();
        foreach ([[1, 'relevance', 'core'], [2, 'relevance', 'junk'], [1, 'strategy_directions', ['dir_x']]] as [$kw, $field, $value]) {
            $db->table('seo_object_assessments')->insert([
                'site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => 880000 + $kw, 'field' => $field,
                'value' => json_encode($value), 'source' => 'native_manager_plan', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $db->table('seo_object_assessments')->insert([
            'site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => 880003, 'field' => 'relevance',
            'value' => json_encode('core'), 'source' => 'native_manager_plan', 'superseded_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('seo_site_keywords')->insert(['site_id' => self::SITE, 'keyword_id' => 880004, 'phrase_kind' => 'keyword_phrase', 'seo_intent' => 'navigational', 'created_at' => $now, 'updated_at' => $now]);
        foreach ([['Balo học sinh tiểu học', 400, 12.0], ['balo hoc sinh tieu hoc', 100, 30.0], ['khác', 5, 3.0]] as $i => [$q, $imp, $pos]) {
            $db->table('seo_gsc_daily_metrics')->insert([
                'site_id' => self::SITE, 'property_id' => 1, 'metric_date' => $now->copy()->subDays(3 + $i)->toDateString(), 'search_type' => 'web',
                'query' => $q, 'normalized_query' => mb_strtolower($q), 'normalized_query_hash' => hash('sha256', $q.$i), 'data_hash' => hash('sha256', 'lane'.$q.$i), 'page' => null, 'country' => null, 'device' => null,
                'clicks' => 1, 'impressions' => $imp, 'ctr' => 0.01, 'position' => $pos, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $raw = [];
        foreach ([1 => 'balo laptop cao cấp', 2 => 'rác rác', 3 => 'balo cũ đã thay', 4 => 'balo giá rẻ quận 1', 5 => 'balo học sinh tiểu học'] as $i => $phrase) {
            $raw[] = ['ref' => 'keyword:'.(880000 + $i), 'object_type' => 'keyword', 'object_id' => 880000 + $i, 'phrase' => $phrase, 'search_volume' => null];
        }
        $pool = app(PlanningCandidatePoolService::class)->withInventory(static fn (int $site, string $kind): array => $kind === 'new' ? $raw : []);
        $res = $pool->pool(self::SITE, 'new', 'example.test');

        $this->assertSame(['kf_junk' => 1, 'navigational' => 1], $res['excluded'], 'current assessments and site keyword class read on the lane');
        $this->assertSame([880001, 880005, 880003], array_map(static fn (array $i): int => $i['object_id'], $res['items']));
        $this->assertSame('core', $res['items'][0]['signals']['kf_relevance']);
        $this->assertNull($res['items'][2]['signals']['kf_relevance'], 'superseded assessment ignored');
        $this->assertSame(500, $res['items'][1]['signals']['gsc_impressions'], 'GSC queries folded and summed');
        $this->assertEqualsWithDelta(15.6, $res['items'][1]['signals']['gsc_position'], 0.05, 'impression-weighted position');

        // Skill Map expansion: the same GSC rows read against the Topics and keywords of the website.
        foreach ([[880001, 'balo laptop cao cấp'], [880005, 'balo học sinh tiểu học']] as [$id, $phrase]) {
            $db->table('keywords')->insert(['id' => $id, 'phrase' => $phrase, 'created_at' => $now, 'updated_at' => $now]);
        }
        $db->table('seo_topics')->insert(['id' => 880001, 'site_id' => self::SITE, 'name' => 'Balo học sinh', 'created_at' => $now, 'updated_at' => $now]);
        $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => 880001, 'keyword_id' => 880005, 'source' => 'recluster', 'is_locked' => true, 'created_at' => $now, 'updated_at' => $now]);
        $demand = app(PlanningCandidatePoolService::class)->searchDemand(self::SITE, 'example.test');
        $this->assertSame([['id' => 880001, 'name' => 'Balo học sinh', 'impressions' => 500, 'clicks' => 2, 'queries' => 1]], $demand['topics']);
        $this->assertSame(['khac'], array_column($demand['uncovered'], 'query'), 'a search no keyword covers');

        // Keyset pages over the real eligibility queries compile on the engine (empty site → no rows, no error).
        $candidates = app(ContentPlanCandidateService::class);
        $this->assertSame(['items' => [], 'next_after' => null], $candidates->newCandidatePage(self::SITE, null, 0, 500));
        $this->assertSame(['items' => [], 'next_after' => null], $candidates->rewriteCandidatePage(self::SITE, null, SeoContentPlan::SCOPE_OUTSIDE, 0, 500));

        // The pages of the website: focus keyword from the current meta key, deleted pages ignored, drafts told apart.
        foreach ([[880001, 'Bí quyết chọn balo laptop cao cấp', 'publish', null], [880002, 'Balo cũ đã thay', 'draft', null], [880003, 'Balo học sinh tiểu học', 'publish', $now]] as [$id, $title, $status, $deleted]) {
            $db->table('articles')->insert(['id' => $id, 'site_id' => self::SITE, 'title' => $title, 'slug' => 'lane-'.$id, 'status' => $status, 'deleted_at' => $deleted, 'created_at' => $now, 'updated_at' => $now]);
        }
        $db->table('article_meta')->insert(['article_id' => 880001, 'meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo laptop cao cấp']);
        $pages = (new \ReflectionMethod(PlanningCandidatePoolService::class, 'existingPages'))->invoke(app(PlanningCandidatePoolService::class), self::SITE);
        $live = $pages->match('balo laptop cao cấp');
        $this->assertSame(['block', 'same_keyword', 880001], [$live['level'], $live['code'], $live['article_id']]);
        $this->assertSame('existing_draft', $pages->match('balo cũ đã thay')['code']);
        $this->assertNull($pages->match('balo học sinh tiểu học'));

        $context = app(PlanningAgentContextService::class)->cluster(1, [self::SITE]);
        $this->assertMatchesRegularExpression('/^ctx_[a-f0-9]{16}$/', $context['context_ref']);
        $this->assertSame(['industry_context', 'website_direction', 'master_strategy', 'market_research'], $context['sites'][0]['missing']);
    }
}
