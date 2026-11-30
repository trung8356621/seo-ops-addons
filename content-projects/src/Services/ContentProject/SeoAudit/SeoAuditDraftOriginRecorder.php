<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit;

use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Illuminate\Support\Facades\DB;

/**
 * Origin + accepted decision for an SEO Audit Draft item (shared by the sync Improve path and the
 * AI Rewrite intake persister, so both write the same provenance).
 */
final class SeoAuditDraftOriginRecorder
{
    public function __construct(
        private readonly SeoAuditSuggestionDecisionService $decisions,
    ) {}

    /**
     * @param  list<string>  $reasonCodes
     */
    public function record(
        SeoProject $project,
        int $siteId,
        SeoProjectTask $task,
        int $articleId,
        array $reasonCodes,
        ?int $actorId,
        ?int $plannerRunId = null,
    ): void {
        DB::connection('omi_seo_ai')->transaction(function () use ($project, $siteId, $task, $articleId, $reasonCodes, $actorId, $plannerRunId): void {
            SeoContentProjectItemOrigin::query()->updateOrCreate(
                ['project_task_id' => (int) $task->getKey()],
                [
                    'project_id' => (int) $project->getKey(),
                    'planner_run_id' => $plannerRunId !== null && $plannerRunId > 0 ? $plannerRunId : null,
                    'source_type' => SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT,
                    'source_article_id' => $articleId,
                    'source_finding_ids' => [],
                    'reason_codes' => array_values($reasonCodes),
                    'source_fingerprint' => SeoContentProjectItemOrigin::fingerprint(
                        SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT,
                        $articleId,
                        $reasonCodes,
                    ),
                    'created_at' => now(),
                ],
            );

            $this->decisions->markAccepted($project, $articleId, $actorId, meta: [
                'task_id' => (int) $task->getKey(),
                'task_type' => (string) $task->type,
                'planner_run_id' => $plannerRunId,
            ], siteId: $siteId > 0 ? $siteId : null);
        });
    }
}
