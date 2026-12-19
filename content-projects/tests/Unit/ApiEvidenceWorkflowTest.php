<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\ContentProjects\Services\ApiEvidence\ApiEvidenceWorkflow;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\SearchIntelligence\Tests\Unit\ApiEvidenceTestCase;

require_once dirname(__DIR__, 3).'/search-intelligence/tests/Unit/ApiEvidenceTestCase.php';

/** Native Manager API surface of the shared API Capability and Evidence layer (owner-scoped). */
final class ApiEvidenceWorkflowTest extends ApiEvidenceTestCase
{
    private function actor(int $owner = self::OWNER): ExternalAgentManagerActor
    {
        return new ExternalAgentManagerActor(5, 1, [9101], null, $owner);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    private function api(string $action, string $method, array $input = [], int $owner = self::OWNER): array
    {
        return app(ContentPlanningWorkflowProvider::class)->handle('api-evidence', $action, $method, $input, $this->actor($owner));
    }

    public function test_workflow_is_registered_and_enforces_methods(): void
    {
        $this->assertContains('api-evidence', app(ContentPlanningWorkflowProvider::class)->workflows());
        $this->assertSame(405, $this->api('serp', 'GET')['status']);
        $this->assertSame(404, $this->api('nope', 'GET')['status']);
        $this->assertSame(ApiEvidenceWorkflow::API, $this->api('capabilities', 'GET')['body']['api']);
    }

    public function test_recover_then_read_evidence_aggregate_and_quota_over_the_api(): void
    {
        Http::fake();
        $conn = $this->connect();
        $records = $this->fixture()['evidence'];
        $dry = $this->api('recover', 'POST', ['records' => $records, 'connection_ref' => 'serp:'.$conn->id, 'dry_run' => true]);
        $this->assertSame(200, $dry['status']);
        $this->assertTrue($dry['body']['results'][0]['would_store']);
        $r = $this->api('recover', 'POST', ['records' => $records, 'connection_ref' => 'serp:'.$conn->id]);
        $this->assertSame(0, $r['body']['requests_used']);

        $one = $this->api('evidence', 'GET', ['ref' => 'SERP-5d40e9a9']);
        $this->assertSame('recovered', $one['body']['evidence']['origin']);
        $this->assertSame(404, $this->api('evidence', 'GET', ['ref' => 'SERP-5d40e9a9'], self::OTHER_OWNER)['status'], 'other owners never see it');
        $list = $this->api('evidence', 'GET', ['capability' => 'serp_snapshot', 'query' => 'IN TÚI VẢI KHÔNG DỆT']);
        $this->assertSame(['SERP-5d40e9a9'], array_column($list['body']['evidence'], 'ref'));
        $this->assertArrayNotHasKey('payload', $list['body']['evidence'][0], 'list is light unless with_payload');

        $agg = $this->api('aggregate', 'GET', ['refs' => 'SERP-5d40e9a9']);
        $this->assertSame(0, $agg['body']['requests_used']);
        $this->assertNotEmpty($agg['body']['competitor_domains']);
        $this->assertSame(200, $this->api('quota', 'GET')['status']);
        Http::assertNothingSent();
    }

    public function test_discovery_task_and_proposals_over_the_api(): void
    {
        $conn = $this->connect();
        $task = $this->api('discovery-task', 'GET', ['connection_ref' => 'serp:'.$conn->id]);
        $this->assertSame(200, $task['status']);
        $this->assertTrue($task['body']['status']['due']);
        $p = $this->api('capability-propose', 'POST', ['connection_ref' => 'serp:'.$conn->id, 'agent' => 'opencode', 'proposals' => [['capability' => 'trend_tool', 'operation' => 'google_trends:TIMESERIES', 'reason' => 'documented engine']]]);
        $this->assertSame('discovered', $p['body']['accepted'][0]['state']);
        $this->assertSame(404, $this->api('discovery-task', 'GET', ['connection_ref' => 'serp:999'])['status']);
        $this->assertSame(422, $this->api('discovery-task', 'GET', ['connection_ref' => 'http://x'])['status']);
    }

    public function test_quota_refusal_maps_to_429(): void
    {
        $this->connect();
        config(['search-intelligence.api_evidence.daily_requests' => 0]);
        Http::fake(['serpapi.com/account.json*' => Http::response(['total_searches_left' => 250])]);
        $r = $this->api('serp', 'POST', ['queries' => ['x']]);
        $this->assertSame(429, $r['status']);
        $this->assertSame('api_quota_exceeded', $r['body']['error']['code']);
        $this->assertSame(1, DB::connection('omi_seo_ai')->table('seo_api_quota_ledger')->where('outcome', 'refused')->count());
    }
}
