<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Retrieval;

use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecision;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;

final class RetrievalPlanner
{
    /** @deprecated Canonical planning is explicit and does not use score thresholds. */
    public const DEFAULT_NEED_THRESHOLD = 0.5;

    /** @param float|null $legacyNeedThreshold Ignored; retained for constructor compatibility. */
    public function __construct(?float $legacyNeedThreshold = null)
    {
        unset($legacyNeedThreshold);
    }

    public function plan(RetrievalDecision $decision, AgentProjectScope $scope): RetrievalPlan
    {
        if ($scope->isGlobal()) {
            return new RetrievalPlan($scope, [], true, $decision->requiresParameterExtraction);
        }

        $steps = [];
        foreach ($decision->modules as $resource) {
            $steps[] = $this->stepFor($resource, $decision, $scope);
        }

        return new RetrievalPlan(
            $scope,
            $steps,
            false,
            $decision->requiresParameterExtraction,
        );
    }

    private function stepFor(string $resource, RetrievalDecision $decision, AgentProjectScope $scope): RetrievalStep
    {
        $query = [];
        $topicRef = null;
        $articleRef = null;
        $dataLanguage = $decision->parameters['data_language'] ?? $scope->dataLanguage;
        if (is_string($dataLanguage) && $dataLanguage !== '' && $dataLanguage !== 'all'
            && in_array($resource, ['articles', 'keyword_inventory', 'keywords', 'topics'], true)) {
            $query['language'] = $dataLanguage;
        }
        // V0.6 WP3: explicit data scope (growth by default on the SEO Access side; admin / remediation on request).
        if (in_array($decision->parameters['data_scope'] ?? null, ['growth', 'admin', 'remediation'], true)) {
            $query['data_scope'] = $decision->parameters['data_scope'];
        }
        if (in_array($resource, ['gsc', 'content_projects'], true)) {
            $period = $decision->parameters['period'] ?? '';
            if (preg_match('/^\d{4}-\d{2}$/', $period) === 1) {
                $query['period'] = $period;
            }
        }
        if (in_array($resource, ['keywords', 'topics'], true)) {
            $topic = $decision->parameters['topic_ref'] ?? '';
            if (preg_match('/^topic:[1-9]\d*$/', $topic) === 1) {
                $topicRef = $topic;
            }
            if (($decision->parameters['entity_type'] ?? null) === 'topic' && is_string($decision->parameters['entity_query'] ?? null)) {
                $query['name'] = mb_substr(trim($decision->parameters['entity_query']), 0, 160);
            } elseif ($topicRef === null) {
                // List paging: the requested size and page reach SEO Access so the context budget is not the pager.
                if (isset($decision->parameters['limit_max']) && ($decision->parameters['limit_explicit'] ?? false) === true) {
                    $query['per_page'] = (string) max(1, min(100, (int) $decision->parameters['limit_max']));
                }
                if (isset($decision->parameters['page']) && (int) $decision->parameters['page'] > 1) {
                    $query['page'] = (string) (int) $decision->parameters['page'];
                }
            }
        }
        if ($resource === 'keyword_inventory') {
            if (isset($decision->parameters['limit_max'])) {
                $query['per_page'] = (string) max(1, min(100, (int) $decision->parameters['limit_max']));
            }
            if (isset($decision->parameters['page']) && (int) $decision->parameters['page'] > 1) {
                $query['page'] = (string) (int) $decision->parameters['page'];
            }
            if (is_string($decision->parameters['mentioned_in'] ?? null) && trim($decision->parameters['mentioned_in']) !== '') {
                $query['mentioned_in'] = mb_substr(trim($decision->parameters['mentioned_in']), 0, 600);
            } elseif (is_string($decision->parameters['keyword_ref'] ?? null)) {
                $query['keyword_ref'] = $decision->parameters['keyword_ref'];
            } elseif (($decision->parameters['entity_type'] ?? null) === 'keyword' && is_string($decision->parameters['entity_query'] ?? null)) {
                $query['phrase'] = mb_substr(trim($decision->parameters['entity_query']), 0, 160);
                if (in_array($decision->parameters['search_mode'] ?? null, ['contains', 'exact_and_contains'], true)) {
                    $query['search_mode'] = $decision->parameters['search_mode'];
                }
            }
        }
        if ($resource === 'articles') {
            $ref = $decision->parameters['article_ref'] ?? '';
            if (is_string($ref) && preg_match('/^article:[1-9]\d*$/', $ref) === 1) {
                $articleRef = $ref;
            }
            $task = $decision->parameters['task'] ?? '';
            if (is_string($task) && $task !== '') {
                $query['task'] = $task;
            }
            if (isset($decision->parameters['limit_max'])) {
                $query['limit'] = (string) $decision->parameters['limit_max'];
            }
            if (isset($decision->parameters['offset']) && (int) $decision->parameters['offset'] > 0) {
                $query['offset'] = (string) (int) $decision->parameters['offset'];
            }
            foreach (['status', 'projection'] as $key) {
                if (is_string($decision->parameters[$key] ?? null) && $decision->parameters[$key] !== '') {
                    $query[$key] = $decision->parameters[$key];
                }
            }
            if (($decision->parameters['entity_type'] ?? null) === 'article' && is_string($decision->parameters['entity_query'] ?? null)) {
                $query['search'] = mb_substr(trim($decision->parameters['entity_query']), 0, 160);
            }
        }

        return new RetrievalStep($resource, $query, $topicRef, $articleRef);
    }
}
