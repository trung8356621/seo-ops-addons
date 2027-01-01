<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActionEffects;

/**
 * What every Manager workflow action changes, at its highest effect. Same names as Desktop
 * (desktop-agent/src/shared/agent-run-contract.js). ManagerActionEffectsTest compares this table with the routes of the
 * workflows, so a new action cannot be forgotten: until it is listed it is refused while a prohibition is in force.
 */
final class ManagerActionEffects implements ExternalAgentManagerActionEffects
{
    /** Every effect that writes business data; `spends_quota` alone writes nothing. */
    public const WRITES = [
        'creates_draft', 'creates_session', 'reserves_keywords', 'changes_plan', 'supersedes_plan', 'changes_prepare', 'approves',
        'creates_task', 'changes_owner', 'changes_article', 'sends_wordpress', 'changes_settings', 'imports_keywords', 'deletes',
    ];

    public const CONSTRAINTS = [
        'simulate_only' => self::WRITES,
        'no_assign' => ['creates_task', 'changes_owner'],
        'no_approve' => ['approves', 'supersedes_plan'],
        'no_publish' => ['sends_wordpress'],
        'no_settings_change' => ['changes_settings'],
        'no_spend' => ['spends_quota'],
    ];

    /** Reads: nothing is written, whatever the HTTP method. */
    private const READS = [
        'content-plans' => ['stats', 'list', 'show', 'history', 'writers'],
        'quarantine' => ['list'],
        'keyword-store' => ['overview', 'site', 'search', 'show'],
        'link-pool' => ['list', 'candidates', 'targets', 'needs'],
        'seo-audit' => ['overview', 'drafts', 'publish-preview'],
        'plan-v2' => ['context', 'dependencies', 'quick-fix-status'],
        'topic-groups' => ['status'],
        'generation' => ['queue', 'item', 'step-input', 'image-input', 'audit-read', 'article-images', 'article-image-preview'],
        'foundation' => ['status', 'overview', 'review', 'scope', 'remediation', 'strategy', 'agent-context', 'link-preview', 'metrics', 'inventory-export', 'auto-allow-preview', 'tag-index',
            'tags-status', 'tags-plan', 'tags-review', 'site-context', 'topic-proposals', 'review-structure', 'strategy-swap-preview'],
        'industry' => ['overview', 'site-summaries', 'workspace', 'group-proposal', 'site-status', 'payload', 'prepare-seed', 'skill-catalog', 'skill-catalog-scaffold', 'summary', 'direction-context',
            'direction-history', 'facts', 'facts-history', 'facts-articles', 'facts-seen', 'facts-websites', 'facts-evidence'],
        'planning' => ['bootstrap', 'overview', 'gsc-status', 'gsc-mapping-preview', 'gsc-run-status', 'settings', 'sessions', 'session-show', 'agent-context', 'agent-manual', 'agent-validate', 'agent-validate-ideas',
            'catalog', 'keyword-search', 'article-search', 'plans', 'plan-show', 'plan-candidates', 'ideas', 'ideas-history', 'execution-preview', 'archive-progress', 'link-validate', 'rank-preview', 'history',
            'history-compare', 'compatibility', 'session-board', 'session-agent-context', 'session-work-plan', 'session-handoff-preview', 'schedule', 'history-sessions', 'prepare-readiness', 'session-export',
            'plan-simulate', 'prepare-audit', 'prepare-impact', 'idea-context', 'idea-basis'],
        'market-research' => ['status', 'overview', 'queue', 'session', 'agent-input', 'history', 'snapshot', 'compare', 'export-preview', 'contract', 'gsc-queries', 'notices', 'tools', 'finding-history'],
        'api-evidence' => ['capabilities', 'discovery-task', 'evidence', 'aggregate', 'quota'],
    ];

