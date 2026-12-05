<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Runtime;

use Omnichannel\Addons\AgentRuntime\Catalog\Skill\ReadOnlyExecutionBoundary;
use InvalidArgumentException;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Response\FactualAgentResponseComposer;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\TopicGroupArticleSource;
use Omnichannel\Addons\Seo\Services\GscContext\GscContextSource;
use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\SeoAuditAgentReadService;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Routing\DeterministicToolParameters;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Routing\UncertainScopeInterpretation;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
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

/**
 * Routing then retrieval then answer. Copy uses the same PreparedModelInput
 * objects and does not call the answer model.
 */
class AgentTurnCoordinator
{
    public function __construct(
        private readonly AgentModelInputBuilder $inputs,
        private readonly RetrievalDecisionParser $decisionParser,
        private readonly RetrievalExecutor $retrieval,
        private readonly ?LocalAgentToolRouter $localToolRouter = null,
        private readonly DeterministicToolParameters $parameters = new DeterministicToolParameters(),
        private readonly FactualAgentResponseComposer $factual = new FactualAgentResponseComposer(),
        private readonly ?AgentConfirmedToolExecutor $confirmedTools = null,
        private readonly ?GscContextSource $gscContext = null,
        private readonly ?AgentOperationHandlerRegistry $operationHandlers = null,
        private readonly ?StructuredRagTurnAdapter $structuredRag = null,
        private readonly ?ReadOnlyExecutionBoundary $readOnlyBoundary = null,
    ) {}

    /** Local route chosen by the latest prepare() of this turn; read by the Read Mode safety net only. */
    private ?LocalToolRoute $lastLocalRoute = null;

    /**
     * One deterministic turn: Routing -> Skill -> Data. No decision model, no answer model, no persistence.
     * The response carries structured data (typed payload / sources) for the client Output Layer and native
     * provider, which do the reasoning and presentation. Used by tests and internal callers; MCP uses
     * prepareWithoutModel().
     *
     * @param  list<array{role: string, content: string}>  $history
     */
    public function prepareTurn(int $userId, AgentProjectScope $scope, string $message, array $history = [], bool $diagnostics = false): AgentTurnResult
    {
        $this->lastLocalRoute = null;
        $mode = $this->structuredRag?->mode($scope) ?? 'off';
        if ($mode !== 'on') {
            return $this->withReadModeNotice($this->deterministicTurn($userId, $scope, $message, $history, $diagnostics), $message);
        }

        $gate = $this->structuredRagGate($scope, $message, $history);
        $routeOverride = $gate['resolved'] ? ['route' => $gate['route']] : null;
        $structuredPrepared = null;
        $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => $gate['reason']];
        if ($gate['eligible']) {
            $attempt = $this->structuredRag->prepareTurn($scope, $message, $history, $this->buildRoutingInput($scope, $message, $history));
            $structuredPrepared = $attempt['prepared'];
            $structuredTrace = $attempt['trace'];
            if ($structuredPrepared !== null && $this->isImprovementComposite(null, $message, $structuredPrepared['bundle'] ?? null)) {
                $structuredPrepared = null;
                $structuredTrace = ['mode' => 'on', 'engine' => 'v1', 'fallback_reason' => 'improvement_composite_v1'];
            }
        }

        $result = $this->deterministicTurn($userId, $scope, $message, $history, $diagnostics, $structuredPrepared, $routeOverride);
        if ($structuredPrepared === null && is_array($result->executionTrace)) {
            $result->executionTrace['structured_rag'] = $structuredTrace;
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

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  array<string, mixed>|null  $structuredPrepared  prepared turn from StructuredRagTurnAdapter (mode on)
     * @param  array{route: ?LocalToolRoute}|null  $routeOverride  local route already resolved by the gate
     */
    private function deterministicTurn(
        int $userId,
        AgentProjectScope $scope,
        string $message,
        array $history,
        bool $diagnostics = false,
        ?array $structuredPrepared = null,
        ?array $routeOverride = null,
    ): AgentTurnResult {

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
            }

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

            return new AgentTurnResult(
                null,
                $prepared['routing'],
                null,
                false,
                confirmationProposal: $prepared['confirmationProposal'],
                executionTrace: $prepared['executionTrace'] ?? null,
            );
        }

        // Evidence without a deterministic response: return the data itself. The client presents it or a
        // native provider reasons over it; the server writes no answer text.
        $trace = $prepared['executionTrace'] ?? [];
        if (is_array($trace)) {
            $trace['synthesis'] = false;
            $trace['external_model_calls'] = 0;
            $trace['internal_only'] = true;
        }
        $bundle = $prepared['bundle'] ?? null;
        $sources = $bundle instanceof RetrievalBundle ? array_map(static fn ($source) => $source->toArray(), $bundle->sources) : [];

        return new AgentTurnResult(
            new AgentResponse('', [], [], $sources),
            $prepared['routing'],
            $prepared['answer'],
            false,
            $prepared['failureCode'] ?? null,
            executionTrace: $trace,
        );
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

        // No local route: the server does not ask a decision model (retired). The client asks the user to rephrase.
        $bundle = new RetrievalBundle($scope, [], ['router_unavailable']);

        return [
            'routing' => $routingInput,
            'answer' => null,
            'bundle' => $bundle,
            'response' => $this->safeResponse('No matching SEO-OPS data route for this request.', $bundle, 'router_unavailable'),
            'failureCode' => 'router_unavailable',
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

