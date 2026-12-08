<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\ExternalAgent;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use App\Api\ExternalAgent\Contracts\ExternalAgentIntentRouteProvider;
use App\Api\ExternalAgent\Contracts\ExternalAgentSeoAnalysisProvider;
use App\Api\ExternalAgent\ExternalAgentContext;
use App\Core\Sites\SiteAccess;
use App\Models\Site;
use InvalidArgumentException;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecision;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Response\AgentPublicPayloadSanitizer;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority;
use Omnichannel\Addons\AgentRuntime\Routing\ImplicitSkillMap;
use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Omnichannel\Addons\AgentRuntime\StructuredRag\DatasetPackageWriter;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use RuntimeException;
use Omnichannel\Addons\WordPress\Services\SitePrimaryLanguageService;

/**
 * External Agent SEO Analysis tools over the same retrieval stack as the Internal Agent:
 * SEO Access resources (RetrievalExecutor), EvidenceContextBuilder budgets, StructuredRagPipeline and
 * DatasetPackageWriter. Read-only; never calls a Decision/Answer model; site scope = connection ∩ account.
 */
final class ExternalAgentSeoAnalysisService implements ExternalAgentSeoAnalysisProvider, ExternalAgentIntentRouteProvider
{
    /** resource => [capability, entity type for `query`] */
    private const RESOURCES = [
        'site' => ['site.knowledge', null],
        'articles' => ['articles.inventory', 'article'],
        'keyword_inventory' => ['keywords.inventory', 'keyword'],
        'keywords' => ['keywords.landscape', null],
        'topics' => ['keywords.relationship', 'topic'],
        'internal_links' => ['links.internal', null],
        'external_links' => ['links.external', null],
        'content_projects' => ['content_projects.read', null],
    ];

    private const MAX_LIMIT = 100;

    /** Records one list page can deliver inside the shared evidence budget (EvidenceContextBuilder). */
    public const LIST_DELIVERY_LIMIT = 25;

    /** List resources and their continuation style. */
    private const PAGINATED = ['articles' => 'offset', 'topics' => 'page', 'keywords' => 'page', 'keyword_inventory' => 'page'];

    public function __construct(
        private readonly SiteAccess $siteAccess,
        private readonly RetrievalExecutor $retrieval,
        private readonly EvidenceContextBuilder $context,
        private readonly StructuredRagPipeline $pipeline,
        private readonly DatasetPackageWriter $datasets,
        private readonly CatalogToolRouteAuthority $authority = new CatalogToolRouteAuthority(),
        private readonly ?AgentTurnCoordinator $coordinator = null,
    ) {}

    /** Router outcomes the Internal Agent answers itself, without the Answer model. */
    private const ROUTING_ONLY_FAILURES = ['uncertain_interpretation', 'out_of_scope', 'parameters_unresolved', 'global_access_unsupported'];

