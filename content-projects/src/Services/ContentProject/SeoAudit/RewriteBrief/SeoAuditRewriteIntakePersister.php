<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionParser;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\SeoAuditDraftOriginRecorder;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\Seo\Services\SeoIssueProjectTaskAssignmentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rewrite intake persistence: the Draft task is created ONLY here, after the AI result for the
 * article was validated (suggested title + focus keyword + Content Brief all non-empty).
 *
 * One transaction: assignment (same dedup / capacity rules as the legacy path, with the AI title and
 * keyword as overrides) + Content Brief (secondary_description) + origin/accepted decision.
 * The SEO Audit reason stays in description / rewrite_notes and is never used as the Content Brief.
 * Exceptions propagate (persistence stage) so the caller can replay the stored AI output without a new AI call.
 */
final class SeoAuditRewriteIntakePersister
{
    public const MAX_BRIEF_CHARS = 2000;

    public function __construct(
        private readonly ?SeoIssueProjectTaskAssignmentService $assignment = null,
        private readonly ?SeoAuditDraftOriginRecorder $origins = null,
        /** Test seam: fn(SeoArticle, int projectId, ?string note, string keyword, string title): array assignment summary */
        private readonly ?\Closure $assigner = null,
        /** Test seam: fn(SeoProject, int siteId, SeoProjectTask, int articleId, list<string> codes, ?int actorId, int runId): void */
        private readonly ?\Closure $originWriter = null,
    ) {}

    /**
     * @param  array<string, mixed>  $item  intake item (article_id, project_id, site_id, audit, note, actor_id)
     * @param  array<string, mixed>  $candidate  validated AI row (keyword, title, description, product_type)
     * @return array{status: string, task_id: int|null, error: string|null, stage: string|null}
     */
    public function persist(int $plannerRunId, array $item, array $candidate, ?int $actorId): array
    {
        $result = static fn (string $status, ?int $taskId = null, ?string $error = null, ?string $stage = null): array => [
            'status' => $status,
            'task_id' => $taskId,
            'error' => $error,
            'stage' => $stage,
        ];

        $keyword = $this->clip(ContentProjectItemIdentity::normalize((string) ($candidate['keyword'] ?? '')), NewContentSuggestionParser::MAX_KEYWORD_CHARS);
        $title = $this->clip(ContentProjectItemIdentity::normalize((string) ($candidate['title'] ?? '')), NewContentSuggestionParser::MAX_KEYWORD_CHARS);
        $brief = trim((string) ($candidate['description'] ?? ''));
        if (mb_strlen($brief) > self::MAX_BRIEF_CHARS) {
            $brief = mb_substr($brief, 0, self::MAX_BRIEF_CHARS - 3).'…';
        }
        if ($keyword === '' || $title === '' || $brief === '') {
            // Never create a Draft without a complete AI result (no legacy fallback).
            return $result(SeoAuditRewriteBriefState::ITEM_FAILED, null, SeoAuditRewriteBriefResultMapper::ERROR_INVALID, SeoAuditRewriteBriefState::STAGE_VALIDATION);
        }

        $projectId = (int) ($item['project_id'] ?? 0);
        $articleId = (int) ($item['article_id'] ?? 0);
        $project = $projectId > 0 ? SeoProject::query()->find($projectId) : null;
        if (! $project instanceof SeoProject || $project->archived_at !== null || ! $project->isDraftPlanning()) {
            return $result(SeoAuditRewriteBriefState::ITEM_SKIPPED, null, 'Draft project is no longer in planning.');
        }
        $article = $articleId > 0
            ? SeoArticle::query()->whereKey($articleId)->notContentArchived()->first()
            : null;
        if (! $article instanceof SeoArticle) {
            return $result(SeoAuditRewriteBriefState::ITEM_SKIPPED, null, 'Article no longer exists or was archived.');
        }

        $audit = is_array($item['audit'] ?? null) ? $item['audit'] : [];
        $note = trim((string) ($item['note'] ?? ($audit['summary'] ?? '')));
        $reasonCodes = array_values(array_map('strval', is_array($audit['codes'] ?? null) ? $audit['codes'] : []));
        $siteId = (int) ($item['site_id'] ?? 0);

        $outcome = $result(SeoAuditRewriteBriefState::ITEM_SKIPPED, null, 'Article is already planned.');

        DB::connection('omi_seo_ai')->transaction(function () use (
            $project, $article, $articleId, $note, $keyword, $title, $brief, $candidate, $reasonCodes, $siteId, $actorId, $plannerRunId, $result, &$outcome
        ): void {
            $summary = $this->assigner !== null
                ? ($this->assigner)($article, (int) $project->getKey(), $note !== '' ? $note : null, $keyword, $title)
                : $this->assignment()->assignArticles(
                    Collection::make([$article]),
                    (int) $project->getKey(),
                    SeoProjectTask::TYPE_REWRITE,
                    SeoProjectTask::REWRITE_MODE_CONTENT,
                    $note !== '' ? $note : null,
                    $keyword,
                    $title,
                );

            if ((int) ($summary['added'] ?? 0) <= 0) {
                // Legitimate skips only; anything unexplained is a persistence failure (replayable).
                $outcome = $result(SeoAuditRewriteBriefState::ITEM_SKIPPED, null, $this->skipReason($summary, $article, (int) $project->getKey()));

                return;
            }

            /** @var SeoProjectTask|null $task */
            $task = SeoProjectTask::query()
                ->where('article_id', $articleId)
                ->where('type', SeoProjectTask::TYPE_REWRITE)
                ->whereNull('archived_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if (! $task instanceof SeoProjectTask) {
                throw new \RuntimeException('Rewrite Draft task was not found after assignment (article '.$articleId.').');
            }

            $task->keyword = $keyword;
            $task->title = $title;
            $task->secondary_description = $brief;
            if (SeoProjectTask::normalizePostType($task->post_type ?? null) === SeoProjectTask::POST_TYPE_PRODUCT) {
                $productType = trim((string) ($candidate['product_type'] ?? ''));
                if ($productType !== '') {
                    $task->loai_san_pham = mb_strlen($productType) > 500 ? mb_substr($productType, 0, 497).'…' : $productType;
                }
            }
            $task->save();

            $taskProject = (int) $task->project_id === (int) $project->getKey()
                ? $project
                : (SeoProject::query()->find((int) $task->project_id) ?? $project);
            if ($this->originWriter !== null) {
                ($this->originWriter)($taskProject, $siteId, $task, $articleId, $reasonCodes, $actorId, $plannerRunId);
            } else {
                $this->origins()->record($taskProject, $siteId, $task, $articleId, $reasonCodes, $actorId, $plannerRunId);
            }

            $outcome = $result(SeoAuditRewriteBriefState::ITEM_READY, (int) $task->getKey());
        });

        return $outcome;
    }

