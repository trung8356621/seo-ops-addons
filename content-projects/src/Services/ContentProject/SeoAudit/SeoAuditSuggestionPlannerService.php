<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectPlannerRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Planner\ContentProjectPlannerRunService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefFeature;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefPlanningStage;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectTaskPostTypeRecheckService;
use Omnichannel\Addons\Seo\Services\SeoIssueProjectTaskAssignmentService;
use Omnichannel\Addons\WordPress\Services\SitePrimaryLanguageService;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Write path: Existing Content suggestions → Draft Content Project items.
 * Uses SeoIssueProjectTaskAssignmentService (shared with Agent action).
 */
final class SeoAuditSuggestionPlannerService
{
    public function __construct(
        private readonly SeoAuditExistingContentSuggestionService $suggestions,
        private readonly SeoAuditSuggestionDecisionService $decisions,
        private readonly SeoIssueProjectTaskAssignmentService $assignment,
        private readonly ContentProjectPlannerRunService $plannerRuns,
        private readonly ?SeoAuditRewriteBriefPlanningStage $rewriteBriefStage = null,
        private readonly ?SeoAuditDraftOriginRecorder $originRecorder = null,
        private readonly ?SeoAuditRewriteBriefState $rewriteBriefState = null,
    ) {}

    private function originRecorder(): SeoAuditDraftOriginRecorder
    {
        return $this->originRecorder ?? new SeoAuditDraftOriginRecorder($this->decisions);
    }

    private function rewriteBriefState(): SeoAuditRewriteBriefState
    {
        return $this->rewriteBriefState ?? new SeoAuditRewriteBriefState;
    }

    private function rewriteBriefStage(): SeoAuditRewriteBriefPlanningStage
    {
        return $this->rewriteBriefStage ?? app(SeoAuditRewriteBriefPlanningStage::class);
    }

