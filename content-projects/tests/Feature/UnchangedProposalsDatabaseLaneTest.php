<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\IndustryContext\IndustryAuxiliarySchema;
use App\IndustryContext\IndustryContextProfileManager;
use App\IndustryContext\IndustryContextSchema;
use App\Models\IndustryContextProfile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * What changes nothing leaves no trace: a generated industry part or catalog equal to the one in use is not a proposal,
 * and confirming the directions of a cluster keeps the confirmation of the websites whose direction and weights stay.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class UnchangedProposalsDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const KEY = 'lane-bags';

    private int $owner;

    /** @var list<int> */
    private array $sites = [];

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
        // The PostgreSQL baseline is older than this column; the migration does nothing when it is there.
        (require base_path('database/migrations/2026_12_09_140000_add_account_owner_id_to_industry_context_profiles.php'))->up();
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
        Http::preventStrayRequests();
        $db = DB::connection('mysql');
        $this->owner = (int) $db->table('users')->insertGetId(['name' => 'Chủ Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2] as $ignored) {
            $this->sites[] = (int) $db->table('sites')->insertGetId(['user_id' => $this->owner, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]);
        }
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

    /** @return array<string, mixed> */
    private function api(string $action, array $input = [], string $method = 'POST'): array
    {
        $r = app(ContentPlanningWorkflowProvider::class)->handle('industry', $action, $method, $input, new ExternalAgentManagerActor($this->owner, 1, $this->sites, 'manager', $this->owner));
        $body = (array) $r['body'];
        $this->assertArrayNotHasKey('error', $body, json_encode($r, JSON_UNESCAPED_UNICODE) ?: '');

        return $body;
    }

    /** @return array<string, mixed> */
    private function core(string $market = 'VN'): array
    {
        $context = array_fill_keys(IndustryContextSchema::TOP_LEVEL_KEYS, []);
        foreach (array_diff(IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => $market, 'ghi_chu' => 'Túi vải'];
        }

        return ['schema_version' => '1.0'] + $context;
    }

    /** @return array<string, mixed> */
    private function matchPart(string $alias = 'backpack'): array
    {
        $match = IndustryAuxiliarySchema::template('match');
        $match['taxonomy']['products'] = [['canonical' => 'balo', 'aliases' => [$alias], 'match_mode' => 'phrase']];

        return $match;
    }

    private function industry(): void
    {
        $mgr = app(IndustryContextProfileManager::class);
        $mgr->createInitial(self::KEY, 'Balo Lane', $this->core(), null, $this->owner);
        $parts = [
            'discovery' => ['schema_version' => '1.0', 'items' => [['id' => 'd1', 'topic' => 'Chủ đề', 'keywords' => ['balo'], 'attention_reason' => 'x', 'bridge' => ['refs' => ['identity.context_name']]]]],
            'breakout' => ['schema_version' => '1.0', 'items' => [['id' => 'b1', 'topic' => 'Hướng', 'attention_angle' => 'x', 'possible_bridges' => [['refs' => ['offerings.product_families']]], 'keywords' => ['balo']]]],
            'match' => $this->matchPart(),
        ];
        foreach ($parts as $type => $payload) {
            $mgr->activate($mgr->createAuxiliaryRevision(self::KEY, $type, $payload, null, $this->owner));
        }
        $draft = $this->saveCatalog('Nhóm chuyên môn');
        app(IndustrySkillCatalogService::class)->activate(self::KEY, (int) $draft['catalog_revision'], $this->owner, $this->owner);
        foreach ($this->sites as $site) {
            $this->api('bind-site', ['site_id' => $site, 'key' => self::KEY]);
            $this->api('confirm-site', ['site_id' => $site]);
        }
    }

    /** @return array<string, mixed> */
    private function saveCatalog(string $name): array
    {
        return $this->api('skill-catalog-save', ['key' => self::KEY, 'provenance' => ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic'], 'catalog' => [
            'schema_version' => IndustrySkillCatalogSchema::VERSION, 'synthesis_mode' => 'semantic',
            'nodes' => [['id' => 'n1', 'name' => $name, 'topics' => [], 'provenance' => ['sources' => ['core'], 'classification' => ['core']]]],
        ]])['draft'];
    }

    private function revisions(string $type): int
    {
        return IndustryContextProfile::query()->where('key', self::KEY)->where('account_owner_id', $this->owner)->where('type', $type)->count();
    }

    public function test_a_generated_part_equal_to_the_one_in_use_is_not_a_proposal(): void
    {
        $this->industry();
        $persist = fn (string $type, array $context, string $name = 'Balo Lane'): array => $this->api('persist', ['type' => $type, 'key' => self::KEY, 'name' => $name, 'context' => $context, 'activate' => false]);
        $active = fn (string $type): IndustryContextProfile => app(IndustryContextProfileManager::class)->active(self::KEY, $type, $this->owner);

        // Same content, keys in another order.
        $r = $persist('core', array_reverse($this->core(), true));
        $this->assertTrue($r['unchanged']);
        $this->assertSame((int) $active('core')->id, $r['revision_id']);
        $this->assertSame(1, $this->revisions('core'));
        $this->assertTrue($persist('match', $this->matchPart())['unchanged']);
        $this->assertSame(1, $this->revisions('match'));

        // One changed value is a proposal again, and the version in use stays.
        $r = $persist('match', $this->matchPart('rucksack'));
        $this->assertFalse($r['is_active']);
        $this->assertArrayNotHasKey('unchanged', $r);
        $this->assertSame(2, $this->revisions('match'));

        // Running out of validity: the same content is needed as a revision, so that approving renews it.
        $active('core')->forceFill(['expires_at' => now()->addDays(10)])->save();
        $this->assertFalse($persist('core', $this->core())['is_active']);

        // Older than the current products: approving the same content is what marks it as right again.
        $active('discovery')->forceFill(['source_core_hash' => str_repeat('0', 64)])->save();
        $this->assertFalse($persist('discovery', (array) $active('discovery')->context_json)['is_active']);
    }

    public function test_a_catalog_equal_to_the_one_in_use_is_not_a_draft(): void
    {
        $this->industry();
        $count = fn (): int => DB::connection(self::SEO)->table('seo_industry_skill_catalogs')->where('industry_context_key', self::KEY)->count();
        $same = $this->saveCatalog('Nhóm chuyên môn');
        $this->assertTrue($same['unchanged']);
        $this->assertSame('active', $same['status']);
        $this->assertSame(1, $count());
        $this->assertSame('draft', $this->saveCatalog('Nhóm khác')['status']);
        $this->assertSame(2, $count());
        // An open draft is still the place where the next result goes.
        $this->assertSame('draft', $this->saveCatalog('Nhóm chuyên môn')['status']);
        $this->assertSame(2, $count());

        DB::connection(self::SEO)->table('seo_industry_skill_catalogs')->where('industry_context_key', self::KEY)->where('status', 'draft')->delete();
        DB::connection(self::SEO)->table('seo_industry_skill_catalogs')->where('industry_context_key', self::KEY)->update(['industry_revision_fingerprint' => 'older']);
        $this->assertSame('draft', $this->saveCatalog('Nhóm chuyên môn')['status'], 'built from older industry data: approving is what clears it');
    }

    private function snapshot(int $version): string
    {
        $db = DB::connection(self::SEO);
        $old = $db->table('seo_market_research_snapshots')->where('industry_context_key', self::KEY)->whereNull('superseded_at');
        $old->update(['superseded_at' => now()]);
        $ref = 'mrs_lane_'.$version;
        $session = $db->table('seo_market_research_sessions')->insertGetId(['ref' => 'mr_lane_'.$version, 'owner_user_id' => $this->owner, 'industry_context_key' => self::KEY, 'site_ids' => json_encode($this->sites), 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_market_research_snapshots')->insert(['ref' => $ref, 'session_id' => $session, 'owner_user_id' => $this->owner, 'industry_context_key' => self::KEY, 'version' => $version, 'site_ids' => json_encode($this->sites), 'schema_version' => '1', 'content' => '{}', 'content_hash' => hash('sha256', $ref), 'approved_by' => $this->owner, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $ref;
    }

    /** @return array<string, mixed> */
    private function direction(int $site, int $core = 30, int $geo = 20, string $text = 'Xưởng may balo'): array
    {
        $criteria = [];
        foreach (['core' => $core, 'geo' => $geo, 'traffic' => 20, 'engagement' => 20, 'expansion' => 10] as $id => $weight) {
            $criteria[] = ['id' => $id, 'direction' => 'Nội dung '.$id, 'weight' => $weight];
        }

        return ['site_id' => $site, 'direction' => $text, 'criteria' => $criteria];
    }

    private function row(int $site): object
    {
        return DB::connection(self::SEO)->table('seo_site_foundations')->where('site_id', $site)->first();
    }

    /** @return list<string> */
    private function links(int $site): array
    {
        return DB::connection(self::SEO)->table('seo_market_research_links')->where('site_id', $site)->where('consumer', 'website_direction')->orderBy('id')->get()->map(static fn (object $l): string => $l->snapshot_ref.':'.($l->gate_mode === 'kept' ? 'kept' : 'confirmed'))->all();
    }

    public function test_confirming_the_cluster_keeps_the_confirmation_of_unchanged_websites(): void
    {
        Config::set('seo-content-ai.market_research.gate', 'advisory');
        $this->industry();
        $this->snapshot(1);
        [$a, $b] = $this->sites;
        $confirm = fn (array $items): array => collect($this->api('direction-confirm', ['key' => self::KEY, 'items' => $items])['confirmed'])->keyBy('site_id')->all();
        $versions = fn (int $site): array => DB::connection(self::SEO)->table('seo_website_direction_versions')->where('site_id', $site)->orderBy('version')->pluck('status', 'version')->all();

        $first = $confirm([$this->direction($a), $this->direction($b)]);
        $this->assertFalse($first[$a]['unchanged']);
        $this->assertTrue($first[$a]['version_created']);
        $this->assertNotNull($this->row($a)->group_direction_confirmed_at);
        $past = '2026-12-01 08:00:00';
        DB::connection(self::SEO)->table('seo_site_foundations')->whereIn('site_id', $this->sites)->update(['group_direction_confirmed_at' => $past, 'group_direction_confirmed_by' => 77]);
        $kept = fn (int $site): bool => str_starts_with((string) $this->row($site)->group_direction_confirmed_at, $past) && (int) $this->row($site)->group_direction_confirmed_by === 77;

        // Only the weights of A change: A gets a version and a new confirmation, B keeps both.
        $r = $confirm([$this->direction($a, 20, 30), $this->direction($b)]);
        $this->assertCount(2, $r, 'both websites are answered as confirmed');
        $this->assertSame([false, true, 2], [$r[$a]['unchanged'], $r[$a]['version_created'], $r[$a]['version']]);
        $this->assertSame([true, false, 1], [$r[$b]['unchanged'], $r[$b]['version_created'], $r[$b]['version']]);
        $this->assertFalse($kept($a));
        $this->assertTrue($kept($b), 'an unchanged website keeps its confirmation date and person');
        $this->assertSame([1 => 'superseded', 2 => 'active'], $versions($a));
        $this->assertSame([1 => 'active'], $versions($b));
        $this->assertSame(20, json_decode((string) $this->row($a)->group_direction_criteria, true)[0]['weight']);
        $this->assertSame(['mrs_lane_1:confirmed'], $this->links($b), 'the same research is not linked twice');

        // New research: confirming B unchanged keeps the date and settles its review once.
        $this->snapshot(2);
        $review = fn (int $site): ?string => collect($this->api('direction-context', ['key' => self::KEY], 'GET')['sites'])->firstWhere('site_id', $site)['direction_lifecycle']['review']['state'] ?? null;
        $this->assertSame('review_suggested', $review($b));
        $confirm([$this->direction($a, 20, 30), $this->direction($b)]);
        $confirm([$this->direction($a, 20, 30), $this->direction($b)]);
        $this->assertTrue($kept($b));
        $this->assertSame(['mrs_lane_1:confirmed', 'mrs_lane_2:kept'], $this->links($b));
        $this->assertNotSame('review_suggested', $review($b));

        // Changed text, and changed priorities, are changes as before.
        $this->assertTrue($confirm([$this->direction($a, 20, 30), $this->direction($b, text: 'Xưởng may túi vải')])[$b]['version_created']);
        $this->assertFalse($kept($b));
        $r = $confirm([$this->direction($a, 20, 30), $this->direction($b, text: 'Xưởng may túi vải') + ['period_priorities' => ['Túi hội nghị']]]);
        $this->assertSame([false, true], [$r[$b]['unchanged'], $r[$b]['version_created']]);
    }
}
