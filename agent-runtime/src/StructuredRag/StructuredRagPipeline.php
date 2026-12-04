<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\StructuredRag;

use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecision;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Response\FactualAgentResponseComposer;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalStep;

final class StructuredRagPipeline
{
    /** Upper bound for the entity-scoped article step that completes a mention-resolved plan (V2.5.1, R4-01). */
    public const ENTITY_SCOPED_ARTICLE_LIMIT = 10;

    public function __construct(
        private readonly QueryUnderstandingService $understanding,
        private readonly StructuredRetrievalPlanner $planner,
        private readonly RetrievalExecutor $retrieval,
        private readonly EvidenceContextBuilder $context,
        private readonly AgentModelInputBuilder $inputs,
        private readonly FactualAgentResponseComposer $factual = new FactualAgentResponseComposer(),
        private readonly ?EntityResolutionService $entityResolution = null,
    ) {}

    /** @param list<array{role: string, content: string}> $history */
    public function prepare(AgentProjectScope $scope, string $message, array $history = []): StructuredRagResult
    {
        $totalStarted = hrtime(true);
        $stageStarted = hrtime(true);
        $understanding = $this->understanding->understand($message, $history);
        $timings = ['query_understanding' => $this->elapsed($stageStarted)];

        $stageStarted = hrtime(true);
        $plan = $this->planner->plan($understanding);
        $timings['retrieval_planning'] = $this->elapsed($stageStarted);

        if (! $understanding->requiresRetrieval) {
            $timings['total'] = $this->elapsed($totalStarted);

            return new StructuredRagResult('no_retrieval_required', $understanding, $plan, null, null, null, $timings, $understanding->limitations);
        }
        if ($plan->modules === []) {
            $timings['total'] = $this->elapsed($totalStarted);

            return new StructuredRagResult('missing_capability', $understanding, $plan, null, null, null, $timings, [...$understanding->limitations, 'no_authorized_capability']);
        }

        if (($understanding->parameters['dataset_export'] ?? false) === true) {
            $timings['total'] = $this->elapsed($totalStarted);

            return new StructuredRagResult('dataset_requested', $understanding, $plan, null, null, null, $timings, $understanding->limitations);
        }

        $stageStarted = hrtime(true);
        $resolution = ($this->entityResolution ?? new EntityResolutionService($this->retrieval))->resolve($scope, $understanding, $message);
        $resolutionLimitations = [];
        if ($resolution !== null) {
            $timings['entity_resolution'] = $this->elapsed($stageStarted);
            $understanding = $understanding->withResolution($resolution->trace, $resolution->parameters);
            $plan = new RetrievalPlanResult(
                $plan->capabilities,
                $plan->modules,
                array_merge($plan->parameters, array_intersect_key($resolution->parameters, array_flip(['entity_type', 'keyword_ref', 'topic_ref', 'article_ref']))),
                $plan->missingRequirements,
                $plan->depth,
            );
            if (! in_array($resolution->status, ['resolved', 'multiple_mentions'], true)) {
                $resolutionLimitations[] = 'entity_resolution:'.$resolution->status;
            }
            foreach ((array) ($resolution->trace['limitations'] ?? []) as $limitation) {
                if (is_string($limitation) && $limitation !== '') {
                    $resolutionLimitations[] = 'entity_resolution:'.$limitation;
                }
            }
            $resolutionLimitations = array_values(array_unique($resolutionLimitations));
        }

        $stageStarted = hrtime(true);
        if ($resolution !== null && $resolution->handled) {
            // V2.5.1 (R4-01): resolution sources are constraints and evidence, not a replacement for the plan.
            [$retrieved, $execution] = $this->completePlan($scope, $plan, $resolution);
            $understanding = $understanding->withResolution($understanding->resolutionTrace + ['retrieval_execution' => $execution], $understanding->parameters);
            foreach ($execution['missing'] as $missing) {
                $resolutionLimitations[] = 'retrieval:'.$missing['requirement'].':'.$missing['reason'];
            }
        } else {
            $decision = new RetrievalDecision(
                true,
                $understanding->intent,
                $plan->capabilities[0] ?? null,
                $plan->capabilities,
                $plan->modules[0] ?? null,
                $plan->modules,
                $plan->parameters,
                false,
                false,
                $understanding->requiresAnalysis ? 'report' : 'table',
                $this->language($message),
            );
            $retrieved = $this->retrieval->execute($decision, $scope);
        }
        $timings['retrieval'] = $this->elapsed($stageStarted);
        if (($understanding->resolutionTrace['search_mode'] ?? null) === 'typed_reference') {
            $trace = $this->verifyTypedReference($understanding->resolutionTrace, $retrieved);
            $understanding = $understanding->withResolution($trace, $understanding->parameters);
            if ($trace['status'] !== 'resolved') {
                $resolutionLimitations[] = 'entity_resolution:typed_reference_'.$trace['status'];
            }
        }

        $stageStarted = hrtime(true);
        $context = $this->context->build($retrieved);
        $timings['context_build'] = $this->elapsed($stageStarted);
        $limitations = array_values(array_unique([...$understanding->limitations, ...$resolutionLimitations, ...$context->limitations]));

        if (($understanding->resolvedContext['direct_response_eligible'] ?? false) === true
            && ! in_array($plan->parameters['task'] ?? null, ['low_score', 'high_score'], true)) {
            $direct = $this->factual->composeStructuredListing($context->bundle, $message, $this->language($message))
                ?? $this->factual->compose($context->bundle, $message, $this->language($message));
            if ($direct !== null) {
                $timings['total'] = $this->elapsed($totalStarted);

                return new StructuredRagResult('direct_response_ready', $understanding, $plan, $context, null, $direct, $timings, $limitations);
            }
        }

        $stageStarted = hrtime(true);
        $input = $this->inputs->buildAnswerInput(
            $scope,
            $message,
            $history,
            $context->bundle,
            $understanding->requiresAnalysis ? 'report' : 'text',
            $this->language($message),
            $plan->missingRequirements,
            structured: true,
        );
        $timings['model_input_build'] = $this->elapsed($stageStarted);
        $timings['total'] = $this->elapsed($totalStarted);

        return new StructuredRagResult('model_input_ready', $understanding, $plan, $context, $input, null, $timings, $limitations);
    }

