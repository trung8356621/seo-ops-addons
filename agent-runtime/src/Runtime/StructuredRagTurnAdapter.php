<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Runtime;

use Closure;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\PreparedModelInput;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagResult;
use Throwable;

/**
 * Connects the accepted Structured RAG V2.5.1 pipeline to the Internal Agent turn without changing the
 * retrieval engine. It only prepares a turn (direct response or Answer Model input); it never calls a model,
 * never executes a tool and never writes business data. The coordinator keeps permissions, thread history,
 * the Answer Model gateway (model configuration, tier, paid consent, cost tracking) and every V1 flow.
 *
 * Modes (config agent-runtime-structured-rag.internal.mode): off (default) | shadow | on.
 */
final class StructuredRagTurnAdapter
{
    public const ENGINE = 'structured_rag_v2.5.1';

    public const MODES = ['off', 'shadow', 'on'];

    /** Capabilities whose flows (GSC gate, confirmation, Content Project workflow) stay on V1. */
    public const V1_ONLY_CAPABILITIES = ['gsc.performance', 'content_projects.read', 'seo_audit.improve', 'seo_audit.publish'];

    /** Pipeline statuses the adapter can answer; everything else falls back to V1. */
    private const HANDLED_STATUSES = ['direct_response_ready', 'model_input_ready'];

    private const MAX_LIMITATIONS = 12;

    /** @var array{mode?: mixed, site_ids?: mixed, shadow_sample_rate?: mixed}|null */
    private ?array $settings;

    private Closure $random;

    /** @param array{mode?: mixed, site_ids?: mixed, shadow_sample_rate?: mixed}|null $settings null = read config at call time */
    public function __construct(
        private readonly StructuredRagPipeline $pipeline,
        ?array $settings = null,
        ?Closure $random = null,
    ) {
        $this->settings = $settings;
        $this->random = $random ?? static fn (): float => mt_rand() / mt_getrandmax();
    }

    /** Effective mode for this scope. Invalid values, non-site scopes and sites outside the canary list are off. */
    public function mode(AgentProjectScope $scope): string
    {
        $settings = $this->settings();
        $mode = strtolower(trim((string) ($settings['mode'] ?? 'off')));
        if (! in_array($mode, self::MODES, true) || $mode === 'off') {
            return 'off';
        }
        if (! $scope->isSite() || $scope->siteId === null || $scope->siteId <= 0) {
            return 'off';
        }
        $allowed = $this->siteAllowList($settings['site_ids'] ?? '');
        if ($allowed !== [] && ! in_array($scope->siteId, $allowed, true)) {
            return 'off';
        }

        return $mode;
    }

    public function shadowSampled(): bool
    {
        $rate = (float) ($this->settings()['shadow_sample_rate'] ?? 1.0);
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }

