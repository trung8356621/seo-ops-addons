<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\AgentRuntimeServiceProvider;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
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
        $baseline = $v1->prepareTurn(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        $pipelineTransport = new AdapterTestTransport();
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'off']));
        $result = $coordinator->prepareTurn(1, AgentProjectScope::site(5), self::ANALYSIS, []);

        self::assertSame([], $pipelineTransport->calls);
        self::assertSame($v1Decisions->calls, $decisions->calls);
        self::assertSame($v1Answers->calls, $answers->calls);
        self::assertSame($this->comparable($baseline), $this->comparable($result));
        self::assertArrayNotHasKey('structured_rag', $result->executionTrace ?? []);
        self::assertArrayNotHasKey('structured_rag_shadow', $result->executionTrace ?? []);
    }

    public function test_on_mode_factual_question_is_answered_without_any_model_call(): void
    {
        [$coordinator, $decisions, $answers] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline(new AdapterTestTransport()), ['mode' => 'on']));

        $result = $coordinator->prepareTurn(1, AgentProjectScope::site(5), self::FACTUAL, []);

        self::assertSame(0, $decisions->calls);
        self::assertSame(0, $answers->calls);
        self::assertFalse($result->answerModelCalled);
        self::assertSame('direct_response_ready', $result->executionTrace['structured_rag']['status']);
        self::assertTrue($result->executionTrace['internal_only']);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
        self::assertNotNull($result->response);
    }

    public function test_global_scope_stays_on_v1_even_when_on(): void
    {
        $pipelineTransport = new AdapterTestTransport();
        [$coordinator] = $this->coordinator(new StructuredRagTurnAdapter($this->pipeline($pipelineTransport), ['mode' => 'on']));

        $result = $coordinator->prepareTurn(1, AgentProjectScope::global(), self::ANALYSIS, []);

        self::assertSame([], $pipelineTransport->calls);
        self::assertSame('global_access_unsupported', $result->failureCode);
    }

    private function migrateAgentTables(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('agent_apps')) {
            $this->artisan('migrate', ['--path' => realpath(dirname(__DIR__, 2).'/database/migrations'), '--realpath' => true]);
        }
    }

    private function sites(): SiteDirectory
    {
        return new class {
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
            new RetrievalDecisionParser(),
            $this->executor(new AdapterTestTransport()),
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

final class AdapterTestDecisionGateway
{
    public int $calls = 0;

    public function __construct(private readonly string $json) {}

    public function decide(DecisionRequest $request): DecisionResult
    {
        $this->calls++;

        return new DecisionResult(true, $this->json);
    }
}

final class AdapterTestAnswerGateway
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
