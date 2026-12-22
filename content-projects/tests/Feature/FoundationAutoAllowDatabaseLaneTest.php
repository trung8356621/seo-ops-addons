<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Auto Allow SQL on real engines (PostgreSQL = production, MySQL = local): boolean lock filter, earlier-run decisions,
 * preview without writes, apply with history, and Tag regeneration with inherited merges. Every row is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class FoundationAutoAllowDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const SITE = 990501;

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

    public function test_backlog_preview_and_apply_with_inherited_decisions(): void
    {
        $db = DB::connection(self::SEO);
        $db->table('seo_site_foundations')->insert(['site_id' => self::SITE, 'run_ref' => 'fnd_lane_2', 'state' => 'review', 'created_at' => now(), 'updated_at' => now()]);
        $row = static fn (string $run, int $kid, string $state, array $p, string $decision = 'keep'): bool => $db->table('seo_foundation_ledger')->insert([
            'run_ref' => $run, 'site_id' => self::SITE, 'keyword_id' => $kid, 'phrase_hash' => hash('sha256', 'k'.$kid), 'state' => $state, 'decision' => $decision,
            'proposal' => json_encode($p + ['decision' => $decision]), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_topics')->insert(['id' => 990001, 'site_id' => self::SITE, 'name' => 'Balo quà tặng', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([990001 => 'balo quà tặng cũ', 990002 => 'may baloquà tặng doanh nghiệp', 990003 => 'balo quà tặng học sinh', 990004 => 'bảng màu xyz', 990005 => 'dây kéo kim loại'] as $kid => $phrase) {
            $db->table('keywords')->insert(['id' => $kid, 'phrase' => $phrase, 'created_at' => now(), 'updated_at' => now()]);
        }
        $topic = ['topic_ref' => 'topic:990001', 'confidence' => 0.9];
        $row('fnd_lane_1', 990001, 'rejected', $topic + ['decision_source' => 'owner']);
        $row('fnd_lane_1', 990002, 'approved', $topic + ['decision_source' => 'auto']);
        foreach ([990001, 990002, 990003] as $kid) {
            $row('fnd_lane_2', $kid, 'proposed', $topic);
        }
        $row('fnd_lane_2', 990004, 'proposed', ['confidence' => 0.2], 'quarantine');
        $row('fnd_lane_2', 990005, 'proposed', $topic);
        $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => 990002, 'keyword_id' => 990003, 'source' => 'recluster', 'is_locked' => true, 'created_at' => now(), 'updated_at' => now()]);

        $svc = app(SiteFoundationService::class);
        $counts = ['total' => 5, 'auto_allowed' => 1, 'corrected' => 0, 'inherited_approved' => 0, 'inherited_rejected' => 1, 'agent_review' => 2, 'exceptions' => 1];
        $preview = $svc->autoAllow(self::SITE, 'fnd_lane_2', false);
        $this->assertSame($counts, array_intersect_key($preview, $counts));
        $this->assertEqualsCanonicalizing(['locked_topic' => 1], $preview['by_reason']);
        $this->assertSame(2, array_sum($preview['agent_by_reason']), 'a wrong Topic and a doubtful quarantine go back to the Agent');
        $this->assertSame(5, $db->table('seo_foundation_ledger')->where('run_ref', 'fnd_lane_2')->where('state', 'proposed')->count());

        $this->assertSame($counts, array_intersect_key($svc->autoAllow(self::SITE, 'fnd_lane_2', true, 1), $counts));
        $this->assertSame([990001 => 'rejected', 990002 => 'approved', 990003 => 'proposed', 990004 => 'proposed', 990005 => 'proposed'],
            $db->table('seo_foundation_ledger')->where('run_ref', 'fnd_lane_2')->orderBy('keyword_id')->pluck('state', 'keyword_id')->all());
        $this->assertSame(['rejected', 'approved'], $db->table('seo_foundation_ledger')->where('run_ref', 'fnd_lane_1')->orderBy('keyword_id')->pluck('state')->all());
    }

    public function test_a_parked_answer_is_stored_and_reused_by_the_next_run(): void
    {
        $db = DB::connection(self::SEO);
        $db->table('seo_site_foundations')->insert(['site_id' => self::SITE, 'run_ref' => 'fnd_lane_1', 'state' => 'review', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_topics')->insert(['id' => 990001, 'site_id' => self::SITE, 'name' => 'Balo quà tặng', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('keywords')->insert(['id' => 990006, 'phrase' => 'Công ty May ABC', 'created_at' => now(), 'updated_at' => now()]);
        $row = static fn (string $run): bool => $db->table('seo_foundation_ledger')->insert(['run_ref' => $run, 'site_id' => self::SITE, 'keyword_id' => 990006, 'phrase_hash' => hash('sha256', 'k'), 'state' => 'retrieved', 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(SiteFoundationService::class);
        if ($db->getDriverName() === 'mysql') {
            // propose() ends with coverage(), whose inventory query casts AS INTEGER (not MySQL): only the new reads are checked here.
            $row('fnd_lane_1');
            $db->table('seo_foundation_ledger')->where('run_ref', 'fnd_lane_1')->update(['state' => 'evaluated', 'decision' => 'keep', 'proposal' => json_encode(['parked' => ['code' => 'semantic_unresolved', 'question' => 'q1'], 'semantic_review' => ['basis' => 'Tên riêng']])]);
            $this->assertSame([990006 => ['question' => 'q1', 'code' => 'semantic_unresolved', 'review' => ['basis' => 'Tên riêng']]], (new \ReflectionMethod($svc, 'priorParked'))->invoke($svc, self::SITE, 'fnd_lane_2', [990006]));
            $this->assertSame(64, strlen((new \ReflectionMethod($svc, 'topicsKey'))->invoke($svc, self::SITE)));

            return;
        }
        $unsure = ['ref' => 'keyword:990006', 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'];
        $row('fnd_lane_1');
        $this->assertSame(1, $svc->propose(self::SITE, 'fnd_lane_1', [$unsure])['counts']['agent_review']);
        $this->assertSame(1, $svc->propose(self::SITE, 'fnd_lane_1', [$unsure + ['semantic_review' => ['basis' => 'Tên riêng, chưa có trang nào nói rõ.']]])['counts']['parked']);
        $row('fnd_lane_2');
        $db->table('seo_site_foundations')->where('site_id', self::SITE)->update(['run_ref' => 'fnd_lane_2']);
        $counts = $svc->propose(self::SITE, 'fnd_lane_2', [$unsure])['counts'];
        $this->assertSame([0, 1], [$counts['agent_review'], $counts['parked']]);
        $this->assertSame(0, $svc->autoAllow(self::SITE, 'fnd_lane_2', false)['total']);
    }

    public function test_regenerated_tags_inherit_merges(): void
    {
        config(['semantic.enabled' => false]);
        $db = DB::connection(self::SEO);
        $keep = (int) $db->table('seo_range_tags')->insertGetId(['industry_context_key' => 'lane-bags', 'account_owner_id' => 990001, 'label' => 'Vải chống nước', 'label_key' => RangeTagService::normalize('Vải chống nước')['key'],
            'state' => 'active', 'review_note' => json_encode(['aliases' => ['Vải chống thấm nước']]), 'created_at' => now(), 'updated_at' => now()]);
        $m = new \ReflectionMethod(RangeTagService::class, 'mergedAliases');
        $this->assertSame([RangeTagService::normalize('vải  CHỐNG thấm nước')['key'] => $keep], $m->invoke(app(RangeTagService::class), 'lane-bags', 990001));
    }
}
