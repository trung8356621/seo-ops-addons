<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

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
use Omnichannel\Addons\AgentRuntime\Routing\ImplicitSkillMap;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Seo\Contracts\ResolvesSettingsPromptHook;
use Tests\TestCase;

/** R-1: AgentTurnCoordinator::prepareWithoutModel is routing + context only, never a model. */
final class AgentPrepareWithoutModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('agent-runtime.local_tool_router.enabled', false);
    }

    public function test_without_a_local_router_it_reports_router_unavailable_and_never_asks_the_decision_model(): void
    {
        [$coordinator, $models, $transport] = $this->coordinator(null);
        $result = $coordinator->prepareWithoutModel(1, AgentProjectScope::site(5), 'Từ khóa nào chưa có bài viết?');

        self::assertSame('router_unavailable', $result['status']);
        self::assertSame(0, $models->calls);
        self::assertSame([], $transport->paths);
    }

    public function test_confident_route_prepares_retrieval_with_one_routing_pass_and_no_model(): void
    {
        $evaluator = new PrepareTestEvaluator([
            new WeightedEvaluation('confident', 'keywords', [['ref' => 'keywords', 'semantic_relevance' => 0.9, 'weight' => 1.0, 'score' => 0.9, 'group_id' => 'g', 'example' => 'e']]),
            new WeightedEvaluation('confident', 'keywords.landscape', [['ref' => 'keywords.landscape', 'semantic_relevance' => 0.9, 'weight' => 1.0, 'score' => 0.9, 'group_id' => 'g', 'example' => 'e']]),
        ]);
        [$coordinator, $models, $transport] = $this->coordinator(new LocalAgentToolRouter($evaluator));
        $result = $coordinator->prepareWithoutModel(1, AgentProjectScope::site(5), 'Bức tranh từ khóa của website');

        self::assertSame('prepared', $result['status']);
        self::assertSame('keywords.landscape', $result['route']->capability);
        self::assertSame(2, $evaluator->calls, 'one global + one module evaluation = a single routing pass');
        self::assertContains('/keywords', $transport->paths);
        self::assertSame(0, $models->calls);
        self::assertSame('keyword-intelligence', ImplicitSkillMap::forRoute($result['route'])['id']);
    }

    public function test_global_scope_is_refused(): void
    {
        [$coordinator, $models] = $this->coordinator(null);
        self::assertSame('scope_not_site', $coordinator->prepareWithoutModel(1, AgentProjectScope::global(), 'x')['status']);
        self::assertSame(0, $models->calls);
    }

    public function test_implicit_skill_follows_module_or_capability_prefix(): void
    {
        $route = static fn (?string $module, ?string $capability): LocalToolRoute => new LocalToolRoute('confident', $capability, 1.0, true, [], 'deterministic', 'READ', $module);
        self::assertSame('keyword-intelligence', ImplicitSkillMap::forRoute($route(null, 'biz.topic.gaps'))['id']);
        self::assertSame('internal-linking', ImplicitSkillMap::forRoute($route('links', 'links.internal'))['id']);
        self::assertSame('search-performance', ImplicitSkillMap::forRoute($route(null, 'gsc.performance'))['id']);
        self::assertNull(ImplicitSkillMap::forRoute($route(null, null)));
        self::assertNull(ImplicitSkillMap::forRoute(null));
    }

    /** @return array{0: AgentTurnCoordinator, 1: PrepareTestModels, 2: PrepareTestTransport} */
    private function coordinator(?LocalAgentToolRouter $router): array
    {
        $models = new PrepareTestModels();
        $transport = new PrepareTestTransport();

        return [new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new PrepareTestPromptResolver()),
            $models,
            new RetrievalDecisionParser(),
            new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
                $transport,
                new class implements SeoAccessCredential {
                    public function bearer(): ?string { return 'svc_test_secret'; }
                },
                new SeoAccessUrlPolicy(),
                'https://seo-ops.test',
            )),
            $models,
            new AgentResponseParser(),
            localToolRouter: $router,
        ), $models, $transport];
    }
}

final class PrepareTestEvaluator implements WeightedRouteEvaluator
{
    public int $calls = 0;

    /** @param list<WeightedEvaluation> $steps */
    public function __construct(private readonly array $steps) {}

    public function evaluate(string $query, array $groups): WeightedEvaluation
    {
        return $this->steps[$this->calls++] ?? $this->steps[array_key_last($this->steps)];
    }
}

final class PrepareTestModels implements DecisionModelGateway, AnswerModelGateway
{
    public int $calls = 0;

    public function decide(DecisionRequest $request): DecisionResult
    {
        $this->calls++;

        return new DecisionResult(false, '', 'must_not_be_called');
    }

    public function complete(int $userId, PreparedModelInput $input, array $options = []): string
    {
        $this->calls++;

        return '{}';
    }
}

final class PrepareTestTransport implements SeoAccessTransport
{
    /** @var list<string> */
    public array $paths = [];

    public function request(string $method, string $url, array $query = [], ?string $bearer = null, ?array $jsonBody = null): array
    {
        if (strtoupper($method) === 'POST') {
            return ['status' => 200, 'json' => ['data' => ['access_url' => 'https://seo-ops.test/api/v1/access/test', 'expires_at' => '2026-12-05T16:00:00+07:00']]];
        }
        $this->paths[] = str_replace('/api/v1/access/test', '', (string) parse_url($url, PHP_URL_PATH));

        return ['status' => 200, 'json' => ['data' => ['site_ref' => 'site:5', 'topics' => [['topic_ref' => 'topic:1', 'name' => 'Balo']]]]];
    }
}

final class PrepareTestPromptResolver implements ResolvesSettingsPromptHook
{
    public function resolveSettingsHook(string $hookKey): SeoPrompt
    {
        $prompt = new SeoPrompt();
        $prompt->forceFill(['hook_key' => $hookKey, 'markdown_content' => 'Use only the structured retrieval evidence.']);

        return $prompt;
    }
}
