<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityCatalog;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityStore;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceException;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceService;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceStore;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiQuotaLedger;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSerpProviderConnection;
use Tests\TestCase;

/**
 * Base for the shared API Capability and Evidence tests. HTTP is faked everywhere: no provider request is billed.
 * The SerpApi key must never appear in any result or stored row.
 */
abstract class ApiEvidenceTestCase extends TestCase
{
    protected const OWNER = 77;

    protected const OTHER_OWNER = 88;

    protected const KEY = 'test-serpapi-key-should-never-leak';

    protected const FIXTURE = __DIR__.'/../Fixtures/serp-evidence-SERP-5d40e9a9.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDatabase();
        $core = Schema::connection('mysql');
        $core->dropIfExists('seo_serp_provider_connections');
        $core->create('seo_serp_provider_connections', function (Blueprint $table): void {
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
        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_api_quota_ledger', 'seo_api_evidence', 'seo_api_capabilities'] as $t) {
            $seo->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_19_160000_create_seo_api_capability_evidence_tables.php')->up();
    }

    protected function configureDatabase(): void
    {
        config([
            'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'database.connections.omi_seo_ai' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
        ]);
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
    }

    protected function connect(string $status = 'active', int $owner = self::OWNER): SeoSerpProviderConnection
    {
        return SeoSerpProviderConnection::query()->create(['user_id' => $owner, 'provider' => 'serpapi', 'name' => 'SerpApi', 'api_key' => self::KEY, 'status' => $status, 'default_country' => 'vn', 'default_language' => 'vi']);
    }

    /** @return array<string, mixed> */
    protected function serpBody(string $q, string $id = 'abc123def456'): array
    {
        return [
            'search_metadata' => ['id' => $id, 'status' => 'Success', 'created_at' => '2026-12-19 08:00:00 UTC', 'processed_at' => '2026-12-19 08:00:01 UTC', 'json_endpoint' => 'https://serpapi.com/searches/'.$id.'.json', 'google_url' => 'https://www.google.com.vn/search?q='.urlencode($q), 'total_time_taken' => 1.2],
            'search_parameters' => ['engine' => 'google', 'q' => $q, 'gl' => 'vn', 'hl' => 'vi'],
            'organic_results' => [
                ['position' => 1, 'title' => 'Xưởng A', 'link' => 'https://www.xuong-a.example.vn/balo', 'snippet' => 'May balo'],
                ['position' => 2, 'title' => 'Shop B', 'link' => 'https://shop-b.example.vn/x', 'snippet' => 'Giá'],
            ],
            'related_questions' => [['question' => 'May balo giá bao nhiêu?', 'link' => 'https://xuong-a.example.vn/faq']],
            'related_searches' => [['query' => 'may balo theo yêu cầu giá rẻ']],
        ];
    }

    /** Fake SerpApi: account (credits), search by engine. Returns the counter of search requests. */
    protected function fakeSerpApi(int $credits = 250, ?callable $search = null): \ArrayObject
    {
        $n = new \ArrayObject(['search' => 0]);
        Http::fake([
            'serpapi.com/account.json*' => Http::response(['total_searches_left' => $credits, 'this_month_usage' => 0, 'plan_name' => 'Free Plan']),
            'serpapi.com/search.json*' => function (Request $req) use ($n, $search) {
                $n['search']++;
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return $search !== null ? $search($q, $n['search']) : Http::response($this->serpBody((string) $q['q'], 'sid'.$n['search'].'xxxxxx'));
            },
        ]);

        return $n;
    }

    protected function svc(): ApiEvidenceService
    {
        return app(ApiEvidenceService::class);
    }

    /** @return array<string, mixed> */
    protected function fixture(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE), true);
    }
}