    /**
     * Shared Rewrite entry (Tạo nháp cải thiện / Thêm vào Draft / Thêm đã chọn / Fill MCP / Idea candidates):
     * queue the selected article ids for the Shared Planning Pipeline (Prompt #25 V2, ≤ 5 per request).
     * No Draft task is created here — only after a valid AI result (SeoAuditRewriteIntakePersister).
     * A stage failure queues nothing and never falls back to a legacy Draft.
     *
     * @param  list<array<string, mixed>>  $rewriteRows  pre-validated rows from addToDraftProject
     * @return array<string, mixed>
     */
    private function queueRewriteIntake(SeoProject $project, Site $site, array $rewriteRows, ?int $plannerRunId, ?int $actorId): array
    {
        if ($rewriteRows === []) {
            return ['queued' => 0, 'reason' => 'no_rewrite_rows'];
        }

        try {
            return $this->rewriteBriefStage()->planIntake($project, $site, $rewriteRows, $plannerRunId, $actorId);
        } catch (\Throwable $e) {
            report($e);

            return ['queued' => 0, 'reason' => 'stage_failed', 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /**
     * @param  list<array{article_id:int, action?:string, reason_codes?:list<string>, recommendation_summary?:string}>  $rows
     * @return array{
     *   added:int,
     *   already_planned:int,
     *   dismissed_skipped:int,
     *   ineligible:int,
     *   domain_mismatch:int,
     *   overflow:int,
     *   duplicate:int,
     *   queued_rewrite:int,
     *   task_ids: list<int>
     * }
     *
     * When the AI Rewrite brief flag is on, Rewrite rows are NOT persisted here: they are validated and
     * queued (queued_rewrite); the Draft task appears only after a valid AI result. Improve is unchanged.
     */
    public function addToDraftProject(
        SeoProject $project,
        Site $site,
        array $rows,
        ?int $actorId = null,
        ?int $plannerRunId = null,
        bool $planRewriteBriefs = true,
    ): array {
        $totals = [
            'added' => 0,
            'already_planned' => 0,
            'dismissed_skipped' => 0,
            'ineligible' => 0,
            'domain_mismatch' => 0,
            'overflow' => 0,
            'duplicate' => 0,
            'queued_rewrite' => 0,
            'task_ids' => [],
        ];

        if (! $project->isDraftPlanning()) {
            $totals['ineligible'] = count($rows);

            return $totals;
        }

        $rewriteIntake = SeoAuditRewriteBriefFeature::enabled();
        $openIntake = $rewriteIntake
            ? array_fill_keys($this->rewriteBriefState()->openIntakeArticleIds((int) $project->getKey()), true)
            : [];
        $rewriteRows = [];

        $siteId = (int) $site->getKey();
        if ($siteId <= 0) {
            $totals['ineligible'] = count($rows);

            return $totals;
        }

        $dismissed = $this->decisions->dismissedArticleIds($project);
        $taskIds = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                $totals['ineligible']++;

                continue;
            }

            $articleId = (int) ($row['article_id'] ?? 0);
            if ($articleId <= 0) {
                $totals['ineligible']++;

                continue;
            }

            if (isset($dismissed[$articleId])) {
                $totals['dismissed_skipped']++;

                continue;
            }

            $article = SeoArticle::query()
                ->whereKey($articleId)
                ->where('site_id', $siteId)
                ->notContentArchived()
                ->first();

            if (! $article instanceof SeoArticle) {
                $totals['ineligible']++;

                continue;
            }

            $taskType = $this->normalizeAction($row['action'] ?? $row['suggested_action'] ?? null);
            $reasonCodes = array_values(array_map('strval', $row['reason_codes'] ?? []));
            $note = trim((string) ($row['recommendation_summary'] ?? ''));
            if ($note === '') {
                $note = $this->suggestions->recommendationSummary(
                    $taskType === SeoProjectTask::TYPE_REWRITE
                        ? SeoAuditExistingContentSuggestionService::ACTION_REWRITE
                        : SeoAuditExistingContentSuggestionService::ACTION_IMPROVE,
                    $reasonCodes,
                );
            }

            if ($rewriteIntake && $taskType === SeoProjectTask::TYPE_REWRITE) {
                // Validate only — persistence waits for a valid AI result (title + keyword + Content Brief).
                if (isset($openIntake[$articleId]) || $this->assignment->articleAssignedContentProjectId($article) !== null) {
                    $totals['already_planned']++;

                    continue;
                }
                $openIntake[$articleId] = true;
                $rewriteRows[] = [
                    'article_id' => $articleId,
                    'site_id' => $siteId,
                    'post_type' => (string) app(ContentProjectTaskPostTypeRecheckService::class)->resolveCanonicalForArticle($article),
                    'note' => $note,
                    'audit' => [
                        'codes' => $reasonCodes,
                        'labels' => array_values(array_map('strval', $row['reason_labels'] ?? [])),
                        'summary' => $note,
                    ],
                ];

                continue;
            }

            $summary = $this->assignment->assignArticles(
                Collection::make([$article]),
                (int) $project->getKey(),
                $taskType,
                $taskType === SeoProjectTask::TYPE_REWRITE ? SeoProjectTask::REWRITE_MODE_CONTENT : null,
                $note,
            );

            $added = (int) ($summary['added'] ?? 0);
            $dup = (int) ($summary['duplicate'] ?? 0);
            $already = (int) ($summary['already_in_project'] ?? 0);

            $totals['added'] += $added;
            $totals['duplicate'] += $dup;
            $totals['already_planned'] += $already + $dup;
            $totals['domain_mismatch'] += (int) ($summary['domain_mismatch'] ?? 0);
            $totals['overflow'] += (int) ($summary['overflow'] ?? 0);

            if ($added <= 0) {
                continue;
            }

            $task = SeoProjectTask::query()
                ->where('project_id', (int) $project->getKey())
                ->where('article_id', $articleId)
                ->whereNull('archived_at')
                ->orderByDesc('id')
                ->first();

            if (! $task instanceof SeoProjectTask) {
                continue;
            }

            $taskIds[] = (int) $task->getKey();
            $this->recordOriginAndAccepted($project, $site, $task, $articleId, $reasonCodes, $actorId, $plannerRunId);
        }

        $totals['task_ids'] = array_values(array_unique($taskIds));

        if ($planRewriteBriefs) {
            $totals['rewrite_brief'] = $this->queueRewriteIntake($project, $site, $rewriteRows, $plannerRunId, $actorId);
            $totals['queued_rewrite'] = (int) ($totals['rewrite_brief']['queued'] ?? 0);
        } else {
            // Caller (fillSuggestions) queues after its run summary is saved.
            $totals['rewrite_rows'] = $rewriteRows;
        }

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function fillSuggestions(
        SeoProject $project,
        Site $site,
        array $filters,
        int|string $limit,
        ?int $actorId = null,
    ): array {
        if (! $project->isDraftPlanning()) {
            return [
                'requested' => 0,
                'matched' => 0,
                'added' => 0,
                'already_planned' => 0,
                'dismissed_skipped' => 0,
                'unavailable' => 0,
                'ineligible' => 0,
                'domain_mismatch' => 0,
                'overflow' => 0,
                'duplicate' => 0,
                'task_ids' => [],
                'planner_run_id' => null,
                'blocked' => 'not_draft',
            ];
        }

        $filters = SeoAuditSuggestionFilterSet::normalize($filters);
        $cap = is_string($limit) && strtolower($limit) === 'all'
            ? 500
            : max(1, (int) $limit);

        $matched = $this->suggestions->countMatched($project, $site, $filters);
        $eligible = $this->suggestions->eligibleForFill($project, $site, $filters, $cap);
        $rows = array_map(static fn (array $c): array => [
            'article_id' => (int) $c['article_id'],
            'action' => (string) ($c['suggested_action'] ?? SeoAuditExistingContentSuggestionService::ACTION_IMPROVE),
            'reason_codes' => $c['reason_codes'] ?? [],
            'reason_labels' => $c['reason_labels'] ?? [],
            'recommendation_summary' => (string) ($c['recommendation_summary'] ?? ''),
        ], $eligible);

        $run = $this->plannerRuns->recordExecuted(
            $project,
            SeoContentProjectPlannerRun::SOURCE_SEO_AUDIT,
            $cap,
            SeoAuditSuggestionFilterSet::snapshot(
                $filters,
                $this->resolvedPrimaryLanguage($site),
                (int) $site->getKey(),
            ),
            [
                'matched_count' => $matched,
                'added_count' => 0,
                'skipped_count' => 0,
            ],
            $actorId,
        );

        $totals = $this->addToDraftProject($project, $site, $rows, $actorId, (int) $run->getKey(), false);
        $rewriteRows = is_array($totals['rewrite_rows'] ?? null) ? $totals['rewrite_rows'] : [];
        unset($totals['rewrite_rows']);
        $added = (int) ($totals['added'] ?? 0);
        $unavailable = max(0, $cap - $added - count($rewriteRows));
        $skipped = (int) ($totals['already_planned'] ?? 0)
            + (int) ($totals['dismissed_skipped'] ?? 0)
            + (int) ($totals['ineligible'] ?? 0);

        $run->result_summary = array_merge(
            is_array($run->result_summary) ? $run->result_summary : [],
            [
                'kind' => SeoContentProjectPlannerRun::KIND_EXECUTED,
                'matched_count' => $matched,
                'added_count' => $added,
                'queued_rewrite_count' => count($rewriteRows),
                'skipped_count' => $skipped,
                'unavailable_count' => $unavailable,
                'already_planned' => (int) ($totals['already_planned'] ?? 0),
                'dismissed_skipped' => (int) ($totals['dismissed_skipped'] ?? 0),
            ],
        );
        $run->save();

        // After the run summary is saved: rewrite_brief state is merged into the same run row.
        $totals['rewrite_brief'] = $this->queueRewriteIntake($project, $site, $rewriteRows, (int) $run->getKey(), $actorId);
        $totals['queued_rewrite'] = (int) ($totals['rewrite_brief']['queued'] ?? 0);

        return array_merge($totals, [
            'requested' => $cap,
            'matched' => $matched,
            'unavailable' => $unavailable,
            'planner_run_id' => (int) $run->getKey(),
            'filter_snapshot' => $run->configuration_snapshot,
        ]);
    }

    /**
     * @param  list<string>  $reasonCodes
     */
    private function recordOriginAndAccepted(
        SeoProject $project,
        Site $site,
        SeoProjectTask $task,
        int $articleId,
        array $reasonCodes,
        ?int $actorId,
        ?int $plannerRunId = null,
    ): void {
        $this->originRecorder()->record($project, (int) $site->getKey(), $task, $articleId, $reasonCodes, $actorId, $plannerRunId);
    }

    private function resolvedPrimaryLanguage(Site $site): ?string
    {
        $svc = app(SitePrimaryLanguageService::class);

        return $svc->resolvePrimaryLanguage($site) ?? $svc->seedCandidate($site);
    }

    private function normalizeAction(mixed $value): string
    {
        $action = strtolower(trim((string) $value));

        return $action === SeoAuditExistingContentSuggestionService::ACTION_REWRITE
            || $action === SeoProjectTask::TYPE_REWRITE
            ? SeoProjectTask::TYPE_REWRITE
            : SeoProjectTask::TYPE_IMPROVE;
    }
}
