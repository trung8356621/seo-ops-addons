<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Feature;

use App\Models\Site;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** Versions, websites and accounts of business facts on the real database engine, with two sessions where it matters. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class BusinessFactVersionsDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    /** A second session: what another person saves at the same time. */
    private const OTHER = 'omi_seo_ai_lane_b';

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
        Config::set('database.connections.'.self::OTHER, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        foreach (['mysql', self::SEO, self::OTHER] as $c) {
            DB::purge($c);
        }
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO, self::OTHER]);
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_31_100000_create_seo_business_fact_tables.php')->up();
        DB::connection('mysql')->beginTransaction();
        DB::connection(self::SEO)->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            foreach (['mysql', self::SEO, self::OTHER] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
            DB::disconnect(self::OTHER);
        }
        parent::tearDown();
    }

    private function user(): int
    {
        return (int) DB::connection('mysql')->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function site(int $owner): int
    {
        return (int) DB::connection('mysql')->table('sites')->insertGetId(['user_id' => $owner, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, mixed> */
    private static function fact(string $kind, string $value, array $more = []): array
    {
        return $more + ['id' => 'f_'.$kind, 'kind' => $kind, 'value' => $value, 'status' => 'confirmed'];
    }

    private static function store(): BusinessFactVersions
    {
        return new BusinessFactVersions;
    }

    private function refused(string $code, int $status, \Closure $do): void
    {
        try {
            $do();
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith($code.':', $e->getMessage());
            $this->assertSame($status, $e->getCode());

            return;
        }
        $this->fail("Expected {$code}.");
    }

    public function test_each_save_is_a_version_with_its_person_and_the_old_one_stays(): void
    {
        $owner = $this->user();
        $site = $this->site($owner);
        $v1 = self::store()->save($owner, ['name' => 'Xưởng Mẫu', 'site_ids' => [$site], 'facts' => [self::fact('experience', 'hơn 20 năm'), self::fact('warranty', '12 tháng', ['status' => 'pending'])]], 501, [$site]);
        $this->assertSame(['xuong-mau', 1, true], [$v1['key'], $v1['version'], $v1['created']]);
        $this->assertSame(1, $v1['counts']['confirmed']);
        $this->assertSame(1, $v1['counts']['pending']);
        $this->assertContains('moq', $v1['counts']['missing']);

        $facts = $v1['facts'];
        $facts[1]['status'] = 'confirmed';
        $v2 = self::store()->save($owner, ['key' => 'xuong-mau', 'name' => 'Xưởng Mẫu', 'site_ids' => [$site], 'facts' => $facts, 'expected_version' => 1, 'note' => 'Chốt bảo hành'], 502, [$site]);
        $this->assertSame(2, $v2['version']);
        $this->assertSame([501, 502], array_column($v2['facts'], 'confirmed_by'), 'a value that did not change keeps the person who confirmed it');

        $same = self::store()->save($owner, ['key' => 'xuong-mau', 'name' => 'Xưởng Mẫu', 'site_ids' => [$site], 'facts' => $v2['facts'], 'expected_version' => 2], 503, [$site]);
        $this->assertSame([false, 2], [$same['created'], $same['version']]);

        $history = self::store()->history($owner, 'xuong-mau', [$site]);
        $this->assertSame([[2, 'active', 502], [1, 'superseded', 501]], array_map(static fn (array $h): array => [$h['version'], $h['status'], $h['confirmed_by']], $history));
        $this->assertSame('pending', $history[1]['facts'][1]['status']);
    }

    public function test_a_save_on_an_old_version_is_refused(): void
    {
        $owner = $this->user();
        $site = $this->site($owner);
        $in = ['name' => 'Xưởng Mẫu', 'site_ids' => [$site], 'facts' => [self::fact('experience', '20 năm')]];
        self::store()->save($owner, $in, 1, [$site]);
        self::store()->save($owner, ['key' => 'xuong-mau', 'expected_version' => 1, 'facts' => [self::fact('experience', '21 năm')]] + $in, 1, [$site]);
        $this->refused('BUSINESS_FACTS_STALE', 409, fn () => self::store()->save($owner, ['key' => 'xuong-mau', 'expected_version' => 1, 'facts' => []] + $in, 2, [$site]));
        $this->refused('BUSINESS_EXISTS', 409, fn () => self::store()->save($owner, $in, 2, [$site]));
        $this->assertSame('21 năm', self::store()->all($owner, [$site])[0]['facts'][0]['value']);
    }

    public function test_a_website_has_one_business_also_when_two_people_save_at_once(): void
    {
        $owner = $this->user();
        [$a, $b] = [$this->site($owner), $this->site($owner)];
        self::store()->save($owner, ['name' => 'Một', 'site_ids' => [$a], 'facts' => []], 1, [$a, $b]);
        $this->refused('SITE_ALREADY_BOUND', 409, fn () => self::store()->save($owner, ['name' => 'Hai', 'site_ids' => [$a, $b], 'facts' => []], 1, [$a, $b]));
        $this->assertCount(1, self::store()->all($owner, [$a, $b]), 'a refused save leaves nothing behind');

        // The second session has already written its row for website b, and commits while the first one waits.
        $other = DB::connection(self::OTHER);
        $other->table('seo_business_fact_sites')->insert(['site_id' => $b, 'account_owner_id' => $owner, 'business_key' => 'khac']);
        try {
            $this->refused('SITE_ALREADY_BOUND', 409, fn () => self::store()->save($owner, ['name' => 'Ba', 'site_ids' => [$b], 'facts' => []], 1, [$a, $b]));
        } finally {
            $other->table('seo_business_fact_sites')->where('site_id', $b)->delete();
        }
    }

    public function test_two_saves_of_the_same_version_cannot_both_win(): void
    {
        $owner = $this->user();
        $site = $this->site($owner);
        $in = ['name' => 'Xưởng Mẫu', 'site_ids' => [$site], 'facts' => []];
        self::store()->save($owner, $in, 1, [$site]);
        // What the other session stored between the read and the write of this one: same version number, not visible to the read.
        $fired = false;
        DB::connection(self::SEO)->beforeExecuting(static function (string $sql) use (&$fired, $owner): void {
            if (! $fired && str_starts_with($sql, 'insert into') && str_contains($sql, 'seo_business_fact_versions')) {
                $fired = true;
                DB::connection(self::SEO)->table('seo_business_fact_versions')->insert(['account_owner_id' => $owner, 'business_key' => 'xuong-mau', 'name' => 'x', 'version' => 2, 'status' => 'active', 'facts' => '[]', 'site_ids' => '[]', 'confirmed_by' => 2, 'confirmed_at' => now()]);
            }
        });
        $this->refused('BUSINESS_FACTS_STALE', 409, fn () => self::store()->save($owner, ['key' => 'xuong-mau', 'expected_version' => 1, 'facts' => [self::fact('experience', '5 năm')]] + $in, 1, [$site]));
        $this->assertTrue($fired);
    }

    public function test_accounts_and_website_scopes_stay_apart(): void
    {
        [$owner, $stranger] = [$this->user(), $this->user()];
        [$a, $b, $foreign] = [$this->site($owner), $this->site($owner), $this->site($stranger)];
        $in = ['name' => 'Xưởng Mẫu', 'site_ids' => [$a, $b], 'facts' => [self::fact('experience', '20 năm')]];
        $this->refused('BUSINESS_FORBIDDEN', 403, fn () => self::store()->save($owner, ['site_ids' => [$a, $foreign]] + $in, 1, [$a, $b, $foreign]));
        $this->refused('BUSINESS_FORBIDDEN', 403, fn () => self::store()->save($owner, $in, 1, [$a]));
        $this->refused('BUSINESS_FORBIDDEN', 403, fn () => self::store()->save(0, $in, 1, [$a, $b]));
        self::store()->save($owner, $in, 1, [$a, $b]);

        $this->assertSame([], self::store()->all($stranger, [$foreign]));
        $this->refused('BUSINESS_NOT_FOUND', 404, fn () => self::store()->history($stranger, 'xuong-mau', [$foreign]));
        // Somebody who may see one of the two websites reads it, without the other website, and cannot change it.
        $partial = self::store()->all($owner, [$a])[0];
        $this->assertSame([[$a], 1], [$partial['site_ids'], $partial['other_sites']]);
        $this->refused('BUSINESS_FORBIDDEN', 403, fn () => self::store()->save($owner, ['key' => 'xuong-mau', 'expected_version' => 1, 'site_ids' => [$a]] + $in, 1, [$a]));

        // The website went to another account: the facts of the old one no longer reach it.
        $this->assertNotSame([], self::store()->promptVariables(Site::query()->find($a)));
        DB::connection('mysql')->table('sites')->where('id', $a)->update(['user_id' => $stranger]);
        $this->assertSame([], self::store()->promptVariables(Site::query()->find($a)));
    }

    public function test_a_website_without_a_business_keeps_its_prompt_variables(): void
    {
        $owner = $this->user();
        [$bound, $free] = [Site::query()->find($this->site($owner)), Site::query()->find($this->site($owner))];
        $vars = static fn (Site $s): array => app(SiteDomainPromptContextService::class)->promptVariablesForSite($s);
        $before = [$vars($bound), $vars($free)];
        self::store()->save($owner, ['name' => 'Xưởng Mẫu', 'site_ids' => [$bound->id], 'facts' => [self::fact('experience', 'hơn 20 năm'), self::fact('moq', '300 sản phẩm', ['status' => 'pending'])]], 1, [$bound->id, $free->id]);
        $this->assertSame($before[1], $vars($free));
        $after = $vars($bound);
        $this->assertSame('xuong-mau@1', $after['business_facts_ref']);
        $this->assertStringContainsString('Kinh nghiệm: hơn 20 năm', $after['business_facts']);
        $this->assertStringNotContainsString('300', $after['business_facts'], 'a value that waits for confirmation is not told to a writer');
        unset($after['business_facts'], $after['business_facts_ref']);
        $this->assertSame($before[0], $after, 'the description and the CTA of the website stay as they were');
    }

    public function test_a_website_can_move_to_another_business(): void
    {
        $owner = $this->user();
        $site = $this->site($owner);
        self::store()->save($owner, ['name' => 'Một', 'site_ids' => [$site], 'facts' => []], 1, [$site]);
        self::store()->save($owner, ['key' => 'mot', 'name' => 'Một', 'site_ids' => [], 'facts' => [], 'expected_version' => 1], 1, [$site]);
        $this->assertNull(self::store()->forSite(Site::query()->find($site)));
        self::store()->save($owner, ['name' => 'Hai', 'site_ids' => [$site], 'facts' => []], 1, [$site]);
        $this->assertSame('hai', self::store()->forSite(Site::query()->find($site))['key']);
        $this->assertSame(['Hai', 'Một'], array_column(self::store()->all($owner, [$site]), 'name'));
    }

    public function test_facts_that_could_not_be_read_are_not_a_website_without_facts(): void
    {
        $owner = $this->user();
        $with = Site::query()->findOrFail($this->site($owner));
        $without = Site::query()->findOrFail($this->site($owner));
        self::store()->save($owner, ['name' => 'Xưởng Lane Đọc', 'site_ids' => [(int) $with->id], 'facts' => [self::fact('address', '12 Đường Mẫu')]], $owner, [(int) $with->id]);
        $this->assertSame('ok', self::store()->read($with)['status']);
        $this->assertSame(['status' => 'missing', 'facts' => null], self::store()->read($without));
        $this->assertSame(['status' => 'missing', 'facts' => null], self::store()->read(null));

        DB::connection(self::SEO)->rollBack();
        $port = config('database.connections.'.self::SEO.'.port');
        $ready = new \ReflectionProperty(BusinessFactVersions::class, 'ready');
        try {
            Config::set('database.connections.'.self::SEO.'.port', 1); // nothing listens there
            DB::purge(self::SEO);
            foreach ([true, false] as $known) { // a process that has seen the table before, and a new one
                $ready->setValue(null, $known);
                $this->assertSame(['status' => 'unreadable', 'facts' => null], self::store()->read($with));
                $this->assertSame([], self::store()->promptVariables($with), 'writing goes on');
                try {
                    self::store()->all($owner, [(int) $with->id]);
                    $this->fail('The list must not come back empty.');
                } catch (\Illuminate\Database\QueryException) {
                }
            }
        } finally {
            Config::set('database.connections.'.self::SEO.'.port', $port);
            DB::purge(self::SEO);
            $ready->setValue(null, false);
        }
    }
}