        return ($this->random)() < $rate;
    }

    /**
     * Mode "on": prepares the turn from Structured RAG. Returns prepared=null when V1 must handle it.
     *
     * @param list<array{role: string, content: string}> $history
     * @return array{prepared: array<string, mixed>|null, trace: array<string, mixed>}
     */
    public function prepareTurn(AgentProjectScope $scope, string $message, array $history, PreparedModelInput $routingInput): array
    {
        try {
            $result = $this->pipeline->prepare($scope, $message, $history);
        } catch (Throwable $e) {
            $this->logFallback('pipeline_error', $scope, $e);

            return ['prepared' => null, 'trace' => $this->fallbackTrace('on', 'pipeline_error:'.$this->shortClass($e))];
        }

        $summary = $this->summarize($result);
        $blocked = array_values(array_intersect($result->plan->capabilities, self::V1_ONLY_CAPABILITIES));
        if ($blocked !== []) {
            return ['prepared' => null, 'trace' => $this->fallbackTrace('on', 'v1_only_capability:'.$blocked[0], $summary)];
        }
        if (! in_array($result->status, self::HANDLED_STATUSES, true) || $result->context === null) {
            return ['prepared' => null, 'trace' => $this->fallbackTrace('on', 'pipeline_status:'.$result->status, $summary)];
        }

        $bundle = $result->context->bundle;
        $language = $this->language($message);
        $trace = [
            'router' => 'structured_rag',
            'outcome' => $result->status,
            'capabilities' => $result->plan->capabilities,
            'tools' => array_values(array_unique(array_map(static fn (RetrievalSource $s): string => $s->name, array_filter($bundle->sources, static fn ($s): bool => $s instanceof RetrievalSource)))),
            'structured_rag' => ['mode' => 'on', 'engine' => self::ENGINE] + $summary,
        ];

        if ($result->status === 'direct_response_ready' && $result->directResponse !== null) {
            return ['prepared' => [
                'routing' => $routingInput,
                'answer' => null,
                'bundle' => $bundle,
                'response' => $result->directResponse,
                'failureCode' => null,
                'decisionDiagnostics' => null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
                'responseLanguage' => $language,
                'engine' => self::ENGINE,
            ], 'trace' => $trace];
        }
        if ($result->status === 'model_input_ready' && $result->modelInput !== null) {
            return ['prepared' => [
                'routing' => $routingInput,
                'answer' => $result->modelInput,
                'bundle' => $bundle,
                'response' => null,
                'failureCode' => null,
                'decisionDiagnostics' => null,
                'confirmationProposal' => null,
                'executionTrace' => $trace,
                'responseLanguage' => $language,
                'engine' => self::ENGINE,
            ], 'trace' => $trace];
        }

        return ['prepared' => null, 'trace' => $this->fallbackTrace('on', 'pipeline_incomplete:'.$result->status, $summary)];
    }

    /**
     * Mode "shadow": runs the pipeline after V1 answered. Read-only and model-free; never throws.
     *
     * @param list<array{role: string, content: string}> $history
     * @param array{eligible: bool, reason: string} $gate
     * @param array<string, mixed> $v1
     * @return array<string, mixed>
     */
    public function shadow(AgentProjectScope $scope, string $message, array $history, array $gate, array $v1): array
    {
        $base = ['mode' => 'shadow', 'engine' => self::ENGINE, 'eligible' => $gate['eligible'], 'gate_reason' => $gate['reason'], 'model_calls' => 0, 'v1' => $v1];
        if (! $gate['eligible']) {
            return $base + ['would_answer_with' => 'v1'];
        }
        $started = hrtime(true);
        try {
            $result = $this->pipeline->prepare($scope, $message, $history);
        } catch (Throwable $e) {
            $this->logFallback('shadow_pipeline_error', $scope, $e);

            return $base + ['would_answer_with' => 'v1', 'error' => 'pipeline_error:'.$this->shortClass($e), 'shadow_ms' => $this->elapsed($started)];
        }
        $blocked = array_values(array_intersect($result->plan->capabilities, self::V1_ONLY_CAPABILITIES));
        $would = match (true) {
            $blocked !== [] => 'v1',
            $result->status === 'direct_response_ready' && $result->directResponse !== null => 'direct',
            $result->status === 'model_input_ready' && $result->modelInput !== null => 'answer_model',
            default => 'v1',
        };

        return $base + ['would_answer_with' => $would] + $this->summarize($result) + ['shadow_ms' => $this->elapsed($started)];
    }

    /** @return array<string, mixed> Compact, credential-free summary for internal diagnostics. */
    public function summarize(StructuredRagResult $result): array
    {
        $sources = [];
        foreach ($result->context?->bundle->sources ?? [] as $source) {
            if ($source instanceof RetrievalSource) {
                $sources[] = $source->name.':'.$source->status.':'.$this->recordCount($source->data);
            }
        }

        return [
            'status' => $result->status,
            'intent' => $result->understanding->intent,
            'resolution_status' => $result->understanding->resolutionTrace['status'] ?? null,
            'capabilities' => $result->plan->capabilities,
            'sources' => $sources,
            'limitations' => array_slice($result->limitations, 0, self::MAX_LIMITATIONS),
            'missing_requirements' => $result->plan->missingRequirements,
            'context_budget' => $result->context?->budget(),
            'model_input_bytes' => $result->modelInput === null ? 0 : strlen((string) json_encode($result->modelInput->messages, JSON_UNESCAPED_UNICODE)),
            'stage_timing_ms' => $result->timings,
        ];
    }

    /** @param array<string, mixed> $summary @return array<string, mixed> */
    private function fallbackTrace(string $mode, string $reason, array $summary = []): array
    {
        return ['mode' => $mode, 'engine' => 'v1', 'fallback_reason' => $reason] + ($summary === [] ? [] : ['pipeline' => $summary]);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }
        $config = function_exists('config') ? config('agent-runtime-structured-rag.internal') : null;

        return is_array($config) ? $config : [];
    }

    /** @return list<int> */
    private function siteAllowList(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($items as $item) {
            $id = (int) trim((string) $item);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $data */
    private function recordCount(array $data): int
    {
        foreach (['items', 'articles', 'keywords', 'topics', 'links'] as $key) {
            if (is_array($data[$key] ?? null)) {
                return count($data[$key]);
            }
        }

        return 0;
    }

    private function language(string $message): string
    {
        return preg_match('/[ăâđêôơưáàảãạéèẻẽẹíìỉĩịóòỏõọúùủũụýỳỷỹỵ]/iu', $message) === 1 ? 'vi' : 'en';
    }

    private function logFallback(string $reason, AgentProjectScope $scope, Throwable $e): void
    {
        try {
            Log::warning('agent_runtime.structured_rag_internal.'.$reason, ['site_id' => $scope->siteId, 'error' => $this->shortClass($e)]);
        } catch (Throwable) {
            // Logging must never change the turn.
        }
    }

    private function shortClass(Throwable $e): string
    {
        $parts = explode('\\', $e::class);

        return (string) end($parts);
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
