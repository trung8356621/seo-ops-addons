<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchException;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchSerpEvidence;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchToolAccess;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchWorkflow;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSerpProviderConnection;
use Tests\TestCase;

/**
 * Market Research tool readiness + SERP Quick Audit on the existing SerpApi API connection (HTTP faked: no search
 * is billed). The SerpApi key must never appear in any result.
 */
final class MarketResearchToolAccessTest extends TestCase
{
    private const OWNER = 77;

    private const KEY = 'test-serpapi-key-should-never-leak';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql');
        Schema::connection('mysql')->dropIfExists('seo_serp_provider_connections');
        Schema::connection('mysql')->create('seo_serp_provider_connections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('provider', 32)->index();
            $table->string('name');
            $table->text('api_key')->nullable();
            $table->string('status')->default('not_configured');
            $table->string('default_country', 8)->nullable();
            $table->string('default_language', 16)->nullable();
            $table->string('default_location')->nullable();
            $table->string('default_device', 16)->default('desktop');
            $table->unsignedSmallInteger('result_depth')->default(100);
            $table->boolean('is_global')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_rank_check_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        $this->evidenceTables();
    }

    private function evidenceTables(): void
    {
        config(['database.connections.omi_seo_ai' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('omi_seo_ai');
        (require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_19_160000_create_seo_api_capability_evidence_tables.php')->up();
    }

    private function connect(string $status = 'active'): void
    {
        SeoSerpProviderConnection::query()->create(['user_id' => self::OWNER, 'provider' => 'serpapi', 'name' => 'SerpApi', 'api_key' => self::KEY, 'status' => $status, 'default_country' => 'vn', 'default_language' => 'vi']);
    }

    /** @return array<string, mixed> */
    private function serpBody(string $q): array
    {
        return [
            'search_metadata' => ['id' => 'abc123', 'status' => 'Success', 'created_at' => '2026-12-19 08:00:00 UTC', 'processed_at' => '2026-12-19 08:00:01 UTC', 'json_endpoint' => 'https://serpapi.com/searches/abc123.json?x=1', 'google_url' => 'https://www.google.com.vn/search?q='.urlencode($q), 'total_time_taken' => 1.2],
            'search_parameters' => ['engine' => 'google', 'q' => $q, 'gl' => 'vn', 'hl' => 'vi'],
            'search_information' => ['total_results' => 1230000, 'query_displayed' => $q, 'organic_results_state' => 'Results for exact spelling'],
            'organic_results' => [
                ['position' => 1, 'title' => 'Xưởng may balo A', 'link' => 'https://xuong-a.example.vn/balo', 'displayed_link' => 'xuong-a.example.vn', 'snippet' => 'May balo theo yêu cầu'],
                ['position' => 2, 'title' => 'Balo quà tặng B', 'link' => 'https://shopee.vn/balo-b', 'snippet' => 'Giá tốt'],
            ],
            'related_questions' => [['question' => 'May balo giá bao nhiêu?', 'link' => 'https://xuong-a.example.vn/faq']],
            'local_results' => ['places' => [['title' => 'Xưởng C', 'address' => 'Q.12']]],
            'related_searches' => [['query' => 'may balo theo yêu cầu giá rẻ']],
            'popular_products' => [['title' => 'Balo X']],
        ];
    }

    public function test_normalize_keeps_features_provenance_and_never_reports_unobserved_as_absent(): void
    {
        $ev = MarketResearchSerpEvidence::normalize($this->serpBody('may balo'), ['engine' => 'google', 'q' => 'may balo', 'gl' => 'vn', 'hl' => 'vi', 'num' => 10]);
        $this->assertSame('may balo', $ev['query']);
        $this->assertCount(2, $ev['organic']);
        $this->assertSame('xuong-a.example.vn', $ev['organic'][0]['domain']);
        $this->assertSame('present', $ev['features']['related_questions']['status']);
        $this->assertSame(['May balo giá bao nhiêu? · https://xuong-a.example.vn/faq'], $ev['features']['related_questions']['sample']);
        $this->assertSame('present', $ev['features']['local_results']['status']);
        $this->assertSame('not_observed', $ev['features']['ads']['status'], 'missing block = not observed in this response, not "absent"');
        $this->assertSame('not_observed', $ev['features']['ai_overview']['status']);
        $this->assertSame(['popular_products'], $ev['present_unparsed'], 'unknown blocks are listed, not dropped');
        $this->assertSame('https://serpapi.com/searches/abc123.json', $ev['provenance']['json_endpoint']);
        $this->assertSame('abc123', $ev['provenance']['search_id']);
        $this->assertSame(['engine' => 'google', 'gl' => 'vn', 'hl' => 'vi', 'num' => 10], $ev['config']);
        $this->assertStringContainsString('không có nghĩa thị trường không có', $ev['limits']);
    }

    public function test_dry_run_shows_the_plan_and_remaining_searches_without_searching(): void
    {
        $this->connect();
        Http::fake(['serpapi.com/account.json*' => Http::response(['total_searches_left' => 250, 'this_month_usage' => 0, 'plan_name' => 'Free'])]);
        $r = app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['may balo', ' may balo ', 'balo quà tặng'], 'dry_run' => true]);
        $this->assertTrue($r['dry_run']);
        $this->assertSame(['may balo', 'balo quà tặng'], $r['plan']['queries'], 'trimmed and deduplicated');
        $this->assertSame(2, $r['plan']['requests']);
        $this->assertSame(250, $r['plan']['credits_remaining']);
        $this->assertSame('vn', $r['plan']['config']['gl']);
        Http::assertNotSent(fn (Request $req): bool => str_contains($req->url(), '/search.json'));
        $this->assertStringNotContainsString(self::KEY, json_encode($r));
    }

    public function test_run_returns_evidence_per_query_and_redacts_the_key_on_errors(): void
    {
        $this->connect();
        Http::fake([
            'serpapi.com/account.json*' => Http::sequence()->push(['total_searches_left' => 250])->push(['total_searches_left' => 248]),
            'serpapi.com/search.json*' => function (Request $req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return ($q['q'] ?? '') === 'loi'
                    ? Http::response(['error' => 'Invalid query for api_key='.self::KEY], 400)
                    : Http::response($this->serpBody((string) $q['q']));
            },
        ]);
        $r = app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['may balo', 'loi'], 'gl' => 'vn', 'hl' => 'vi']);
        $this->assertFalse($r['dry_run']);
        $this->assertSame(2, $r['requests_used']);
        $this->assertSame(248, $r['credits_after']);
        $this->assertTrue($r['results'][0]['ok']);
        $this->assertSame(MarketResearchSerpEvidence::CONTRACT, $r['results'][0]['evidence']['contract']);
        $this->assertFalse($r['results'][1]['ok']);
        $this->assertNull($r['results'][1]['evidence']);
        $this->assertStringContainsString('[redacted]', (string) $r['results'][1]['error']);
        $this->assertStringNotContainsString(self::KEY, json_encode($r));
        Http::assertSentCount(4);
    }

    public function test_refuses_without_an_active_connection_and_outside_one_to_three_queries(): void
    {
        $access = app(MarketResearchToolAccess::class);
        try {
            $access->quickAudit(self::OWNER, ['queries' => ['may balo']]);
            $this->fail('expected tool_not_connected');
        } catch (MarketResearchException $e) {
            $this->assertSame('tool_not_connected', $e->errorCode());
            $this->assertSame(409, $e->httpStatus());
            $this->assertStringStartsWith('/', (string) $e->details()['config_path']);
        }
        $this->connect('disabled');
        $this->expectExceptionObject(new MarketResearchException('quick_audit_queries_invalid', 'Quick Audit cần 1–3 truy vấn.', 422));
        $access->quickAudit(self::OWNER, ['queries' => ['a', 'b', 'c', 'd']]);
    }

    public function test_tools_lists_the_serpapi_connection_without_secrets(): void
    {
        $this->connect();
        Http::fake(['serpapi.com/account.json*' => Http::response(['total_searches_left' => 250])]);
        $t = app(MarketResearchToolAccess::class)->tools(self::OWNER);
        $serp = collect($t['tools'])->firstWhere('provider', 'serpapi');
        $this->assertTrue($serp['configured']);
        $this->assertTrue($serp['active']);
        $this->assertTrue($serp['quick_audit']);
        $this->assertSame(['serp_snapshot'], $serp['capabilities']);
        $this->assertStringStartsWith('/', $serp['config_path']);
        $this->assertFalse(collect($t['tools'])->firstWhere('provider', 'serper')['configured']);
        $this->assertStringNotContainsString(self::KEY, json_encode($t));
        $this->assertSame(3, $t['quick_audit_max_queries']);
    }

    public function test_workflow_exposes_tools_read_and_quick_audit_write(): void
    {
        $this->assertFalse(MarketResearchWorkflow::ACTIONS['tools']);
        $this->assertTrue(MarketResearchWorkflow::ACTIONS['serp-quick-audit']);
    }

    public function test_quick_audit_persists_evidence_server_side_and_a_second_client_reuses_it(): void
    {
        $this->connect();
        $searches = 0;
        Http::fake([
            'serpapi.com/account.json*' => Http::response(['total_searches_left' => 250]),
            'serpapi.com/search.json*' => function (Request $req) use (&$searches) {
                $searches++;
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return Http::response($this->serpBody((string) $q['q']));
            },
        ]);
        $first = app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['may balo'], 'session_ref' => 'mr_abc'], 5);
        $this->assertSame(1, $first['requests_used']);
        $ref = $first['results'][0]['ref'];
        $this->assertMatchesRegularExpression('/^SERP-[0-9a-f]{8}$/', $ref);
        $this->assertSame($ref, $first['results'][0]['evidence']['ref']);
        $this->assertFalse($first['results'][0]['reused']);
        $this->assertSame('mr_abc', DB::connection('omi_seo_ai')->table('seo_api_evidence')->value('consumer_ref'));

        // Another Desktop client of the same owner: dry run shows 0 requests, the run reuses the stored evidence.
        $plan = app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['May Balo'], 'dry_run' => true]);
        $this->assertSame(0, $plan['plan']['requests']);
        $this->assertSame($ref, $plan['plan']['reuse'][0]['ref']);
        $second = app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['may balo']]);
        $this->assertSame(0, $second['requests_used']);
        $this->assertTrue($second['results'][0]['reused']);
        $this->assertSame(1, $searches);

        $tools = app(MarketResearchToolAccess::class)->tools(self::OWNER);
        $tags = collect(collect($tools['tools'])->firstWhere('provider', 'serpapi')['capability_tags']);
        $this->assertSame('verified', $tags->first(fn (array $t): bool => $t['capability'] === 'serp_snapshot' && $t['operation'] === 'google')['state']);
        $this->assertSame('declared', $tags->firstWhere('operation', 'google_trends:TIMESERIES')['state']);
        $this->assertStringNotContainsString(self::KEY, json_encode($tools));
    }

    public function test_quick_audit_quota_refusal_is_a_market_research_error(): void
    {
        $this->connect();
        config(['search-intelligence.api_evidence.daily_requests' => 0]);
        Http::fake(['serpapi.com/account.json*' => Http::response(['total_searches_left' => 250])]);
        try {
            app(MarketResearchToolAccess::class)->quickAudit(self::OWNER, ['queries' => ['may balo']]);
            $this->fail('expected api_quota_exceeded');
        } catch (MarketResearchException $e) {
            $this->assertSame('api_quota_exceeded', $e->errorCode());
            $this->assertSame(429, $e->httpStatus());
        }
        Http::assertNotSent(fn (Request $req): bool => str_contains($req->url(), '/search.json'));
    }
}