    /**
     * Reason for a legitimate "no insert" outcome. Throws when the assignment reported a duplicate
     * that no active task explains (e.g. a DB constraint error swallowed upstream): that is a
     * persistence failure, never a silent skip.
     *
     * @param  array<string, mixed>  $summary
     */
    private function skipReason(array $summary, SeoArticle $article, int $projectId): string
    {
        if ((int) ($summary['overflow'] ?? 0) > 0) {
            return 'Draft capacity exceeded'.(isset($summary['code']) ? ' ('.$summary['code'].')' : '').'.';
        }
        if ((int) ($summary['domain_mismatch'] ?? 0) > 0) {
            return 'Article site does not match the project.';
        }

        $articleId = (int) $article->getKey();
        $holder = SeoProjectTask::query()->active()->where('article_id', $articleId)->orderBy('id')->first(['id', 'project_id']);
        if ($holder instanceof SeoProjectTask) {
            return 'Article is already planned (task #'.(int) $holder->id.', project #'.(int) $holder->project_id.').';
        }
        if ((int) ($summary['already_in_project'] ?? 0) > 0) {
            return 'Article is already planned in another project or archived.';
        }
        $title = mb_strtolower(trim((string) ($article->title ?? '')));
        if ((int) ($summary['duplicate'] ?? 0) > 0 && $title !== '') {
            $sameSource = SeoProjectTask::query()->active()
                ->where('project_id', $projectId)
                ->where('type', SeoProjectTask::TYPE_REWRITE)
                ->whereRaw('LOWER(TRIM(source_content)) = ?', [$title])
                ->value('id');
            if ($sameSource !== null) {
                return 'Article is already planned (task #'.(int) $sameSource.', same source in this Draft).';
            }
        }

        throw new \RuntimeException(sprintf(
            'Rewrite Draft was not created for article:%d (assignment: added=%d, duplicate=%d) and no active task holds the article.',
            $articleId,
            (int) ($summary['added'] ?? 0),
            (int) ($summary['duplicate'] ?? 0),
        ));
    }

    private function assignment(): SeoIssueProjectTaskAssignmentService
    {
        return $this->assignment ?? app(SeoIssueProjectTaskAssignmentService::class);
    }

    private function origins(): SeoAuditDraftOriginRecorder
    {
        return $this->origins ?? app(SeoAuditDraftOriginRecorder::class);
    }

    private function clip(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
