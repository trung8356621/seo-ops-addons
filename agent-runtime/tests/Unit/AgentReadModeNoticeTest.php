<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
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
use Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority;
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
 * Read Mode (owner decision 2026-12-05): a request to change data may be answered with the relevant data and
 * recommendations, but the answer must state that no changes have been applied, on the web and on MCP.
 */
final class AgentReadModeNoticeTest extends TestCase
{
    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    private const CHANGE_VI = 'Xóa các link hỏng khỏi bài viết giúp mình';

    private const CHANGE_EN = 'Delete the broken internal links from the articles';

    private const READ_VI = 'Site có link nội bộ nào bị hỏng không?';

    protected function setUp(): void
    {
        parent::setUp();
        BrokenLinkReadHandler::$calls = 0;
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
    public function a_change_request_answered_from_read_data_states_that_nothing_was_applied(): void
    {
        $analysed = [];
        foreach ([[self::CHANGE_VI, AgentTurnCoordinator::READ_MODE_NOTICE_VI], [self::CHANGE_EN, AgentTurnCoordinator::READ_MODE_NOTICE_EN]] as [$question, $notice]) {
            foreach (['hybrid', 'tool_card_v1'] as $engine) {
                $label = "{$engine}: {$question}";
                $result = $this->coordinator($engine, $question)->send(1, AgentProjectScope::site(5), $question, [], true);
                $response = $result->response;
                self::assertNotNull($response, $label);
                self::assertStringStartsWith($notice, $response->message, $label);
                self::assertSame(['type' => 'warning', 'text' => $notice], $response->blocks[0], $label);
                self::assertSame(1, substr_count($response->message, $notice), $label);
                self::assertSame(['change_requested' => true, 'changes_applied' => false], $result->executionTrace['read_mode'] ?? null, $label);
                if (($result->executionTrace['tools'] ?? null) === ['registered:biz.link.broken']) {
                    // The analysis still runs (read), and the typed payload says nothing was changed.
                    self::assertSame(1, BrokenLinkReadHandler::$calls, $label);
                    self::assertFalse($response->data['read_mode']['changes_applied'], $label);
                    self::assertSame(BusinessAnswer::DATA_SCHEMA, $response->data['schema'], $label);
                    $analysed[] = $label;
                }
                BrokenLinkReadHandler::$calls = 0;
            }
        }
        self::assertNotEmpty($analysed, 'a change request must still get the read analysis on at least one engine');
    }

    #[Test]
    public function a_read_question_gets_no_read_mode_notice(): void
    {
        foreach (['hybrid', 'tool_card_v1'] as $engine) {
            $result = $this->coordinator($engine, self::READ_VI)->send(1, AgentProjectScope::site(5), self::READ_VI, [], true);
            self::assertStringNotContainsString('Chế độ đọc', (string) $result->response?->message, $engine);
            self::assertArrayNotHasKey('read_mode', $result->executionTrace ?? [], $engine);
            self::assertArrayNotHasKey('read_mode', $result->response?->data ?? [], $engine);
        }
    }

    #[Test]
    public function the_mcp_path_carries_the_same_statement(): void
    {
        foreach (['hybrid', 'tool_card_v1'] as $engine) {
            $result = $this->coordinator($engine, self::CHANGE_VI)->prepareWithoutModel(1, AgentProjectScope::site(5), self::CHANGE_VI, []);
            if ($result['status'] !== 'prepared') {
                self::assertContains($result['status'], ['router_unavailable', 'confirmation_required'], $engine);
                continue;
            }
            $response = $result['prepared']['response'];
            self::assertInstanceOf(AgentResponse::class, $response, $engine);
            self::assertStringStartsWith(AgentTurnCoordinator::READ_MODE_NOTICE_VI, $response->message, $engine);
            self::assertSame(['change_requested' => true, 'changes_applied' => false], $result['prepared']['executionTrace']['read_mode'] ?? null, $engine);
            if ($response->data !== []) {
                self::assertFalse($response->data['read_mode']['changes_applied'], $engine);
            }
        }
    }

    #[Test]
    public function the_boundary_refusal_states_it_without_a_second_notice(): void
    {
        $capability = new BusinessCapability('seo_audit.publish', 'Mock', 'Mock', 'operations', '/^dang bai thu nghiem len wordpress$/u', ['XX99'], [BrokenLinkReadHandler::class, 'answer'], 'content_manager');
        $result = $this->coordinator('hybrid', '', $capability)->send(1, AgentProjectScope::site(5), 'dang bai thu nghiem len wordpress', [], true);
        self::assertSame(0, BrokenLinkReadHandler::$calls);
        $message = (string) $result->response?->message;
        self::assertMatchesRegularExpression('/Chưa có thay đổi nào được áp dụng|No changes have been applied/u', $message);
        self::assertStringNotContainsString('Chế độ đọc', $message);
    }

    private function coordinator(string $engine, string $question, ?BusinessCapability $capability = null): AgentTurnCoordinator
    {
        $capability ??= new BusinessCapability('biz.link.broken', 'Broken', 'Broken', 'internal_links', '/^(?:'.preg_quote($question, '/').'|'.preg_quote(\Omnichannel\Addons\AgentRuntime\Routing\InputNormalizer::fold($question), '/').')$/u', ['IL10'], [BrokenLinkReadHandler::class, 'answer'], 'content_manager');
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

final class BrokenLinkReadHandler
{
    public static int $calls = 0;

    public function answer(BusinessCapabilityRequest $request): AgentResponse
    {
        self::$calls++;

        return BusinessAnswer::make('biz.link.broken', BusinessAnswer::OK, 'Link nội bộ hỏng', 'BrokenLinkReadHandler')
            ->line('Có 2 link nội bộ hỏng. Đề xuất: sửa hoặc gỡ 2 link này trong bài.')
            ->dataset('link_health_report', 'report', [['ref' => 'link_health:5', 'broken_candidates' => 2]])
            ->toResponse();
    }
}
