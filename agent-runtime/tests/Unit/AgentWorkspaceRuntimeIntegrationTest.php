<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Http\AgentRuntimeController;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentThreadRepository;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentTurnPersistence;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentRun;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\QueryUnderstandingService;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRetrievalPlanner;
use Tests\TestCase;

// Reuse the accepted Agent Core fakes (decision/answer gateways, SEO Access transport, prompt resolver).
require_once __DIR__.'/InternalAgentStructuredRagAdapterTest.php';

/**
 * Agent Workspace preset turns on the accepted Internal Agent runtime (V1 + Structured RAG V2.5.1 adapter).
 * The Workspace hint (hostContext.agent) is history only: it must not change routing, engine, scope or access.
 * No real model, no network.
 */
final class AgentWorkspaceRuntimeIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    /** Exact Workspace task prompt (seo_audit_analyst / low_score). */
    private const PRESET = 'Những bài nào có điểm SEO thấp?';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('agent-runtime.local_tool_router.enabled', false);
        config()->set('agent-runtime.workspace.enabled', true);
        if (! Schema::hasTable('agent_apps')) {
            $this->artisan('migrate', ['--path' => realpath(dirname(__DIR__, 2).'/database/migrations'), '--realpath' => true]);
        }
    }

    public function test_preset_turn_on_canary_site_tags_thread_and_keeps_the_same_answer_and_engine(): void
    {
        [$coordinator, $decisions, $answers, $transport] = $this->coordinator(['mode' => 'on', 'site_ids' => '5']);

        $plain = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET]);
        $callsAfterPlain = [$decisions->calls, $answers->calls, count($transport->calls)];
        $preset = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('seo_audit_analyst', 'low_score')]);

        self::assertSame(200, $plain['status']);
        self::assertSame(200, $preset['status']);
        self::assertSame($this->publicAnswer($plain['data']), $this->publicAnswer($preset['data']), 'The hint never changes the answer.');
        self::assertSame('structured_rag', $preset['data']['execution']['router'] ?? null, 'Canary site 5 answers through Structured RAG V2.5.1.');
        self::assertSame([$callsAfterPlain[0] * 2, $callsAfterPlain[1] * 2, $callsAfterPlain[2] * 2], [$decisions->calls, $answers->calls, count($transport->calls)], 'Same model and retrieval calls with or without the hint.');
        self::assertSame(0, $decisions->calls, 'Structured RAG skips the paid Decision Model.');
        self::assertStringNotContainsString('workspace_agent', $preset['raw'], 'The tag never reaches the browser.');

        self::assertArrayNotHasKey('workspace_agent', (array) $this->thread($plain['data'])->metadata);
        $tag = $this->thread($preset['data'])->metadata['workspace_agent'] ?? null;
        self::assertSame('seo_audit_analyst', $tag['id'] ?? null);
        self::assertSame('low_score', $tag['task_id'] ?? null);
        self::assertIsInt($tag['version'] ?? null);
        self::assertSame('site:5', AgentRun::where('ulid', $preset['data']['run_ulid'])->value('scope_ref'));
    }

    public function test_preset_turn_on_a_v1_site_stays_on_v1_with_the_same_tag(): void
    {
        [$coordinator, $decisions] = $this->coordinator(['mode' => 'on', 'site_ids' => '99']);

        $preset = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('seo_audit_analyst', 'low_score')]);

        self::assertSame(200, $preset['status']);
        self::assertNotSame('structured_rag', $preset['data']['execution']['router'] ?? null, 'Sites outside SITE_IDS keep V1.');
        self::assertSame(1, $decisions->calls, 'V1 path (Decision Model is faked here).');
        self::assertSame('seo_audit_analyst', $this->thread($preset['data'])->metadata['workspace_agent']['id'] ?? null);
    }

    public function test_feature_flag_off_ignores_the_hint(): void
    {
        config()->set('agent-runtime.workspace.enabled', false);
        [$coordinator] = $this->coordinator(['mode' => 'on', 'site_ids' => '5']);

        $preset = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('seo_audit_analyst', 'low_score')]);

        self::assertSame(200, $preset['status']);
        self::assertArrayNotHasKey('workspace_agent', (array) $this->thread($preset['data'])->metadata);
    }

    public function test_agent_hint_is_never_an_access_grant(): void
    {
        [$coordinator, $decisions, $answers, $transport] = $this->coordinator(['mode' => 'on', 'site_ids' => '5,6']);
        $threadsBefore = AgentThread::count();

        // ai_usage_analyst is a manager-only card; site 6 is not visible to this user.
        $denied = $this->turn($coordinator, ['scope' => ['type' => 'site', 'siteId' => 6], 'message' => self::PRESET, 'hostContext' => $this->hint('ai_usage_analyst', null)]);

        self::assertSame(403, $denied['status']);
        self::assertSame([], $transport->calls);
        self::assertSame(0, $decisions->calls + $answers->calls);
        self::assertSame($threadsBefore, AgentThread::count());
    }

    public function test_unknown_agent_or_foreign_task_is_not_trusted(): void
    {
        [$coordinator] = $this->coordinator(['mode' => 'on', 'site_ids' => '5']);

        $unknown = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('not_an_agent', 'low_score')]);
        $foreign = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('keyword_analyst', 'low_score')]);

        self::assertArrayNotHasKey('workspace_agent', (array) $this->thread($unknown['data'])->metadata);
        $tag = $this->thread($foreign['data'])->metadata['workspace_agent'];
        self::assertSame('keyword_analyst', $tag['id']);
        self::assertNull($tag['task_id'], 'A task id that does not belong to the agent is dropped.');
    }

    public function test_follow_up_stays_in_the_agent_thread_and_keeps_its_original_tag(): void
    {
        [$coordinator, , $answers] = $this->coordinator(['mode' => 'on', 'site_ids' => '5']);

        $first = $this->turn($coordinator, ['scope' => $this->site5(), 'message' => self::PRESET, 'hostContext' => $this->hint('seo_audit_analyst', 'low_score')]);
        $second = $this->turn($coordinator, [
            'scope' => $this->site5(),
            'thread_ulid' => $first['data']['thread_ulid'],
            'message' => 'Vậy trong các bài đó nên sửa bài nào trước?',
            'history' => [['role' => 'user', 'content' => self::PRESET], ['role' => 'assistant', 'content' => 'Bài article:1 có điểm 35.']],
            'hostContext' => $this->hint('keyword_analyst', 'tracked'),
        ]);

        self::assertSame(200, $second['status']);
        self::assertSame($first['data']['thread_ulid'], $second['data']['thread_ulid']);
        self::assertStringContainsString('Bài article:1 có điểm 35.', $answers->lastExport, 'Explicit history reaches the answer model.');
        $tag = $this->thread($second['data'])->metadata['workspace_agent'];
        self::assertSame(['seo_audit_analyst', 'low_score'], [$tag['id'], $tag['task_id']], 'Tag is set once, on thread creation.');
    }

    // ---------------------------------------------------------------------

    /** @return array{0: AgentTurnCoordinator, 1: AdapterTestDecisionGateway, 2: AdapterTestAnswerGateway, 3: AdapterTestTransport} */
    private function coordinator(array $settings): array
    {
        $decisions = new AdapterTestDecisionGateway(self::NO_RETRIEVAL_DECISION);
        $answers = new AdapterTestAnswerGateway();
        $transport = new AdapterTestTransport();
        $pipeline = new StructuredRagPipeline(
            new QueryUnderstandingService(),
            new StructuredRetrievalPlanner(),
            $this->executor($transport),
            new EvidenceContextBuilder(maxSources: 5, maxRecordsPerList: 10, maxEvidenceBytes: 50_000),
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
        );

        return [new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
            $decisions,
            new RetrievalDecisionParser(),
            $this->executor(new AdapterTestTransport()),
            $answers,
            new AgentResponseParser(),
            structuredRag: new StructuredRagTurnAdapter($pipeline, $settings + ['shadow_sample_rate' => 1.0]),
        ), $decisions, $answers, $transport];
    }

    private function executor(SeoAccessTransport $transport): RetrievalExecutor
    {
        return new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
            $transport,
            new class implements SeoAccessCredential {
                public function bearer(): ?string
                {
                    return 'svc_test_secret';
                }
            },
            new SeoAccessUrlPolicy(),
            'https://seo-ops.test',
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $visibleSites
     * @return array{status: int, data: array<string, mixed>, raw: string}
     */
    private function turn(AgentTurnCoordinator $coordinator, array $payload, array $visibleSites = [5]): array
    {
        $request = Request::create('/agent-runtime/turns', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($payload + ['tier' => 'free', 'appKey' => 'seo-ops'], JSON_THROW_ON_ERROR));
        $user = new class {
            public int $id = 1;
        };
        $request->setUserResolver(static fn () => $user);
        $sites = new class($visibleSites) implements SiteDirectory {
            /** @param list<int> $ids */
            public function __construct(private readonly array $ids) {}

            public function listActiveSites(?int $userId = null): array
            {
                return array_map(static fn (int $id): array => ['id' => $id, 'domain' => "site-{$id}.test"], $this->ids);
            }

            public function isSiteVisible(int $siteId, ?int $userId = null): bool
            {
                return in_array($siteId, $this->ids, true);
            }
        };

        $response = (new AgentRuntimeController())->turn($request, $coordinator, $sites, app(AgentThreadRepository::class), app(AgentTurnPersistence::class));
        $raw = (string) $response->getContent();

        return ['status' => $response->getStatusCode(), 'data' => (array) (json_decode($raw, true)['data'] ?? []), 'raw' => $raw];
    }

    /** @return array<string, mixed> */
    private function site5(): array
    {
        return ['type' => 'site', 'siteId' => 5];
    }

    /** @return array<string, mixed> */
    private function hint(string $id, ?string $taskId): array
    {
        return ['appKey' => 'seo-ops', 'agent' => array_filter(['id' => $id, 'taskId' => $taskId], static fn ($v) => $v !== null)];
    }

    /** @param array<string, mixed> $data */
    private function thread(array $data): AgentThread
    {
        return AgentThread::where('ulid', $data['thread_ulid'])->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function publicAnswer(array $data): array
    {
        return ['message' => $data['message'] ?? null, 'blocks' => $data['blocks'] ?? null, 'router' => $data['execution']['router'] ?? null];
    }
}
