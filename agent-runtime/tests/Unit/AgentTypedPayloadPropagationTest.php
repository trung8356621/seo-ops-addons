<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentMessage;
use Omnichannel\Addons\AgentRuntime\Response\AgentPublicPayloadSanitizer;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

require_once __DIR__.'/InternalAgentStructuredRagAdapterTest.php';

/**
 * Typed payload (agent.typed-data.v1) propagation, hop by hop, on the server side:
 * handler -> registry stamp -> coordinator (web send and prepareWithoutModel) -> controller JSON (toArray)
 * -> persistence (response_payload, read back through AgentMessage::toArray) -> MCP seo.intent_route
 * context.direct_response -> gateway scrub. Presentation sanitizers may redact credential strings inside
 * `data`, never drop the envelope. The Native Provider hop (desktop routed-turn.js) is checked separately
 * with node, read-only.
 */
final class AgentTypedPayloadPropagationTest extends TestCase
{
    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    private const QUESTION = 'trang thai dong bo thu nghiem';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BusinessCapabilityAccess::class, new class extends BusinessCapabilityAccess
        {
            public function __construct() {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return new AgentActorAccessContext($userId, 'manager', [], [5], true, true);
            }
        });
    }

    protected function tearDown(): void
    {
        BusinessCapabilityRegistry::flush();
        parent::tearDown();
    }

    #[Test]
    public function typed_data_survives_coordinator_controller_and_persistence(): void
    {
        foreach (['hybrid', 'tool_card_v1'] as $engine) {
            $result = $this->coordinator($engine, 'biz.ops.wp_sync')->send(1, AgentProjectScope::site(5), self::QUESTION, [], true);
            self::assertSame(['registered:biz.ops.wp_sync'], $result->executionTrace['tools'] ?? null, $engine);
            $data = $result->response?->data ?? [];
            $this->assertEnvelope($data, $engine);

            // Controller hop: every send/QA path returns $result->response->toArray() (AgentRuntimeController:1333).
            $json = json_decode((string) json_encode(['data' => $result->response->toArray()]), true);
            // toArray() already redacts credential-bearing SEO Access URLs; nothing else in the envelope changes.
            self::assertSame((new AgentPublicPayloadSanitizer())->sanitize($data), $json['data']['data'], $engine);
            self::assertSame('https://seo-ops.test', $json['data']['data']['datasets'][0]['items'][0]['log_url'], $engine);

            // Persistence hop: AgentTurnPersistence::completeRun stores toArray() as response_payload;
            // threads are read back through AgentMessage::toArray (public sanitizer).
            $message = new AgentMessage(['role' => 'assistant', 'content' => $result->response->message, 'response_payload' => $result->response->toArray()]);
            $stored = $message->toArray()['response_payload']['data'];
            self::assertSame($data['schema'], $stored['schema'], $engine);
            self::assertSame($data['datasets'][0]['items'][0]['ref'], $stored['datasets'][0]['items'][0]['ref'], $engine);
            self::assertStringNotContainsString('/api/v1/access/', (string) json_encode($stored), $engine);
            self::assertSame(count($data['datasets'][0]['items']), count($stored['datasets'][0]['items']), $engine);
        }
    }

    #[Test]
    public function typed_data_reaches_the_mcp_intent_route_context(): void
    {
        foreach (['hybrid', 'tool_card_v1'] as $engine) {
            $result = $this->coordinator($engine, 'biz.ops.wp_sync')->prepareWithoutModel(1, AgentProjectScope::site(5), self::QUESTION, []);
            self::assertSame('prepared', $result['status'], $engine);
            self::assertInstanceOf(LocalToolRoute::class, $result['route']);
            $this->assertEnvelope($result['prepared']['response']->data, $engine);

            $context = $this->routedContext($result, 'vi');
            self::assertSame('provider_with_context', $context['policy'], $engine);
            self::assertSame('direct_response', $context['context']['status'], $engine);
            $out = (new AgentPublicPayloadSanitizer())->sanitize(['context' => $context['context']]);
            if (class_exists(\App\Api\ExternalAgent\ExternalAgentResponseSanitizer::class)) {
                $out = (new \App\Api\ExternalAgent\ExternalAgentResponseSanitizer())->scrub($out); // MCP gateway, structuredContent
            }
            $wire = json_decode((string) json_encode($out), true);
            $data = $wire['context']['direct_response']['data'] ?? null;
            self::assertIsArray($data, $engine);
            self::assertSame(BusinessAnswer::DATA_SCHEMA, $data['schema']);
            self::assertSame('site:5', $data['site_ref']);
            self::assertSame('run:42', $data['datasets'][0]['items'][0]['ref']);
            self::assertSame(3, $data['summary']['failed_items']);
        }
    }

    /** The MCP path (prepareWithoutModel) runs the same structural boundary as the web send. */
    #[Test]
    public function the_mcp_path_never_dispatches_a_connected_write_handler(): void
    {
        foreach (['seo_audit.publish', 'cms.publish'] as $writeKey) {
            foreach (['hybrid', 'tool_card_v1'] as $engine) {
                TypedReadHandler::$calls = 0;
                $result = $this->coordinator($engine, $writeKey)->prepareWithoutModel(1, AgentProjectScope::site(5), self::QUESTION, []);
                self::assertSame(0, TypedReadHandler::$calls, "{$writeKey} {$engine}");
                self::assertSame('read_only_boundary', $result['prepared']['failureCode'] ?? null, "{$writeKey} {$engine}");
                $context = $this->routedContext($result, 'vi');
                self::assertSame('answer_from_routing', $context['policy'], "{$writeKey} {$engine}: no provider turn after a refusal");
                self::assertArrayNotHasKey('data', $context['context']['direct_response'] ?? []);
            }
        }
    }

    #[Test]
    public function product_id_is_one_value_across_catalog_boundary_and_payload(): void
    {
        $catalog = SkillCatalog::load(SkillRetrievalRuntime::resourceRoot().'/catalog');
        self::assertSame('seo-ops', $catalog->productId());
        self::assertSame($catalog->productId(), SkillRetrievalRuntime::readOnlyBoundary()->productId());
        self::assertSame($catalog->productId(), BusinessAnswer::PRODUCT_ID);
    }

    /** @param array<string, mixed> $data */
    private function assertEnvelope(array $data, string $label): void
    {
        self::assertSame(BusinessAnswer::DATA_SCHEMA, $data['schema'] ?? null, $label);
        self::assertSame('seo-ops', $data['product_id'] ?? null, $label);
        self::assertSame('biz.ops.wp_sync', $data['capability'] ?? null, $label);
        self::assertSame('site:5', $data['site_ref'] ?? null, $label);
        self::assertSame(['OS04'], $data['skill_ids'] ?? null, $label); // stamped from the catalog, not from the handler definition
        self::assertSame(BusinessCapabilityRegistry::skillIdsFor('biz.ops.wp_sync'), $data['skill_ids'], $label);
        self::assertSame('run:42', $data['datasets'][0]['items'][0]['ref'] ?? null, $label);
    }

    /**
     * ExternalAgentSeoAnalysisService::routedContext, the exact code that builds seo.intent_route `context`.
     * Built without its DB-bound collaborators (SiteAccess etc.): only the evidence builder is used here.
     *
     * @param  array<string, mixed>  $result
     * @return array{context: array<string, mixed>, policy: string, retrievals: int}
     */
    private function routedContext(array $result, string $language): array
    {
        if (! interface_exists(\App\Api\ExternalAgent\Contracts\ExternalAgentIntentRouteProvider::class)) {
            // The client checkout used for tests predates R-1 (e317bce); declare the same contract so the service loads.
            eval('namespace App\Api\ExternalAgent\Contracts; interface ExternalAgentIntentRouteProvider { public function routeIntent(\App\Api\ExternalAgent\ExternalAgentContext $context, array $arguments): array; }');
        }
        $class = \Omnichannel\Addons\AgentRuntime\ExternalAgent\ExternalAgentSeoAnalysisService::class;
        $service = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        (function (): void {
            $this->context = new EvidenceContextBuilder();
        })->call($service);
        $method = new \ReflectionMethod($class, 'routedContext');

        return $method->invoke($service, $result['status'], $result['route'], $result['prepared'], true, $language);
    }

    private function coordinator(string $engine, string $key): AgentTurnCoordinator
    {
        $capability = new BusinessCapability($key, 'Mock', 'Mock', 'operations', '/^'.self::QUESTION.'$/u', ['XX99'], [TypedReadHandler::class, 'answer'], 'content_manager');
        BusinessCapabilityRegistry::swap([$capability]);
        $handlers = new AgentOperationHandlerRegistry();
        BusinessCapabilityRegistry::registerHandlers($handlers, $this->app);
        $evaluator = new class implements WeightedRouteEvaluator
        {
            public function evaluate(string $query, array $groups): WeightedEvaluation
            {
                return new WeightedEvaluation('none', null, []);
            }
        };
        $executor = new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
            new AdapterTestTransport(),
            new class implements SeoAccessCredential {
                public function bearer(): ?string
                {
                    return 'svc_test_secret';
                }
            },
            new SeoAccessUrlPolicy(),
            'https://seo-ops.test',
        ));

        return new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
            new AdapterTestDecisionGateway(self::NO_RETRIEVAL_DECISION),
            new RetrievalDecisionParser(),
            $executor,
            new AdapterTestAnswerGateway(),
            new AgentResponseParser(),
            localToolRouter: new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig(), new CatalogToolRouteAuthority(),
                SkillRetrievalRuntime::build($evaluator, ['engine' => $engine, 'profile' => 'v1.4', 'catalog' => 'real'])),
            operationHandlers: $handlers,
            readOnlyBoundary: SkillRetrievalRuntime::readOnlyBoundary(),
        );
    }
}

final class TypedReadHandler
{
    public static int $calls = 0;

    public function answer(BusinessCapabilityRequest $request): AgentResponse
    {
        self::$calls++;

        return BusinessAnswer::make('biz.ops.wp_sync', BusinessAnswer::OK, 'Đồng bộ WordPress', 'TypedReadHandler')
            ->line('Lần đồng bộ gần nhất: completed, 3 mục lỗi.')
            ->summary(['failed_items' => 3, 'status' => 'completed'])
            ->dataset('wp_sync_run', 'entity', [
                ['ref' => 'run:42', 'status' => 'completed', 'failed_items' => 3, 'log_url' => 'https://seo-ops.test/api/v1/access/abc123'],
            ])
            ->toResponse();
    }
}
