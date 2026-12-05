<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Answer\AnswerModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\AiSettingsDecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Seo\Contracts\ResolvesSettingsPromptHook;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentConfirmedToolExecutor;
use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\SeoAuditAgentReadService;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\HybridRouteEvaluator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AgentLocalExecutionTest extends TestCase
{
    #[Test]
    public function case_a_worst_articles_extracts_limits_and_period_without_a_model(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $coordinator = $this->coordinator($decisions, $answers, $this->script('seo_audit', 'seo_audit.worst_articles'));

        $result = $coordinator->send(
            1,
            AgentProjectScope::site(4),
            'tháng 9 này cần sửa những bài nào? gợi ý 30-50 bài',
            [],
        );

        self::assertNull($result->confirmationProposal);
        self::assertNotNull($result->response);
        self::assertSame('seo_audit.worst_articles', $result->executionTrace['capabilities'][0] ?? null);
        self::assertSame(50, $result->executionTrace['parameters']['limit_max'] ?? null);
        self::assertSame(date('Y').'-09', $result->executionTrace['parameters']['period'] ?? null);
        self::assertCount(50, $result->response->blocks[0]['rows']);
        self::assertFalse($result->answerModelCalled);
        self::assertSame(0, $result->executionTrace['external_model_calls']);

        $bundle = new RetrievalBundle(AgentProjectScope::site(4), [
            new RetrievalSource('articles', 'ok', 'SeoAuditAgentReadService::listArticles?low_score=true&limit=50', [
                'items' => [
                    ['article_ref' => 'article:7', 'title' => 'Balo học sinh', 'seo_score' => 21],
                ],
                'total' => 1,
            ]),
        ]);
        $answered = $coordinator->answerConfirmed(
            1,
            AgentProjectScope::site(4),
            'tháng 9 này cần sửa những bài nào? gợi ý 30-50 bài',
            [],
            $bundle,
            'table',
            'vi',
        );

        self::assertFalse($answered->answerModelCalled);
        self::assertSame(0, $answered->executionTrace['external_model_calls']);
        self::assertSame('table', $answered->response->blocks[0]['type']);
        self::assertSame('article:7', $answered->response->blocks[0]['rows'][0]['article_ref']);
        self::assertSame(21, $answered->response->blocks[0]['rows'][0]['seo_score']);
    }

    #[Test]
    public function case_b_cross_source_analysis_uses_one_answer_model_and_no_decision_model(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->once())->method('complete')->willReturn(json_encode([
            'message' => 'Hai tập dữ liệu chưa đủ để kết luận nguyên nhân.',
            'blocks' => [['type' => 'markdown', 'text' => 'Hai tập dữ liệu chưa đủ để kết luận nguyên nhân.']],
            'actions' => [],
        ], JSON_THROW_ON_ERROR));
        $coordinator = $this->coordinator($decisions, $answers, $this->script('seo_audit', 'seo_audit.worst_articles'));
        $bundle = new RetrievalBundle(AgentProjectScope::site(4), [
            new RetrievalSource('articles', 'ok', 'articles', ['items' => [['article_ref' => 'article:1', 'seo_score' => 20]]]),
            new RetrievalSource('keywords', 'ok', 'keywords', ['items' => [['keyword' => 'balo', 'clicks' => 3]]]),
        ]);

        $result = $coordinator->answerConfirmed(
            1,
            AgentProjectScope::site(4),
            'Hãy phân tích vì sao bài và từ khóa khác nhau',
            [],
            $bundle,
            'report',
            'vi',
        );

        self::assertTrue($result->answerModelCalled);
        self::assertSame(1, $result->executionTrace['external_model_calls']);
        self::assertStringContainsString('unresolved_requirements', $result->answerInput->exportText());
    }

    #[Test]
    public function case_c_user_selected_models_stay_available_without_a_mandatory_decision_call(): void
    {
        self::assertTrue(class_exists(AiSettingsDecisionModelGateway::class));
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->once())->method('complete')->willReturn(json_encode([
            'message' => 'Synthesized from retrieved facts.',
            'blocks' => [['type' => 'markdown', 'text' => 'Synthesized from retrieved facts.']],
            'actions' => [],
        ], JSON_THROW_ON_ERROR));
        $coordinator = $this->coordinator($decisions, $answers, $this->script('articles', 'articles.inventory'));

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'article inventory please explain the gap', []);

        self::assertTrue($result->answerModelCalled);
        self::assertSame(1, $result->executionTrace['external_model_calls']);
        $progress = $coordinator->startIntercepted(AgentProjectScope::site(4), 'article inventory please explain the gap', []);
        self::assertSame('answer', $progress->modelCall?->key);
    }

    #[Test]
    public function case_d_out_of_scope_is_explained_internally(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $coordinator = $this->coordinator($decisions, $answers, new CyclingWeightedEvaluator([
            new WeightedEvaluation('none', null, []),
        ]));

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'thời tiết hôm nay thế nào', []);

        self::assertSame('out_of_scope', $result->failureCode);
        self::assertFalse($result->answerModelCalled);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
        self::assertFalse($result->executionTrace['uncertain_interpretation']);
        self::assertStringContainsString('ngoài phạm vi', $result->response->message);
    }

    #[Test]
    public function informal_work_questions_stay_on_work_stats_without_a_model(): void
    {
        $evaluator = $this->createMock(WeightedRouteEvaluator::class);
        $evaluator->expects($this->never())->method('evaluate');
        $router = new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig());
        foreach ([
            'Tôi còn nợ mấy bài?',
            'Còn việc gì chưa xong?',
        ] as $message) {
            $route = $router->route($message);
            self::assertSame('work.stats', $route->capability, $message);
            self::assertSame('confident', $route->outcome, $message);
            self::assertFalse($route->answerModelRequired, $message);
        }
    }

    #[Test]
    public function ambiguous_site_question_asks_using_existing_candidates_without_a_model_or_mutation(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $transport = new LocalExecutionTransport();
        $coordinator = $this->coordinator($decisions, $answers, new CyclingWeightedEvaluator([
            new WeightedEvaluation('none', null, [
                ['ref' => 'seo_audit', 'semantic_relevance' => 0.2, 'weight' => 1, 'score' => 0.2, 'group_id' => 'audit', 'example' => 'SEO Audit'],
                ['ref' => 'gsc', 'semantic_relevance' => 0.18, 'weight' => 1, 'score' => 0.18, 'group_id' => 'gsc', 'example' => 'Google Search Console'],
            ]),
        ]), $transport);

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'Site tôi đang thế nào?', []);

        self::assertSame('uncertain_interpretation', $result->failureCode);
        self::assertTrue($result->executionTrace['uncertain_interpretation']);
        self::assertSame(['seo_audit', 'gsc'], $result->executionTrace['uncertain_candidates']);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
        self::assertFalse($result->answerModelCalled);
        self::assertNull($result->confirmationProposal);
        self::assertSame([], $transport->methods);
        self::assertStringContainsString('SEO Audit', $result->response->message);
        self::assertStringContainsString('Google Search Console', $result->response->message);
        self::assertStringNotContainsString('ngoài phạm vi', $result->response->message);
    }

    #[Test]
    public function case_e_ambiguous_counts_ask_instead_of_inventing_parameters(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $transport = new LocalExecutionTransport();
        $coordinator = $this->coordinator($decisions, $answers, $this->script('seo_audit', 'seo_audit.worst_articles'), $transport);

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'cần sửa những bài nào, 30 hoặc 50 bài', []);

        self::assertSame('parameters_unresolved', $result->failureCode);
        self::assertNull($result->confirmationProposal);
        self::assertSame([], $transport->methods);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
    }

    #[Test]
    public function case_f_unavailable_capability_does_not_execute(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $transport = new LocalExecutionTransport();
        $coordinator = $this->coordinator($decisions, $answers, $this->script('seo_audit', 'seo_audit.publish'), $transport);

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'hãy làm điều không có ví dụ tường minh', []);

        self::assertSame('local_tool_router_unsupported', $result->failureCode);
        // (D-39 / D-41: an unsupported change route also carries the Read Mode notice)
        self::assertStringStartsWith(\Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator::READ_MODE_NOTICE_VI, (string) $result->response?->message);
        self::assertStringEndsWith('Agent đã hiểu yêu cầu nhưng chức năng này hiện chưa được hỗ trợ.', (string) $result->response?->message);
        self::assertStringNotContainsString('seo_audit.publish', (string) $result->response?->message);
        self::assertSame([], $transport->methods);
        self::assertSame(0, $result->executionTrace['external_model_calls']);
    }

    #[Test]
    public function declared_operations_separate_execution_from_authorization(): void
    {
        $decisions = $this->createMock(DecisionModelGateway::class);
        $decisions->expects($this->never())->method('decide');
        $answers = $this->createMock(AnswerModelGateway::class);
        $answers->expects($this->never())->method('complete');
        $handlers = new AgentOperationHandlerRegistry();
        $transport = new LocalExecutionTransport();
        $coordinator = $this->coordinator(
            $decisions,
            $answers,
            $this->script('keywords', 'keywords.topic_suggestions'),
            $transport,
            handlers: $handlers,
        );

        $result = $coordinator->send(1, AgentProjectScope::site(4), 'Đề xuất bài viết cho chủ đề yếu', []);

        self::assertTrue(AgentCapabilityCatalog::known('content.topic_suggestions'));
        self::assertFalse(AgentCapabilityCatalog::isAvailable('content.topic_suggestions'));
        self::assertFalse($handlers->canDispatch('content.topic_suggestions'));
        self::assertSame('keywords.topic_suggestions', $result->executionTrace['operation'] ?? null);
        self::assertSame('local_tool_router_unsupported', $result->failureCode);
        self::assertSame([], $transport->methods);
        self::assertSame(0, $result->executionTrace['external_model_calls']);

        $router = new LocalAgentToolRouter($this->script('keywords', 'keywords.landscape'));
        $landscape = $router->route('Xem độ bao phủ chủ đề');
        $article = (new LocalAgentToolRouter($this->script('articles', 'articles.improve')))->route('Cải thiện một bài');

        self::assertTrue(AgentCapabilityCatalog::isAvailable('keywords.landscape'));
        self::assertTrue($landscape->catalogAuthorized);
        self::assertSame('confident', $landscape->outcome);
        self::assertSame('keywords.landscape', $landscape->capability);
        self::assertFalse($handlers->canDispatch('keywords.landscape'));
        self::assertSame('unsupported', $article->outcome);
        self::assertSame('articles.improve', $article->diagnostics['operation'] ?? null);
        self::assertFalse($article->catalogAuthorized);
    }

    #[Test]
    public function registered_service_capability_executes_without_a_core_dispatch_branch(): void
    {
        AgentCapabilityCatalog::register('demo.status', [
            'label' => 'Demo Status', 'description' => 'Synthetic status.',
            'jev_selectable' => true, 'execution_mode' => 'direct',
            'requires_confirmation' => false, 'status' => 'available', 'modules' => [],
            'access_mode' => 'read', // Read Runtime Integration: runtime registrations opt in to NL dispatch explicitly
        ]);
        try {
            $handlers = new AgentOperationHandlerRegistry();
            $handlers->register('demo.status', static fn (array $request): AgentResponse => new AgentResponse(
                'demo-ok:'.$request['message'],
                [['type' => 'markdown', 'text' => 'demo-ok']],
                [],
                [],
            ));
            $routing = new SemanticRoutingConfig([
                'revision' => 1,
                'global' => [['id' => 'demo', 'name' => 'Demo', 'examples' => ['demo status'], 'targets' => [['ref' => 'demo', 'weight' => 10]]]],
                'modules' => ['demo' => [['id' => 'demo_read', 'name' => 'Demo', 'examples' => ['demo status'], 'targets' => [['ref' => 'demo.read', 'weight' => 10]]]]],
                'operations' => ['demo.read' => ['family' => 'READ', 'capability' => 'demo.status', 'answer_model' => false, 'secondary' => []]],
                'policy' => [],
            ]);
            $coordinator = $this->coordinator(
                $this->createMock(DecisionModelGateway::class),
                $this->createMock(AnswerModelGateway::class),
                $this->script('demo', 'demo.read'),
                routing: $routing,
                handlers: $handlers,
            );

            $result = $coordinator->send(7, AgentProjectScope::site(4), 'demo status', []);

            self::assertSame('demo-ok:demo status', $result->response?->message);
            self::assertSame(['registered:demo.status'], $result->executionTrace['tools']);
            self::assertSame(
                'operation:demo.read|group:group',
                $result->executionTrace['routing_review']['selected_candidate_id'],
            );
            self::assertCount(1, $result->executionTrace['routing_review']['candidates']);
            self::assertSame('example', $result->executionTrace['routing_review']['candidates'][0]['question']);
        } finally {
            AgentCapabilityCatalog::unregister('demo.status');
        }
    }

    #[Test]
    public function routing_review_uses_selected_and_skipped_candidates_from_hybrid_evidence(): void
    {
        foreach (['demo.selected', 'demo.alternative'] as $key) {
            AgentCapabilityCatalog::register($key, [
                'label' => $key, 'description' => $key,
                'jev_selectable' => true, 'execution_mode' => 'direct',
                'requires_confirmation' => false, 'status' => 'available', 'modules' => [],
            ]);
        }
        try {
            $handlers = new AgentOperationHandlerRegistry();
            $handlers->register('demo.selected', static fn (): AgentResponse => new AgentResponse(
                'ok', [['type' => 'markdown', 'text' => 'ok']], [], [],
            ));
            $routing = new SemanticRoutingConfig([
                'revision' => 3,
                'global' => [['id' => 'demo', 'name' => 'Demo', 'examples' => ['Global demo question?'], 'targets' => [['ref' => 'demo', 'weight' => 10]]]],
                'modules' => ['demo' => [
                    ['id' => 'selected', 'name' => 'Selected', 'examples' => ['Selected natural question?'], 'targets' => [['ref' => 'demo.read', 'weight' => 10]]],
                    ['id' => 'alternative', 'name' => 'Alternative', 'examples' => ['Alternative natural question?'], 'targets' => [['ref' => 'demo.other', 'weight' => 10]]],
                ]],
                'operations' => [
                    'demo.read' => ['family' => 'READ', 'capability' => 'demo.selected', 'answer_model' => false, 'secondary' => []],
                    'demo.other' => ['family' => 'READ', 'capability' => 'demo.alternative', 'answer_model' => false, 'secondary' => []],
                ],
                'policy' => [],
            ]);
            $coordinator = $this->coordinator(
                $this->createMock(DecisionModelGateway::class),
                $this->createMock(AnswerModelGateway::class),
                new HybridReviewEvaluator(),
                routing: $routing,
                handlers: $handlers,
            );

            $review = $coordinator->send(1, AgentProjectScope::site(4), 'demo', [])->executionTrace['routing_review'];

            self::assertSame('operation:demo.read|group:selected', $review['selected_candidate_id']);
            self::assertSame(
                ['Selected natural question?', 'Alternative natural question?'],
                array_column($review['candidates'], 'question'),
            );
            self::assertSame([true, false], array_column($review['candidates'], 'selected'));
        } finally {
            AgentCapabilityCatalog::unregister('demo.selected');
            AgentCapabilityCatalog::unregister('demo.alternative');
        }
    }

    private function script(string $module, string $operation): CyclingWeightedEvaluator
    {
        return new CyclingWeightedEvaluator([
            new WeightedEvaluation('confident', $module, [[
                'ref' => $module,
                'semantic_relevance' => 0.8,
                'weight' => 10.0,
                'score' => 0.8,
                'group_id' => 'group',
                'example' => 'example',
            ]]),
            new WeightedEvaluation('confident', $operation, [[
                'ref' => $operation,
                'semantic_relevance' => 0.8,
                'weight' => 10.0,
                'score' => 0.8,
                'group_id' => 'group',
                'example' => 'example',
            ]]),
        ]);
    }

    private function coordinator(
        DecisionModelGateway $decisions,
        AnswerModelGateway $answers,
        WeightedRouteEvaluator $evaluator,
        ?LocalExecutionTransport $transport = null,
        ?SemanticRoutingConfig $routing = null,
        ?AgentOperationHandlerRegistry $handlers = null,
    ): AgentTurnCoordinator {
        $transport ??= new LocalExecutionTransport();
        $retrieval = new RetrievalExecutor(
            new RetrievalPlanner(),
            new SeoAccessExecutor(
                $transport,
                new class implements SeoAccessCredential {
                    public function bearer(): ?string
                    {
                        return 'svc_live_test';
                    }
                },
                new SeoAccessUrlPolicy(),
                'https://app.example.test',
            ),
        );
        $audit = $this->createMock(SeoAuditAgentReadService::class);
        $audit->method('listArticles')->willReturn([
            'items' => array_map(static fn (int $id): array => [
                'article_ref' => 'article:'.$id,
                'title' => 'Article '.$id,
                'focus_keyword' => 'kw',
                'quality_score' => 20,
                'seo_score' => 20,
                'rankable' => true,
                'system_point' => null,
            ], range(1, 50)),
            'total' => 453,
            'post_type' => null,
        ]);

        return new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new class implements ResolvesSettingsPromptHook {
                public function resolveSettingsHook(string $hookKey): SeoPrompt
                {
                    $prompt = new SeoPrompt();
                    $prompt->markdown_content = 'local execution test';

                    return $prompt;
                }
            }),
            $decisions,
            new RetrievalDecisionParser(),
            $retrieval,
            $answers,
            new AgentResponseParser(),
            localToolRouter: new LocalAgentToolRouter($evaluator, $routing ?? new SemanticRoutingConfig()),
            confirmedTools: new AgentConfirmedToolExecutor($retrieval, $audit),
            operationHandlers: $handlers,
        );
    }
}

