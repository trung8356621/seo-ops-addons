<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Runtime;

use Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary;
use InvalidArgumentException;
use Omnichannel\Addons\AgentRuntime\Answer\AnswerModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionModelGateway;
use Omnichannel\Addons\AgentRuntime\Decision\DecisionRequest;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Decision\RoutingDecisionRejected;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
use Omnichannel\Addons\AgentRuntime\Model\SecretRedactor;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseRejected;
use Omnichannel\Addons\AgentRuntime\Response\EvidenceNumberIndex;
use Omnichannel\Addons\AgentRuntime\Response\FactualAgentResponseComposer;
use Omnichannel\Addons\AgentRuntime\Response\TopicSuggestionsResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\TopicGroupArticleSource;
use Omnichannel\Addons\Seo\Services\GscContext\GscContextSource;
use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\SeoAuditAgentReadService;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Model\AssumedModelResolver;
use Omnichannel\Addons\AgentRuntime\Routing\DeterministicToolParameters;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\UncertainScopeInterpretation;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use Illuminate\Support\Str;
use Throwable;

final class AgentTurnResult
{
    public function __construct(
        public ?AgentResponse $response,
        public PreparedModelInput $routingInput,
        public ?PreparedModelInput $answerInput,
        public bool $answerModelCalled,
        public ?string $failureCode = null,
        public ?array $answerDiagnostics = null,
        public ?array $modelDiagnostics = null,
        public ?AgentToolConfirmationProposal $confirmationProposal = null,
        public ?array $executionTrace = null,
        public ?array $gscContinuation = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'response' => $this->response?->toArray(),
            'copy' => [
                'answer' => $this->answerInput?->exportText(),
                'routing' => $this->routingInput->exportText(),
            ],
            'answer_model_called' => $this->answerModelCalled,
        ];

        if ($this->modelDiagnostics !== null) {
            $data['model_diagnostics'] = $this->modelDiagnostics;
        }

        if ($this->answerDiagnostics !== null) {
            $data['answer_diagnostics'] = $this->answerDiagnostics;
        }

        return $data;
    }
}

final readonly class InterceptedModelCall
{
    /** @param array<string, mixed> $state */
    public function __construct(
        public string $key,
        public PreparedModelInput $input,
        public array $state,
    ) {}
}

final readonly class AgentTurnProgress
{
    private function __construct(
        public ?AgentTurnResult $result,
        public ?InterceptedModelCall $modelCall,
        public ?AgentToolConfirmationProposal $confirmationProposal,
    ) {}

    public static function paused(InterceptedModelCall $call): self
    {
        return new self(null, $call, null);
    }

    public static function completed(AgentTurnResult $result): self
    {
        return new self($result, null, null);
    }

    public static function confirmationRequired(AgentToolConfirmationProposal $proposal): self
    {
        return new self(null, null, $proposal);
    }
}

/**
 * Routing then retrieval then answer. Copy uses the same PreparedModelInput
 * objects and does not call the answer model.
 */
class AgentTurnCoordinator
{
    public function __construct(
        private readonly AgentModelInputBuilder $inputs,
        private readonly DecisionModelGateway $decisions,
        private readonly RetrievalDecisionParser $decisionParser,
        private readonly RetrievalExecutor $retrieval,
        private readonly AnswerModelGateway $answers,
        private readonly AgentResponseParser $responses,
        private readonly ContentProjectDraftIntakeTool $draftIntake = new ContentProjectDraftIntakeTool(),
        private readonly ?LocalAgentToolRouter $localToolRouter = null,
        private readonly DeterministicToolParameters $parameters = new DeterministicToolParameters(),
        private readonly FactualAgentResponseComposer $factual = new FactualAgentResponseComposer(),
        private readonly ?AgentConfirmedToolExecutor $confirmedTools = null,
        private readonly ?GscContextSource $gscContext = null,
        private readonly ?AgentOperationHandlerRegistry $operationHandlers = null,
        private readonly TopicSuggestionsResponseParser $topicSuggestionsParser = new TopicSuggestionsResponseParser(),
        private readonly ?StructuredRagTurnAdapter $structuredRag = null,
        private readonly ?ReadOnlyExecutionBoundary $readOnlyBoundary = null,
    ) {}

