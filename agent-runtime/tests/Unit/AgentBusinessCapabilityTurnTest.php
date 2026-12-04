<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\Runtime\StructuredRagTurnAdapter;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\QueryUnderstandingService;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRetrievalPlanner;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

require_once __DIR__.'/InternalAgentStructuredRagAdapterTest.php';

/**
 * Wave 2 capabilities through the real coordinator: same handler on V1 and Structured RAG sites,
 * no Decision/Answer model call, no SEO Access (External plane) request.
 */
final class AgentBusinessCapabilityTurnTest extends TestCase
{
    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BusinessCapabilityAccess::class, new class extends BusinessCapabilityAccess
        {
            public function __construct() {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return new AgentActorAccessContext($userId, 'manager', [], [5, 3], true, true);
            }
        });
    }

    #[Test]
    public function wave2_phrase_uses_the_registered_handler_on_v1_and_structured_rag_sites(): void
    {
        foreach (['off', 'on'] as $mode) {
            foreach ([5, 3] as $siteId) {
                $transport = new AdapterTestTransport();
                [$coordinator, $decisions, $answers] = $this->coordinator($mode, $transport);
                $result = $coordinator->send(1, AgentProjectScope::site($siteId), 'Đánh giá chất lượng keyword của website', [], true);
                $label = "mode={$mode} site={$siteId}";
                self::assertSame(['registered:biz.keyword.quality'], $result->executionTrace['tools'] ?? null, $label);
                self::assertSame('biz.keyword.quality', $result->response?->sources[0]['name'] ?? null, $label);
                self::assertSame(0, $decisions->calls, $label);
                self::assertSame(0, $answers->calls, $label);
                self::assertSame([], $transport->calls, $label);
                self::assertFalse($result->answerModelCalled, $label);
            }
        }
    }

    #[Test]
    public function global_and_assigned_scopes_never_reach_the_business_handler(): void
    {
        foreach ([AgentProjectScope::global(), AgentProjectScope::assigned()] as $scope) {
            [$coordinator, $decisions, $answers] = $this->coordinator('on', $transport = new AdapterTestTransport());
            $result = $coordinator->send(1, $scope, 'Tóm tắt các nhóm keyword hiện có', [], true);
            if ($scope->isAssigned()) {
                // Dispatched, then refused by the server-side site guard.
                self::assertSame('scope_required', $result->response?->sources[0]['status'] ?? null);
                self::assertStringContainsString('Content Project được giao', (string) $result->response?->message);
            } else {
                // The coordinator refuses global scope before routing.
                self::assertNotContains('registered:biz.keyword.clusters', (array) ($result->executionTrace['tools'] ?? []));
                self::assertSame('global_access_unsupported', $result->failureCode);
            }
            self::assertSame(0, $decisions->calls + $answers->calls, $scope->type);
            self::assertSame([], $transport->calls, $scope->type);
        }
    }

    /** @return array{0: AgentTurnCoordinator, 1: AdapterTestDecisionGateway, 2: AdapterTestAnswerGateway} */
    private function coordinator(string $mode, SeoAccessTransport $transport): array
    {
        $decisions = new AdapterTestDecisionGateway(self::NO_RETRIEVAL_DECISION);
        $answers = new AdapterTestAnswerGateway();
        $evaluator = $this->createMock(WeightedRouteEvaluator::class);
        $evaluator->expects($this->never())->method('evaluate');
        $handlers = new AgentOperationHandlerRegistry();
        BusinessCapabilityRegistry::registerHandlers($handlers, $this->app);
        $executor = new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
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
        $pipeline = new StructuredRagPipeline(
            new QueryUnderstandingService(),
            new StructuredRetrievalPlanner(),
            $executor,
            new EvidenceContextBuilder(maxSources: 5, maxRecordsPerList: 10, maxEvidenceBytes: 50_000),
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
        );

        return [new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
            $decisions,
            new RetrievalDecisionParser(),
            $executor,
            $answers,
            new AgentResponseParser(),
            localToolRouter: new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig()),
            operationHandlers: $handlers,
            structuredRag: new StructuredRagTurnAdapter($pipeline, ['mode' => $mode]),
        ), $decisions, $answers];
    }
}