final class CyclingWeightedEvaluator implements WeightedRouteEvaluator
{
    private int $index = 0;

    /** @param list<WeightedEvaluation> $steps */
    public function __construct(private array $steps) {}

    public function evaluate(string $query, array $groups): WeightedEvaluation
    {
        $step = $this->steps[$this->index % count($this->steps)];
        $this->index++;

        return $step;
    }
}

final class LocalExecutionTransport implements SeoAccessTransport
{
    /** @var list<string> */
    public array $methods = [];

    public function request(string $method, string $url, array $query = [], ?string $bearer = null, ?array $jsonBody = null): array
    {
        $this->methods[] = $method;
        if (strtoupper($method) === 'POST') {
            return ['status' => 200, 'json' => ['data' => [
                'access_url' => 'https://app.example.test/api/v1/services/seo/access/tok',
                'expires_at' => '',
            ]]];
        }

        return ['status' => 200, 'json' => ['data' => ['available' => true]]];
    }
}

final class HybridReviewEvaluator implements WeightedRouteEvaluator, HybridRouteEvaluator
{
    public function evaluate(string $query, array $groups): WeightedEvaluation
    {
        throw new \LogicException('Hybrid evaluator should not use staged evaluation.');
    }

    public function evaluateHybrid(string $query, array $document): array
    {
        return [
            'status' => 'confident',
            'module' => 'demo',
            'operation' => 'demo.read',
            'reason' => 'selected',
            'global_candidates' => [
                ['ref' => 'demo', 'group_id' => 'demo', 'example' => 'Global demo question?', 'semantic_score' => 0.9],
            ],
            'operation_candidates' => [
                ['module' => 'demo', 'operation' => 'demo.read', 'group_id' => 'selected', 'example' => 'Selected natural question?', 'internal_semantic_score' => 0.9],
                ['module' => 'demo', 'operation' => 'demo.other', 'group_id' => 'alternative', 'example' => 'Alternative natural question?', 'internal_semantic_score' => 0.8],
            ],
        ];
    }
}