    /**
     * Runs the planned modules a handled resolution did not already satisfy, and records why each module was
     * executed or skipped. A skip always carries evidence; nothing falls back to an unrelated site-wide scan.
     *
     * @return array{0: RetrievalBundle, 1: array{planned: list<string>, executed: list<array<string, mixed>>, skipped: list<array<string, mixed>>, missing: list<array<string, string>>}}
     */
    private function completePlan(AgentProjectScope $scope, RetrievalPlanResult $plan, EntityResolutionResult $resolution): array
    {
        $trace = $resolution->trace;
        $mentionMode = ($trace['search_mode'] ?? null) === 'managed_keyword_mention';
        $selected = is_array($trace['selected'] ?? null) ? $trace['selected'] : [];
        $selected = $selected !== [] && ! array_is_list($selected) ? [$selected] : $selected;
        $resolved = $selected !== [];
        $entitySources = [];
        $lookupSources = [];
        foreach ($resolution->sources as $source) {
            if ($mentionMode && str_contains($source->request, 'mentioned_in=')) {
                $lookupSources[] = $source; // summarised by resolution_trace (selected / candidates / optional_mentions)
            } else {
                $entitySources[] = $source;
            }
        }
        $warnings = $resolution->warnings;
        $added = [];
        $execution = ['planned' => $plan->modules, 'executed' => [], 'skipped' => [], 'missing' => []];
        foreach ($resolution->sources as $source) {
            $execution['executed'][] = ['module' => $source->name, 'stage' => 'entity_resolution', 'request' => $source->request, 'status' => $source->status]
                + (in_array($source, $lookupSources, true) ? ['context' => 'summarised_in_resolution_trace'] : []);
        }
        $generic = [];
        foreach ($plan->modules as $module) {
            $evidence = $this->moduleEvidence($module, $entitySources);
            if ($evidence !== null) {
                $execution['skipped'][] = ['module' => $module, 'reason' => 'satisfied_by_entity_resolution', 'evidence' => $evidence];
                continue;
            }
            if ($module === 'articles' && $mentionMode && $resolved) {
                [$source, $attempts, $stepWarnings] = $this->entityScopedArticles($scope, $plan, $selected);
                $warnings = [...$warnings, ...$stepWarnings];
                foreach ($attempts as $attempt) {
                    $execution['executed'][] = ['module' => 'articles', 'stage' => 'plan_completion', 'scope' => 'entity'] + $attempt;
                }
                if ($source !== null) {
                    $added[] = $source;
                }
                if ($source === null || $this->recordCount($source->data) === 0) {
                    $execution['missing'][] = ['requirement' => 'articles', 'reason' => $source === null ? 'entity_scoped_article_lookup_unavailable' : 'no_article_matched_resolved_subject'];
                }
                continue;
            }
            if (in_array($module, ['articles', 'keywords', 'topics', 'keyword_inventory'], true)) {
                // Entity-scoped question: an unrelated site-wide listing is not evidence for it. Articles of a resolved
                // entity come only from its confirmed relationship (topic focus articles), never from title matching.
                $relationship = $module === 'articles' && $resolved ? $this->moduleEvidence('keywords', $entitySources) : null;
                $execution['skipped'][] = match (true) {
                    $relationship !== null => ['module' => $module, 'reason' => 'entity_articles_from_confirmed_relationship', 'evidence' => $relationship],
                    $resolved => ['module' => $module, 'reason' => 'entity_scoped_relationship_only', 'evidence' => 'resolution_status='.$resolution->status],
                    default => ['module' => $module, 'reason' => 'entity_not_resolved_no_generic_fallback', 'evidence' => 'resolution_status='.$resolution->status],
                };
                continue;
            }
            $generic[] = $module;
        }
        if ($generic !== []) {
            $bundle = $this->retrieval->execute(new RetrievalDecision(true, 'analysis', $plan->capabilities[0] ?? null, $plan->capabilities, $generic[0], $generic, $plan->parameters, false, false, 'report', 'vi'), $scope);
            $warnings = [...$warnings, ...$bundle->warnings];
            foreach ($bundle->sources as $source) {
                if ($source instanceof RetrievalSource) {
                    $added[] = $source;
                    $execution['executed'][] = ['module' => $source->name, 'stage' => 'plan_completion', 'scope' => 'plan', 'request' => $source->request, 'status' => $source->status];
                }
            }
        }
        // Keyword evidence first, then plan completions, then dependent topics, so the source budget keeps the articles.
        $keywords = array_values(array_filter($entitySources, static fn (RetrievalSource $s): bool => $s->name === 'keyword_inventory'));
        $others = array_values(array_filter($entitySources, static fn (RetrievalSource $s): bool => $s->name !== 'keyword_inventory'));

        return [new RetrievalBundle($scope, [...$keywords, ...$added, ...$others], array_values(array_unique($warnings))), $execution];
    }

