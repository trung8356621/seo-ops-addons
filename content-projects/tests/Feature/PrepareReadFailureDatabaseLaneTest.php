<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGscIntelligence;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchInputCollector;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAgentContextService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** "Could not be read" is never told as "there is none", neither to the Agent nor through context_ref. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PrepareReadFailureDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const SITE = 990041;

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
    }

    /** Nothing listens on this port: every read of the SEO database fails, the core database still answers. */
    private function breakSeoDatabase(): void
    {
        Config::set('database.connections.'.self::SEO.'.port', 1);
        DB::purge(self::SEO);
    }

    /** @param list<string> $broken */
    private function layers(array $broken = []): void
    {
        $this->app->instance(PrepareLayerReader::class, (new PrepareLayerReader)->withSource(static function (string $layer) use ($broken): ?array {
            if (in_array($layer, $broken, true)) {
                throw new \RuntimeException('SQLSTATE[08006] connection lost');
            }

            return match ($layer) {
                'industry_context' => ['available' => true, 'industry_context_key' => 'balo', 'core_revision_id' => 3, 'name' => 'Balo'],
                'market_research' => ['available' => true, 'snapshot_ref' => 'mrsn_1', 'version' => 2, 'approved_at' => '2026-12-23', 'sections' => []],
                'website_direction' => ['version' => 4, 'confirmed_at' => '2026-12-23', 'direction' => 'Bán sỉ'],
                'master_strategy' => ['version' => 5, 'approved_at' => '2026-12-24', 'body' => []],
                'keyword_foundation' => ['unlocked' => true, 'run_ref' => 'fnd_1', 'verified_at' => '2026-12-24'],
                default => null,
            };
        }));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function layerNames(): array
    {
        return [
            'industry' => ['industry_context', 'Kiến thức ngành'], 'research' => ['market_research', 'Nghiên cứu thị trường'],
            'direction' => ['website_direction', 'Định hướng website'], 'strategy' => ['master_strategy', 'Chiến lược chủ đề'],
            'keywords' => ['keyword_foundation', 'Kho từ khóa'],
        ];
    }

    #[DataProvider('layerNames')]
    public function test_a_layer_that_could_not_be_read_stops_the_context_instead_of_looking_missing(string $layer, string $label): void
    {
        $this->layers();
        $context = app(PlanningAgentContextService::class)->cluster(1, [self::SITE]);
        $this->assertSame([], $context['sites'][0]['missing']);

        $this->layers([$layer]);
        try {
            app(PlanningAgentContextService::class)->cluster(1, [self::SITE]);
            $this->fail('A failed read must not give a context_ref.');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Chưa đọc được '.$label.' của website #'.self::SITE.'.', $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
        }
        if ($layer !== 'industry_context') { // site() does not carry the industry
            $this->expectExceptionMessage('Chưa đọc được '.$label);
            app(PlanningAgentContextService::class)->site(self::SITE);
        }

        $this->layers();
        $this->assertSame($context['context_ref'], app(PlanningAgentContextService::class)->cluster(1, [self::SITE])['context_ref']);
    }

    public function test_the_real_services_on_a_broken_database_are_unreadable_too(): void
    {
        $missing = app(PlanningAgentContextService::class)->cluster(1, [self::SITE])['sites'][0]['missing'];
        $this->assertSame(['industry_context', 'website_direction', 'master_strategy', 'market_research'], $missing, 'nothing approved: missing, no error');

        $this->breakSeoDatabase();
        $this->expectExceptionMessage('Chưa đọc được ');
        app(PlanningAgentContextService::class)->cluster(1, [self::SITE]);
    }

    public function test_published_articles_that_could_not_be_read_do_not_change_the_context_ref(): void
    {
        $this->layers();
        $this->breakSeoDatabase();
        $this->expectExceptionMessage('Chưa đọc được danh sách bài đã đăng của website #'.self::SITE);
        app(PlanningAgentContextService::class)->cluster(1, [self::SITE]);
    }

    public function test_queries_of_search_console_that_could_not_be_read_are_not_an_empty_list(): void
    {
        $gsc = app(MarketResearchGscIntelligence::class);
        $this->assertTrue($gsc->queries(self::SITE, ['balo'])['available']);
        $this->breakSeoDatabase();
        $site = $gsc->forSites([self::SITE])['sites'][self::SITE];
        $this->assertSame('read_failed', $site['queries']['error'] ?? null);
        $this->expectException(\Illuminate\Database\QueryException::class);
        $gsc->queries(self::SITE, ['balo']);
    }

    public function test_candidates_that_could_not_be_read_are_named(): void
    {
        $this->layers();
        $fine = app(PlanningAgentContextService::class)->site(self::SITE);
        $this->assertSame([], $fine['read_errors']);

        $this->app->bind(PlanningCandidatePoolService::class, static fn () => throw new \RuntimeException('connection lost'));
        $site = app(PlanningAgentContextService::class)->site(self::SITE);
        $this->assertSame(['candidates.new', 'candidates.rewrite'], $site['read_errors']);
        $this->assertSame(['available' => false, 'status' => 'unreadable', 'reason' => 'read_failed'], $site['candidates']['new']);
    }

    /** @return array{input: array<string, mixed>, sources: list<array<string, mixed>>, capabilities: array<string, mixed>} */
    private static function collect(callable $gsc): array
    {
        $collector = new MarketResearchInputCollector;
        $collector->setIndustrySource(static fn (): array => ['available' => false]);
        $collector->setDriveStatusSource(static fn (): array => ['available' => false, 'status' => 'not_connected']);
        $collector->setGscSource($gsc);

        return $collector->collect(1, [
            'industry_context_key' => 'balo', 'name' => 'Balo', 'core_revision_id' => 3, 'site_ids' => [11, 12],
            'sites' => [['site_id' => 11, 'domain' => 'a.test'], ['site_id' => 12, 'domain' => 'b.test']],
        ], null);
    }

    public function test_search_console_that_could_not_be_read_is_not_a_website_without_search_console(): void
    {
        $failed = self::collect(static fn () => throw new \RuntimeException('connection lost'));
        foreach ($failed['input']['sites'] as $site) {
            $this->assertSame([false, 'unreadable', 'read_failed'], [$site['gsc']['available'], $site['gsc']['status'], $site['gsc']['reason']]);
            $this->assertStringStartsWith('Chưa đọc được dữ liệu Search Console', $site['gsc']['limitations'][0]);
        }
        $status = $failed['capabilities']['statuses']['gsc'];
        $this->assertSame(['unavailable', 'read_failed', [11, 12]], [$status['status'], $status['detail'], $status['unreadable_site_ids']]);

        // The reader of Search Console swallows a failure of one part and marks it: website 12 has its daily numbers only.
        $partly = self::collect(static fn (): array => ['window' => ['start' => 'a', 'end' => 'b'], 'sites' => [
            11 => ['site_id' => 11, 'available' => false, 'performance' => ['days_with_data' => 0, 'source' => 'none'], 'queries' => ['available' => false], 'limitations' => ['Dữ liệu hiệu suất có 0/365 ngày; x']],
            12 => ['site_id' => 12, 'available' => true, 'performance' => ['days_with_data' => 365, 'source' => 'website_performance'], 'queries' => ['available' => false, 'error' => 'read_failed'], 'limitations' => ['Chỉ có tối đa 12 tháng']],
        ]]);
        [$none, $half] = array_column($partly['input']['sites'], 'gsc');
        $this->assertArrayNotHasKey('status', $none, 'no data is no failure');
        $this->assertSame(['Dữ liệu hiệu suất có 0/365 ngày; x'], $none['limitations']);
        $this->assertSame([true, 'unreadable'], [$half['available'], $half['status']]);
        $this->assertStringContainsString('danh sách truy vấn', $half['limitations'][0]);
        $this->assertSame('Chỉ có tối đa 12 tháng', $half['limitations'][1]);
        $status = $partly['capabilities']['statuses']['gsc'];
        $this->assertSame(['verified', 'read_failed', [12]], [$status['status'], $status['detail'], $status['unreadable_site_ids']]);

        $daily = self::collect(static fn (): array => ['window' => null, 'sites' => array_fill_keys([11, 12], ['available' => false, 'performance' => ['days_with_data' => 0, 'source' => 'error'], 'queries' => ['available' => false], 'limitations' => ['Dữ liệu hiệu suất có 0/365 ngày; x']])]);
        $this->assertCount(1, $daily['input']['sites'][0]['gsc']['limitations'], 'an unread year is not told as 0 days');
    }
}
