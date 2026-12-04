<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\AgentRuntimeServiceProvider;
use Omnichannel\Addons\AgentRuntime\Answer\AnswerModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionRequest;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionResult;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnResult;
use Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\QueryUnderstandingService;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRetrievalPlanner;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use Omnichannel\Addons\Seo\Contracts\ResolvesSettingsPromptHook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Omnichannel\Addons\AgentRuntime\Http\AgentRuntimeController;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentThreadRepository;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentTurnPersistence;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentMessage;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentRun;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use RuntimeException;
use Tests\TestCase;

/**
 * Internal Agent on Structured RAG V2.5.1: flag off / shadow / on (release readiness, option B).
 * No real model, no network: model gateways and SEO Access transports are in-memory fakes.
 */
final class InternalAgentStructuredRagAdapterTest extends TestCase
{
    use DatabaseTransactions;

    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    private const ANALYSIS = 'Website nên ưu tiên viết bài mới hay viết lại bài cũ theo topic và từ khóa?';

    private const FACTUAL = 'Website có bao nhiêu bài viết?';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('agent-runtime.local_tool_router.enabled', false);
        config()->set('agent-runtime-structured-rag.internal', ['mode' => 'off', 'site_ids' => '', 'shadow_sample_rate' => 1.0]);
    }

    public function test_default_config_is_off_and_container_wires_the_adapter(): void
    {
        $defaults = require dirname(__DIR__, 2).'/config/agent-runtime-structured-rag.php';
        self::assertSame('off', $defaults['internal']['mode']);

        $this->app->register(AgentRuntimeServiceProvider::class);
        config()->set('agent-runtime-structured-rag.internal', $defaults['internal']);
        $adapter = app(StructuredRagTurnAdapter::class);
        self::assertSame('off', $adapter->mode(AgentProjectScope::site(5)));
        self::assertInstanceOf(AgentTurnCoordinator::class, app(AgentTurnCoordinator::class));
    }

    public function test_mode_resolution_fails_closed(): void
    {
        $pipeline = $this->pipeline(new AdapterTestTransport());
        $mode = static fn (array $s, AgentProjectScope $scope): string => (new StructuredRagTurnAdapter($pipeline, $s))->mode($scope);

        self::assertSame('off', $mode(['mode' => 'ON-ish'], AgentProjectScope::site(5)));
        self::assertSame('off', $mode([], AgentProjectScope::site(5)));
        self::assertSame('on', $mode(['mode' => ' On '], AgentProjectScope::site(5)));
        self::assertSame('off', $mode(['mode' => 'on'], AgentProjectScope::global()));
        self::assertSame('off', $mode(['mode' => 'shadow'], AgentProjectScope::assigned()));
        self::assertSame('off', $mode(['mode' => 'on', 'site_ids' => '3, 6'], AgentProjectScope::site(5)));
        self::assertSame('on', $mode(['mode' => 'on', 'site_ids' => '3, 5'], AgentProjectScope::site(5)));
        self::assertFalse((new StructuredRagTurnAdapter($pipeline, ['mode' => 'shadow', 'shadow_sample_rate' => 0]))->shadowSampled());
        self::assertTrue((new StructuredRagTurnAdapter($pipeline, ['mode' => 'shadow', 'shadow_sample_rate' => 0.5], static fn (): float => 0.1))->shadowSampled());
        self::assertFalse((new StructuredRagTurnAdapter($pipeline, ['mode' => 'shadow', 'shadow_sample_rate' => 0.5], static fn (): float => 0.9))->shadowSampled());
    }

    public function test_off_mode_is_identical_to_v1_and_never_touches_the_pipeline(): void
    {
        [$v1, $v1Decisions, $v1Answers] = $this->coordinator(null);
        $baseline = $v1->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'off']));
        $result = $coordinator->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        self::assertSame([], $pipelineTransport->calls);
        self::assertSame($v1Decisions->calls, $decisions->calls);
        self::assertSame($v1Answers->calls, $answers->calls);
        self::assertSame($this->comparable($baseline), $this->comparable($result));
        self::assertArrayNotHasKey('structured_rag', $result->executionTrace ?? []);
        self::assertArrayNotHasKey('structured_rag_shadow', $result->executionTrace ?? []);
    }

    public function test_shadow_keeps_v1_answer_and_never_calls_a_model_twice(): void
    {
        [$v1] = $this->coordinator(null);
        $baseline = $v1->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'shadow']));
        $result = $coordinator->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        self::assertSame(1, $decisions->calls, 'Decision model runs once, for V1 only.');
        self::assertSame(1, $answers->calls, 'Answer model runs once, for V1 only.');
        self::assertSame($this->comparable($baseline), $this->comparable($result));
        self::assertNotSame([], $pipelineTransport->calls, 'Shadow pipeline retrieved evidence.');
        self::assertSame([], $pipelineTransport->nonReadCalls(), 'Shadow issues no write: only GET reads plus the read-token mint.');

        $shadow = $result->executionTrace['structured_rag_shadow'];
        self::assertSame('shadow', $shadow['mode']);
        self::assertSame(0, $shadow['model_calls']);
        self::assertSame('model_input_ready', $shadow['status']);
        self::assertSame('answer_model', $shadow['would_answer_with']);
        self::assertTrue($shadow['v1']['answer_model_called']);
        self::assertStringNotContainsString('svc_test_secret', json_encode($shadow, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('structured_rag_shadow', $result->toArray(), 'Shadow data stays internal.');
    }

    public function test_shadow_failure_never_changes_the_v1_turn(): void
    {
        [$v1] = $this->coordinator(null);
        $baseline = $v1->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        [$coordinator, , $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport(fail: true)), ['mode' => 'shadow']));
        $result = $coordinator->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        self::assertSame($this->comparable($baseline), $this->comparable($result));
        self::assertSame(1, $answers->calls);
        self::assertSame('v1', $result->executionTrace['structured_rag_shadow']['would_answer_with']);
    }

    public function test_on_mode_analysis_uses_existing_answer_gateway_once_and_skips_decision_model(): void
    {
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'on']));
        $history = [
            ['role' => 'user', 'content' => 'So sánh topic Balo và topic Túi theo coverage.'],
            ['role' => 'assistant', 'content' => 'Topic Balo đang yếu hơn.'],
        ];

        $result = $coordinator->send(7, AgentProjectScope::site(5), self::ANALYSIS, $history, false, AiRoutingPolicy::Normal, 'master', 'run-ulid-1');

        self::assertSame(0, $decisions->calls, 'Structured RAG replaces the routing model.');
        self::assertSame(1, $answers->calls);
        self::assertTrue($result->answerModelCalled);
        self::assertSame(7, $answers->lastUserId);
        self::assertSame(AiRoutingPolicy::Normal, $answers->lastOptions['routing_policy'] ?? null, 'Model configuration (routing policy) is preserved.');
        self::assertSame('master', $answers->lastOptions['tier'] ?? null);
        self::assertSame('run-ulid-1', $answers->lastOptions['correlation_id'] ?? null);
        self::assertStringContainsString('retrieval_bundle', $answers->lastExport);
        self::assertStringContainsString('Topic Balo đang yếu hơn.', $answers->lastExport, 'Thread history reaches the answer input.');
        self::assertStringContainsString('"site_id":5', $answers->lastExport, 'Site scope is carried into the input.');
        self::assertSame('structured_rag', $result->executionTrace['router']);
        self::assertSame(StructuredRagTurnAdapter::ENGINE, $result->executionTrace['structured_rag']['engine']);
        self::assertSame('Bài viết cần ưu tiên theo dữ liệu đã truy xuất.', $result->response->message);
        foreach ($pipelineTransport->calls as $call) {
            if ($call['method'] === 'POST') {
                self::assertSame(['site_id' => 5], $call['body'], 'Read access is minted for the selected site only.');
            }
        }
    }

    public function test_on_mode_factual_question_is_answered_without_any_model_call(): void
    {
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport()), ['mode' => 'on']));

        $result = $coordinator->send(1, AgentProjectScope::site(5), self::FACTUAL, []);

        self::assertSame(0, $decisions->calls);
        self::assertSame(0, $answers->calls);
        self::assertFalse($result->answerModelCalled);
        self::assertSame('direct_response_ready', $result->executionTrace['structured_rag']['status']);
        self::assertTrue($result->executionTrace['internal_only']);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
        self::assertNotNull($result->response);
    }

    public function test_on_mode_keeps_draft_requests_on_v1(): void
    {
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'on']));

        $result = $coordinator->send(1, AgentProjectScope::site(5), 'Tạo draft bài viết về túi vải không dệt', []);

        self::assertSame(1, $decisions->calls, 'V1 routing handled the draft request.');
        self::assertSame([], $pipelineTransport->calls);
        self::assertSame('draft_request_v1', $result->executionTrace['structured_rag']['fallback_reason']);
    }

    public function test_on_mode_falls_back_to_v1_when_pipeline_cannot_answer(): void
    {
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport()), ['mode' => 'on']));

        $result = $coordinator->send(1, AgentProjectScope::site(5), 'Internal link là gì?', []);

        self::assertSame(1, $decisions->calls);
        self::assertSame(1, $answers->calls);
        self::assertSame('pipeline_status:no_retrieval_required', $result->executionTrace['structured_rag']['fallback_reason']);
    }

    public function test_on_mode_pipeline_error_falls_back_to_v1(): void
    {
        [$v1] = $this->coordinator(null);
        $baseline = $v1->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);
        [$coordinator, $decisions] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport(fail: true)), ['mode' => 'on']));

        $result = $coordinator->send(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        self::assertSame(1, $decisions->calls);
        self::assertSame('v1', $result->executionTrace['structured_rag']['engine']);
        self::assertSame($baseline->response?->toArray(), $result->response?->toArray());
    }

    public function test_global_scope_stays_on_v1_even_when_on(): void
    {
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'on']));

        $result = $coordinator->send(1, AgentProjectScope::global(), self::ANALYSIS, []);

        self::assertSame([], $pipelineTransport->calls);
        self::assertSame('global_access_unsupported', $result->failureCode);
    }

    public function test_switching_config_to_off_rolls_back_to_v1_on_the_next_turn(): void
    {
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport)));

        config()->set('agent-runtime-structured-rag.internal.mode', 'on');
        $coordinator->send(1, AgentProjectScope::site(5), self::FACTUAL, []);
        self::assertSame(0, $decisions->calls);

        config()->set('agent-runtime-structured-rag.internal.mode', 'off');
        $calls = count($pipelineTransport->calls);
        $result = $coordinator->send(1, AgentProjectScope::site(5), self::FACTUAL, []);
        self::assertSame(1, $decisions->calls, 'V1 routing is back.');
        self::assertSame($calls, count($pipelineTransport->calls));
        self::assertArrayNotHasKey('structured_rag', $result->executionTrace ?? []);
    }

    public function test_http_shadow_turn_persists_thread_and_keeps_shadow_out_of_the_public_payload(): void
    {
        $this->migrateAgentTables();
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'shadow']));
        $controller = new AgentRuntimeController();

        $response = $controller->turn($this->turnRequest(['scope' => ['type' => 'site', 'siteId' => 5], 'message' => self::ANALYSIS]), $coordinator, $this->sites(), app(AgentThreadRepository::class), app(AgentTurnPersistence::class));

        self::assertSame(200, $response->getStatusCode());
        $json = $response->getContent();
        self::assertStringNotContainsString('structured_rag', $json, 'Shadow comparison is never sent to the browser.');
        $data = $response->getData(true)['data'];
        $run = AgentRun::where('ulid', $data['run_ulid'])->firstOrFail();
        self::assertSame('done', $run->status);
        $shadow = $run->retrieval_summary['model_diagnostics']['execution']['structured_rag_shadow'] ?? null;
        self::assertIsArray($shadow, 'Shadow comparison is stored in internal run diagnostics.');
        self::assertSame(0, $shadow['model_calls']);
        self::assertSame(1, $decisions->calls);
        self::assertSame(1, $answers->calls);
        self::assertSame(['user', 'assistant'], AgentMessage::where('thread_id', $run->thread_id)->orderBy('position')->pluck('role')->all());
    }

    public function test_http_on_mode_denies_inaccessible_site_before_any_retrieval(): void
    {
        $this->migrateAgentTables();
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'on']));

        $response = (new AgentRuntimeController())->turn($this->turnRequest(['scope' => ['type' => 'site', 'siteId' => 6], 'message' => self::FACTUAL]), $coordinator, $this->sites(), app(AgentThreadRepository::class), app(AgentTurnPersistence::class));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $pipelineTransport->calls);
        self::assertSame(0, $decisions->calls + $answers->calls);
    }

    public function test_http_on_mode_follow_up_stays_in_thread_and_site(): void
    {
        $this->migrateAgentTables();
        [$coordinator, , $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport()), ['mode' => 'on']));
        $controller = new AgentRuntimeController();
        $threads = app(AgentThreadRepository::class);
        $persistence = app(AgentTurnPersistence::class);

        $first = $controller->turn($this->turnRequest(['scope' => ['type' => 'site', 'siteId' => 5], 'message' => self::FACTUAL]), $coordinator, $this->sites(), $threads, $persistence)->getData(true)['data'];
        $second = $controller->turn($this->turnRequest([
            'scope' => ['type' => 'site', 'siteId' => 5],
            'thread_ulid' => $first['thread_ulid'],
            'message' => self::ANALYSIS,
            'history' => [['role' => 'user', 'content' => self::FACTUAL], ['role' => 'assistant', 'content' => 'Website có 2 bài viết.']],
        ]), $coordinator, $this->sites(), $threads, $persistence)->getData(true)['data'];

        self::assertSame($first['thread_ulid'], $second['thread_ulid']);
        self::assertSame(1, $answers->calls);
        self::assertStringContainsString('Website có 2 bài viết.', $answers->lastExport);
        $run = AgentRun::where('ulid', $second['run_ulid'])->firstOrFail();
        self::assertSame('site:5', $run->scope_ref);
        self::assertSame(StructuredRagTurnAdapter::ENGINE, $run->retrieval_summary['model_diagnostics']['execution']['structured_rag']['engine']);
        self::assertSame('structured_rag', $second['execution']['router'] ?? null);
    }

    private function migrateAgentTables(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('agent_apps')) {
            $this->artisan('migrate', ['--path' => realpath(dirname(__DIR__, 2).'/database/migrations'), '--realpath' => true]);
        }
    }

    private function sites(): SiteDirectory
    {
        return new class implements SiteDirectory {
            public function listActiveSites(?int $userId = null): array
            {
                return [['id' => 5, 'domain' => 'site-five.test']];
            }

            public function isSiteVisible(int $siteId, ?int $userId = null): bool
            {
                return $siteId === 5;
            }
        };
    }

    /** @param array<string, mixed> $payload */
    private function turnRequest(array $payload): Request
    {
        $request = Request::create('/agent-runtime/turns', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
        $user = new class {
            public int $id = 1;
        };
        $request->setUserResolver(static fn () => $user);

        return $request;
    }

    /** @return array{0: AgentTurnCoordinator, 1: AdapterTestDecisionGateway, 2: AdapterTestAnswerGateway} */
    private function coordinator(?StructuredRagTurnAdapter $adapter): array
    {
        $decisions = new AdapterTestDecisionGateway(self::NO_RETRIEVAL_DECISION);
        $answers = new AdapterTestAnswerGateway();

        return [new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
            $decisions,
            new RetrievalDecisionParser(),
            $this->executor(new AdapterTestTransport()),
            $answers,
            new AgentResponseParser(),
            structuredRag: $adapter,
        ), $decisions, $answers];
    }

    private function pipeline(SeoAccessTransport $transport): StructuredRagPipeline
    {
        return new StructuredRagPipeline(
            new QueryUnderstandingService(),
            new StructuredRetrievalPlanner(),
            $this->executor($transport),
            new EvidenceContextBuilder(maxSources: 5, maxRecordsPerList: 10, maxEvidenceBytes: 50_000),
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
        );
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

    /** @return array<string, mixed> */
    private function comparable(AgentTurnResult $result): array
    {
        $trace = is_array($result->executionTrace) ? $result->executionTrace : [];
        unset($trace['structured_rag_shadow']);

        return ['result' => $result->toArray(), 'failure' => $result->failureCode, 'trace' => $trace];
    }
}

