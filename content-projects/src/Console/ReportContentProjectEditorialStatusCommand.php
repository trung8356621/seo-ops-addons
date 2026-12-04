<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialEvidenceLoader;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialStatus;

/**
 * READ-ONLY report of Content Project editorial status (Normal / Cần biên tập / Đã biên tập)
 * from real Generate evidence + approval history. Editorial status is derived, never stored,
 * so existing data needs no repair: this command only shows what the UI will display.
 *
 * Examples:
 *   php artisan content-project:editorial-status-report --month=2026-08
 *   php artisan content-project:editorial-status-report --task=437 --task=423 --task=3346
 */
final class ReportContentProjectEditorialStatusCommand extends Command
{
    protected $signature = 'content-project:editorial-status-report
        {--month= : Planning month YYYY-MM (project.month)}
        {--project=* : Project id(s)}
        {--task=* : Content Project Item (task) id(s) — prints per-item evidence}';

    protected $description = 'Read-only: editorial status counters + per-item evidence (no writes, no AI).';

    public function handle(): int
    {
        $taskIds = array_values(array_filter(array_map('intval', (array) $this->option('task'))));
        if ($taskIds !== []) {
            $this->reportTasks($taskIds);
        }

        $projectIds = array_values(array_filter(array_map('intval', (array) $this->option('project'))));
        $month = trim((string) $this->option('month'));
        if ($projectIds === [] && $month === '' && $taskIds === []) {
            $this->error('Pass --month, --project or --task.');

            return self::INVALID;
        }

        if ($projectIds !== [] || $month !== '') {
            $query = SeoProject::query()->with('user:id,name')->whereNull('archived_at');
            if ($projectIds !== []) {
                $query->whereIn('id', $projectIds);
            }
            if ($month !== '') {
                $query->where('month', 'like', $month.'%');
            }
            $this->reportProjects($query->orderBy('id')->get()->all());
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<SeoProject>  $projects
     */
    private function reportProjects(array $projects): void
    {
        $rows = [];
        foreach ($projects as $project) {
            $tasks = SeoProjectTask::query()
                ->where('project_id', (int) $project->id)
                ->planned()
                ->get(['id', 'publishing_queued_at', 'content_manager_reviewed_at'])
                ->all();
            $evidence = ContentProjectEditorialEvidenceLoader::forTaskIds(
                array_map(static fn (SeoProjectTask $t): int => (int) $t->id, $tasks),
            );
            $counts = ContentProjectEditorialStatus::count(array_values($evidence));
            $queue = count(array_filter($tasks, static fn (SeoProjectTask $t): bool => $t->publishing_queued_at !== null));
            $cmStamped = count(array_filter($tasks, static fn (SeoProjectTask $t): bool => $t->content_manager_reviewed_at !== null));
            $rows[] = [
                (int) $project->id,
                mb_substr((string) $project->name, 0, 30),
                (string) ($project->user?->name ?? '—'),
                count($tasks),
                $counts[ContentProjectEditorialStatus::NORMAL],
                $counts[ContentProjectEditorialStatus::NEEDS_EDITING],
                $counts[ContentProjectEditorialStatus::EDITED],
                $queue,
                $cmStamped,
            ];
        }

        $this->table(
            ['project', 'name', 'writer', 'items', 'Normal', 'Cần biên tập', 'Đã biên tập', 'in queue', 'CM-saved'],
            $rows,
        );
    }

    /**
     * @param  list<int>  $taskIds
     */
    private function reportTasks(array $taskIds): void
    {
        $evidence = ContentProjectEditorialEvidenceLoader::forTaskIds($taskIds);
        $rows = [];
        foreach ($taskIds as $taskId) {
            $row = $evidence[$taskId] ?? null;
            if ($row === null) {
                $rows[] = [$taskId, '—', '—', '—', '—', '—', '—', '—', 'not found'];

                continue;
            }
            $rows[] = [
                $taskId,
                $row['type'],
                $row['task_status'],
                $row['article_id'] ?: '—',
                $row['execution_status'] !== '' ? $row['execution_status'] : '—',
                $row['generation_completed_at'] ?? '—',
                $row['review_status'] !== '' ? $row['review_status'] : '—',
                $row['approval_at'] ?? '—',
                $row['editorial_status'],
            ];
        }

        $this->table(
            ['task', 'type', 'task status', 'article', 'latest exec', 'generated at', 'review', 'approval at', 'editorial'],
            $rows,
        );
    }
}
