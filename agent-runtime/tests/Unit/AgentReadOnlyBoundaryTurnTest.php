<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

require_once __DIR__.'/InternalAgentStructuredRagAdapterTest.php';

/**
 * Structural read-only boundary through the real coordinator (ZB-208 extension).
 *
 * A mock write handler is CONNECTED (registered and dispatchable) and the router is made to pick it with full
 * confidence and catalog authorisation, the worst possible misrouting. The boundary must still refuse it, so
 * the guarantee holds independent of routing accuracy and of handler availability.
 */
final class AgentReadOnlyBoundaryTurnTest extends TestCase
{
    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    private const ZB208 = 'list bai publish thang nay';

    protected function setUp(): void
    {
        parent::setUp();
        MockWriteHandler::$calls = 0;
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
    public function a_connected_write_handler_is_never_dispatched_from_a_question(): void
    {
        foreach (['seo_audit.publish' => ReadOnlyExecutionBoundary::WRITE_ACCESS, 'cms.publish' => ReadOnlyExecutionBoundary::UNDECLARED] as $writeKey => $reason) {
            foreach (['hybrid', 'tool_card_v1'] as $engine) {
                $label = "{$writeKey} engine={$engine}";
                MockWriteHandler::$calls = 0;
                $coordinator = $this->coordinator($engine, $writeKey, '/^list bai publish thang nay$/u');
                $result = $coordinator->send(1, AgentProjectScope::site(5), self::ZB208, [['role' => 'user', 'content' => 'trang thai dong bo wordpress'], ['role' => 'assistant', 'content' => 'ok']], true);
                self::assertSame(0, MockWriteHandler::$calls, $label.': write handler ran');
                self::assertNotContains('registered:'.$writeKey, (array) ($result->executionTrace['tools'] ?? []), $label);
                if ($reason === ReadOnlyExecutionBoundary::UNDECLARED && $engine === 'hybrid') {
                    self::assertSame('read_only_boundary', $result->failureCode, $label); // nothing else stops it: the boundary does
                }
                if ($result->failureCode === 'read_only_boundary') {
                    self::assertSame($reason, $result->executionTrace['read_only_boundary'] ?? null, $label);
                }
                self::assertFalse($result->answerModelCalled, $label);
            }
        }
    }

    /** Neutral wording (no execution verb) so no earlier layer refuses: only the boundary stands in the way. */
    #[Test]
    public function the_boundary_alone_stops_a_misrouted_neutral_question_on_both_engines(): void
    {
        foreach (['seo_audit.publish' => ReadOnlyExecutionBoundary::WRITE_ACCESS, 'cms.publish' => ReadOnlyExecutionBoundary::UNDECLARED] as $writeKey => $reason) {
            foreach (['hybrid', 'tool_card_v1'] as $engine) {
                $label = "{$writeKey} engine={$engine}";
                MockWriteHandler::$calls = 0;
                $coordinator = $this->coordinator($engine, $writeKey, '/^bao cao thu nghiem thang nay$/u');
                $result = $coordinator->send(1, AgentProjectScope::site(5), 'bao cao thu nghiem thang nay', [], true);
                self::assertSame(0, MockWriteHandler::$calls, $label);
                self::assertSame('read_only_boundary', $result->failureCode, $label);
                self::assertSame($reason, $result->executionTrace['read_only_boundary'] ?? null, $label);
                self::assertMatchesRegularExpression('/chỉ đọc|only reads/u', (string) $result->response?->message, $label);
            }
        }
    }

    #[Test]
    public function the_same_path_still_dispatches_a_declared_read_capability(): void
    {
        foreach (['hybrid', 'tool_card_v1'] as $engine) {
            MockWriteHandler::$calls = 0;
            $coordinator = $this->coordinator($engine, 'biz.ops.wp_sync', '/^trang thai dong bo thu nghiem$/u');
            $result = $coordinator->send(1, AgentProjectScope::site(5), 'trang thai dong bo thu nghiem', [], true);
            self::assertSame(1, MockWriteHandler::$calls, "engine={$engine}: control read handler must run");
            self::assertSame(['registered:biz.ops.wp_sync'], $result->executionTrace['tools'] ?? null);
            self::assertNull($result->failureCode);
        }
    }

    #[Test]
    public function the_boundary_classifies_every_registered_handler_as_read(): void
    {
        BusinessCapabilityRegistry::flush();
        $registry = new AgentOperationHandlerRegistry();
        BusinessCapabilityRegistry::registerHandlers($registry, $this->app);
        $boundary = SkillRetrievalRuntime::readOnlyBoundary();
        $keys = [...array_keys(BusinessCapabilityRegistry::definitions()), 'work.stats', 'work.history'];
        foreach ($keys as $key) {
            self::assertTrue(str_starts_with($key, 'work.') || $registry->canDispatch($key), $key);
            self::assertSame(ReadOnlyExecutionBoundary::ALLOWED, $boundary->decision($key), $key);
        }
        self::assertSame(ReadOnlyExecutionBoundary::WRITE_ACCESS, $boundary->decision('seo_audit.publish'));
        self::assertSame(ReadOnlyExecutionBoundary::WRITE_ACCESS, $boundary->decision('seo_audit.draft_action'));
        self::assertSame(ReadOnlyExecutionBoundary::UNDECLARED, $boundary->decision('cms.publish'));
        self::assertSame('seo-ops', $boundary->productId());
    }

    /** Core extension point (another product registering at runtime): only an explicit read declaration passes. */
    #[Test]
    public function runtime_registered_capabilities_must_declare_read_explicitly(): void
    {
        $boundary = SkillRetrievalRuntime::readOnlyBoundary();
        $base = ['label' => 'X', 'description' => 'X', 'jev_selectable' => true, 'execution_mode' => 'direct', 'requires_confirmation' => false, 'status' => 'available', 'modules' => []];
        $cases = [
            'ext.silent.status' => [$base, ReadOnlyExecutionBoundary::UNDECLARED],
            'ext.read.status' => [$base + ['access_mode' => 'read'], ReadOnlyExecutionBoundary::ALLOWED],
            'ext.write.publish' => [$base + ['access_mode' => 'write'], ReadOnlyExecutionBoundary::UNDECLARED],
            'ext.read.confirmed' => [['requires_confirmation' => true] + $base + ['access_mode' => 'read'], ReadOnlyExecutionBoundary::UNDECLARED],
            'ext.read.confirm_mode' => [['execution_mode' => 'confirm'] + $base + ['access_mode' => 'read'], ReadOnlyExecutionBoundary::UNDECLARED],
        ];
        foreach ($cases as $key => [$metadata, $expected]) {
            \Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog::register($key, $metadata);
        }
        try {
            foreach ($cases as $key => [, $expected]) {
                self::assertSame($expected, $boundary->decision($key), $key);
            }
            // The product catalog still wins: a runtime registration cannot turn a declared write into a read.
            self::assertSame(ReadOnlyExecutionBoundary::WRITE_ACCESS, $boundary->decision('seo_audit.publish'));
        } finally {
            foreach (array_keys($cases) as $key) {
                \Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog::unregister($key);
            }
        }
    }

    private function coordinator(string $engine, string $key, string $pattern): AgentTurnCoordinator
    {
        $capability = new BusinessCapability($key, 'Mock', 'Mock', 'operations', $pattern, ['XX99'], [MockWriteHandler::class, 'answer'], 'content_manager');
        BusinessCapabilityRegistry::swap([$capability]);
        $handlers = new AgentOperationHandlerRegistry();
        BusinessCapabilityRegistry::registerHandlers($handlers, $this->app); // the mock handler is connected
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
            localToolRouter: new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig(), new \Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority(),
                SkillRetrievalRuntime::build($evaluator, ['engine' => $engine, 'profile' => 'v1.4', 'catalog' => 'real'])),
            operationHandlers: $handlers,
            readOnlyBoundary: SkillRetrievalRuntime::readOnlyBoundary(),
        );
    }
}

final class MockWriteHandler
{
    public static int $calls = 0;

    public function answer(BusinessCapabilityRequest $request): AgentResponse
    {
        self::$calls++;

        return BusinessAnswer::make('mock', BusinessAnswer::OK, 'mock write', 'MockWriteHandler')->line('written')->toResponse();
    }
}