final class AdapterTestDecisionGateway implements DecisionModelGateway
{
    public int $calls = 0;

    public function __construct(private readonly string $json) {}

    public function decide(DecisionRequest $request): DecisionResult
    {
        $this->calls++;

        return new DecisionResult(true, $this->json);
    }
}

final class AdapterTestAnswerGateway implements AnswerModelGateway
{
    public int $calls = 0;

    public int $lastUserId = 0;

    public string $lastExport = '';

    /** @var array<string, mixed> */
    public array $lastOptions = [];

    public function complete(int $userId, PreparedModelInput $input, array $options = []): string
    {
        $this->calls++;
        $this->lastUserId = $userId;
        $this->lastExport = $input->exportText();
        $this->lastOptions = $options;

        return json_encode([
            'message' => 'Bài viết cần ưu tiên theo dữ liệu đã truy xuất.',
            'blocks' => [['type' => 'markdown', 'text' => 'Ưu tiên bài article:1 thuộc topic Balo.']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

final class AdapterTestTransport implements SeoAccessTransport
{
    /** @var list<array{method: string, path: string, body: ?array}> */
    public array $calls = [];

    public function __construct(private readonly bool $fail = false) {}

    /** @return list<array{method: string, path: string, body: ?array}> */
    public function nonReadCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['method'] !== 'GET' && ! ($c['method'] === 'POST' && $c['path'] === '/api/v1/services/seo/access')));
    }

    public function request(string $method, string $url, array $query = [], ?string $bearer = null, ?array $jsonBody = null): array
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->calls[] = ['method' => strtoupper($method), 'path' => $path, 'body' => $jsonBody];
        if ($this->fail) {
            throw new RuntimeException('transport unavailable');
        }
        if (strtoupper($method) === 'POST') {
            return ['status' => 200, 'json' => ['data' => ['access_url' => 'https://seo-ops.test/api/v1/access/test', 'expires_at' => '2026-12-04T16:00:00+07:00']]];
        }
        $path = str_replace('/api/v1/access/test', '', $path);
        $data = match ($path) {
            '/articles' => ['total' => 2, 'pagination' => ['total' => 2], 'relationships' => ['edges' => [[
                'article_ref' => 'article:1', 'keyword_ref' => 'keyword:9', 'topic_ref' => 'topic:1',
                'provenance' => ['focus' => 'keyword_meta'],
            ]]], 'items' => [
                ['article_ref' => 'article:1', 'title' => 'A', 'status' => 'publish', 'seo_score' => 35, 'reason_labels' => ['missing links']],
                ['article_ref' => 'article:2', 'title' => 'B', 'status' => 'draft', 'seo_score' => 70, 'reason_labels' => []],
            ]],
            '/keywords' => ['summary' => ['topic_count' => 2], 'topics' => [
                ['topic_ref' => 'topic:1', 'name' => 'Balo', 'coverage' => 'weak', 'article_count' => 1],
                ['topic_ref' => 'topic:2', 'name' => 'Túi', 'coverage' => 'strong', 'article_count' => 5],
            ]],
            default => ['available' => false, 'reason' => 'fixture_unavailable'],
        };

        return ['status' => 200, 'json' => ['data' => $data]];
    }
}

final class AdapterTestPromptResolver implements ResolvesSettingsPromptHook
{
    public function resolveSettingsHook(string $hookKey): SeoPrompt
    {
        $prompt = new SeoPrompt();
        $prompt->forceFill(['hook_key' => $hookKey, 'markdown_content' => 'Use only the structured retrieval evidence.']);

        return $prompt;
    }
}
