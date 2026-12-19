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

require_once __DIR__.'/ApiEvidenceTestCase.php';

/**
 * Shared API Capability and Evidence layer: recovery of SERP-5d40e9a9, reuse, quota, capability states, Trends.
 */
class ApiEvidenceTest extends ApiEvidenceTestCase
{
    public function test_desktop_ref_formula_matches_the_recorded_smoke_test_evidence(): void
    {
        $e = $this->fixture()['evidence'][0];
        $this->assertSame('SERP-5d40e9a9', $e['ref']);
        $this->assertSame('SERP-5d40e9a9', ApiEvidenceStore::ref('SERP', $e['provenance']['search_id'], $e['query'], $e['retrieved_at']));
        $this->assertSame([], $this->svc()->validateSerpRecord($e));
    }

    public function test_recover_validates_then_stores_serp_5d40e9a9_without_any_provider_request(): void
    {
        Http::fake();
        $conn = $this->connect();
        $records = $this->fixture()['evidence'];

        $dry = $this->svc()->recoverSerp(self::OWNER, $records, ['connection_ref' => 'serp:'.$conn->id, 'dry_run' => true]);
        $this->assertTrue($dry['dry_run']);
        $this->assertTrue($dry['results'][0]['would_store']);
        $this->assertSame(8, $dry['results'][0]['organic']);
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_api_evidence')->count(), 'dry run stores nothing');

        $r = $this->svc()->recoverSerp(self::OWNER, $records, ['connection_ref' => 'serp:'.$conn->id, 'source_file_sha256' => hash_file('sha256', self::FIXTURE)]);
        $this->assertSame(0, $r['requests_used']);
        $this->assertTrue($r['results'][0]['ok']);
        $this->assertFalse($r['results'][0]['duplicate']);
        Http::assertNothingSent();

        $stored = app(ApiEvidenceStore::class)->get(self::OWNER, 'SERP-5d40e9a9');
        $this->assertSame('recovered', $stored['origin']);
        $this->assertSame(0, $stored['requests_used']);
        $this->assertSame('6b26308d92b329cc54b4b1dc', $stored['provider_request_id']);
        $this->assertSame('2026-12-19T07:21:55+00:00', $stored['retrieved_at'], 'original retrieval time is kept');
        $this->assertSame('2026-12-26T07:21:55+00:00', $stored['fresh_until'], 'freshness counts from retrieval, not recovery');
        $this->assertSame('in túi vải không dệt', $stored['payload']['query']);
        $this->assertSame('present', $stored['payload']['features']['ai_overview']['status']);
        $this->assertSame(hash_file('sha256', self::FIXTURE), $stored['provenance_meta']['source_file_sha256']);
        $this->assertNull(app(ApiEvidenceStore::class)->get(self::OTHER_OWNER, 'SERP-5d40e9a9'), 'owner scoped');

        $cap = collect(app(ApiCapabilityStore::class)->list(self::OWNER, 'serp:'.$conn->id))->firstWhere('capability', 'serp_snapshot');
        $this->assertSame('verified', $cap['state']);
        $this->assertSame('recovery', $cap['source']);
        $this->assertSame('SERP-5d40e9a9', $cap['evidence_ref']);

        $again = $this->svc()->recoverSerp(self::OWNER, $records, ['connection_ref' => 'serp:'.$conn->id]);
        $this->assertTrue($again['results'][0]['duplicate']);
        $this->assertFalse($again['results'][0]['conflict']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_evidence')->count());
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->count(), 'recovery is not a provider request');
    }

    public function test_recover_refuses_tampered_or_secret_bearing_records(): void
    {
        $e = $this->fixture()['evidence'][0];
        $tampered = $e;
        $tampered['query'] = 'in túi vải';
        $secret = $e;
        $secret['provenance']['google_url'] = 'https://serpapi.com/search.json?api_key=abcdef1234567890';
        $future = $e;
        $future['retrieved_at'] = now()->addDay()->toIso8601String();
        $future['ref'] = ApiEvidenceStore::ref('SERP', $e['provenance']['search_id'], $e['query'], $future['retrieved_at']);
        $wrongProvider = $e;
        $wrongProvider['provenance']['provider'] = 'serper';

        $r = $this->svc()->recoverSerp(self::OWNER, [$tampered, $secret, $future, $wrongProvider]);
        $this->assertContains('ref_mismatch', $r['results'][0]['issues']);
        $this->assertContains('secret_present', $r['results'][1]['issues']);
        $this->assertContains('retrieved_at_invalid', $r['results'][2]['issues']);
        $this->assertContains('provider_not_serpapi', $r['results'][3]['issues']);
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_api_evidence')->count());
    }

