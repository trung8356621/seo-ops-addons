<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Batch evidence for {@see ContentProjectEditorialStatus} — the ONE loader every consumer
 * (Project listing, Project detail cards/list/filters, Agent outstanding work) uses, so the
 * same task always resolves to the same editorial status everywhere.
 *
 * Reads only existing data: task row, run-item execution history, article review_status /
 * reviewed_at and the append-only approval history. No stored editorial state.
 */
final class ContentProjectEditorialEvidenceLoader
{
    private const APPROVAL_ACTIONS = ['approve', 'archive'];

    /**
     * @param  list<int>  $taskIds
     * @return array<int, array{
     *     task_status: string,
     *     type: string,
     *     article_id: int,
     *     execution_status: string,
     *     generation_completed_at: ?string,
     *     task_created_at: ?string,
     *     review_status: string,
     *     approval_at: ?string,
     *     editorial_status: string,
     * }>
     */
    public static function forTaskIds(array $taskIds): array
    {
        $taskIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $taskIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($taskIds === []) {
            return [];
        }

        $tasks = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach (SeoProjectTask::query()
                ->whereIn('id', $chunk)
                ->get(['id', 'status', 'type', 'article_id', 'created_at']) as $task) {
                $tasks[(int) $task->id] = $task;
            }
        }

        $execution = self::executionByTask(array_keys($tasks));

        $articleIds = [];
        foreach ($tasks as $task) {
            $articleId = (int) ($task->article_id ?? 0);
            if ($articleId > 0) {
                $articleIds[$articleId] = $articleId;
            }
        }
        $approval = self::approvalByArticle(array_values($articleIds));

        $out = [];
        foreach ($tasks as $taskId => $task) {
            $articleId = (int) ($task->article_id ?? 0);
            $exec = $execution[$taskId] ?? ['status' => '', 'success_finished_at' => null];
            $article = $articleId > 0 ? ($approval[$articleId] ?? null) : null;
            $row = [
                'task_status' => (string) ($task->status ?? ''),
                'type' => (string) ($task->type ?? ''),
                'article_id' => $article !== null ? $articleId : 0,
                'execution_status' => $exec['status'],
                'generation_completed_at' => $exec['success_finished_at'],
                'task_created_at' => $task->created_at?->toIso8601String(),
                'review_status' => $article['review_status'] ?? '',
                'approval_at' => $article['approval_at'] ?? null,
            ];
            $row['editorial_status'] = ContentProjectEditorialStatus::resolve($row);
            $out[$taskId] = $row;
        }

        return $out;
    }

    /**
     * Latest real execution status + finish time of the newest successful execution.
     *
     * @param  list<int>  $taskIds
     * @return array<int, array{status: string, success_finished_at: ?string}>
     */
    private static function executionByTask(array $taskIds): array
    {
        if ($taskIds === [] || ! Schema::connection('omi_seo_ai')->hasTable('seo_project_run_items')) {
            return [];
        }

        $items = [];
        foreach (array_chunk($taskIds, 1000) as $chunk) {
            foreach (SeoProjectRunItem::query()
                ->whereIn('task_id', $chunk)
                ->orderByDesc('id')
                ->get(['id', 'task_id', 'run_id', 'status', 'started_at', 'finished_at']) as $item) {
                $items[] = [
                    'id' => (int) $item->id,
                    'task_id' => (int) $item->task_id,
                    'run_id' => (int) $item->run_id,
                    'status' => (string) $item->status,
                    'started_at' => $item->started_at?->toIso8601String(),
                    'finished_at' => $item->finished_at?->toIso8601String(),
                    'lazy_bulk' => false,
                ];
            }
        }
        usort($items, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        $latest = ContentProjectRunItemEvidenceIndex::partition($items, null, null)['latest_execution_by_task'];

        $out = [];
        foreach ($latest as $taskId => $item) {
            $out[(int) $taskId] = [
                'status' => strtolower(trim((string) ($item['status'] ?? ''))),
                'success_finished_at' => null,
            ];
        }
        foreach ($items as $item) {
            $taskId = $item['task_id'];
            if (! in_array(strtolower($item['status']), ['success', 'completed'], true) || $item['finished_at'] === null) {
                continue;
            }
            $out[$taskId] ??= ['status' => '', 'success_finished_at' => null];
            if ($out[$taskId]['success_finished_at'] === null) {
                // Newest-first: first success seen is the latest successful generation.
                $out[$taskId]['success_finished_at'] = $item['finished_at'];
            }
        }

        return $out;
    }

    /**
     * Current review status + newest approval evidence (re-approval rows, archive event,
     * or the first-approval stamp). Count of approval rows is never used.
     *
     * @param  list<int>  $articleIds
     * @return array<int, array{review_status: string, approval_at: ?string}>
     */
    private static function approvalByArticle(array $articleIds): array
    {
        if ($articleIds === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($articleIds, 1000) as $chunk) {
            foreach (SeoArticle::query()->whereIn('id', $chunk)->get(['id', 'review_status', 'reviewed_at']) as $article) {
                $out[(int) $article->id] = [
                    'review_status' => strtolower(trim((string) ($article->review_status ?? ''))),
                    'approval_at' => $article->reviewed_at?->toIso8601String(),
                ];
            }

            $reviewTable = (new SeoArticleReview)->getTable();
            if (! Schema::connection((new SeoArticleReview)->getConnectionName())->hasTable($reviewTable)) {
                continue;
            }
            foreach (SeoArticleReview::query()
                ->whereIn('article_id', $chunk)
                ->whereIn('action_type', self::APPROVAL_ACTIONS)
                ->groupBy('article_id')
                ->selectRaw('article_id, MAX(created_at) as last_approval_at')
                ->get() as $review) {
                $articleId = (int) $review->article_id;
                if (! isset($out[$articleId]) || $review->last_approval_at === null) {
                    continue;
                }
                $last = ContentProjectEditorialStatus::parse((string) $review->last_approval_at);
                $current = ContentProjectEditorialStatus::parse($out[$articleId]['approval_at']);
                if ($last !== null && ($current === null || $last->greaterThan($current))) {
                    $out[$articleId]['approval_at'] = $last->toIso8601String();
                }
            }
        }

        return $out;
    }
}