    /** Local route chosen by the latest prepare() of this turn; read by the Read Mode safety net only. */
    private ?LocalToolRoute $lastLocalRoute = null;

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function send(
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        bool $diagnostics = false,
        ?AiRoutingPolicy $routingPolicy = null,
        ?string $tier = null,
        ?string $runUlid = null,
    ): AgentTurnResult {
        $this->lastLocalRoute = null;
        // Structured RAG V2.5.1 for the Internal Agent (off by default). "off" never touches the adapter.
        $mode = $this->structuredRag?->mode($scope) ?? 'off';
        if ($mode === 'off') {
            return $this->withReadModeNotice($this->sendTurn($userId, $scope, $message, $history, $diagnostics, $routingPolicy, $tier, $runUlid), $message);
        }

        $gate = $this->structuredRagGate($scope, $message, $history);
        $routeOverride = $gate['resolved'] ? ['route' => $gate['route']] : null;
        $structuredPrepared = null;
        $structuredTrace = null;
        if ($mode === 'on') {
            if ($gate['eligible']) {
                $attempt = $this->structuredRag->prepareTurn($scope, $message, $history, $this->buildRoutingInput($scope, $message, $history));
                $structuredPrepared = $attempt['prepared'];
                $structuredTrace = $attempt['trace'];
                if ($structuredPrepared !== null && $this->isImprovementComposite(null, $message, $structuredPrepared['bundle'] ?? null)) {
                    // The composite site-improvement flow has its own prompt and parser on V1.
                    $structuredPrepared = null;
                    $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => 'improvement_composite_v1'];
                }
            } else {
                $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => $gate['reason']];
            }
        }

        $result = $this->sendTurn($userId, $scope, $message, $history, $diagnostics, $routingPolicy, $tier, $runUlid, $structuredPrepared, $routeOverride);

        if ($mode === 'on' && $structuredPrepared === null && is_array($result->executionTrace)) {
            $result->executionTrace['structured_rag'] = $structuredTrace;
        }
        if ($mode === 'shadow' && $this->structuredRag->shadowSampled()) {
            // After V1 answered: the pipeline only retrieves (no model call, no tool, no mutation).
            $shadow = $this->structuredRag->shadow($scope, $message, $history, $gate, $this->shadowV1Facts($result));
            if (is_array($result->executionTrace)) {
                $result->executionTrace['structured_rag_shadow'] = $shadow;
            }
        }

        return $this->withReadModeNotice($result, $message);
    }

    /**
     * Which turns Structured RAG may take. V1 keeps drafts and Content Project intake, the composite
     * site-improvement flow, local guidance, GSC, confirmation tools and registered operations.
     *
     * @param  list<array{role: string, content: string}>  $history
     * @return array{eligible: bool, reason: string, resolved: bool, route: ?LocalToolRoute}
     */
    private function structuredRagGate(AgentProjectScope $scope, string $message, array $history = []): array
    {
        $deny = static fn (string $reason, bool $resolved = false, ?LocalToolRoute $route = null): array => ['eligible' => false, 'reason' => $reason, 'resolved' => $resolved, 'route' => $route];
        if (! $scope->isSite()) {
            return $deny('scope_not_site');
        }
        if ($this->factual->isExplicitDraftRequest($message)) {
            return $deny('draft_request_v1');
        }
        try {
            $route = $this->resolveLocalRoute($message, $history);
        } catch (Throwable) {
            return $deny('local_route_error');
        }
        if ($route instanceof LocalToolRoute) {
            if (is_string($route->guidance) && $route->guidance !== '') {
                return $deny('local_guidance_v1', true, $route);
            }
            if ($this->isImprovementComposite($route)) {
                return $deny('improvement_composite_v1', true, $route);
            }
            $capability = (string) ($route->capability ?? '');
            if ($capability !== '' && (
                in_array($capability, StructuredRagTurnAdapter::V1_ONLY_CAPABILITIES, true)
                || AgentCapabilityCatalog::requiresConfirmation($capability)
                || AgentCapabilityCatalog::isRuntimeRegistered($capability)
                || $this->operationHandlers?->canDispatch($capability) === true
            )) {
                return $deny('v1_only_capability:'.$capability, true, $route);
            }
        }

        return ['eligible' => true, 'reason' => 'eligible', 'resolved' => true, 'route' => $route];
    }

    /** @return array<string, mixed> */
    private function shadowV1Facts(AgentTurnResult $result): array
    {
        $trace = is_array($result->executionTrace) ? $result->executionTrace : [];

        return [
            'router' => $trace['router'] ?? null,
            'tools' => array_values(array_filter((array) ($trace['tools'] ?? []), 'is_string')),
            'answer_model_called' => $result->answerModelCalled,
            'failure_code' => $result->failureCode,
            'confirmation' => $result->confirmationProposal !== null,
        ];
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  array<string, mixed>|null  $structuredPrepared  prepared turn from StructuredRagTurnAdapter (mode on)
     * @param  array{route: ?LocalToolRoute}|null  $routeOverride  local route already resolved by the gate
     */
    private function sendTurn(
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        bool $diagnostics,
        ?AiRoutingPolicy $routingPolicy,
        ?string $tier,
        ?string $runUlid,
        ?array $structuredPrepared = null,
        ?array $routeOverride = null,
    ): AgentTurnResult {
        $effectiveRunUlid = ($runUlid !== null && trim($runUlid) !== '') ? trim($runUlid) : (string) Str::ulid();
        $tracker = new AgentRunExecutionTracker($effectiveRunUlid, $userId, $tier, $routingPolicy?->value);

        $prepared = $structuredPrepared ?? $this->prepare($userId, $scope, $message, $history, $diagnostics, $routeOverride);
        $modelDiagnostics = null;
        if ($diagnostics) {
            $modelDiagnostics = [];
            if (! empty($prepared['decisionDiagnostics'])) {
                $modelDiagnostics['decision'] = $prepared['decisionDiagnostics'];
            }
        }

        if ($prepared['response'] instanceof AgentResponse) {
            $trace = $prepared['executionTrace'] ?? [];
            if (is_array($trace)) {
                $trace['router'] = $trace['router'] ?? 'local';
                $trace['synthesis'] = false;
                $trace['external_model'] = null;
                $trace['external_model_calls'] = 0;
                $trace['internal_only'] = true;
                if ($tier !== null) {
                    $trace['tier'] = $tier;
                }
                if ($routingPolicy !== null) {
                    $trace['routing_policy'] = $routingPolicy->value;
                }
            }
            $tracker->markInternalOnly();

            return new AgentTurnResult(
                $prepared['response'],
                $prepared['routing'],
                $prepared['answer'],
                false,
                $prepared['failureCode'],
                null,
                $modelDiagnostics !== null && count($modelDiagnostics) > 0 ? $modelDiagnostics : null,
                executionTrace: $trace,
                gscContinuation: $prepared['gscContinuation'] ?? null,
            );
        }

        if ($prepared['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
            $tracker->markPaused();

            return new AgentTurnResult(
                null,
                $prepared['routing'],
                null,
                false,
                confirmationProposal: $prepared['confirmationProposal'],
                executionTrace: $prepared['executionTrace'] ?? null,
            );
        }

        $assumedModel = $this->assumedAnswerLabel($userId, $routingPolicy);
        $trace = $prepared['executionTrace'] ?? [];
        if (is_array($trace)) {
            $trace['synthesis'] = true;
            $trace['assumed_model'] = $assumedModel;
            if ($tier !== null) {
                $trace['tier'] = $tier;
            }
            if ($routingPolicy !== null) {
                $trace['routing_policy'] = $routingPolicy->value;
            }
        }

        $isComposite = $this->isImprovementComposite(null, $message, $prepared['bundle'], $trace);
        if ($isComposite && is_array($trace)) {
            $trace['prompt_hook'] = 'agent.topic_suggestions.generate@0.1.0';
            $trace['operation'] = 'seo_audit.site_improve_composite';
        }

        $answerOptions = [
            'execution_tracker' => $tracker,
            'correlation_id' => $effectiveRunUlid,
        ];
        if ($routingPolicy !== null) {
            $answerOptions['routing_policy'] = $routingPolicy;
        }
        if ($tier !== null) {
            $answerOptions['tier'] = $tier;
        }

        $answerError = null;
        try {
            $raw = $this->answers->complete($userId, $prepared['answer'], $answerOptions);
            if ($isComposite) {
                $response = $this->composeCompositeImprovementResponse($raw, $prepared['bundle'], $message, (string) ($prepared['responseLanguage'] ?? $this->legacyResponseLanguage()));
                $answerDiagnostics = null;
            } else {
                $recovered = $this->recoverParsedAnswer($raw, $prepared['bundle'], $message, (string) ($prepared['responseLanguage'] ?? $this->legacyResponseLanguage()), $diagnostics);
                $response = $recovered['response'];
                $answerDiagnostics = $recovered['diagnostics'];
                if (is_array($trace) && $recovered['diagnostics'] !== null) {
                    $trace['answer_status'] = 'rejected';
                }
            }
        } catch (AgentResponseRejected $e) {
            $answerError = $e->getMessage();
            if ($isComposite) {
                $response = $this->composeCompositeImprovementResponse('', $prepared['bundle'], $message, (string) ($prepared['responseLanguage'] ?? $this->legacyResponseLanguage()));
            } else {
                $response = $this->recoverParsedAnswer('', $prepared['bundle'], $message, (string) ($prepared['responseLanguage'] ?? $this->legacyResponseLanguage()), $diagnostics)['response'];
            }
            $answerDiagnostics = $diagnostics ? $this->answerDiagnostics($raw ?? '', $e) : null;
            if (is_array($trace)) {
                $trace['answer_status'] = 'rejected';
            }
        } catch (Throwable $e) {
            $answerError = $e->getMessage();
            if ($isComposite) {
                $response = $this->composeCompositeImprovementResponse('', $prepared['bundle'], $message, (string) ($prepared['responseLanguage'] ?? $this->legacyResponseLanguage()));
                $answerDiagnostics = $diagnostics ? [
                    'status' => 'failed',
                    'failure_code' => 'answer_failed',
                    'error' => $e->getMessage(),
                ] : null;
            } else {
                $response = $this->safeResponse(
                    'The answer could not be verified against the retrieved evidence, so measured values were omitted.',
                    $prepared['bundle'],
                );
                $answerDiagnostics = $diagnostics ? [
                    'status' => 'failed',
                    'failure_code' => 'answer_failed',
                    'error' => $e->getMessage(),
                ] : null;
            }
        }

        $tracker->markCompleted($answerError);

        $winningModel = $tracker->getSuccessfulModel();
        $attempts = $tracker->getAttempts();
        $usageSummary = $tracker->getUsageSummary();
        $costSummary = $tracker->getCostSummary();
        $attemptedModels = $tracker->getAttemptedModels();

        // If mock answer gateway was used in tests without provider attempts, preserve compatibility
        $effectiveModel = $winningModel ?? ($answerError === null && count($attempts) === 0 ? $assumedModel : null);

        if (is_array($trace)) {
            $trace['external_model'] = $effectiveModel;
            $trace['successful_model'] = $winningModel;
            $trace['successful_provider'] = $tracker->getSuccessfulProvider();
            $trace['successful_cost_class'] = $tracker->getSuccessfulCostClass();
            $trace['external_model_calls'] = max(count($attempts), 1);
            $trace['internal_only'] = false;
            $trace['attempts'] = $attempts;
            $trace['attempted_models'] = $attemptedModels;
            $trace['usage'] = $usageSummary;
            $trace['cost'] = $costSummary;
        }

        if ($diagnostics && $answerDiagnostics !== null) {
            $modelDiagnostics['answer'] = $answerDiagnostics;
        }

        return new AgentTurnResult(
            $response,
            $prepared['routing'],
            $prepared['answer'],
            true,
            $this->failureCodeFromBundle($prepared['bundle']),
            $answerDiagnostics ?? null,
            $modelDiagnostics !== null && count($modelDiagnostics) > 0 ? $modelDiagnostics : null,
            executionTrace: $trace,
        );
    }

    /**
     * Starts the production pipeline with model completion intercepted.
     * The caller persists the returned state on the normal run.
     *
     * @param list<array{role: string, content: string}> $history
     */
    public function startIntercepted(AgentProjectScope $scope, string $message, array $history): AgentTurnProgress
    {
        if ($this->localToolRouter instanceof LocalAgentToolRouter) {
            return $this->progressFromPrepared($this->prepare(0, $scope, $message, $history));
        }

        $routingInput = $this->buildRoutingInput($scope, $message, $history);
        if ($scope->isGlobal()) {
            $bundle = RetrievalBundle::unsupportedGlobal($scope);
            $answer = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text');

            return AgentTurnProgress::completed(new AgentTurnResult(
                $this->safeResponse(
                    'All Sites is selected, but a global SEO Access API is not available. Ask again inside a site project.',
                    $bundle,
                    'global_access_unsupported',
                ),
                $routingInput,
                $answer,
                false,
                'global_access_unsupported',
            ));
        }

        return AgentTurnProgress::paused(new InterceptedModelCall('decision', $routingInput, [
            'routing_input' => ['stage' => $routingInput->stage, 'messages' => $routingInput->messages],
        ]));
    }

    /** @param array<string, mixed> $state */
    public function resumeIntercepted(
        AgentProjectScope $scope,
        string $message,
        array $history,
        string $callKey,
        string $rawCompletion,
        array $state,
        int $userId = 0,
    ): AgentTurnProgress {
        $routingData = (array) ($state['routing_input'] ?? []);
        $routingInput = new PreparedModelInput(
            (string) ($routingData['stage'] ?? 'decision'),
            (array) ($routingData['messages'] ?? []),
        );

        if ($callKey === 'decision') {
            $processed = $this->processDecisionAndRetrieve($scope, $message, $history, $rawCompletion, $userId);
            if ($processed['error'] !== null || $processed['decision'] === null) {
                throw new RoutingDecisionRejected(
                    $processed['error'] ?? 'The routing model did not return a usable decision.',
                );
            }

            if ($processed['response'] instanceof AgentResponse) {
                return AgentTurnProgress::completed(new AgentTurnResult(
                    $processed['response'],
                    $routingInput,
                    $processed['answerInput'],
                    false,
                    gscContinuation: is_array($processed['gscContinuation'] ?? null) ? $processed['gscContinuation'] : null,
                ));
            }

            if ($processed['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
                return AgentTurnProgress::confirmationRequired($processed['confirmationProposal']);
            }

            return AgentTurnProgress::paused(new InterceptedModelCall('answer', $processed['answerInput'], [
                'routing_input' => $state['routing_input'],
                'bundle' => $processed['bundle']->toArray(),
                'selected_response_template' => $processed['decision']->responseTemplate,
                'selected_response_language' => $processed['decision']->responseLanguage,
                'execution' => $this->executionFromBundle($processed['bundle'], $processed['decision']->capabilities),
            ]));
        }

        if ($callKey !== 'answer' || ! isset($state['bundle']) || ! is_array($state['bundle'])) {
            throw new InvalidArgumentException('The paused model call is invalid.');
        }

        $bundle = RetrievalBundle::fromArray($state['bundle']);
        $selectedResponseTemplate = (string) ($state['selected_response_template'] ?? '');
        $selectedResponseLanguage = (string) ($state['selected_response_language'] ?? $this->legacyResponseLanguage());

        $isComposite = $this->isImprovementComposite(null, $message, $bundle, $state);
        if ($isComposite) {
            $answerInput = $this->inputs->buildTopicSuggestionsInput($scope, $bundle, $selectedResponseLanguage);
            $allowedTopicRefs = $this->inputs->extractAllowedTopicRefs($bundle);
            $this->topicSuggestionsParser->parse($rawCompletion, $allowedTopicRefs);
            $response = $this->composeCompositeImprovementResponse($rawCompletion, $bundle, $message, $selectedResponseLanguage);
        } else {
            $answerInput = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, $selectedResponseTemplate, $selectedResponseLanguage);
            $response = $this->responses->parse($rawCompletion, $bundle);
            if ($this->responses->lastRejections() !== []) {
                throw new AgentResponseRejected($this->responses->lastRejections()[0]);
            }
        }

        return AgentTurnProgress::completed(new AgentTurnResult(
            $response,
            $routingInput,
            $answerInput,
            true,
            $this->failureCodeFromBundle($bundle),
            executionTrace: is_array($state['execution'] ?? null) ? $state['execution'] : null,
        ));
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function copy(int $userId, AgentProjectScope $scope, string $message, array $history): AgentTurnResult
    {
        $prepared = $this->prepare($userId, $scope, $message, $history);
        if ($prepared['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
            return new AgentTurnResult(
                null,
                $prepared['routing'],
                null,
                false,
                confirmationProposal: $prepared['confirmationProposal'],
            );
        }
        $response = $prepared['response'] instanceof AgentResponse
            ? $prepared['response']
            : $this->safeResponse('Model input is ready. Copy does not call the model.', $prepared['bundle']);

        return new AgentTurnResult($response, $prepared['routing'], $prepared['answer'], false);
    }

    /**
     * R-1 Unified Semantic Skill Routing: the Internal Agent's own routing and context preparation for a
     * site turn, stopped before any model. Same order as send(): one local route (the Structured RAG gate
     * reuses it), then Structured RAG when the site runs it and the turn is eligible, otherwise the V1
     * route path with that same route (no second routing). Guarantees for callers outside the Internal
     * Agent (External MCP / native providers):
     * - never calls the Decision or Answer model (no local route = `router_unavailable`, no model fallback);
     * - never executes a tool that needs user confirmation (returns `confirmation_required` instead);
     * - only read-only registered handlers run, with the caller's own permission checks.
     *
     * @param  list<array{role: string, content: string}>  $history
     * `read_mode` is set when the question asks for a change (Read Mode, D-39), on every prepared path
     * (Structured RAG or V1, with or without a direct response), so MCP / Native clients always get the notice.
     *
     * @return array{status: string, route: ?LocalToolRoute, prepared: array<string, mixed>|null, structured_rag: array<string, mixed>|null, mode: string, read_mode?: array{change_requested: bool, changes_applied: bool, notice: string}|null}
     */
    public function prepareWithoutModel(int $userId, AgentProjectScope $scope, string $message, array $history = []): array
    {
        $message = trim($message);
        if ($message === '') {
            throw new InvalidArgumentException('Message is required.');
        }
        if (! $scope->isSite()) {
            return ['status' => 'scope_not_site', 'route' => null, 'prepared' => null, 'structured_rag' => null, 'mode' => 'off'];
        }

        $mode = $this->structuredRag?->mode($scope) ?? 'off';
        $structuredPrepared = null;
        $structuredTrace = null;
        if ($mode === 'on') {
            $gate = $this->structuredRagGate($scope, $message, $history);
            $route = $gate['resolved'] ? $gate['route'] : null;
            if ($gate['eligible'] && $route instanceof LocalToolRoute) {
                $attempt = $this->structuredRag->prepareTurn($scope, $message, $history, $this->buildRoutingInput($scope, $message, $history));
                $structuredPrepared = $attempt['prepared'];
                $structuredTrace = $attempt['trace'];
                if ($structuredPrepared !== null && $this->isImprovementComposite(null, $message, $structuredPrepared['bundle'] ?? null)) {
                    $structuredPrepared = null;
                    $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => 'improvement_composite_v1'];
                }
            } else {
                $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => $gate['reason']];
            }
        } else {
            try {
                $route = $this->resolveLocalRoute($message, $history);
            } catch (Throwable) {
                $route = null;
            }
        }

        if (! $route instanceof LocalToolRoute) {
            return ['status' => 'router_unavailable', 'route' => null, 'prepared' => null, 'structured_rag' => $structuredTrace, 'mode' => $mode];
        }
        if ($structuredPrepared !== null) {
            return $this->withReadModeForPrepared(['status' => 'prepared', 'route' => $route, 'prepared' => $structuredPrepared, 'structured_rag' => $structuredTrace, 'mode' => $mode], $message);
        }
        foreach (array_filter([$route->capability, ...$route->secondaryCapabilities], 'is_string') as $capability) {
            if (AgentCapabilityCatalog::requiresConfirmation($capability)) {
                return ['status' => 'confirmation_required', 'route' => $route, 'prepared' => null, 'structured_rag' => $structuredTrace, 'mode' => $mode];
            }
        }

        $prepared = $this->prepare($userId, $scope, $message, $history, false, ['route' => $route]);
        if ($prepared['confirmationProposal'] instanceof AgentToolConfirmationProposal || ($prepared['gscContinuation'] ?? null) !== null) {
            return ['status' => 'confirmation_required', 'route' => $route, 'prepared' => null, 'structured_rag' => $structuredTrace, 'mode' => $mode];
        }

        return $this->withReadModeForPrepared(['status' => 'prepared', 'route' => $route, 'prepared' => $prepared, 'structured_rag' => $structuredTrace, 'mode' => $mode], $message);
    }

    /**
     * Read Mode for routing-only preparation: notice on the direct response when there is one, and a
     * `read_mode` signal for evidence-only context (Structured RAG / V1 bundle without a response).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function withReadModeForPrepared(array $result, string $message): array
    {
        $result['read_mode'] = null;
        $prepared = $result['prepared'];
        $route = ($result['route'] ?? null) instanceof LocalToolRoute ? $result['route'] : null;
        if (! is_array($prepared) || ($prepared['failureCode'] ?? null) === 'read_only_boundary'
            || ! ($this->isChangeRequest($message) || $this->routedToChange($route, is_string($prepared['failureCode'] ?? null) ? $prepared['failureCode'] : null))) {
            return $result;
        }
        if (($prepared['response'] ?? null) instanceof AgentResponse) {
            $prepared['response'] = $this->readModeResponse($prepared['response'], $message);
        }
        $prepared['executionTrace'] = [...(is_array($prepared['executionTrace'] ?? null) ? $prepared['executionTrace'] : []), 'read_mode' => ['change_requested' => true, 'changes_applied' => false]];
        $result['prepared'] = $prepared;
        $result['read_mode'] = ['change_requested' => true, 'changes_applied' => false, 'notice' => $this->readModeNotice($message)];

        return $result;
    }

    private static ?\Omnichannel\Addons\AgentRuntime\Routing\ExecutionIntentDetector $changeIntent = null;

    /** A request to change data (existing V1.3 execution detector, no new tuning). */
    private function isChangeRequest(string $message): bool
    {
        self::$changeIntent ??= \Omnichannel\Addons\AgentRuntime\Routing\ExecutionIntentDetector::fromCatalog(
            \Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog::load(\Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime::resourceRoot().'/tool-cards-rev5.json'),
        );

        // Union of the V1.1 head-verb test and the V1.3 test: V1.3 reads "khỏi" (from) as a negation and would miss
        // "Xóa các link hỏng khỏi bài viết". Over-stating "no changes applied" on a read is harmless; missing it is not.
        return self::$changeIntent->isExecutionV13($message) || self::$changeIntent->isExecution($message);
    }

    /**
     * Structural Read Mode safety net next to the frozen V1.4 phrase detector (which is not re-tuned): the
     * router itself chose a change: a resolved EXECUTE route, a resolved route to a capability the read-only
     * boundary classifies as write, or an IMPROVE route the read runtime cannot serve as a read (unsupported /
     * undeclared). A confident route to an unavailable tool is a router miss and never counts.
     * Read routes such as articles.improve (declared read) never trigger it.
     */
    private function routedToChange(?LocalToolRoute $route, ?string $failureCode = null): bool
    {
        if (! $route instanceof LocalToolRoute) {
            return false;
        }
        $routerUnsupported = $route->outcome === 'unsupported';
        if (! $routerUnsupported && $failureCode === 'local_tool_router_unsupported') {
            // Confident route to a tool that is not available: a router miss, possibly on a read question.
            return false;
        }
        $family = strtoupper((string) $route->intentFamily);
        if ($routerUnsupported) {
            // The router understood a change it cannot serve (e.g. E2E-W05 "Apply the SEO fixes … save it as a draft").
            // A router miss on a read question also lands here: the notice is then over-stated, which D-39 accepts.
            return in_array($family, ['IMPROVE', 'EXECUTE'], true);
        }
        if ($family === 'EXECUTE') {
            return true;
        }
        $capabilities = array_values(array_filter([$route->capability, ...$route->secondaryCapabilities], 'is_string'));
        $undeclared = false;
        foreach ($capabilities as $capability) {
            $decision = $this->readOnlyBoundary()->decision($capability);
            if (! $routerUnsupported
                && in_array($decision, [ReadOnlyExecutionBoundary::WRITE_ACCESS, ReadOnlyExecutionBoundary::WRITE_OPERATION, ReadOnlyExecutionBoundary::WRITE_SKILL], true)) {
                return true;
            }
            $undeclared = $undeclared || $decision === ReadOnlyExecutionBoundary::UNDECLARED;
        }

        return $family === 'IMPROVE' && ($routerUnsupported || $capabilities === [] || $undeclared);
    }

    /**
     * Read Mode: a change request may be answered with the relevant data and recommendations, but the answer
     * always states that nothing was changed. Typed payloads carry the same fact for MCP / Native clients.
     */
    private function withReadModeNotice(AgentTurnResult $result, string $message): AgentTurnResult
    {
        if (! $result->response instanceof AgentResponse || $result->confirmationProposal !== null
            || $result->failureCode === 'read_only_boundary'
            || ! ($this->isChangeRequest($message) || $this->routedToChange($this->lastLocalRoute, $result->failureCode))) {
            return $result;
        }
        $result->response = $this->readModeResponse($result->response, $message);
        $result->executionTrace = [...($result->executionTrace ?? []), 'read_mode' => ['change_requested' => true, 'changes_applied' => false]];

        return $result;
    }

    public const READ_MODE_NOTICE_VI = 'Chế độ đọc: chưa có thay đổi nào được áp dụng. Agent chỉ phân tích dữ liệu và đề xuất; bạn tự thực hiện thay đổi trong SEO-OPS.';

    public const READ_MODE_NOTICE_EN = 'Read Mode: no changes have been applied. The Agent only analyses data and recommends actions; make the change yourself in SEO-OPS.';

    private function readModeNotice(string $message): string
    {
        $folded = \Omnichannel\Addons\AgentRuntime\Routing\InputNormalizer::fold($message);
        $vi = preg_match('/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu', $message) === 1
            || preg_match('/\b(?:bai|giup|minh|cho|xoa|sua|dang|luu|nha|roi|cua|cac|luon|lai)\b/u', $folded) === 1;

        return $vi ? self::READ_MODE_NOTICE_VI : self::READ_MODE_NOTICE_EN;
    }

    private function readModeResponse(AgentResponse $response, string $message): AgentResponse
    {
        $notice = $this->readModeNotice($message);
        $data = $response->data;
        if ($data !== []) {
            $data['read_mode'] = ['change_requested' => true, 'changes_applied' => false];
        }

        return new AgentResponse(
            $notice."\n\n".$response->message,
            [['type' => 'warning', 'text' => $notice], ...$response->blocks],
            $response->actions,
            $response->sources,
            $data,
        );
    }

    private function readOnlyBoundary(): ReadOnlyExecutionBoundary
    {
        if ($this->readOnlyBoundary instanceof ReadOnlyExecutionBoundary) {
            return $this->readOnlyBoundary;
        }

        return app()->bound(ReadOnlyExecutionBoundary::class)
            ? app(ReadOnlyExecutionBoundary::class)
            : \Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalRuntime::readOnlyBoundary();
    }

    public function buildRoutingInput(AgentProjectScope $scope, string $message, array $history): PreparedModelInput
    {
        $message = trim($message);
        if ($message === '') {
            throw new InvalidArgumentException('Message is required.');
        }

        return $this->inputs->buildRoutingInput($scope, $message, $history);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     */
    public function buildAnswerInput(AgentProjectScope $scope, string $message, array $history, RetrievalBundle $bundle, string $selectedResponseTemplate, string $selectedResponseLanguage = 'en'): PreparedModelInput
    {
        return $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, $selectedResponseTemplate, $selectedResponseLanguage);
    }

    public function buildTopicSuggestionsInput(AgentProjectScope $scope, RetrievalBundle $bundle, string $language = 'vi'): PreparedModelInput
    {
        return $this->inputs->buildTopicSuggestionsInput($scope, $bundle, $language);
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    public function isImprovementComposite(
        ?LocalToolRoute $route = null,
        ?string $message = null,
        ?RetrievalBundle $bundle = null,
        ?array $state = null,
    ): bool {
        if ($route !== null && ($route->diagnostics['operation'] ?? null) === 'seo_audit.site_improve_composite') {
            return true;
        }
        if (is_array($state) && (($state['operation'] ?? null) === 'seo_audit.site_improve_composite' || ($state['is_composite_improvement'] ?? false) === true)) {
            return true;
        }
        if ($message !== null && $this->factual->isImprovementAnalysis($message) && ! $this->factual->isExplicitDraftRequest($message)) {
            if ($bundle instanceof RetrievalBundle) {
                $hasAudit = false;
                $hasTopics = false;
                foreach ($bundle->sources as $source) {
                    if (($source->name ?? '') === 'topics' || isset($source->data['topics'])) {
                        $hasTopics = true;
                    }
                    if (is_array($source->data['items'] ?? null) && (isset($source->data['items'][0]['seo_score']) || isset($source->data['items'][0]['reason_labels']))) {
                        $hasAudit = true;
                    }
                }

                return $hasAudit && $hasTopics;
            }
        }

        return false;
    }

    public function composeCompositeImprovementResponse(
        string $rawCompletion,
        RetrievalBundle $bundle,
        string $message,
        string $language,
    ): AgentResponse {
        $auditSummary = $this->factual->auditImprovementSummary($bundle, $language);
        $sectionABlocks = $auditSummary instanceof AgentResponse ? $auditSummary->blocks : [];

        if ($sectionABlocks === []) {
            $missingAuditNotice = $language === 'vi'
                ? 'Không có sẵn dữ liệu kiểm toán SEO để hiển thị danh sách bài viết cần cải thiện.'
                : 'SEO audit data is unavailable to display articles needing improvement.';
            $sectionABlocks = [
                ['type' => 'warning', 'text' => $missingAuditNotice],
            ];
        }

        $allowedTopicRefs = $this->inputs->extractAllowedTopicRefs($bundle);
        $sectionBBlocks = [];

        try {
            $parsedSuggestions = $this->topicSuggestionsParser->parse($rawCompletion, $allowedTopicRefs);
            $sectionBBlocks = $this->factual->composeTopicSuggestionsBlocks($parsedSuggestions['suggestions'], $bundle, $language);
        } catch (Throwable $e) {
            $failNotice = $language === 'vi'
                ? 'Không thể tạo đề xuất bài viết mới từ mô hình AI ('.$e->getMessage().').'
                : 'Could not generate new article suggestions from AI model ('.$e->getMessage().').';
            $sectionBBlocks = [
                ['type' => 'warning', 'text' => $failNotice],
            ];
        }

        $combinedBlocks = array_merge($sectionABlocks, $sectionBBlocks);

        $summaryMessage = $language === 'vi'
            ? 'Đề xuất cải thiện SEO tổng thể gồm các bài viết cần tối ưu lại và gợi ý nội dung mới theo Topic.'
            : 'Overall SEO improvement proposal including articles needing optimization and new topic content suggestions.';

        return new AgentResponse(
            $summaryMessage,
            $combinedBlocks,
            [],
            array_map(static fn (RetrievalSource $source): array => $source->toArray(), $bundle->sources),
        );
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @return array{bundle: RetrievalBundle|null, answerInput: PreparedModelInput|null, decision: \Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecision|null, response: AgentResponse|null, confirmationProposal: AgentToolConfirmationProposal|null, error: string|null}
     */
    public function processDecisionAndRetrieve(
        AgentProjectScope $scope,
        string $message,
        array $history,
        string $rawDecisionJson,
        int $userId = 0,
    ): array {
        $message = trim($message);
        if ($message === '') {
            throw new InvalidArgumentException('Message is required.');
        }

        if ($scope->isGlobal()) {
            $bundle = RetrievalBundle::unsupportedGlobal($scope);
            $answerInput = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text');

            return [
                'bundle' => $bundle,
                'answerInput' => $answerInput,
                'decision' => null,
                'response' => null,
                'confirmationProposal' => null,
                'error' => 'All Sites is selected, but a global SEO Access API is not available. Ask again inside a site project.',
            ];
        }

        try {
            $decision = $this->decisionParser->parse($rawDecisionJson);
        } catch (InvalidArgumentException $e) {
            $bundle = new RetrievalBundle($scope, [], ['routing_decision_invalid']);
            $answerInput = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text');

            return [
                'bundle' => $bundle,
                'answerInput' => $answerInput,
                'decision' => null,
                'response' => null,
                'confirmationProposal' => null,
                'error' => $e->getMessage() ?: 'The routing model did not return a usable decision, so no SEO data was fetched.',
            ];
        }

        $confirmationProposal = AgentToolConfirmationProposal::fromDecision($decision, $scope);
        $gscContinuation = null;
        if ($confirmationProposal !== null) {
            try {
                $bundle = $this->toolExecutor()->execute($confirmationProposal, $userId);
            } catch (InvalidArgumentException $e) {
                $bundle = new RetrievalBundle($scope, [], ['confirmed_tool_unavailable']);

                return [
                    'bundle' => $bundle,
                    'answerInput' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $decision->responseLanguage),
                    'decision' => $decision,
                    'response' => $this->safeResponse($e->getMessage(), $bundle, 'confirmed_tool_unavailable'),
                    'confirmationProposal' => null,
                    'gscContinuation' => null,
                    'error' => null,
                ];
            }
            $gscContinuation = $this->gscContinuation($bundle, $confirmationProposal);
            if ($gscContinuation !== null) {
                return [
                    'bundle' => $bundle,
                    'answerInput' => null,
                    'decision' => $decision,
                    'response' => $gscContinuation['response'],
                    'confirmationProposal' => null,
                    'gscContinuation' => $gscContinuation['pending'],
                    'gscGate' => true,
                    'error' => null,
                ];
            }
        } else {
            $bundle = $decision->modules === []
                ? new RetrievalBundle($scope, [])
                : $this->retrieval->execute($decision, $scope);
        }
        $answerInput = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, $decision->responseTemplate, $decision->responseLanguage);

        if (! $decision->isInScope) {
            return [
                'bundle' => $bundle,
                'answerInput' => $answerInput,
                'decision' => $decision,
                'response' => $this->outOfScopeResponse($decision->responseLanguage),
                'confirmationProposal' => null,
                'error' => null,
            ];
        }

        return [
            'bundle' => $bundle,
            'answerInput' => $answerInput,
            'decision' => $decision,
            'response' => null,
            'confirmationProposal' => null,
            'gscContinuation' => null,
            'error' => null,
        ];
    }

    public function parseAnswerResult(string $rawAnswerText, RetrievalBundle $bundle): AgentResponse
    {
        return $this->responses->parse($rawAnswerText, $bundle);
    }

    /** @param list<array{role: string, content: string}> $history */
    public function answerConfirmed(
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        RetrievalBundle $bundle,
        string $responseTemplate,
        string $responseLanguage,
        ?AiRoutingPolicy $routingPolicy = null,
        ?string $tier = null,
        ?string $runUlid = null,
    ): AgentTurnResult {
        $effectiveRunUlid = ($runUlid !== null && trim($runUlid) !== '') ? trim($runUlid) : (string) Str::ulid();
        $tracker = new AgentRunExecutionTracker($effectiveRunUlid, $userId, $tier, $routingPolicy?->value);

        $routingInput = $this->buildRoutingInput($scope, $message, $history);
        $factual = $this->factual->compose($bundle, $message, $responseLanguage);
        $unresolved = $this->factual->unresolvedRequirements($bundle, $message);
        $answerInput = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, $responseTemplate, $responseLanguage, $unresolved);
        if ($factual instanceof AgentResponse) {
            $tracker->markInternalOnly();

            return new AgentTurnResult(
                $factual,
                $routingInput,
                $answerInput,
                false,
                $this->failureCodeFromBundle($bundle),
                executionTrace: [
                    'router' => 'local',
                    'synthesis' => false,
                    'external_model' => null,
                    'external_model_calls' => 0,
                    'internal_only' => true,
                    'tools' => array_map(static fn (RetrievalSource $source): string => $source->name, $bundle->sources),
                    'tier' => $tier,
                    'routing_policy' => $routingPolicy?->value,
                ],
            );
        }

        $assumedModel = $this->assumedAnswerLabel($userId, $routingPolicy);

        $answerOptions = [
            'execution_tracker' => $tracker,
            'correlation_id' => $effectiveRunUlid,
        ];
        if ($routingPolicy !== null) {
            $answerOptions['routing_policy'] = $routingPolicy;
        }
        if ($tier !== null) {
            $answerOptions['tier'] = $tier;
        }

        $answerError = null;
        try {
            $raw = $this->answers->complete($userId, $answerInput, $answerOptions);
            $response = $this->recoverParsedAnswer($raw, $bundle, $message, $responseLanguage, false)['response'];
        } catch (Throwable $e) {
            $answerError = $e->getMessage();
            $response = $this->verifiedFallback($bundle, $message, $responseLanguage);
        }

        $tracker->markCompleted($answerError);

        $winningModel = $tracker->getSuccessfulModel();
        $attempts = $tracker->getAttempts();
        $usageSummary = $tracker->getUsageSummary();
        $costSummary = $tracker->getCostSummary();
        $attemptedModels = $tracker->getAttemptedModels();

        $effectiveModel = $winningModel ?? ($answerError === null && count($attempts) === 0 ? $assumedModel : null);

        $confirmedTrace = [
            'router' => 'local',
            'synthesis' => true,
            'assumed_model' => $assumedModel,
            'external_model' => $effectiveModel,
            'successful_model' => $winningModel,
            'successful_provider' => $tracker->getSuccessfulProvider(),
            'successful_cost_class' => $tracker->getSuccessfulCostClass(),
            'external_model_calls' => max(count($attempts), 1),
            'internal_only' => false,
            'unresolved' => $unresolved,
            'tools' => array_map(static fn (RetrievalSource $source): string => $source->name, $bundle->sources),
            'attempts' => $attempts,
            'attempted_models' => $attemptedModels,
            'usage' => $usageSummary,
            'cost' => $costSummary,
        ];
        if ($tier !== null) {
            $confirmedTrace['tier'] = $tier;
        }
        if ($routingPolicy !== null) {
            $confirmedTrace['routing_policy'] = $routingPolicy->value;
        }

        return new AgentTurnResult(
            $response,
            $routingInput,
            $answerInput,
            true,
            $this->failureCodeFromBundle($bundle),
            executionTrace: $confirmedTrace,
        );
    }

    public function composeFactual(RetrievalBundle $bundle, string $message, string $language): ?AgentResponse
    {
        return $this->factual->compose($bundle, $message, $language);
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @return array{routing: PreparedModelInput, answer: PreparedModelInput|null, bundle: RetrievalBundle|null, response: AgentResponse|null, confirmationProposal: AgentToolConfirmationProposal|null, failureCode: string|null, decisionDiagnostics?: array|null}
     */
    private function prepare(int $userId, AgentProjectScope $scope, string $message, array $history, bool $diagnostics = false, ?array $routeOverride = null): array
    {
        $routingInput = $this->buildRoutingInput($scope, $message, $history);
        if ($scope->isGlobal()) {
            $bundle = RetrievalBundle::unsupportedGlobal($scope);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text'),
                'bundle' => $bundle,
                'response' => $this->safeResponse(
                    'All Sites is selected, but a global SEO Access API is not available. Ask again inside a site project.',
                    $bundle,
                    'global_access_unsupported',
                ),
                'failureCode' => 'global_access_unsupported',
                'decisionDiagnostics' => null,
                'confirmationProposal' => null,
            ];
        }

        $localRoute = $routeOverride !== null ? $routeOverride['route'] : $this->resolveLocalRoute($message, $history);
        $this->lastLocalRoute = $localRoute instanceof LocalToolRoute ? $localRoute : null;
        if ($localRoute instanceof LocalToolRoute) {
            return $this->finishFromLocalRoute($userId, $scope, $message, $history, $routingInput, $localRoute, $diagnostics);
        }

        $decisionResult = $this->decisions->decide(new DecisionRequest($userId, $routingInput));
        if (! $decisionResult->ok) {
            $bundle = new RetrievalBundle($scope, [], [$decisionResult->failureCode ?? 'decision_unavailable']);
            $decisionDiagnostics = $diagnostics ? [
                'status' => 'failed',
                'failure_code' => $decisionResult->failureCode ?? 'decision_unavailable',
                'error' => $this->decisionFailureMessage($decisionResult->failureCode),
                'raw_completion' => (new SecretRedactor())->redact($decisionResult->rawText ?? ''),
            ] : null;

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text'),
                'bundle' => $bundle,
                'response' => $this->safeResponse(
                    $this->decisionFailureMessage($decisionResult->failureCode),
                    $bundle,
                    $decisionResult->failureCode ?? 'decision_unavailable',
                ),
                'failureCode' => $decisionResult->failureCode ?? 'decision_unavailable',
                'decisionDiagnostics' => $decisionDiagnostics,
                'confirmationProposal' => null,
            ];
        }

        $processed = $this->processDecisionAndRetrieve($scope, $message, $history, $decisionResult->rawText, $userId);
        if ($processed['error'] !== null || $processed['decision'] === null) {
            $decisionDiagnostics = $diagnostics ? [
                'status' => 'rejected',
                'failure_code' => 'routing_decision_invalid',
                'parser_error' => $processed['error'] ?? 'The routing model did not return a usable decision, so no SEO data was fetched.',
                'raw_completion' => (new SecretRedactor())->redact($decisionResult->rawText ?? ''),
            ] : null;

            return [
                'routing' => $routingInput,
                'answer' => $processed['answerInput'],
                'bundle' => $processed['bundle'],
                'response' => $this->safeResponse(
                    'The routing model did not return a usable decision, so no SEO data was fetched.',
                    $processed['bundle'],
                    'routing_decision_invalid',
                ),
                'failureCode' => 'routing_decision_invalid',
                'decisionDiagnostics' => $decisionDiagnostics,
                'confirmationProposal' => null,
            ];
        }

        if ($processed['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
            return [
                'routing' => $routingInput,
                'answer' => null,
                'bundle' => null,
                'response' => null,
                'confirmationProposal' => $processed['confirmationProposal'],
                'failureCode' => null,
                'decisionDiagnostics' => null,
                'gscContinuation' => null,
            ];
        }

        if (($processed['gscGate'] ?? false) === true) {
            return [
                'routing' => $routingInput,
                'answer' => null,
                'bundle' => $processed['bundle'],
                'response' => $processed['response'],
                'failureCode' => null,
                'decisionDiagnostics' => null,
                'confirmationProposal' => null,
                'gscContinuation' => is_array($processed['gscContinuation'] ?? null) ? $processed['gscContinuation'] : null,
                'executionTrace' => [
                    'capabilities' => $processed['decision']?->capabilities ?? [],
                    'tools' => $processed['bundle'] instanceof RetrievalBundle
                        ? array_map(static fn (RetrievalSource $source): string => $source->name, $processed['bundle']->sources)
                        : [],
                    'synthesis' => false,
                    'external_model' => null,
                    'external_model_calls' => 0,
                ],
            ];
        }

        if ($processed['response'] instanceof AgentResponse) {
            return [
                'routing' => $routingInput,
                'answer' => $processed['answerInput'],
                'bundle' => $processed['bundle'],
                'response' => $processed['response'],
                'failureCode' => null,
                'decisionDiagnostics' => null,
                'confirmationProposal' => null,
            ];
        }

        if (! $this->draftIntake->isConnected()) {
            // Write stays unwired. The answer instructions already forbid inventing the call.
        }

        return [
            'routing' => $routingInput,
            'answer' => $processed['answerInput'],
            'bundle' => $processed['bundle'],
            'response' => null,
            'failureCode' => $this->failureCodeFromBundle($processed['bundle']),
            'decisionDiagnostics' => null,
            'confirmationProposal' => null,
        ];
    }

    /** @param list<array{role: string, content: string}> $history */
    private function resolveLocalRoute(string $message, array $history = []): ?LocalToolRoute
    {
        $router = $this->localToolRouter;
        if ($router instanceof LocalAgentToolRouter) {
            return $router->routeTurn($message, $history);
        }

        if (config('agent-runtime.local_tool_router.enabled') !== true) {
            return null;
        }
        if (! function_exists('app') || ! app()->bound(LocalAgentToolRouter::class)) {
            return null;
        }
        $resolved = app()->make(LocalAgentToolRouter::class);

        return $resolved instanceof LocalAgentToolRouter ? $resolved->routeTurn($message, $history) : null;
    }

    /**
     * Local routing does not call the decision model. Ambiguous and rejected
     * results stay unresolved instead of falling back to the decision model.
     *
     * @param  list<array{role: string, content: string}>  $history
     * @return array{routing: PreparedModelInput, answer: PreparedModelInput|null, bundle: RetrievalBundle|null, response: AgentResponse|null, confirmationProposal: AgentToolConfirmationProposal|null, failureCode: string|null, decisionDiagnostics?: array|null}
     */
    private function finishFromLocalRoute(
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        PreparedModelInput $routingInput,
        LocalToolRoute $route,
        bool $diagnostics,
    ): array {
        $extracted = $this->parameters->extract($message);
        $trace = $this->executionTrace($route, $extracted['parameters'], []);
        if (is_string($route->guidance) && $route->guidance !== '') {
            $bundle = new RetrievalBundle($scope, [], []);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->safeResponse($route->guidance, $bundle),
                'failureCode' => null,
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
            ];
        }
        if ($route->outcome === 'none') {
            $interpretation = (new UncertainScopeInterpretation())->interpret($route);
            if ($interpretation['kind'] === 'clarify') {
                $trace['uncertain_interpretation'] = true;
                $trace['uncertain_candidates'] = $interpretation['refs'];
                $bundle = new RetrievalBundle($scope, [], ['uncertain_interpretation']);
                $text = $extracted['language'] === 'vi' ? $interpretation['vi'] : $interpretation['en'];

                return [
                    'routing' => $routingInput,
                    'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                    'bundle' => $bundle,
                    'response' => $this->safeResponse($text, $bundle),
                    'failureCode' => 'uncertain_interpretation',
                    'decisionDiagnostics' => $diagnostics ? $trace : null,
                    'confirmationProposal' => null,
                    'executionTrace' => $trace,
                ];
            }

            $trace['uncertain_interpretation'] = false;
            $bundle = new RetrievalBundle($scope, [], ['out_of_scope']);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->outOfScopeResponse($extracted['language']),
                'failureCode' => 'out_of_scope',
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
            ];
        }

        if ($route->outcome !== 'confident' || $route->catalogAuthorized !== true || $route->capability === null) {
            $bundle = new RetrievalBundle($scope, [], ['local_tool_router_'.$route->outcome]);
            $text = match ($route->outcome) {
                'ambiguous' => (is_array($route->diagnostics['clarification'] ?? null) ? ($route->diagnostics['clarification'][$extracted['language']] ?? $route->diagnostics['clarification']['en'] ?? null) : null) ?? ($extracted['language'] === 'vi'
                    ? 'Bạn muốn xem dữ liệu hiện có hay nhận đề xuất cải thiện?'
                    : 'Do you want to see the current data, or receive improvement suggestions?'),
                'unsupported' => $extracted['language'] === 'vi'
                    ? 'Agent đã hiểu yêu cầu nhưng chức năng này hiện chưa được hỗ trợ.'
                    : 'The request was understood, but this function is not supported yet.',
                'rejected' => $extracted['language'] === 'vi'
                    ? 'Bạn chưa được phép thực hiện yêu cầu này.'
                    : 'You are not allowed to run this request.',
                'unavailable' => $extracted['language'] === 'vi'
                    ? 'Bộ định tuyến nội bộ không phân loại được yêu cầu, nên không có công cụ nào được chạy.'
                    : 'The local tool router could not classify this request, so no tool was executed.',
                default => $extracted['language'] === 'vi'
                    ? 'Không chọn được công cụ phù hợp, nên không có công cụ nào được chạy.'
                    : 'No suitable tool was selected, so no tool was executed.',
            };

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->safeResponse($text, $bundle, 'local_tool_router_'.$route->outcome),
                'failureCode' => 'local_tool_router_'.$route->outcome,
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
            ];
        }

        if ($extracted['clarification'] !== null) {
            $bundle = new RetrievalBundle($scope, [], ['parameters_unresolved']);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->safeResponse($extracted['clarification'], $bundle, 'parameters_unresolved'),
                'failureCode' => 'parameters_unresolved',
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
            ];
        }

        if (AgentCapabilityCatalog::isRuntimeRegistered((string) $route->capability)
            && $this->operationHandlers?->canDispatch((string) $route->capability) !== true) {
            $bundle = new RetrievalBundle($scope, [], ['local_tool_router_unsupported']);
            $trace['handler'] = 'missing';

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->safeResponse(
                    $extracted['language'] === 'vi'
                        ? 'Agent đã hiểu yêu cầu nhưng chức năng này hiện chưa được hỗ trợ.'
                        : 'The request was understood, but this function is not supported yet.',
                    $bundle,
                    'registered_handler_missing',
                ),
                'confirmationProposal' => null,
                'failureCode' => 'local_tool_router_unsupported',
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'executionTrace' => $trace,
                'gscContinuation' => null,
            ];
        }

        if ($this->operationHandlers?->canDispatch((string) $route->capability) === true
            && ! $this->readOnlyBoundary()->allowsNaturalLanguageDispatch((string) $route->capability)) {
            // Structural read-only boundary: independent of routing accuracy and of which handlers are registered.
            $bundle = new RetrievalBundle($scope, [], ['read_only_boundary']);
            $trace['read_only_boundary'] = $this->readOnlyBoundary()->decision((string) $route->capability);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $this->safeResponse(
                    $extracted['language'] === 'vi'
                        ? 'Agent chỉ đọc và phân tích dữ liệu. Chưa có thay đổi nào được áp dụng; thao tác thay đổi dữ liệu không được thực hiện từ câu hỏi.'
                        : 'The Agent only reads and analyses data. No changes have been applied; changes are never made from a question.',
                    $bundle,
                    'read_only_boundary',
                ),
                'confirmationProposal' => null,
                'failureCode' => 'read_only_boundary',
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'executionTrace' => $trace,
                'gscContinuation' => null,
            ];
        }

        if ($this->operationHandlers?->canDispatch((string) $route->capability) === true
            && ! AgentCapabilityCatalog::requiresConfirmation((string) $route->capability)) {
            $response = $this->operationHandlers->dispatch((string) $route->capability, [
                'user_id' => $userId,
                'scope' => $scope,
                'message' => $message,
                'history' => $history,
                'parameters' => $extracted['parameters'],
                'route' => $route,
            ]);
            if (! $response instanceof AgentResponse) {
                throw new \UnexpectedValueException('Registered Agent handlers must return an AgentResponse.');
            }
            $trace['tools'] = ['registered:'.(string) $route->capability];
            $bundle = new RetrievalBundle($scope, [], []);

            return [
                'routing' => $routingInput,
                'answer' => $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, 'text', $extracted['language']),
                'bundle' => $bundle,
                'response' => $response,
                'confirmationProposal' => null,
                'failureCode' => null,
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'executionTrace' => $trace,
                'gscContinuation' => null,
            ];
        }

        $processed = $this->processDecisionAndRetrieve(
            $scope,
            $message,
            $history,
            $this->localDecisionJson($route, $message, $extracted),
            $userId,
        );
        if ($processed['error'] !== null || $processed['decision'] === null) {
            $bundle = $processed['bundle'] ?? new RetrievalBundle($scope, [], ['routing_decision_invalid']);

            return [
                'routing' => $routingInput,
                'answer' => $processed['answerInput'],
                'bundle' => $bundle,
                'response' => $this->safeResponse(
                    'The local tool router did not produce an executable capability, so no tool was executed.',
                    $bundle,
                    'routing_decision_invalid',
                ),
                'failureCode' => 'routing_decision_invalid',
                'decisionDiagnostics' => $diagnostics ? ['status' => 'rejected', 'router' => 'local'] : null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
            ];
        }

        if ($processed['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
            $trace['parameters'] = $processed['confirmationProposal']->parameters;
            $trace['capabilities'] = $processed['confirmationProposal']->capabilities;

            return [
                'routing' => $routingInput,
                'answer' => null,
                'bundle' => null,
                'response' => null,
                'confirmationProposal' => $processed['confirmationProposal'],
                'failureCode' => null,
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'executionTrace' => $trace,
                'gscContinuation' => null,
            ];
        }

        if (($processed['gscGate'] ?? false) === true) {
            $trace['capabilities'] = $processed['decision']?->capabilities ?? $trace['capabilities'];
            $trace['tools'] = $processed['bundle'] instanceof RetrievalBundle
                ? array_map(static fn (RetrievalSource $source): string => $source->name, $processed['bundle']->sources)
                : [];

            return [
                'routing' => $routingInput,
                'answer' => null,
                'bundle' => $processed['bundle'],
                'response' => $processed['response'],
                'confirmationProposal' => null,
                'failureCode' => null,
                'decisionDiagnostics' => $diagnostics ? $trace : null,
                'executionTrace' => $trace,
                'gscContinuation' => is_array($processed['gscContinuation'] ?? null) ? $processed['gscContinuation'] : null,
            ];
        }

        $bundle = $processed['bundle'] instanceof RetrievalBundle
            ? $this->withTopicGroupSource($processed['bundle'], $message, (string) $route->capability)
            : $processed['bundle'];
        $response = $processed['response'];
        $answer = $processed['answerInput'];
        $language = $processed['decision']?->responseLanguage ?? $extracted['language'];

        $isComposite = $this->isImprovementComposite($route, $message, $bundle);
        if ($isComposite && $bundle instanceof RetrievalBundle) {
            $answer = $this->inputs->buildTopicSuggestionsInput($scope, $bundle, $language);
            $trace['prompt_hook'] = 'agent.topic_suggestions.generate@0.1.0';
            $trace['operation'] = 'seo_audit.site_improve_composite';
        }

        if ($response === null && $bundle instanceof RetrievalBundle && ! $route->answerModelRequired) {
            $response = $this->factual->compose($bundle, $message, $language);
            if ($response === null && $route->capability === 'keywords.inventory') {
                $text = $language === 'vi'
                    ? 'Không thể đọc kho từ khóa được quản lý cho website này từ nguồn dữ liệu hiện có.'
                    : 'The managed keyword inventory could not be read from the available data source.';
                $response = $this->safeResponse($text, $bundle, 'keyword_inventory_unavailable');
            }
            if ($response === null) {
                $unresolved = $this->factual->unresolvedRequirements($bundle, $message);
                $template = $processed['decision']?->responseTemplate ?? 'text';
                $answer = $this->inputs->buildAnswerInput($scope, $message, $history, $bundle, $template, $language, $unresolved);
                $trace['synthesis'] = true;
                $trace['unresolved'] = $unresolved;
                $preparedTemplate = $template;
                $preparedLanguage = $language;
            }
        }
        $trace['capabilities'] = $processed['decision']?->capabilities ?? [(string) $route->capability];
        $trace['parameters'] = $processed['decision']?->parameters ?? $extracted['parameters'];
        $trace['tools'] = $bundle instanceof RetrievalBundle
            ? array_map(static fn (RetrievalSource $source): string => $source->name, $bundle->sources)
            : [];

        return [
            'routing' => $routingInput,
            'answer' => $answer,
            'bundle' => $bundle,
            'response' => $response,
            'failureCode' => $bundle instanceof RetrievalBundle ? $this->failureCodeFromBundle($bundle) : null,
            'decisionDiagnostics' => $diagnostics ? $trace : null,
            'confirmationProposal' => null,
            'executionTrace' => $trace,
            'responseTemplate' => $preparedTemplate ?? ($processed['decision']?->responseTemplate ?? 'text'),
            'responseLanguage' => $preparedLanguage ?? $language,
        ];
    }

    private function withTopicGroupSource(RetrievalBundle $bundle, string $message, string $capability): RetrievalBundle
    {
        if (! in_array($capability, ['keywords.relationship', 'articles.inventory'], true)) {
            return $bundle;
        }
        if ($bundle->scope->siteId === null || ! function_exists('app') || ! app()->bound(TopicGroupArticleSource::class)) {
            return $bundle;
        }
        $source = app()->make(TopicGroupArticleSource::class);
        if (! $source instanceof TopicGroupArticleSource) {
            return $bundle;
        }
        $data = $source->retrieve((int) $bundle->scope->siteId, $message);

        return new RetrievalBundle(
            $bundle->scope,
            [...$bundle->sources, new RetrievalSource('topic_groups', (string) ($data['status'] ?? 'ok'), 'topic-group-retrieval', $data)],
            $bundle->warnings,
        );
    }

    /**
     * @param  array{parameters: array<string, int|string>, clarification: ?string, language: string}  $extracted
     */
    private function localDecisionJson(LocalToolRoute $route, string $message, array $extracted): string
    {
        $key = (string) $route->capability;
        $listCapabilities = [
            'seo_audit.worst_articles',
            'articles.inventory',
            'keywords.inventory',
            'keywords.landscape',
            'keywords.relationship',
            'links.internal',
            'links.external',
            'gsc.performance',
            'content_projects.read',
        ];

        $capabilities = array_values(array_unique([$key, ...$route->secondaryCapabilities]));

        $template = 'text';
        if ($route->intentFamily === 'IMPROVE' || $key === 'seo_audit.site_improve_composite' || $key === 'seo_audit.site_improve') {
            $template = 'report';
        } elseif (in_array($key, $listCapabilities, true)) {
            $template = 'table';
        }

        return json_encode([
            'is_in_scope' => true,
            'intent' => mb_substr(trim($message), 0, 180),
            'primary_capability' => $key,
            'capabilities' => $capabilities,
            'parameters' => $extracted['parameters'],
            'requires_parameter_extraction' => false,
            'requires_user_confirmation' => AgentCapabilityCatalog::requiresConfirmation($key),
            'response_template' => $template,
            'response_language' => $extracted['language'],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, int|string>  $parameters
     * @param  list<string>  $tools
     * @return array<string, mixed>
     */
    public function recoverRejectedAnswer(string $raw, RetrievalBundle $bundle, string $message, string $language): AgentResponse
    {
        return $this->recoverParsedAnswer($raw, $bundle, $message, $language, false)['response'];
    }

    public function verifiedFallback(RetrievalBundle $bundle, string $message, string $language): AgentResponse
    {
        $facts = $this->factual->verifiedFacts($bundle, $language, $message);
        $isImprovement = $this->factual->isImprovementAnalysis($message);
        $analysis = $this->factual->unresolvedRequirements($bundle, $message) !== [] || $isImprovement;
        if ($facts instanceof AgentResponse) {
            $notice = $isImprovement
                ? ($language === 'vi'
                    ? 'Đề xuất cải thiện của mô hình không được xác minh. Dưới đây chỉ là tóm tắt dữ liệu kiểm toán SEO đã truy xuất.'
                    : 'The model improvement recommendations could not be verified. Only a summary of retrieved SEO audit data is shown.')
                : ($analysis
                    ? ($language === 'vi'
                        ? 'Phân tích của mô hình không được xác minh. Bên dưới chỉ là dữ liệu đã truy xuất.'
                        : 'The model analysis could not be verified. Only retrieved facts are shown.')
                    : ($language === 'vi'
                        ? 'Đã dùng dữ liệu đã truy xuất. Kết quả mô hình không được chấp nhận.'
                        : 'The answer could not be verified against the retrieved evidence, so measured values were omitted.'));
            $blocks = array_merge(
                [['type' => 'warning', 'text' => $notice]],
                $facts->blocks,
            );

            return new AgentResponse($notice, $blocks, $facts->actions, $facts->sources);
        }

        $notice = $language === 'vi'
            ? 'Không có dữ liệu đã xác minh để trả lời, và kết quả mô hình không dùng được.'
            : 'The answer could not be verified against the retrieved evidence, so measured values were omitted.';

        return $this->safeResponse($notice, $bundle, 'answer_unverified');
    }

    /**
     * @return array{response: AgentResponse, diagnostics: ?array}
     */
    private function recoverParsedAnswer(string $raw, RetrievalBundle $bundle, string $message, string $language, bool $diagnostics): array
    {
        try {
            $parsed = $this->responses->parse($raw, $bundle);
        } catch (AgentResponseRejected $error) {
            return [
                'response' => $this->verifiedFallback($bundle, $message, $language),
                'diagnostics' => $diagnostics ? $this->answerDiagnostics($raw, $error) : null,
            ];
        }

        $rejections = $this->responses->lastRejections();
        if ($rejections === []) {
            return ['response' => $this->enrichCompositeResponse($parsed, $bundle, $message, $language), 'diagnostics' => null];
        }

        $evidence = EvidenceNumberIndex::fromBundle($bundle);
        $kept = [];
        foreach ($parsed->blocks as $block) {
            $type = (string) ($block['type'] ?? '');
            if (! in_array($type, ['markdown', 'warning'], true)) {
                continue;
            }
            if ($this->textHasUnsupportedNumber((string) ($block['text'] ?? ''), $evidence)) {
                continue;
            }
            $kept[] = $block;
        }
        $facts = $this->factual->verifiedFacts($bundle, $language, $message);
        $notice = $this->factual->isImprovementAnalysis($message)
            ? ($language === 'vi'
                ? 'Đề xuất cải thiện của mô hình không được xác minh. Dưới đây chỉ là tóm tắt dữ liệu kiểm toán SEO đã truy xuất.'
                : 'The model improvement recommendations could not be verified. Only a summary of retrieved SEO audit data is shown.')
            : ($language === 'vi'
                ? 'Câu trả lời không thể xác minh với dữ liệu đã truy xuất, nên các giá trị đo lường đã bị lược bỏ.'
                : 'The answer could not be verified against the retrieved evidence, so measured values were omitted.');
        $blocks = array_merge([['type' => 'warning', 'text' => $notice]], $kept);
        if ($facts instanceof AgentResponse) {
            foreach ($facts->blocks as $block) {
                if (($block['type'] ?? '') === 'table') {
                    $blocks[] = $block;
                }
            }
        }
        $messageText = $notice;
        if (! $this->textHasUnsupportedNumber($parsed->message, $evidence) && $kept !== []) {
            $messageText = $parsed->message;
        }

        return [
            'response' => new AgentResponse($messageText, $blocks, [], $parsed->sources),
            'diagnostics' => $diagnostics ? [
                'status' => 'rejected',
                'parser_error' => $rejections[0],
                'rejections' => $rejections,
                'raw_completion' => (new SecretRedactor())->redact($raw),
            ] : null,
        ];
    }

    private function enrichCompositeResponse(AgentResponse $parsed, RetrievalBundle $bundle, string $message, string $language): AgentResponse
    {
        if (! $this->factual->isImprovementAnalysis($message) || $this->factual->isExplicitDraftRequest($message)) {
            return $parsed;
        }

        $auditSummary = $this->factual->auditImprovementSummary($bundle, $language);
        if ($auditSummary === null) {
            return $parsed;
        }

        // Section A: Articles needing improvement (from deterministic audit summary)
        $sectionABlocks = $auditSummary->blocks;

        // Section B: Suggestions / Ideation from Answer Model
        $sectionBHeader = $language === 'vi'
            ? '### B. Bài viết mới nên bổ sung'
            : '### B. Recommended New Content';

        $sectionBBlocks = [];
        $hasSectionBHeader = false;
        foreach ($parsed->blocks as $block) {
            $text = (string) ($block['text'] ?? '');
            if (str_contains($text, '### B.') || str_contains($text, '## B.')) {
                $hasSectionBHeader = true;
                break;
            }
        }
        if (! $hasSectionBHeader) {
            $sectionBBlocks[] = ['type' => 'markdown', 'text' => $sectionBHeader];
        }
        foreach ($parsed->blocks as $block) {
            $sectionBBlocks[] = $block;
        }

        $combinedBlocks = array_merge($sectionABlocks, $sectionBBlocks);

        return new AgentResponse(
            $parsed->message,
            $combinedBlocks,
            $parsed->actions,
            $parsed->sources,
        );
    }

    private function textHasUnsupportedNumber(string $text, EvidenceNumberIndex $evidence): bool
    {
        if (preg_match_all('/(?<![\w.])\d+(?:\.\d+)?(?![\w.])/', $text, $matches) < 1) {
            return false;
        }
        foreach ($matches[0] as $raw) {
            $value = str_contains($raw, '.') ? (float) $raw : (int) $raw;
            if (! $evidence->contains($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $capabilities
     * @return array<string, mixed>
     */
    private function toolExecutor(): AgentConfirmedToolExecutor
    {
        return $this->confirmedTools ?? new AgentConfirmedToolExecutor(
            $this->retrieval,
            app(SeoAuditAgentReadService::class),
        );
    }

    /**
     * Fresh GSC is blocked only when Google is not connected or not authorized.
     * Missing rows for a period stay a normal retrieval result.
     *
     * @return array{response: AgentResponse, pending: array<string, mixed>|null}|null
     */
    private function gscContinuation(RetrievalBundle $bundle, AgentToolConfirmationProposal $proposal): ?array
    {
        if (! in_array('gsc.performance', $proposal->toolCapabilities, true)) {
            return null;
        }
        $blocked = false;
        foreach ($bundle->sources as $source) {
            if ($source->name !== 'gsc') {
                continue;
            }
            $reason = (string) ($source->reason ?: ($source->data['reason'] ?? ''));
            if (in_array($reason, ['no_gsc_property', 'unauthorized', 'http_401', 'http_403'], true)) {
                $blocked = true;
            }
        }
        if (! $blocked || $bundle->scope->siteId === null) {
            return null;
        }

        $requested = is_string($proposal->parameters['period'] ?? null) ? $proposal->parameters['period'] : null;
        $latest = $this->gscPeriods()->latestSyncedPeriod((int) $bundle->scope->siteId);
        $language = $proposal->responseLanguage === 'vi' ? 'vi' : 'en';
        if (! is_string($latest) || $latest === '') {
            $message = $language === 'vi'
                ? 'Google chưa được kết nối hoặc chưa được ủy quyền cho site này, và không có dữ liệu GSC đã đồng bộ.'
                : 'Google is not connected or authorized for this site, and there is no synchronized GSC data.';

            return [
                'response' => new AgentResponse($message, [['type' => 'markdown', 'text' => $message]], [], array_map(
                    static fn (RetrievalSource $source): array => $source->toArray(),
                    $bundle->sources,
                )),
                'pending' => null,
            ];
        }

        $requestedLabel = $requested ?? ($language === 'vi' ? 'kỳ hiện tại' : 'the current period');
        $message = $language === 'vi'
            ? 'Google chưa được kết nối hoặc chưa được ủy quyền. Kỳ đã yêu cầu: '.$requestedLabel.'. Dữ liệu đã đồng bộ gần nhất là '.$latest.'.'
            : 'Google is not connected or authorized. Requested period: '.$requestedLabel.'. The latest synchronized period is '.$latest.'.';
        if ($requested !== null && $requested !== $latest) {
            $message .= $language === 'vi'
                ? ' Kỳ đồng bộ khác kỳ đã yêu cầu.'
                : ' The synchronized period differs from the requested period.';
        }
        $href = $this->googleConnectHref((int) $bundle->scope->siteId);

        return [
            'response' => new AgentResponse($message, [['type' => 'markdown', 'text' => $message]], [
                ['type' => 'gsc_continuation', 'action' => 'connect', 'label' => $language === 'vi' ? 'Kết nối Google' : 'Connect Google', 'href' => $href],
                ['type' => 'gsc_continuation', 'action' => 'cached', 'label' => $language === 'vi' ? 'Dùng dữ liệu đã đồng bộ' : 'Use synchronized data'],
            ], array_map(static fn (RetrievalSource $source): array => $source->toArray(), $bundle->sources)),
            'pending' => [
                'proposal' => $proposal->toArray(),
                'requested_period' => $requested,
                'cached_period' => $latest,
            ],
        ];
    }

    private function gscPeriods(): GscContextSource
    {
        if ($this->gscContext instanceof GscContextSource) {
            return $this->gscContext;
        }

        return app(GscContextSource::class);
    }

    private function googleConnectHref(int $siteId): ?string
    {
        try {
            if (! function_exists('app') || ! app()->bound(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class)) {
                return null;
            }
            $connections = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class);
            $connection = $connections->resolveForSite($siteId, null);
            if ($connection === null) {
                return null;
            }

            return \Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource::gscEditUrl((int) $connection->id);
        } catch (\Throwable) {
            return null;
        }
    }

    private function executionFromBundle(RetrievalBundle $bundle, array $capabilities): array
    {
        return [
            'capabilities' => array_values($capabilities),
            'tools' => array_map(static fn (RetrievalSource $source): string => $source->name, $bundle->sources),
            'external_model_calls' => 0,
            'external_model' => null,
            'synthesis' => false,
        ];
    }

    private function executionTrace(LocalToolRoute $route, array $parameters, array $tools): array
    {
        $routingReview = $this->routingReviewSnapshot($route);

        return [
            'router' => $route->evidenceKind,
            'outcome' => $route->outcome,
            'module' => $route->module,
            'operation' => $route->diagnostics['operation'] ?? null,
            'family' => $route->intentFamily,
            'service_id' => $route->diagnostics['service_id'] ?? null,
            'routing_version' => $route->diagnostics['routing_version'] ?? null,
            'answer_model_required' => $route->answerModelRequired,
            'capabilities' => $route->capability !== null ? [$route->capability] : [],
            'parameters' => $parameters,
            'tools' => $tools,
            'synthesis' => $route->answerModelRequired,
            'external_model' => null,
            'external_model_calls' => 0,
            'candidates' => $route->diagnostics['global']['candidates'] ?? [],
            'routing_group_id' => $this->selectedGroupId(
                $route->diagnostics['internal']['candidates'] ?? [],
                $route->diagnostics['operation'] ?? null,
            ),
            'routing_review' => $routingReview,
            'jev_scores' => [
                'global' => $this->selectedSemanticScore(
                    $route->diagnostics['global']['candidates'] ?? [],
                    $route->module,
                ),
                'internal' => $this->selectedSemanticScore(
                    $route->diagnostics['internal']['candidates'] ?? [],
                    $route->diagnostics['operation'] ?? null,
                ),
            ],
        ];
    }

    /** @return array{selected_candidate_id: string|null, candidates: list<array{id: string, question: string, selected: bool, considered_only: bool}>} */
    private function routingReviewSnapshot(LocalToolRoute $route): array
    {
        $selectedOperation = is_string($route->diagnostics['operation'] ?? null)
            ? $route->diagnostics['operation']
            : null;
        $selectedCandidateId = null;
        $candidates = [];
        $seen = [];

        foreach ((array) ($route->diagnostics['internal']['candidates'] ?? []) as $candidate) {
            if (! is_array($candidate)) continue;
            $operation = trim((string) ($candidate['operation'] ?? $candidate['ref'] ?? ''));
            $group = trim((string) ($candidate['group_id'] ?? ''));
            $question = trim((string) ($candidate['example'] ?? ''));
            if ($operation === '' || $group === '' || $question === '') continue;
            $id = 'operation:'.$operation.'|group:'.$group;
            if (isset($seen[$id]) || isset($seen['question:'.$question])) continue;
            $selected = $route->outcome === 'confident'
                && $route->catalogAuthorized
                && $operation === $selectedOperation;
            if ($selected) $selectedCandidateId = $id;
            $seen[$id] = $seen['question:'.$question] = true;
            $candidates[] = [
                'id' => $id,
                'question' => $question,
                'selected' => $selected,
                'considered_only' => ! $selected,
            ];
        }

        foreach ((array) ($route->diagnostics['global']['candidates'] ?? []) as $candidate) {
            if (count($candidates) >= 3 || ! is_array($candidate)) continue;
            $module = trim((string) ($candidate['ref'] ?? ''));
            $group = trim((string) ($candidate['group_id'] ?? ''));
            $question = trim((string) ($candidate['example'] ?? ''));
            if ($module === '' || $group === '' || $question === '') continue;
            if ($route->module !== null && $module === $route->module) continue;
            $id = 'module:'.$module.'|group:'.$group;
            if (isset($seen[$id]) || isset($seen['question:'.$question])) continue;
            $seen[$id] = $seen['question:'.$question] = true;
            $candidates[] = [
                'id' => $id,
                'question' => $question,
                'selected' => false,
                'considered_only' => true,
            ];
        }

        usort($candidates, static fn (array $left, array $right): int => ($right['selected'] <=> $left['selected']));

        return [
            'selected_candidate_id' => $selectedCandidateId,
            'candidates' => array_slice($candidates, 0, 3),
        ];
    }

    /** @param mixed $candidates */
    private function selectedGroupId(mixed $candidates, mixed $selectedRef): ?string
    {
        foreach (is_array($candidates) ? $candidates : [] as $candidate) {
            if (is_array($candidate)
                && ($candidate['operation'] ?? $candidate['ref'] ?? null) === $selectedRef
                && is_string($candidate['group_id'] ?? null)) {
                return $candidate['group_id'];
            }
        }

        return null;
    }

    /** @param mixed $candidates */
    private function selectedSemanticScore(mixed $candidates, mixed $selectedRef): ?float
    {
        if (! is_array($candidates) || ! is_string($selectedRef) || $selectedRef === '') {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (! is_array($candidate) || ($candidate['ref'] ?? null) !== $selectedRef) {
                continue;
            }
            $score = $candidate['semantic_relevance'] ?? $candidate['semantic_score'] ?? $candidate['internal_semantic_score'] ?? $candidate['score'] ?? null;
            if (! is_numeric($score)) {
                return null;
            }
            $value = (float) $score;

            return is_finite($value) && $value >= 0 && $value <= 1 ? $value : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $prepared
     */
    private function progressFromPrepared(array $prepared): AgentTurnProgress
    {
        if ($prepared['confirmationProposal'] instanceof AgentToolConfirmationProposal) {
            return AgentTurnProgress::confirmationRequired($prepared['confirmationProposal']);
        }

        $trace = $prepared['executionTrace'] ?? null;
        if ($prepared['response'] instanceof AgentResponse) {
            return AgentTurnProgress::completed(new AgentTurnResult(
                $prepared['response'],
                $prepared['routing'],
                $prepared['answer'],
                false,
                $prepared['failureCode'] ?? null,
                executionTrace: is_array($trace) ? $trace : null,
            ));
        }

        $answer = $prepared['answer'];
        $bundle = $prepared['bundle'];
        if (! $answer instanceof PreparedModelInput || ! $bundle instanceof RetrievalBundle) {
            throw new InvalidArgumentException('Local routing did not produce an answer or a result.');
        }

        return AgentTurnProgress::paused(new InterceptedModelCall('answer', $answer, [
            'routing_input' => ['stage' => $prepared['routing']->stage, 'messages' => $prepared['routing']->messages],
            'bundle' => $bundle->toArray(),
            'selected_response_template' => (string) ($prepared['responseTemplate'] ?? 'text'),
            'selected_response_language' => (string) ($prepared['responseLanguage'] ?? 'en'),
            'execution' => $trace,
            'operation' => is_array($trace) ? ($trace['operation'] ?? null) : null,
            'is_composite_improvement' => is_array($trace) && (($trace['operation'] ?? null) === 'seo_audit.site_improve_composite'),
        ]));
    }

    private function assumedAnswerLabel(int $userId, ?AiRoutingPolicy $routingPolicy = null): ?string
    {
        if ($userId <= 0 || ! function_exists('app') || ! app()->bound(AssumedModelResolver::class)) {
            return null;
        }
        $resolver = app()->make(AssumedModelResolver::class);
        if (! $resolver instanceof AssumedModelResolver) {
            return null;
        }
        $model = $resolver->resolveAnswerModel($userId, $routingPolicy);

        return $model->model ?? $model->displayName;
    }

    private function failureCodeFromBundle(RetrievalBundle $bundle): ?string
    {
        foreach ($bundle->sources as $source) {
            if ($source->status !== 'ok' && $source->reason !== null && $source->reason !== '') {
                return $source->reason;
            }
        }

        foreach ($bundle->warnings as $warning) {
            if (is_string($warning) && $warning !== '') {
                return $warning;
            }
        }

        return null;
    }

    /** @return array{status: string, parser_error: string, raw_completion: string} */
    private function answerDiagnostics(string $raw, AgentResponseRejected $error): array
    {
        return [
            'status' => 'rejected',
            'parser_error' => $error->getMessage(),
            'raw_completion' => (new SecretRedactor())->redact($raw),
        ];
    }

    private function decisionFailureMessage(?string $code): string
    {
        if ($code === 'decision_models_not_configured') {
            return 'No Decision Model is enabled in AI Settings, so this turn did not fetch SEO data.';
        }

        return 'The Decision Model did not complete, so this turn did not fetch SEO data.';
    }

    private function safeResponse(string $message, RetrievalBundle $bundle, ?string $warning = null): AgentResponse
    {
        $blocks = [['type' => 'markdown', 'text' => $message]];
        if ($warning !== null) {
            $blocks[] = ['type' => 'warning', 'text' => $warning];
        }

        return new AgentResponse(
            $message,
            $blocks,
            [],
            array_map(static fn ($source) => $source->toArray(), $bundle->sources),
        );
    }

    private function outOfScopeResponse(string $responseLanguage): AgentResponse
    {
        $message = $responseLanguage === 'vi'
            ? 'Yêu cầu này nằm ngoài phạm vi Agent SEO nội bộ. Hãy hỏi về website, nội dung, keyword, GSC, SEO Audit, Content Projects hoặc Industry Context.'
            : 'This request is outside the internal SEO Agent scope. Ask about websites, content, keywords, GSC, SEO Audit, Content Projects, or Industry Context.';

        return new AgentResponse($message, [['type' => 'markdown', 'text' => $message]], [], []);
    }

    private function legacyResponseLanguage(): string
    {
        $locale = function_exists('app') ? strtolower((string) app()->getLocale()) : 'en';

        return in_array($locale, ['vi', 'en'], true) ? $locale : 'en';
    }
}