    public function test_recover_command_dry_run_then_store(): void
    {
        Http::fake();
        // Addon providers are discovered at runtime in production; register the command the same way they would.
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->registerCommand($this->app->make(\Omnichannel\Addons\SearchIntelligence\Console\ApiEvidenceRecoverCommand::class));
        $conn = $this->connect();
        $this->assertSame(0, Artisan::call('seo-ops:api-evidence:recover', ['file' => self::FIXTURE, '--owner' => self::OWNER, '--connection-ref' => 'serp:'.$conn->id, '--dry-run' => true]));
        $this->assertSame(0, DB::connection('omi_seo_ai')->table('seo_api_evidence')->count());
        $this->assertSame(0, Artisan::call('seo-ops:api-evidence:recover', ['file' => self::FIXTURE, '--owner' => self::OWNER, '--connection-ref' => 'serp:'.$conn->id, '--only' => 'SERP-5d40e9a9']));
        $this->assertStringContainsString('SERP-5d40e9a9', Artisan::output());
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_evidence')->count());
        Http::assertNothingSent();
    }

    public function test_recovered_evidence_is_reused_by_a_later_identical_search_at_zero_cost(): void
    {
        $this->travelTo('2026-12-20 09:00:00');
        $conn = $this->connect();
        $this->svc()->recoverSerp(self::OWNER, $this->fixture()['evidence'], ['connection_ref' => 'serp:'.$conn->id]);
        $n = $this->fakeSerpApi();

        $plan = $this->svc()->serpSearch(self::OWNER, ['queries' => ['In túi vải  không dệt'], 'gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'dry_run' => true]);
        $this->assertSame(0, $plan['plan']['requests'], 'same query/config (case and spaces normalized) is reused');
        $this->assertSame('SERP-5d40e9a9', $plan['plan']['reuse'][0]['ref']);

        $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['in túi vải không dệt'], 'gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop']);
        $this->assertSame(0, $r['requests_used']);
        $this->assertSame(1, $r['reused']);
        $this->assertTrue($r['results'][0]['reused']);
        $this->assertSame('SERP-5d40e9a9', $r['results'][0]['ref']);
        $this->assertSame(8, count($r['results'][0]['evidence']['organic']));
        $this->assertSame(0, $n['search']);
        Http::assertNotSent(fn (Request $req): bool => str_contains($req->url(), '/search.json'));

        $this->travelTo('2026-12-27 09:00:00');
        $stale = $this->svc()->serpSearch(self::OWNER, ['queries' => ['in túi vải không dệt'], 'gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'dry_run' => true]);
        $this->assertSame(1, $stale['plan']['requests'], 'evidence past fresh_until is not reused');
    }

    public function test_live_search_persists_evidence_ledger_and_verification_and_dedupes(): void
    {
        $conn = $this->connect();
        $n = $this->fakeSerpApi();
        $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo', ' may balo ', 'balo quà tặng']], ['consumer' => 'market-research', 'consumer_ref' => 'mr_x', 'actor_user_id' => 5]);
        $this->assertSame(2, $r['requests_used'], 'duplicates collapse before any request');
        $this->assertSame(2, $n['search']);
        $this->assertCount(2, $r['refs']);
        $this->assertMatchesRegularExpression('/^SERP-[0-9a-f]{8}$/', $r['results'][0]['ref']);
        $this->assertSame($r['results'][0]['ref'], $r['results'][0]['evidence']['ref']);
        $ev = $r['results'][0]['evidence'];
        $this->assertSame($r['results'][0]['ref'], ApiEvidenceStore::ref('SERP', $ev['provenance']['search_id'], 'may balo', $ev['retrieved_at']), 'server ref follows the Desktop formula');

        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_api_evidence')->where('origin', 'live')->count());
        $this->assertSame(2, (int) DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'used')->sum('requests'));
        $this->assertSame('mr_x', DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->value('consumer_ref'));
        $cap = app(ApiCapabilityStore::class)->best(self::OWNER, 'serp_snapshot');
        $this->assertSame('verified', $cap['effective_state']);
        $this->assertSame('quick_audit', $cap['source']);

        $again = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
        $this->assertSame(0, $again['requests_used']);
        $this->assertSame(2, $n['search'], 'second client gets stored evidence');
        $forced = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo'], 'force_refresh' => true]);
        $this->assertSame(1, $forced['requests_used']);

        $this->assertStringNotContainsString(self::KEY, json_encode($r).json_encode(DB::connection('omi_seo_ai')->table('seo_api_evidence')->get()).json_encode(DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->get()));
        $this->assertSame('serp:'.$conn->id, $r['plan']['connection_ref']);
    }

    public function test_quota_guard_refuses_before_any_request(): void
    {
        $this->connect();
        config(['search-intelligence.api_evidence.daily_requests' => ['serpapi' => 2]]);
        $n = $this->fakeSerpApi(250);
        $this->svc()->serpSearch(self::OWNER, ['queries' => ['a1', 'a2']]);
        try {
            $this->svc()->serpSearch(self::OWNER, ['queries' => ['a3']]);
            $this->fail('expected api_quota_exceeded');
        } catch (ApiEvidenceException $e) {
            $this->assertSame('api_quota_exceeded', $e->errorCode());
            $this->assertSame(429, $e->httpStatus());
            $this->assertSame('daily_cap', $e->details()['reason']);
        }
        $this->assertSame(2, $n['search']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'refused')->count());
        $dry = $this->svc()->serpSearch(self::OWNER, ['queries' => ['a3'], 'dry_run' => true]);
        $this->assertFalse($dry['plan']['budget']['allowed']);
        $this->assertSame(0, $this->svc()->serpSearch(self::OWNER, ['queries' => ['a1']])['requests_used'], 'reuse is always allowed');
    }