    /** @param list<RetrievalSource> $sources */
    private function moduleEvidence(string $module, array $sources): ?string
    {
        foreach ($sources as $source) {
            if ($source->status !== 'ok') {
                continue;
            }
            if ($module === $source->name && in_array($module, ['keyword_inventory', 'articles', 'topics'], true)) {
                return $source->name.':'.$source->request;
            }
            if (in_array($module, ['keywords', 'topics'], true)) {
                if ($source->name === 'topics') {
                    return 'topics:'.$source->request;
                }
                $relationship = $source->data['lookup']['relationship_status'] ?? (isset($source->data['lookup']['relationship']) ? 'available' : null);
                if ($source->name === 'keyword_inventory' && is_string($relationship)) {
                    return 'keyword_lookup.relationship_status='.$relationship.':'.$source->request;
                }
            }
        }

        return null;
    }

    /**
     * One bounded articles step per resolved subject phrase (verbatim mentions first), stopping at the first match.
     *
     * @param list<array<string, mixed>> $selected
     * @return array{0: ?RetrievalSource, 1: list<array<string, mixed>>, 2: list<string>}
     */
    private function entityScopedArticles(AgentProjectScope $scope, RetrievalPlanResult $plan, array $selected): array
    {
        usort($selected, static fn (array $a, array $b): int => (($b['match'] ?? '') === 'exact_phrase_in_message') <=> (($a['match'] ?? '') === 'exact_phrase_in_message'));
        $task = is_string($plan->parameters['task'] ?? null) && $plan->parameters['task'] !== '' ? $plan->parameters['task'] : 'relationship_context';
        $attempts = [];
        $warnings = [];
        $last = null;
        foreach (array_slice($selected, 0, EntityResolutionService::MAX_MENTIONED_KEYWORDS) as $subject) {
            $label = trim((string) ($subject['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $query = ['task' => $task, 'search' => mb_substr($label, 0, 160), 'limit' => (string) min(self::ENTITY_SCOPED_ARTICLE_LIMIT, max(1, (int) ($plan->parameters['limit_max'] ?? self::ENTITY_SCOPED_ARTICLE_LIMIT)))];
            if (is_string($plan->parameters['status'] ?? null) && $plan->parameters['status'] !== '') {
                $query['status'] = $plan->parameters['status'];
            }
            $bundle = $this->retrieval->executeSteps($scope, [new RetrievalStep('articles', $query)]);
            $warnings = [...$warnings, ...$bundle->warnings];
            $source = $bundle->sources[0] ?? null;
            if (! $source instanceof RetrievalSource) {
                continue;
            }
            $count = $source->status === 'ok' ? $this->recordCount($source->data) : 0;
            $attempts[] = ['request' => $source->request, 'status' => $source->status, 'subject_ref' => (string) ($subject['ref'] ?? ''), 'returned' => $count];
            if ($source->status === 'ok') {
                $last = $source;
                if ($count > 0) {
                    break;
                }
            }
        }

        return [$last, $attempts, $warnings];
    }

    /** @param array<string, mixed> $data */
    private function recordCount(array $data): int
    {
        foreach (['articles', 'items'] as $key) {
            if (is_array($data[$key] ?? null)) {
                return count($data[$key]);
            }
        }

        return 0;
    }

    /**
     * V2.5.1 (R4-04): the final status of a typed reference comes from its own lookup in this scope.
     *
     * @param array<string, mixed> $trace
     * @return array<string, mixed>
     */
    private function verifyTypedReference(array $trace, RetrievalBundle $retrieved): array
    {
        $ref = (string) ($trace['selected']['ref'] ?? '');
        [$type] = explode(':', $ref) + [''];
        $resource = ['keyword' => 'keyword_inventory', 'topic' => 'topics', 'article' => 'articles'][$type] ?? null;
        $status = 'unknown';
        $checked = null;
        foreach ($retrieved->sources as $source) {
            if (! $source instanceof RetrievalSource || $source->name !== $resource || ! str_contains(rawurldecode($source->request), $ref)) {
                continue;
            }
            $lookup = $source->data['lookup']['status'] ?? null;
            $status = match (true) {
                $source->status === 'error' && $source->reason === 'http_404', $lookup === 'not_found' => 'not_found',
                $source->status === 'error' && $source->reason === 'http_403' => 'out_of_scope',
                $source->status === 'ok' => 'resolved',
                default => 'unknown',
            };
            $checked = ['resource' => $source->name, 'status' => $source->status, 'lookup_status' => is_string($lookup) ? $lookup : null, 'reason' => $source->reason];
            break;
        }
        $trace['status'] = $status;
        $trace['lookup_sources'] = $checked === null ? [] : [$checked];
        $trace['verified_by'] = $checked === null ? 'no_lookup_for_reference' : 'scoped_lookup';
        if ($status !== 'resolved' && is_array($trace['selected'] ?? null)) {
            $trace['selected']['reason'] .= '_not_confirmed';
        }

        return $trace;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    private function language(string $message): string
    {
        return preg_match('/[ăâđêôơưáàảãạéèẻẽẹíìỉĩịóòỏõọúùủũụýỳỷỹỵ]/iu', $message) === 1 ? 'vi' : 'en';
    }
}