    /**
     * R-1 Unified Semantic Skill Routing: Routing -> Implicit Skill -> Context for one site turn, through the
     * Internal Agent's own path (AgentTurnCoordinator::prepareWithoutModel). One routing pass, one context
     * retrieval; never a model call, never a confirmation-gated tool. Permission = connection scope
     * intersected with the account owner's site access; registered read-only handlers check the owner's role.
     *
     * provider_policy tells the client what may follow:
     * - answer_from_routing: the router already answered (clarify, guidance, out of scope, unsupported,
     *   confirmation on the web); no provider call is needed.
     * - provider_with_context: the provider answers from `context` and should not fetch it again.
     * - provider_without_context: the router was unavailable; the provider may use the MCP tools.
     */
    public function routeIntent(ExternalAgentContext $context, array $arguments): array
    {
        $started = hrtime(true);
        $question = is_string($arguments['question'] ?? null) ? trim($arguments['question']) : '';
        if ($question === '' || mb_strlen($question) > 2000) {
            throw new InvalidArgumentException('question is required (max 2000 characters).');
        }
        $siteId = $this->resolveSite($context, $arguments['site_id'] ?? null);
        $dataLanguage = $this->resolveDataLanguage($siteId, $arguments['data_language'] ?? null);
        $includeEvidence = ($arguments['include_evidence'] ?? true) !== false;
        $language = preg_match('/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu', $question) === 1 ? 'vi' : 'en';

        $history = $this->history($arguments['history'] ?? null);
        $coordinator = $this->coordinator ?? app(AgentTurnCoordinator::class);
        $result = $coordinator->prepareWithoutModel(
            (int) ($context->accountOwnerId() ?? 0),
            AgentProjectScope::site($siteId, $dataLanguage),
            $question,
            $history,
        );
        $route = $result['route'] instanceof LocalToolRoute ? $result['route'] : null;
        $prepared = is_array($result['prepared']) ? $result['prepared'] : null;
        $trace = is_array($prepared['executionTrace'] ?? null) ? $prepared['executionTrace'] : [];
        if ($result['structured_rag'] !== null) {
            $trace['structured_rag'] = $result['structured_rag'];
        }

        $contextOut = $this->routedContext($result['status'], $route, $prepared, $includeEvidence, $language, $question, $history);
        if ($contextOut['policy'] === 'provider_with_context') {
            // V0.4 feedback loop: the routed context carries approved assessments for the records it delivers too.
            $contextOut['context'] += $this->approvedAssessments($siteId, ['keyword', 'topic', 'article'], [
                $contextOut['context']['direct_response'] ?? null,
                $contextOut['context']['evidence'] ?? null,
            ]);
        }
        $readMode = $this->readMode($result, $language);
        if ($readMode !== null && is_string($contextOut['context']['message'] ?? null)
            && ! str_starts_with($contextOut['context']['message'], $readMode['notice'])) {
            // Guidance and web-confirmation texts are plain messages: they open with the notice too (D-39).
            $contextOut['context']['message'] = $readMode['notice']."\n\n".$contextOut['context']['message'];
        }

        return $this->sanitize([
            'site_ref' => 'site:'.$siteId,
            'data_language' => $dataLanguage,
            'routing' => $this->routingSummary($route, $result['status'], $result['mode']),
            'skill' => ImplicitSkillMap::forRoute($route),
            'context' => $contextOut['context'],
            'provider_policy' => $contextOut['policy'],
            'presentation' => $this->presentation($route, $contextOut, $question),
            // Read Mode (D-39): set for change requests on every prepared path, also when the context is evidence only.
            'read_mode' => $readMode,
            'execution_trace' => [
                'router' => $trace['router'] ?? ($route?->evidenceKind === 'deterministic' ? 'business_capability' : 'local'),
                'tools' => array_values(array_filter((array) ($trace['tools'] ?? []), 'is_string')),
                'structured_rag' => $trace['structured_rag'] ?? null,
                'routing_passes' => 1,
                'context_retrievals' => $contextOut['retrievals'],
            ],
            'model_execution' => ['decision_model_called' => false, 'answer_model_called' => false, 'status' => 'not_called_routing_only'],
            'runtime_metrics' => [
                'elapsed_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
                'php_peak_memory_bytes' => memory_get_peak_usage(true),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    /**
     * How the client should present this turn. "render": a plain read whose data answers the question; the
     * client Output Layer shows it without any model. "reason": the question asks for assessment, analysis,
     * comparison or advice, combines several capabilities, or is not a read; a native provider reasons over the
     * data. Routing-only answers (clarification, guidance, out of scope) are "router".
     *
     * @param  array<string, mixed>  $contextOut
     * @return array{mode: string, reason: string}
     */
    private function presentation(?LocalToolRoute $route, array $contextOut, string $question): array
    {
        if ($contextOut['policy'] !== 'provider_with_context') {
            return ['mode' => 'router', 'reason' => 'routing_only'];
        }
        $family = strtoupper((string) ($route?->intentFamily ?? ''));
        if ($family !== '' && $family !== 'READ') {
            return ['mode' => 'reason', 'reason' => 'family_'.strtolower($family)];
        }
        if ($route !== null && array_values(array_filter($route->secondaryCapabilities, 'is_string')) !== []) {
            return ['mode' => 'reason', 'reason' => 'multi_source'];
        }
        $text = mb_strtolower($question);
        if (BusinessCapabilityRegistry::isAnalytical($text)
            || preg_match('/(?<!\p{L})(?:đánh giá|nhận xét|tổng quan|tình hình|chất lượng|hiệu quả|evaluate|assess|review|overview)(?!\p{L})/u', $text) === 1) {
            return ['mode' => 'reason', 'reason' => 'analysis_requested'];
        }

        return ['mode' => 'render', 'reason' => 'plain_read'];
    }

    private function routingSummary(?LocalToolRoute $route, string $status, string $mode): array
    {
        if (! $route instanceof LocalToolRoute) {
            return ['status' => $status, 'outcome' => 'unavailable', 'structured_rag_mode' => $mode];
        }

        return [
            'status' => $status,
            'outcome' => $route->outcome,
            'capability' => $route->capability,
            'secondary_capabilities' => $route->secondaryCapabilities,
            'module' => $route->module,
            'operation' => is_string($route->diagnostics['operation'] ?? null) ? $route->diagnostics['operation'] : null,
            'family' => $route->intentFamily,
            'score' => $route->score,
            'evidence_kind' => $route->evidenceKind,
            'catalog_authorized' => $route->catalogAuthorized,
            'candidates' => array_slice($route->matches, 0, 3),
            'routing_version' => is_string($route->diagnostics['routing_version'] ?? null) ? $route->diagnostics['routing_version'] : null,
            'structured_rag_mode' => $mode,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $prepared
     * @return array{context: array<string, mixed>, policy: string, retrievals: int}
     */
    /**
     * Read Mode signal for the MCP output: the coordinator's (prepared paths), and for confirmation-gated
     * routes, which are changes by definition and are never run from MCP.
     *
     * @param  array<string, mixed>  $result
     * @return array{change_requested: true, changes_applied: false, notice: string}|null
     */
    private function readMode(array $result, string $language): ?array
    {
        if (is_array($result['read_mode'] ?? null) && is_string($result['read_mode']['notice'] ?? null)) {
            return $result['read_mode'];
        }
        if (($result['status'] ?? null) !== 'confirmation_required') {
            return null;
        }

        return [
            'change_requested' => true,
            'changes_applied' => false,
            'notice' => $language === 'vi' ? AgentTurnCoordinator::READ_MODE_NOTICE_VI : AgentTurnCoordinator::READ_MODE_NOTICE_EN,
        ];
    }

    private function routedContext(string $status, ?LocalToolRoute $route, ?array $prepared, bool $includeEvidence, string $language, string $question, array $history): array
    {
        $failure0 = is_string($prepared['failureCode'] ?? null) ? $prepared['failureCode'] : null;
        if ($status === 'router_unavailable' || $status === 'scope_not_site' || $failure0 === 'local_tool_router_unavailable') {
            return ['context' => ['status' => 'router_unavailable', 'language' => $language], 'policy' => 'provider_without_context', 'retrievals' => 0];
        }
        if ($status === 'confirmation_required') {
            $text = $language === 'vi'
                ? 'Yêu cầu này cần xác nhận trước khi chạy. Hãy thực hiện trong SEO-OPS Agent trên web; Desktop không chạy thao tác cần xác nhận.'
                : 'This request needs confirmation before it runs. Use the SEO-OPS Agent on the web; the desktop does not run confirmation-gated actions.';

            return ['context' => ['status' => 'web_confirmation_required', 'language' => $language, 'message' => $text], 'policy' => 'answer_from_routing', 'retrievals' => 0];
        }

        $response = ($prepared['response'] ?? null) instanceof AgentResponse ? $prepared['response'] : null;
        $failure = is_string($prepared['failureCode'] ?? null) ? $prepared['failureCode'] : null;
        $bundle = ($prepared['bundle'] ?? null) instanceof RetrievalBundle ? $prepared['bundle'] : null;
        $hasSources = $bundle !== null && $bundle->sources !== [];

        if ($route instanceof LocalToolRoute && is_string($route->guidance) && $route->guidance !== '') {
            return ['context' => ['status' => 'guidance', 'language' => $language, 'message' => $route->guidance], 'policy' => 'answer_from_routing', 'retrievals' => 0];
        }
        if ($response !== null && $failure !== null && str_starts_with($failure, 'local_tool_router_')
            && $this->isContextualFollowUp($question, $history)) {
            return ['context' => [
                'status' => 'conversation_context',
                'language' => $language,
                'conversation_context' => ['messages' => $history],
                'limitations' => ['No new server retrieval was required; resolve the follow-up from the existing conversation context.'],
            ], 'policy' => 'provider_with_context', 'retrievals' => 0];
        }
        if ($response !== null && $failure !== null && (! $hasSources || in_array($failure, self::ROUTING_ONLY_FAILURES, true) || str_starts_with($failure, 'local_tool_router_'))) {
            $kind = match (true) {
                $failure === 'uncertain_interpretation', $failure === 'local_tool_router_ambiguous', $failure === 'parameters_unresolved' => 'clarification',
                $failure === 'out_of_scope', $failure === 'local_tool_router_none' => 'out_of_scope',
                default => 'not_answerable',
            };

            return ['context' => ['status' => $kind, 'language' => $language, 'failure_code' => $failure, 'direct_response' => $response->toArray()], 'policy' => 'answer_from_routing', 'retrievals' => 0];
        }

        $out = ['status' => $response !== null ? 'direct_response' : ($hasSources ? 'evidence' : 'no_evidence'), 'language' => $language];
        if ($response !== null) {
            // Data, not an answer: the typed payload and raw sources. The client Output Layer or the native
            // provider writes the reply; backend prose and Markdown blocks are not forwarded.
            $out['direct_response'] = array_filter([
                'data' => $response->data !== [] ? $response->data : null,
                'sources' => $response->sources !== [] ? $response->sources : null,
            ], static fn ($v): bool => $v !== null);
        }
        if ($bundle !== null) {
            $built = $this->context->build($bundle);
            if ($includeEvidence) {
                $out['evidence'] = $built->bundle->toArray();
            }
            $out['limitations'] = $built->limitations;
            $out['context_budget'] = $built->budget();
        }

        return ['context' => $out, 'policy' => 'provider_with_context', 'retrievals' => $hasSources ? 1 : 0];
    }

    public function listSites(ExternalAgentContext $context): array
    {
        $ids = $this->accessibleSiteIds($context);
        $languageService = app(SitePrimaryLanguageService::class);
        $sites = $ids === [] ? [] : Site::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'domain', 'status'])
            ->map(static function (Site $site) use ($languageService): array {
                $primary = $languageService->resolvePrimaryLanguage($site);
                $options = $languageService->hasPolylang($site) ? $languageService->syncedLanguageOptions($site) : [];
                if ($primary !== null && ! isset($options[$primary])) {
                    $options[$primary] = $languageService->primaryLanguageLabel($site, $primary) ?? strtoupper($primary);
                }
                return [
                'site_id' => (int) $site->id,
                'site_ref' => 'site:'.$site->id,
                'domain' => (string) $site->domain,
                'status' => $site->status,
                'primary_language' => $primary,
                'languages' => array_map(static fn (string $code, string $label): array => ['code' => $code, 'label' => $label], array_keys($options), array_values($options)),
                ];
            })->values()->all();

        return ['sites' => $sites, 'connection_site_id' => $context->scopedSiteId(), 'total' => count($sites)];
    }

    public function readData(ExternalAgentContext $context, array $arguments): array
    {
        $resource = is_string($arguments['resource'] ?? null) ? trim($arguments['resource']) : '';
        if (! isset(self::RESOURCES[$resource])) {
            throw new InvalidArgumentException('resource must be one of: '.implode(', ', array_keys(self::RESOURCES)).'.');
        }
        $siteId = $this->resolveSite($context, $arguments['site_id'] ?? null);
        $dataLanguage = $this->resolveDataLanguage($siteId, $arguments['data_language'] ?? null);
        [$capability, $entityType] = self::RESOURCES[$resource];
        $parameters = $this->parameters($resource, $entityType, $arguments);
        $parameters['data_language'] = $dataLanguage;
        if (in_array($arguments['data_scope'] ?? null, ['growth', 'admin', 'remediation'], true)) {
            $parameters['data_scope'] = $arguments['data_scope'];
        }
        if ($resource === 'articles' && in_array($parameters['task'] ?? null, ['low_score', 'high_score'], true)) {
            $capability = 'seo_audit.worst_articles';
        }
        if (! AgentCapabilityCatalog::known($capability) || ! $this->authority->accepts($capability)
            || AgentCapabilityCatalog::requiresConfirmation($capability)) {
            throw new RuntimeException("Capability {$capability} is not available.", 503);
        }

        $requestedLimit = isset($parameters['limit_max']) ? (int) $parameters['limit_max'] : null;
        $isList = $this->isListRequest($resource, $parameters);
        if ($isList) {
            $parameters['limit_max'] = min($requestedLimit ?? self::LIST_DELIVERY_LIMIT, self::LIST_DELIVERY_LIMIT);
            $parameters['limit_explicit'] = true;
        }

        $scope = AgentProjectScope::site($siteId, $dataLanguage);
        $decision = new RetrievalDecision(true, 'factual', $capability, [$capability], $resource, [$resource], $parameters, false, false, 'table', 'vi');
        $built = $this->context->build($this->retrieval->execute($decision, $scope));
        $source = $built->bundle->sources[0] ?? null;
        unset($parameters['limit_explicit']);
        $pagination = $isList ? $this->listPagination($resource, $parameters, $requestedLimit, $source) : null;
        $data = $source instanceof RetrievalSource ? $source->data : null;
        // V0.6 WP3: reads not built from one scoped query (topics, landscape, links) drop growth-excluded refs here;
        // keyword_inventory and articles are already scoped at query level by SEO Access.
        $scopeMeta = null;
        if (in_array($resource, ['topics', 'keywords', 'internal_links'], true) && class_exists(\Omnichannel\Addons\Seo\Services\Access\GrowthScopeFilter::class)) {
            $scope = \Omnichannel\Addons\Seo\Services\Access\GrowthScopeFilter::scope($arguments);
            [$data, $removed] = \Omnichannel\Addons\Seo\Services\Access\GrowthScopeFilter::prune($data, $siteId, $dataLanguage, $scope);
            $scopeMeta = \Omnichannel\Addons\Seo\Services\Access\GrowthScopeFilter::meta($scope, $removed);
        }
        if ($source instanceof RetrievalSource && $entityType !== null) {
            $this->recordLedger($context, $arguments, $siteId, [$entityType], $data, 'mcp', $isList ? $resource : null, $pagination);
        }

        return $this->sanitize([
            'site_ref' => 'site:'.$siteId,
            'data_language' => $dataLanguage,
            'resource' => $resource,
            'capability' => $capability,
            'parameters' => $parameters,
            'status' => $source instanceof RetrievalSource ? $source->status : 'unavailable',
            'reason' => $source instanceof RetrievalSource ? $source->reason : 'no_source_returned',
            'request' => $source instanceof RetrievalSource ? $source->request : null,
            'data' => $data,
            ...($scopeMeta !== null ? ['growth_scope' => $scopeMeta] : []),
            ...($isList ? ['pagination' => $pagination] : []),
            ...$this->approvedAssessments($siteId, $entityType !== null ? [$entityType] : [], $data),
            'limitations' => $built->limitations,
            'context_budget' => $built->budget(),
            'runtime_metrics' => ['php_peak_memory_bytes' => memory_get_peak_usage(true)],
        ]);
    }

    private function resolveDataLanguage(int $siteId, mixed $requested): string
    {
        $site = Site::query()->findOrFail($siteId);
        $service = app(SitePrimaryLanguageService::class);
        $primary = $service->resolvePrimaryLanguage($site);
        $options = $service->hasPolylang($site) ? $service->syncedLanguageOptions($site) : [];
        if ($primary !== null) $options[$primary] ??= $service->primaryLanguageLabel($site, $primary) ?? strtoupper($primary);
        $language = is_string($requested) && trim($requested) !== '' ? strtolower(trim($requested)) : $primary;
        if ($language === 'all') return 'all';
        if ($language === null || ! isset($options[$language])) {
            throw new InvalidArgumentException('data_language must be one of the languages configured for this website, or all.');
        }
        return $language;
    }

    public function prepareContext(ExternalAgentContext $context, array $arguments): array
    {
        $question = is_string($arguments['question'] ?? null) ? trim($arguments['question']) : '';
        if ($question === '' || mb_strlen($question) > 2000) {
            throw new InvalidArgumentException('question is required (max 2000 characters).');
        }
        $siteId = $this->resolveSite($context, $arguments['site_id'] ?? null);
        $dataLanguage = $this->resolveDataLanguage($siteId, $arguments['data_language'] ?? null);
        $result = $this->pipeline->prepare(AgentProjectScope::site($siteId, $dataLanguage), $question, $this->history($arguments['history'] ?? null))->toArray();
        if (($arguments['include_model_input'] ?? false) !== true) {
            unset($result['model_input']);
        } elseif (is_array($result['model_input'] ?? null) && array_key_exists('export_text', $result['model_input'])) {
            // V2.5.1 (R4-03): export_text is a byte-for-byte rendering of `messages`; send it once, with the rule to rebuild it.
            $bytes = strlen((string) $result['model_input']['export_text']);
            unset($result['model_input']['export_text']);
            $result['model_input']['export_text_omitted'] = [
                'reason' => 'duplicate_of_messages',
                'bytes' => $bytes,
                'derivation' => 'join(UPPER(role) + "\n" + content, "\n\n") over messages',
            ];
        }
        if ($result['status'] === 'dataset_requested') {
            $result['next_tool'] = 'seo.dataset_export';
            // The explicit filters understood from the question travel with the route, so the export cannot drop them.
            $understood = is_array($result['retrieval_parameters'] ?? null) ? $result['retrieval_parameters'] : [];
            $result['next_tool_arguments'] = array_filter([
                'site_id' => $siteId,
                'data_language' => $dataLanguage,
                'status' => is_string($understood['status'] ?? null) ? $understood['status'] : null,
                'limit' => isset($understood['limit_max']) ? (int) $understood['limit_max'] : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        $this->recordLedger($context, $arguments, $siteId, ['keyword', 'topic', 'article'], $result['retrieved_evidence'] ?? null, 'prepared_context');

        return $this->sanitize([
            'site_ref' => 'site:'.$siteId,
            'data_language' => $dataLanguage,
            ...$result,
            ...$this->approvedAssessments($siteId, ['keyword', 'topic', 'article'], $result['retrieved_evidence'] ?? null),
            'runtime_metrics' => ['php_peak_memory_bytes' => memory_get_peak_usage(true)],
        ]);
    }

    public function exportDataset(ExternalAgentContext $context, array $arguments): array
    {
        $siteId = $this->resolveSite($context, $arguments['site_id'] ?? null);
        $parameters = [];
        if (isset($arguments['limit'])) {
            $parameters['limit_max'] = $this->positiveInt($arguments['limit'], 'limit');
        }
        if (is_string($arguments['status'] ?? null) && trim($arguments['status']) !== '') {
            $parameters['status'] = mb_substr(trim($arguments['status']), 0, 32);
            $parameters['status_source'] = 'request';
        }
        $manifest = $this->datasets->writeArticleInventory($siteId, $parameters);
        unset($manifest['download_url']);
        $manifest['next_tool'] = 'seo.dataset_read';

        return ['dataset' => $manifest, 'runtime_metrics' => ['php_peak_memory_bytes' => memory_get_peak_usage(true)]];
    }

    public function readDataset(ExternalAgentContext $context, array $arguments): array
    {
        $id = is_string($arguments['dataset_id'] ?? null) ? trim($arguments['dataset_id']) : '';
        $manifest = $this->datasets->manifest($id);
        if ($manifest === null) {
            throw new RuntimeException('Dataset not found or expired.', 404);
        }
        $siteId = preg_match('/^site:([1-9]\d*)$/', (string) ($manifest['site_ref'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
        if (! in_array($siteId, $this->accessibleSiteIds($context), true)) {
            throw new RuntimeException('Dataset is outside connection scope.', 403);
        }
        $offset = isset($arguments['offset']) ? max(0, (int) $arguments['offset']) : 0;
        $limit = isset($arguments['limit']) ? min(self::MAX_LIMIT, $this->positiveInt($arguments['limit'], 'limit')) : 50;
        $page = $this->datasets->rows($id, $offset, $limit) ?? throw new RuntimeException('Dataset not found or expired.', 404);
        unset($manifest['download_url']);
        $this->recordLedger($context, $arguments, $siteId, ['article'], $page['rows'], 'dataset');

        return ['dataset' => $manifest, 'offset' => $offset, 'returned' => count($page['rows']), 'next_offset' => $page['next_offset'], 'rows' => $page['rows']];
    }

    /** @return array<string, scalar> */
    private function parameters(string $resource, ?string $entityType, array $arguments): array
    {
        $parameters = [];
        if (isset($arguments['limit'])) {
            $parameters['limit_max'] = min(self::MAX_LIMIT, $this->positiveInt($arguments['limit'], 'limit'));
        }
        if (isset($arguments['task'])) {
            $task = is_string($arguments['task']) ? $arguments['task'] : '';
            if ($resource !== 'articles' || ! in_array($task, ['low_score', 'high_score', 'relationship_context', 'improve'], true)) {
                throw new InvalidArgumentException('task is only valid for resource=articles: low_score, high_score, relationship_context, improve.');
            }
            $parameters['task'] = $task;
        }
        foreach (['article_ref' => 'articles', 'topic_ref' => 'topics', 'keyword_ref' => 'keyword_inventory'] as $key => $owner) {
            if (! isset($arguments[$key])) {
                continue;
            }
            $prefix = substr($key, 0, -4);
            if ($resource !== $owner || ! is_string($arguments[$key]) || preg_match('/^'.$prefix.':[1-9]\d*$/', $arguments[$key]) !== 1) {
                throw new InvalidArgumentException("{$key} must be {$prefix}:<id> and is only valid for resource={$owner}.");
            }
            $parameters[$key] = $arguments[$key];
            $parameters['entity_type'] = $prefix;
        }
        $query = is_string($arguments['query'] ?? null) ? trim($arguments['query']) : '';
        if ($query !== '') {
            if ($entityType === null) {
                throw new InvalidArgumentException('query is only valid for resource=articles, keyword_inventory or topics.');
            }
            $parameters['entity_type'] = $entityType;
            $parameters['entity_query'] = mb_substr($query, 0, 160);
        }
        if (in_array($arguments['search_mode'] ?? null, ['contains', 'exact_and_contains'], true)) {
            $parameters['search_mode'] = $arguments['search_mode'];
        }
        if ($resource === 'articles') {
            if (is_string($arguments['status'] ?? null) && trim($arguments['status']) !== '') {
                $parameters['status'] = mb_substr(trim($arguments['status']), 0, 32);
            }
            if (($arguments['projection'] ?? null) === 'article_identity') {
                $parameters['projection'] = 'article_identity';
            }
        }
        if (isset($arguments['offset'])) {
            if ((self::PAGINATED[$resource] ?? null) !== 'offset' || ! ((is_int($arguments['offset']) && $arguments['offset'] >= 0) || (is_string($arguments['offset']) && ctype_digit($arguments['offset'])))) {
                throw new InvalidArgumentException('offset must be a non-negative integer and is only valid for resource=articles.');
            }
            $parameters['offset'] = (int) $arguments['offset'];
        }
        if (isset($arguments['page'])) {
            if ((self::PAGINATED[$resource] ?? null) !== 'page') {
                throw new InvalidArgumentException('page is only valid for resource=topics, keywords or keyword_inventory.');
            }
            $parameters['page'] = $this->positiveInt($arguments['page'], 'page');
        }
        if (isset($arguments['period'])) {
            if ($resource !== 'content_projects' || ! is_string($arguments['period']) || preg_match('/^\d{4}-\d{2}$/', $arguments['period']) !== 1) {
                throw new InvalidArgumentException('period must be YYYY-MM and is only valid for resource=content_projects.');
            }
            $parameters['period'] = $arguments['period'];
        }

        return $parameters;
    }

    /** @param array<string, mixed> $parameters */
    private function isListRequest(string $resource, array $parameters): bool
    {
        if (! isset(self::PAGINATED[$resource])) {
            return false;
        }
        foreach (['article_ref', 'topic_ref', 'keyword_ref', 'entity_query'] as $single) {
            if (isset($parameters[$single])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Honest list contract: requested vs effective size, retrieved vs delivered records and an exact continuation.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private function listPagination(string $resource, array $parameters, ?int $requestedLimit, mixed $source): array
    {
        $data = $source instanceof RetrievalSource ? $source->data : [];
        $upstream = is_array($data['pagination'] ?? null) ? $data['pagination'] : [];
        $meta = is_array($data['_context_meta'] ?? null) ? $data['_context_meta'] : [];
        $effective = (int) $parameters['limit_max'];
        $delivered = (int) ($upstream['delivered_count'] ?? $meta['included'] ?? 0);
        $retrieved = (int) ($upstream['retrieved_count'] ?? $meta['retrieved'] ?? $delivered);
        $total = isset($upstream['total']) && is_numeric($upstream['total']) ? (int) $upstream['total'] : null;
        $out = [
            'style' => self::PAGINATED[$resource],
            'requested_limit' => $requestedLimit,
            'effective_limit' => $effective,
            'limit_capped' => $requestedLimit !== null && $requestedLimit > $effective,
            'cap_reason' => $requestedLimit !== null && $requestedLimit > $effective ? 'list_delivery_limit_'.self::LIST_DELIVERY_LIMIT : null,
            'retrieved_count' => $retrieved,
            'delivered_count' => $delivered,
            'total' => $total,
            'ordering' => $data['selection']['order'] ?? ($data['selection']['tie_breaker'] ?? null),
        ];
        if (self::PAGINATED[$resource] === 'offset') {
            $offset = (int) ($parameters['offset'] ?? 0);
            $next = $upstream['next_offset'] ?? null;
            if ($next === null && $total !== null && $offset + $delivered < $total && $delivered > 0) {
                $next = $offset + $delivered;
            }

            return $out + ['offset' => $offset, 'next_offset' => $next, 'has_more' => $next !== null];
        }
        $page = (int) ($parameters['page'] ?? 1);
        $pages = isset($upstream['total_pages']) && is_numeric($upstream['total_pages']) ? (int) $upstream['total_pages'] : null;
        $next = $pages !== null && $page < $pages && $delivered >= $retrieved ? $page + 1 : null;

        return $out + ['page' => $page, 'total_pages' => $pages, 'next_page' => $next, 'has_more' => $next !== null || ($delivered < $retrieved)];
    }

    /** List resources → Plan V2 population binding ids (V0.4 coverage ledger). */
    private const LEDGER_POPULATIONS = ['keyword_inventory' => 'keywords.all', 'articles' => 'articles.all', 'topics' => 'topics.all'];

    /**
     * V0.4 coverage ledger: record the record refs this read delivered to the agent, when the client asked for a
     * ledger (X-Native-Ledger → ledger_key, set by the MCP controller only). Refs only; failures never break the read.
     *
     * @param  list<string>  $types
     * @param  array<string, mixed>|null  $pagination
     */
    private function recordLedger(ExternalAgentContext $context, array $arguments, int $siteId, array $types, mixed $data, string $source, ?string $resource = null, ?array $pagination = null): void
    {
        $key = $arguments['ledger_key'] ?? null;
        if (! is_string($key) || ! class_exists(\App\Api\ExternalAgent\ExternalAgentReadLedger::class)) {
            return;
        }
        try {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $ledger = app(\App\Api\ExternalAgent\ExternalAgentReadLedger::class);
            foreach ($types as $type) {
                preg_match_all('/"'.$type.':([1-9]\d*)"/', $json, $m);
                $refs = array_values(array_unique(array_map(static fn (string $id): string => $type.':'.$id, $m[1])));
                $population = $resource !== null ? (self::LEDGER_POPULATIONS[$resource] ?? null) : null;
                if ($refs === [] && $population === null) {
                    continue;
                }
                $next = null;
                if ($population !== null && is_array($pagination) && ($pagination['has_more'] ?? false)) {
                    $next = array_filter(['resource' => $resource, 'page' => $pagination['next_page'] ?? null, 'offset' => $pagination['next_offset'] ?? null], static fn ($v) => $v !== null);
                }
                $ledger->record((int) $context->connectionId(), $key, $siteId, $type, $refs, $population, $next,
                    isset($pagination['total']) ? (int) $pagination['total'] : null, $source);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * V0.4 feedback loop: Manager-approved assessments (Plan V2) for the records this read delivered, keyed by ref.
     * Read-only; absent when the product binds no reader or nothing was approved. Failures never break the read.
     *
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    private function approvedAssessments(int $siteId, array $types, mixed $data): array
    {
        if ($types === [] || $data === null || ! app()->bound(\Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader::class)) {
            return [];
        }
        try {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $refs = [];
            foreach ($types as $type) {
                preg_match_all('/"'.$type.':([1-9]\d*)"/', $json, $m);
                foreach ($m[1] as $id) {
                    $refs[$type.':'.$id] = true;
                }
            }
            if ($refs === []) {
                return [];
            }
            $current = app(\Omnichannel\Addons\AgentRuntime\Contracts\ApprovedAssessmentReader::class)->current($siteId, array_slice(array_keys($refs), 0, 2000));
            if ($current === []) {
                return [];
            }
            $out = [];
            foreach ($current as $ref => $fields) {
                foreach ($fields as $field => $row) {
                    $out[$ref][$field] = $row['value'];
                }
                $out[$ref]['_source'] = array_values(array_unique(array_map(static fn (array $r): string => $r['source'], $fields)));
                $out[$ref]['_plan_ref'] = array_values(array_filter(array_unique(array_map(static fn (array $r): ?string => $r['plan_ref'], $fields))));
            }

            return ['approved_assessments' => [
                'note' => 'Earlier Manager-approved classifications for these records (website-scoped). Reuse them as the starting point; change one only with a reason (reassessment). source "manual" values are Manager-set.',
                'records' => $out,
            ]];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    private function resolveSite(ExternalAgentContext $context, mixed $raw): int
    {
        $requested = null;
        if ($raw !== null && $raw !== '') {
            $requested = $this->positiveInt($raw, 'site_id');
        }
        $requested ??= $context->effectiveSiteId();
        $accessible = $this->accessibleSiteIds($context);
        if ($requested === null || $requested <= 0) {
            if (count($accessible) === 1) {
                return $accessible[0];
            }
            throw new InvalidArgumentException('site_id is required; call seo.site_list to choose a website.');
        }
        if (! $context->connection->allowsSite($requested) || ! in_array($requested, $accessible, true)) {
            throw new RuntimeException('Requested site is outside connection scope.', 403);
        }

        return $requested;
    }

    /** @return list<int> */
    private function accessibleSiteIds(ExternalAgentContext $context): array
    {
        $ownerId = (int) ($context->accountOwnerId() ?? 0);
        if ($ownerId <= 0) {
            return [];
        }
        if (method_exists($context, 'effectiveSiteIds')) {
            // Generic resource scope (include / exclude), resolved from live account data per request.
            return $context->effectiveSiteIds();
        }
        $ids = $this->siteAccess->accessibleSiteIds(fallbackOwnerId: $ownerId);
        $scoped = $context->scopedSiteId();
        if ($scoped !== null && $scoped > 0) {
            $ids = in_array($scoped, $ids, true) ? [$scoped] : [];
        }
        sort($ids);

        return array_values($ids);
    }

    /** @return list<array{role: string, content: string}> */
    private function history(mixed $history): array
    {
        if (! is_array($history)) {
            return [];
        }
        $safe = [];
        foreach (array_values($history) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $role = in_array($item['role'] ?? '', ['user', 'assistant'], true) ? (string) $item['role'] : 'user';
            $content = trim((string) ($item['content'] ?? ''));
            if ($content !== '') {
                $entry = ['role' => $role, 'content' => $content];
                if ($role === 'assistant' && is_array($item['context'] ?? null)) {
                    $structured = (new AgentPublicPayloadSanitizer())->sanitize($item['context']);
                    if (is_array($structured)) {
                        $entry['context'] = $structured;
                    }
                }
                $safe[] = $entry;
            }
        }

        return $safe;
    }

    /** Existing-answer references should be resolved by the native provider, not rejected as a new tool intent. */
    private function isContextualFollowUp(string $question, array $history): bool
    {
        if (! collect($history)->contains(static fn (array $item): bool => ($item['role'] ?? null) === 'assistant' && trim((string) ($item['content'] ?? '')) !== '')) {
            return false;
        }
        $folded = mb_strtolower($question);

        return preg_match('/\b(?:đề xuất|khuyến nghị|ý|mục|phương án|recommendation|option)\s+(?:thứ\s+)?(?:\d+|nhất|hai|ba|tư|bốn|năm|first|second|third|fourth|fifth)\b/iu', $folded) === 1
            || preg_match('/\b(?:phân tích kỹ hơn|đào sâu|giải thích thêm|nói rõ hơn|more detail|go deeper|expand on)\b/iu', $folded) === 1;
    }

    private function positiveInt(mixed $value, string $field): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $int = (int) $value;
            if ($int > 0) {
                return $int;
            }
        }
        throw new InvalidArgumentException("{$field} must be a positive integer.");
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function sanitize(array $payload): array
    {
        $clean = (new AgentPublicPayloadSanitizer())->sanitize($payload);

        return is_array($clean) ? $clean : $payload;
    }
}