    private const WRITE_ACTIONS = [
        'content-plans' => [
            'create' => ['creates_draft', 'changes_plan', 'reserves_keywords'], 'ideas' => ['creates_draft', 'changes_plan'], 'edit' => ['changes_plan'], 'exclude' => ['changes_plan'],
            'include' => ['changes_plan', 'reserves_keywords'], 'quarantine' => ['changes_plan', 'deletes'], 'cancel' => ['changes_plan', 'deletes'], 'publish' => ['creates_task', 'changes_owner', 'approves', 'changes_plan'],
        ],
        'quarantine' => ['add' => ['changes_prepare', 'deletes'], 'restore' => ['changes_prepare']],
        'link-pool' => [
            'replenish' => ['changes_plan'], 'match-plan' => ['changes_plan'], 'match-tasks' => ['changes_plan', 'changes_article'], 'unmatch' => ['changes_plan'], 'verify' => ['changes_plan'], 'set-links' => ['changes_plan'],
        ],
        'seo-audit' => [
            'edit' => ['creates_draft', 'changes_plan'], 'review' => ['approves', 'changes_plan'], 'remove' => ['changes_plan', 'deletes'], 'publish' => ['creates_task', 'changes_owner', 'approves', 'changes_plan'],
        ],
        'plan-v2' => [
            'hydrate' => ['changes_prepare', 'spends_quota'], 'apply' => ['changes_prepare', 'approves', 'changes_plan', 'imports_keywords'],
            'quick-fix-start' => ['changes_article', 'approves', 'spends_quota'], 'quick-fix-retry' => ['changes_article', 'spends_quota'], 'quick-fix-cancel' => ['changes_plan'],
        ],
        'topic-groups' => ['prepare' => ['changes_prepare', 'spends_quota']],
        'generation' => [
            'submit' => ['changes_article'], 'concept-save' => ['creates_draft', 'changes_article'], 'image-submit' => ['changes_article'], 'audit-apply' => ['changes_article'],
            'article-images-plan' => ['creates_draft', 'changes_article'], 'article-image-submit' => ['changes_article'], 'article-image-decide' => ['approves', 'changes_article'],
        ],
        'foundation' => [
            'start' => ['creates_session', 'changes_prepare'], 'batch' => ['changes_prepare'], 'retrieve' => ['changes_prepare'], 'auto-allow' => ['approves', 'changes_prepare'], 'propose' => ['creates_draft', 'changes_prepare'],
            'decide' => ['approves', 'changes_prepare'], 'keyword-edit' => ['changes_prepare'], 'apply' => ['approves', 'changes_prepare'], 'retry' => ['approves', 'changes_prepare'], 'verify' => ['approves', 'changes_prepare'],
            'merge-pending' => ['changes_prepare'], 'semantic-groups' => ['changes_prepare', 'spends_quota'], 'tags-scan' => ['changes_prepare'], 'tags-save' => ['approves', 'changes_prepare'],
            'tags-resolve' => ['approves', 'changes_prepare'], 'tags-resolve-batch' => ['approves', 'changes_prepare'], 'strategy-save' => ['creates_draft', 'changes_prepare'], 'strategy-activate' => ['approves', 'changes_prepare'],
            'strategy-close-draft' => ['changes_prepare', 'deletes'], 'strategy-swap' => ['approves', 'changes_prepare'], 'direction' => ['approves', 'changes_prepare'], 'ratio' => ['approves', 'changes_prepare', 'changes_settings'],
            'link-apply' => ['changes_article'], 'link-sync' => ['sends_wordpress', 'changes_article'], 'synthesize' => ['creates_draft', 'changes_prepare'], 'doubt-resolve' => ['approves', 'changes_prepare'],
            'orientation-save' => ['creates_draft', 'changes_prepare'], 'orientation-confirm' => ['approves', 'changes_prepare'], 'orientation-dismiss-additions' => ['changes_prepare'],
        ],
        'industry' => [
            // Prompts are compiled into stored records, so they are not counted as reads.
            'compile-prompt' => ['creates_draft', 'changes_prepare'], 'skill-catalog-compile-prompt' => ['creates_draft', 'changes_prepare'],
            'generate' => ['creates_draft', 'changes_prepare', 'spends_quota'], 'persist' => ['approves', 'changes_prepare'], 'activate' => ['approves', 'changes_prepare'],
            'group-proposal-save' => ['creates_draft', 'changes_prepare'], 'group-proposal-confirm' => ['approves', 'changes_prepare'], 'bind-site' => ['changes_prepare', 'changes_settings'],
            'confirm-site' => ['approves', 'changes_prepare'], 'confirm-setup' => ['approves', 'changes_prepare'], 'skill-catalog-save' => ['creates_draft', 'changes_prepare'], 'skill-catalog-activate' => ['approves', 'changes_prepare'],
            'direction-draft-save' => ['creates_draft', 'changes_prepare'], 'direction-confirm' => ['approves', 'changes_prepare'], 'direction-keep' => ['approves', 'changes_prepare'],
            'facts-save' => ['approves', 'changes_prepare'], 'facts-scan' => ['changes_prepare'],
        ],
        'planning' => [
            'gsc-mapping-confirm' => ['changes_settings'], 'gsc-sync' => ['changes_prepare', 'spends_quota'], 'gsc-sync-all' => ['changes_prepare', 'spends_quota'], 'gsc-retry' => ['changes_prepare', 'spends_quota'],
            'gsc-retry-failed' => ['changes_prepare', 'spends_quota'], 'gsc-blank' => ['changes_prepare'], 'settings-save' => ['changes_settings'],
            'session-create' => ['creates_session', 'changes_plan'], 'session-revise' => ['changes_plan'], 'session-approve' => ['approves', 'supersedes_plan', 'changes_plan'], 'session-cancel' => ['changes_plan', 'deletes'],
            'agent-persist' => ['creates_draft', 'changes_plan'], 'plan-create' => ['creates_draft', 'changes_plan', 'reserves_keywords'], 'plan-add-items' => ['changes_plan', 'reserves_keywords'],
            'plan-approve-item' => ['approves', 'changes_plan'], 'plan-save-proposal' => ['changes_plan'], 'plan-approve-bulk' => ['approves', 'changes_plan'], 'plan-remove-item' => ['changes_plan', 'deletes'],
            'ideas-add' => ['creates_draft'], 'ideas-intake' => ['creates_draft'], 'ideas-generate' => ['creates_draft', 'changes_plan', 'reserves_keywords'], 'ideas-consume' => ['changes_plan'],
            'ideas-propose' => ['changes_plan', 'reserves_keywords'], 'execution-confirm' => ['creates_task', 'changes_owner', 'changes_plan'], 'execution-cancel' => ['deletes', 'changes_owner', 'changes_plan'],
            'link-attach' => ['changes_plan'], 'rank-dispatch' => ['spends_quota', 'changes_prepare'],
            'session-start' => ['creates_session', 'changes_plan'], 'session-advance' => ['creates_draft', 'changes_plan', 'reserves_keywords', 'changes_prepare'], 'session-retry' => ['changes_plan'],
            'session-agent-result' => ['creates_draft', 'changes_plan', 'reserves_keywords'], 'session-adjust' => ['changes_plan', 'reserves_keywords'], 'session-reanalyze' => ['changes_plan', 'reserves_keywords', 'deletes'],
            'session-deploy' => ['approves', 'creates_task', 'changes_owner', 'changes_plan'], 'session-approve-plan' => ['approves', 'supersedes_plan', 'changes_plan'], 'session-work-plan-decide' => ['approves', 'changes_plan'],
            // Reads Prepare for the Agent, but records every read on the session.
            'session-context-read' => ['changes_plan'], 'session-work-plan-assess' => ['creates_draft', 'changes_plan'],
            'session-handoff' => ['creates_task', 'changes_owner', 'changes_plan'], 'schedule-deploy' => ['creates_task', 'changes_owner', 'changes_plan'], 'standalone-deploy' => ['creates_task', 'changes_owner', 'changes_plan'],
        ],
        'market-research' => [
            'serp-quick-audit' => ['changes_prepare', 'spends_quota'], 'start' => ['creates_session', 'changes_prepare'], 'refresh' => ['creates_session', 'changes_prepare'], 'claim' => ['changes_prepare'],
            'submit' => ['creates_draft', 'changes_prepare'], 'import' => ['creates_draft', 'changes_prepare'], 'acknowledge-gaps' => ['approves', 'changes_prepare'], 'apply-audit' => ['approves', 'changes_prepare'],
            'review-decision' => ['approves', 'changes_prepare'], 'sync-summary' => ['changes_prepare'], 'revise' => ['creates_draft', 'changes_prepare'], 'approve' => ['approves', 'changes_prepare'],
            'request-changes' => ['changes_prepare'], 'reject' => ['approves', 'changes_prepare'], 'reopen' => ['changes_prepare'], 'cancel' => ['changes_prepare', 'deletes'], 'export' => ['changes_prepare'],
            'notice-dismiss' => ['changes_settings'], 'opinion' => ['changes_prepare'], 'restore-finding' => ['approves', 'changes_prepare'],
        ],
        'api-evidence' => [
            'capability-propose' => ['creates_draft', 'changes_prepare'], 'serp' => ['changes_prepare', 'spends_quota'], 'engine' => ['changes_prepare', 'spends_quota'], 'recover' => ['changes_prepare', 'spends_quota'],
        ],
    ];

    public function effects(string $workflow, string $action): ?array
    {
        return in_array($action, self::READS[$workflow] ?? [], true) ? [] : (self::WRITE_ACTIONS[$workflow][$action] ?? null);
    }

    public function constraints(): array
    {
        return self::CONSTRAINTS;
    }

    /** @return list<string> workflow.action of everything declared */
    public static function declared(): array
    {
        $out = [];
        foreach (self::READS as $w => $actions) {
            foreach ($actions as $a) {
                $out[] = $w.'.'.$a;
            }
        }
        foreach (self::WRITE_ACTIONS as $w => $actions) {
            foreach (array_keys($actions) as $a) {
                $out[] = $w.'.'.$a;
            }
        }

        return $out;
    }
}