    public function test_provider_credits_guard(): void
    {
        $this->connect();
        $n = $this->fakeSerpApi(1);
        $this->expectExceptionObject(new ApiEvidenceException('api_quota_exceeded', 'Nhà cung cấp chỉ còn 1 lượt, cần 2.', 429));
        try {
            $this->svc()->serpSearch(self::OWNER, ['queries' => ['b1', 'b2']]);
        } finally {
            $this->assertSame(0, $n['search']);
        }
    }

    public function test_transient_error_keeps_verified_state_but_auth_error_fails_it(): void
    {
        $conn = $this->connect();
        $this->fakeSerpApi(250, fn (array $q, int $i) => match ($q['q']) {
            'ok' => Http::response($this->serpBody('ok', 'okid000000')),
            'busy' => Http::response(['error' => 'Too many requests'], 429),
            default => Http::response(['error' => 'Invalid API key. api_key='.self::KEY], 401),
        });
        $this->svc()->serpSearch(self::OWNER, ['queries' => ['ok']]);
        $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['busy']]);
        $this->assertFalse($r['results'][0]['ok']);
        $store = app(ApiCapabilityStore::class);
        $cap = collect($store->list(self::OWNER, 'serp:'.$conn->id))->first(fn (array $c): bool => $c['capability'] === 'serp_snapshot' && $c['operation'] === 'google');
        $this->assertSame('verified', $cap['state'], '429 does not unverify');
        $this->assertNotNull($cap['last_error']);
        $bad = $this->svc()->serpSearch(self::OWNER, ['queries' => ['auth']]);
        $this->assertStringNotContainsString(self::KEY, json_encode($bad));
        $cap = collect($store->list(self::OWNER, 'serp:'.$conn->id))->first(fn (array $c): bool => $c['capability'] === 'serp_snapshot' && $c['operation'] === 'google');
        $this->assertSame('failed', $cap['state']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'used')->count());
        $this->assertSame(2, DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'failed')->count(), 'failed requests still count against quota');
    }

    public function test_capabilities_overview_declares_serpapi_trends_and_indirect_capabilities_unverified(): void
    {
        $conn = $this->connect();
        $o = $this->svc()->overview(self::OWNER);
        $serp = collect($o['connections'])->firstWhere('connection_ref', 'serp:'.$conn->id);
        $this->assertTrue($serp['configured']);
        $caps = collect($serp['capabilities']);
        $this->assertSame(['competitor_discovery', 'keyword_ideas', 'serp_snapshot', 'trend_tool'], $caps->pluck('capability')->unique()->sort()->values()->all());
        $this->assertTrue($caps->every(fn (array $c): bool => $c['state'] === 'declared'), 'nothing is verified without a request');
        $trends = $caps->firstWhere('operation', 'google_trends:TIMESERIES');
        $this->assertSame(1, $trends['requests_per_call']);
        $this->assertSame('trend_tool', $trends['market_research_capability']);
        $this->assertTrue($caps->firstWhere('operation', 'derived:serp_domains')['derived']);
        $this->assertNull($caps->firstWhere('capability', 'keyword_volume_tool'), 'SerpApi never claims volume');
        $this->assertTrue($serp['discovery']['due']);
        $this->svc()->overview(self::OWNER);
        $this->assertSame(6, DB::connection('omi_seo_ai')->table('seo_api_capabilities')->count(), 'declaration sync is idempotent');
        $this->assertStringNotContainsString(self::KEY, json_encode($o));
    }

    public function test_agent_discovery_proposes_but_never_verifies_and_is_recorded_once(): void
    {
        $conn = $this->connect();
        $ref = 'serp:'.$conn->id;
        $task = $this->svc()->discoveryTask(self::OWNER, $ref);
        $this->assertTrue($task['status']['due']);
        $this->assertContains('https://serpapi.com/google-trends-api', $task['documentation']);

        $r = $this->svc()->propose(self::OWNER, $ref, [
            ['capability' => 'trend_tool', 'operation' => 'google_trends:TIMESERIES', 'reason' => 'Docs list engine=google_trends with data_type TIMESERIES', 'doc_url' => 'https://serpapi.com/google-trends-api'],
            ['capability' => 'keyword_ideas', 'operation' => 'google_trends:RELATED_QUERIES', 'reason' => 'related queries top/rising'],
            ['capability' => 'keyword_volume_tool', 'operation' => 'google', 'reason' => 'x', 'doc_url' => 'http://evil.example/?api_key=1'],
            ['capability' => 'teleport', 'operation' => 'x', 'reason' => 'x'],
            ['capability' => 'serp_snapshot', 'operation' => 'derived:fake', 'reason' => 'x'],
        ], 'opencode', 'SerpApi docs reviewed');
        $this->assertSame(['discovered', 'created'], [$r['accepted'][0]['state'], $r['accepted'][1]['result']]);
        $this->assertSame(['invalid_doc_url', 'unknown_capability', 'invalid_operation'], array_column($r['rejected'], 'code'));

        $store = app(ApiCapabilityStore::class);
        $trends = collect($store->list(self::OWNER, $ref))->firstWhere('operation', 'google_trends:TIMESERIES');
        $this->assertSame('discovered', $trends['state']);
        $this->assertSame('agent', $trends['source']);
        $this->assertFalse($this->svc()->discoveryTask(self::OWNER, $ref)['status']['due'], 'pass recorded: no re-discovery each turn');

        // An agent cannot override a verified or failed state.
        $store->recordCheck(self::OWNER, $ref, 'serpapi', 'serp_snapshot', 'google', false, null, 'Invalid plan');
        $this->svc()->propose(self::OWNER, $ref, [['capability' => 'serp_snapshot', 'operation' => 'google', 'reason' => 'docs say so']], 'opencode');
        $this->assertSame('failed', collect($store->list(self::OWNER, $ref))->first(fn (array $c): bool => $c['capability'] === 'serp_snapshot' && $c['operation'] === 'google')['state']);

        $this->travel(31)->days();
        $this->assertSame('expired', $this->svc()->discoveryTask(self::OWNER, $ref)['status']['reason']);
    }

    public function test_verified_capability_becomes_stale_after_ttl(): void
    {
        $conn = $this->connect();
        $store = app(ApiCapabilityStore::class);
        $store->recordCheck(self::OWNER, 'serp:'.$conn->id, 'serpapi', 'serp_snapshot', 'google', true, 'SERP-00000000');
        $this->travel(ApiCapabilityCatalog::VERIFIED_TTL_DAYS + 1)->days();
        $row = $store->best(self::OWNER, 'serp_snapshot');
        $this->assertSame('verified', $row['state']);
        $this->assertSame('stale', $row['effective_state']);
    }

    public function test_trends_and_autocomplete_are_normalized_persisted_and_never_volume(): void
    {
        $conn = $this->connect();
        $seen = [];
        $this->fakeSerpApi(250, function (array $q) use (&$seen) {
            $seen[] = $q;

            return match ($q['engine']) {
                'google_trends' => ($q['data_type'] ?? '') === 'RELATED_QUERIES'
                    ? Http::response(['search_metadata' => ['id' => 'trq0000001', 'status' => 'Success'], 'related_queries' => ['top' => [['query' => 'túi vải không dệt giá rẻ', 'value' => '100', 'extracted_value' => 100]], 'rising' => [['query' => 'túi vải in logo', 'value' => '+250%', 'extracted_value' => 250]]]])
                    : Http::response(['search_metadata' => ['id' => 'trt0000001', 'status' => 'Success'], 'interest_over_time' => ['timeline_data' => [['date' => 'Jan 2026', 'timestamp' => '1767225600', 'values' => [['query' => 'túi vải', 'value' => '55', 'extracted_value' => 55]]]], 'averages' => [['query' => 'túi vải', 'value' => 55]]]]),
                'google_autocomplete' => Http::response(['search_metadata' => ['id' => 'acp0000001', 'status' => 'Success'], 'suggestions' => [['value' => 'túi vải canvas', 'relevance' => 601, 'type' => 'QUERY']]]),
                default => Http::response(['error' => 'unexpected'], 400),
            };
        });
        $ts = $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_trends:TIMESERIES', 'queries' => ['túi vải'], 'geo' => 'VN']);
        $this->assertSame(1, $ts['requests_used']);
        $ev = $ts['results'][0]['evidence'];
        $this->assertMatchesRegularExpression('/^TRD-[0-9a-f]{8}$/', $ts['results'][0]['ref']);
        $this->assertSame('relative_interest_0_100', $ev['unit']);
        $this->assertSame(55, $ev['timeline'][0]['values']['túi vải']);
        $this->assertStringContainsString('Không phải volume', $ev['limits']);
        $this->assertSame('VN', $seen[0]['geo']);
        $this->assertSame('today 12-m', $seen[0]['date']);
        $this->assertArrayNotHasKey('location', $seen[0], 'only whitelisted engine parameters are forwarded');

        $rq = $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_trends:RELATED_QUERIES', 'queries' => ['túi vải']]);
        $this->assertSame('túi vải in logo', $rq['results'][0]['evidence']['related_queries']['rising'][0]['query']);
        $ac = $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_autocomplete', 'queries' => ['túi vải']]);
        $this->assertMatchesRegularExpression('/^KWI-[0-9a-f]{8}$/', $ac['results'][0]['ref']);

        $store = app(ApiCapabilityStore::class);
        $this->assertSame('verified', collect($store->list(self::OWNER, 'serp:'.$conn->id))->firstWhere('operation', 'google_trends:TIMESERIES')['state']);
        $this->assertSame('declared', collect($store->list(self::OWNER, 'serp:'.$conn->id))->firstWhere('operation', 'google')['state'], 'Trends success does not verify SERP');
        $this->assertSame(0, $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_trends:TIMESERIES', 'queries' => ['túi vải'], 'geo' => 'vn'])['requests_used'], 'trends evidence reused');

        $this->expectExceptionObject(new ApiEvidenceException('unsupported_operation', 'Chỉ hỗ trợ google_trends:TIMESERIES, google_trends:RELATED_QUERIES, google_autocomplete.', 422));
        $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_shopping', 'queries' => ['x']]);
    }

    public function test_aggregate_builds_competitors_and_keyword_ideas_from_stored_evidence_at_zero_cost(): void
    {
        $conn = $this->connect();
        $this->svc()->recoverSerp(self::OWNER, $this->fixture()['evidence'], ['connection_ref' => 'serp:'.$conn->id]);
        $this->fakeSerpApi();
        $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
        Http::fake();
        $agg = app(ApiEvidenceStore::class)->aggregate(self::OWNER);
        Http::assertNothingSent();
        $this->assertSame(0, $agg['requests_used']);
        $this->assertCount(2, $agg['evidence_refs']);
        $canavi = collect($agg['competitor_domains'])->firstWhere('domain', 'canavibag.com');
        $this->assertSame(1, $canavi['best_position']);
        $this->assertSame(['SERP-5d40e9a9'], $canavi['refs']);
        $this->assertNotNull(collect($agg['competitor_domains'])->firstWhere('domain', 'xuong-a.example.vn'), 'www. is folded');
        $this->assertNotNull(collect($agg['keyword_ideas'])->firstWhere('keyword', 'may balo theo yêu cầu giá rẻ'));
        $this->assertStringContainsString('không phải traffic', $agg['limits']);
    }

    public function test_store_refuses_secrets_and_cross_owner_identity(): void
    {
        $store = app(ApiEvidenceStore::class);
        $base = ['ref' => 'SERP-aaaaaaaa', 'capability' => 'serp_snapshot', 'provider' => 'serpapi', 'operation' => 'google', 'contract' => 'x', 'fingerprint' => str_repeat('a', 64), 'provider_request_id' => 'req1', 'origin' => 'live', 'retrieved_at' => '2026-12-19T00:00:00Z'];
        try {
            $store->store(self::OWNER, $base + ['payload' => ['u' => 'https://x/?api_key=abcdef123456']]);
            $this->fail('secret must be refused');
        } catch (ApiEvidenceException $e) {
            $this->assertSame('secret_in_payload', $e->errorCode());
        }
        $store->store(self::OWNER, $base + ['payload' => ['a' => 1]]);
        $dup = $store->store(self::OWNER, ['ref' => 'SERP-bbbbbbbb'] + $base + ['payload' => ['a' => 2]]);
        $this->assertTrue($dup['duplicate'], 'same provider request id = same evidence');
        $this->assertTrue($dup['conflict']);
        $this->expectExceptionObject(new ApiEvidenceException('evidence_ref_conflict', 'Ref đã thuộc về chủ sở hữu khác.', 409));
        $store->store(self::OTHER_OWNER, $base + ['payload' => ['a' => 1]]);
    }

    public function test_fingerprint_normalizes_query_and_ignores_unrelated_params(): void
    {
        $a = ApiEvidenceStore::fingerprint('serpapi', 'google', ['q' => ' May  Balo ', 'gl' => 'VN', 'hl' => 'vi', 'num' => 10, 'engine' => 'google']);
        $b = ApiEvidenceStore::fingerprint('serpapi', 'google', ['hl' => 'vi', 'q' => 'may balo', 'gl' => 'vn', 'num' => '10', 'api_key' => 'zzz']);
        $this->assertSame($a, $b);
        $this->assertNotSame($a, ApiEvidenceStore::fingerprint('serpapi', 'google', ['q' => 'may balo', 'gl' => 'vn', 'hl' => 'vi', 'num' => 10, 'device' => 'mobile']));
        $this->assertNotSame($a, ApiEvidenceStore::fingerprint('serpapi', 'google_autocomplete', ['q' => 'may balo', 'gl' => 'vn', 'hl' => 'vi', 'num' => 10]));
    }

    public function test_quota_summary(): void
    {
        $ledger = app(ApiQuotaLedger::class);
        $ledger->record(self::OWNER, 'serpapi', 1, 'used', ['evidence_ref' => 'SERP-11111111']);
        $ledger->record(self::OWNER, 'serpapi', 1, 'failed');
        $ledger->record(self::OWNER, 'serpapi', 0, 'refused');
        $s = $ledger->summary(self::OWNER);
        $row = collect($s['providers'])->firstWhere('provider', 'serpapi');
        $this->assertSame([1, 1, 1, 2], [$row['used'], $row['failed'], $row['refused_runs'], $row['used_today']]);
        $this->assertSame(ApiQuotaLedger::DEFAULT_DAILY, $row['daily_cap']);
    }

    public function test_api_connections_tag_presenter_shows_best_state_per_capability(): void
    {
        $conn = $this->connect();
        app(ApiCapabilityStore::class)->recordCheck(self::OWNER, 'serp:'.$conn->id, 'serpapi', 'serp_snapshot', 'google', true, 'SERP-00000000');
        $p = new \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityTagPresenter(app(ApiCapabilityStore::class));
        $tokens = $p->tokens(self::OWNER, 'serp:'.$conn->id);
        $this->assertContains('serp_snapshot|verified', $tokens);
        $this->assertContains('trend_tool|declared', $tokens);
        $this->assertSame([], $p->tokens(self::OWNER, 'ext_agent:3'), 'non-provider rows get no tag');
        $this->assertSame('success', \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityTagPresenter::color('serp_snapshot|verified'));
        $this->assertStringStartsWith('serp_snapshot · ', \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityTagPresenter::label('serp_snapshot|verified'));
    }

    // ---- Final verification: owner isolation, fingerprint scope, concurrency, credential leaks ----

    public function test_owner_isolation_evidence_reuse_quota_and_shared_provider_request_ids(): void
    {
        $this->connect('active', self::OWNER);
        $this->connect('active', self::OTHER_OWNER);
        // SerpApi may serve the same cached search id to both accounts.
        $n = $this->fakeSerpApi(250, fn (array $q) => Http::response($this->serpBody((string) $q['q'], 'samecachedid01')));
        $a = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
        $b = $this->svc()->serpSearch(self::OTHER_OWNER, ['queries' => ['may balo']]);
        $this->assertSame(2, $n['search'], 'another owner never reuses evidence it does not own');
        $this->assertSame(1, $b['requests_used']);
        $this->assertNotSame($a['refs'][0], $b['refs'][0]);
        $store = app(ApiEvidenceStore::class);
        $this->assertNull($store->get(self::OTHER_OWNER, $a['refs'][0]));
        $this->assertSame([$b['refs'][0]], array_column($store->list(self::OTHER_OWNER), 'ref'));
        $this->assertSame([$b['refs'][0]], app(ApiEvidenceStore::class)->aggregate(self::OTHER_OWNER)['evidence_refs']);
        $this->assertSame([], app(ApiEvidenceStore::class)->aggregate(self::OTHER_OWNER, [$a['refs'][0]])['evidence_refs'], 'asking for another owner\'s ref by name returns nothing');
        $this->assertSame(1, app(ApiQuotaLedger::class)->usedToday(self::OWNER, 'serpapi'));
        $this->assertSame(1, app(ApiQuotaLedger::class)->usedToday(self::OTHER_OWNER, 'serpapi'));
        $this->assertSame([], app(ApiCapabilityStore::class)->list(self::OTHER_OWNER, 'serp:1'), 'capability tags are per owner');
        // Same owner, same provider request id again (provider cache): stored row is cited, no 409.
        $again = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo'], 'force_refresh' => true]);
        $this->assertSame($a['refs'][0], $again['refs'][0]);
        $this->assertSame($a['refs'][0], $again['results'][0]['evidence']['ref']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_evidence')->where('owner_user_id', self::OWNER)->count());
        // Recovery under another owner of a record already held by the first owner is refused, never merged.
        $this->svc()->recoverSerp(self::OWNER, $this->fixture()['evidence']);
        $this->expectExceptionObject(new ApiEvidenceException('evidence_ref_conflict', 'Ref đã thuộc về chủ sở hữu khác.', 409));
        $this->svc()->recoverSerp(self::OTHER_OWNER, $this->fixture()['evidence']);
    }

    public function test_fingerprint_scope_covers_location_device_engine_and_measurement_period(): void
    {
        $this->connect();
        $seen = [];
        $n = $this->fakeSerpApi(250, function (array $q, int $i) use (&$seen) {
            $seen[] = $q;

            return match ($q['engine']) {
                'google_trends' => Http::response(['search_metadata' => ['id' => 'trd'.$i.'0000000', 'status' => 'Success'], 'interest_over_time' => ['timeline_data' => []]]),
                'google_autocomplete' => Http::response(['search_metadata' => ['id' => 'acp'.$i.'0000000', 'status' => 'Success'], 'suggestions' => []]),
                default => Http::response($this->serpBody((string) $q['q'], 'serp'.$i.'0000000')),
            };
        });
        $svc = $this->svc();
        $serp = fn (array $extra): int => $svc->serpSearch(self::OWNER, ['queries' => ['túi vải']] + $extra)['requests_used'];
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop']));
        $this->assertSame(0, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop']), 'identical request reused');
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'mobile']), 'device is in scope');
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'location' => 'Ho Chi Minh City, Vietnam']), 'location is in scope');
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'location' => 'Hanoi, Vietnam']));
        $this->assertSame(1, $serp(['gl' => 'us', 'hl' => 'vi', 'device' => 'desktop']), 'market (gl) is in scope');
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'en', 'device' => 'desktop']), 'language is in scope');
        $this->assertSame(1, $serp(['gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'num' => 20]), 'result depth is in scope');

        $engine = fn (string $op, array $extra = []): int => $svc->engineSearch(self::OWNER, ['operation' => $op, 'queries' => ['túi vải']] + $extra)['requests_used'];
        $this->assertSame(1, $engine('google_autocomplete'), 'engine is in scope: SERP evidence is not autocomplete evidence');
        $this->assertSame(1, $engine('google_trends:TIMESERIES', ['date' => 'today 12-m', 'geo' => 'VN']));
        $this->assertSame(0, $engine('google_trends:TIMESERIES', ['date' => 'today 12-m', 'geo' => 'vn']));
        $this->assertSame(1, $engine('google_trends:TIMESERIES', ['date' => 'today 5-y', 'geo' => 'VN']), 'measurement period is in scope');
        $this->assertSame(1, $engine('google_trends:TIMESERIES', ['date' => '2025-01-01 2025-12-31', 'geo' => 'VN']), 'custom period is in scope');
        $this->assertSame(1, $engine('google_trends:TIMESERIES', ['date' => 'today 12-m', 'geo' => 'US']), 'trends geo is in scope');
        $this->assertSame(1, $engine('google_trends:RELATED_QUERIES', ['date' => 'today 12-m', 'geo' => 'VN']), 'data type is in scope');
        $this->assertSame(13, $n['search']);
        $this->assertSame('2025-01-01 2025-12-31', $seen[10]['date']);
        $this->assertSame('Ho Chi Minh City, Vietnam', $seen[2]['location']);
    }

    public function test_concurrent_caller_waits_then_reuses_evidence_stored_meanwhile_even_with_force_refresh(): void
    {
        $conn = $this->connect();
        $store = app(ApiEvidenceStore::class);
        $fp = ApiEvidenceStore::fingerprint('serpapi', 'google', ['q' => 'may balo', 'gl' => 'vn', 'hl' => 'vi', 'device' => 'desktop', 'num' => 10]);
        $searches = 0;
        Http::fake([
            // The account check runs before the lock: simulate another client finishing the same search meanwhile.
            'serpapi.com/account.json*' => function () use ($store, $fp, $conn) {
                if ($store->findFresh(self::OWNER, $fp) === null) {
                    $store->store(self::OWNER, ['ref' => 'SERP-0c0c0c0c', 'capability' => 'serp_snapshot', 'provider' => 'serpapi', 'operation' => 'google', 'connection_ref' => 'serp:'.$conn->id, 'contract' => 'x', 'fingerprint' => $fp, 'query' => 'may balo', 'provider_request_id' => 'otherclient01', 'payload' => ['organic' => []], 'origin' => 'live', 'requests_used' => 1, 'retrieved_at' => now()->toIso8601String()]);
                }

                return Http::response(['total_searches_left' => 250]);
            },
            'serpapi.com/search.json*' => function () use (&$searches) {
                $searches++;

                return Http::response($this->serpBody('may balo'));
            },
        ]);
        $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo'], 'force_refresh' => true]);
        $this->assertSame(0, $searches, 'the duplicate request is not sent');
        $this->assertSame(0, $r['requests_used']);
        $this->assertSame('SERP-0c0c0c0c', $r['results'][0]['ref']);
        $this->assertTrue($r['results'][0]['reused']);
    }

    public function test_quota_is_enforced_inside_the_lock_against_concurrent_usage(): void
    {
        $this->connect();
        config(['search-intelligence.api_evidence.daily_requests' => ['serpapi' => 1]]);
        $searches = 0;
        Http::fake([
            // Another process spends the last request between this call's plan and its lock.
            'serpapi.com/account.json*' => function () {
                if (app(ApiQuotaLedger::class)->usedToday(self::OWNER, 'serpapi') === 0) {
                    app(ApiQuotaLedger::class)->record(self::OWNER, 'serpapi', 1, 'used', ['note' => 'concurrent run']);
                }

                return Http::response(['total_searches_left' => 250]);
            },
            'serpapi.com/search.json*' => function () use (&$searches) {
                $searches++;

                return Http::response($this->serpBody('x'));
            },
        ]);
        try {
            $this->svc()->serpSearch(self::OWNER, ['queries' => ['x']]);
            $this->fail('expected api_quota_exceeded');
        } catch (ApiEvidenceException $e) {
            $this->assertSame('api_quota_exceeded', $e->errorCode());
        }
        $this->assertSame(0, $searches);
    }

    public function test_a_second_live_run_cannot_start_while_one_holds_the_lock(): void
    {
        $this->connect();
        config(['search-intelligence.api_evidence.lock_wait_seconds' => 0]);
        $inner = null;
        $searches = 0;
        $this->fakeSerpApi(250, function (array $q) use (&$inner, &$searches) {
            $searches++;
            if ($inner === null) {
                try {
                    $this->svc()->serpSearch(self::OWNER, ['queries' => ['other query']]);
                    $inner = 'ran';
                } catch (ApiEvidenceException $e) {
                    $inner = $e->errorCode().':'.$e->httpStatus();
                }
            }

            return Http::response($this->serpBody((string) $q['q'], 'lockid'.$searches.'0000'));
        });
        $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
        $this->assertSame('conflict:409', $inner);
        $this->assertSame(1, $searches, 'the competing run sent nothing');
        $this->assertSame(1, $r['requests_used']);
        $this->assertSame(1, (int) DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->sum('requests'));
    }

    public function test_failures_never_leak_the_api_key(): void
    {
        $conn = $this->connect();
        $logged = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        $this->fakeSerpApi(250, fn (array $q) => match ($q['q']) {
            'conn' => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timeout for https://serpapi.com/search.json?engine=google&api_key='.self::KEY.'&q=conn'),
            'echo' => Http::response(['error' => 'Invalid API key '.self::KEY.' (key='.urlencode(self::KEY).')'], 401),
            'json' => Http::response('{"api_key":"'.self::KEY.'","error":"bad"}', 500),
            default => Http::response(['error' => 'Your account '.rawurlencode(self::KEY).' has run out of searches'], 429),
        });
        $out = [];
        foreach (['conn', 'echo', 'json', 'quota'] as $q) {
            $out[] = $this->svc()->serpSearch(self::OWNER, ['queries' => [$q]]);
        }
        $out[] = $this->svc()->engineSearch(self::OWNER, ['operation' => 'google_trends:TIMESERIES', 'queries' => ['conn']]);
        foreach ($out as $r) {
            $this->assertFalse($r['results'][0]['ok']);
            $this->assertNotNull($r['results'][0]['error']);
        }
        $db = DB::connection('omi_seo_ai');
        $haystack = json_encode($out).json_encode($db->table('seo_api_quota_ledger')->get()).json_encode($db->table('seo_api_capabilities')->get()).json_encode($db->table('seo_api_evidence')->get()).implode("\n", $logged)
            .json_encode($this->svc()->overview(self::OWNER)).json_encode(app(ApiQuotaLedger::class)->summary(self::OWNER));
        foreach ([self::KEY, rawurlencode(self::KEY), urlencode(self::KEY)] as $needle) {
            $this->assertStringNotContainsString($needle, $haystack);
        }
        $this->assertStringContainsString('[redacted]', json_encode($out));
        $this->assertSame(5, (int) $db->table('seo_api_quota_ledger')->where('outcome', 'failed')->count());
        $cap = collect(app(ApiCapabilityStore::class)->list(self::OWNER, 'serp:'.$conn->id))->first(fn (array $c): bool => $c['capability'] === 'serp_snapshot' && $c['operation'] === 'google');
        $this->assertSame('failed', $cap['state'], '401 is recorded (redacted)');
        $this->assertNotNull($cap['last_error']);
    }

    public function test_process_local_lock_store_is_refused_outside_tests_and_shared_store_is_used(): void
    {
        $this->connect();
        $n = $this->fakeSerpApi(250, fn (array $q) => Http::response($this->serpBody((string) $q['q'])));
        config(['cache.default' => 'array', 'search-intelligence.api_evidence.lock_store' => null]);
        $this->app['env'] = 'production';
        try {
            $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
            $this->fail('expected lock_store_unsafe');
        } catch (ApiEvidenceException $e) {
            $this->assertSame('lock_store_unsafe', $e->errorCode());
            $this->assertSame(503, $e->httpStatus());
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame(0, $n['search'], 'refused before any request');
        $this->assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'used')->count());
        // A shared store (file here) is accepted in production; its lock is held and released around the run.
        $dir = sys_get_temp_dir().'/api-ev-lock-'.getmypid();
        config(['cache.stores.api_ev_file' => ['driver' => 'file', 'path' => $dir], 'search-intelligence.api_evidence.lock_store' => 'api_ev_file']);
        $this->app['env'] = 'production';
        try {
            $r = $this->svc()->serpSearch(self::OWNER, ['queries' => ['may balo']]);
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame(1, $r['requests_used']);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::store('api_ev_file')->lock('api-evidence:serpapi:'.self::OWNER, 5)->get(), 'released after the run');
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
    }
}
