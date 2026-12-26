<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;

/**
 * The one duplicate check of every path that creates a new-article task (Web Assign, drafts, sync, Agent, Planning):
 * one website never gets two new articles for the same keyword.
 *
 * Taken = a task that writes a new article for the keyword (not cancelled or deleted; an archived one counts when it
 * has an article: that page is then rewritten, not written twice), or a keyword an open plan still holds. The keyword identity is the one of the Keyword
 * table: case, accents and spacing are ignored, đ differs from d. A task without a website is not checked: its website
 * is chosen later.
 */
final class ContentProjectKeywordGuard
{
    private const C = 'omi_seo_ai';

    private const CLAIMS = 'seo_task_keyword_claims';

    public static function key(string $keyword): string
    {
        $text = mb_strtolower(Keyword::normalizeFocusPhrase($keyword));
        $text = Str::ascii(str_replace('đ', 'dzqz', $text));

        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower($text)));
    }

    /** The keyword a task writes for: its keyword, else its source content (Web Assign keeps the phrase there). */
    public static function keywordOf(?string $keyword, ?string $sourceContent): string
    {
        $keyword = trim((string) $keyword);

        return $keyword !== '' ? $keyword : trim((string) $sourceContent);
    }

    /**
     * Who already has the keyword on this website; null when it is free.
     *
     * @param  int|null  $planItemId  the plan item being handed over: its own reservation is not a conflict
     * @return array{source: string, keyword: string, task_id: ?int, project_id: ?int, plan_ref: ?string, plan_item_id: ?int}|null
     */
    public function conflict(int $siteId, string $keyword, ?int $planItemId = null, ?int $exceptTaskId = null): ?array
    {
        $key = self::key($keyword);
        if ($siteId <= 0 || $key === '') {
            return null;
        }
        foreach ($this->liveTasks($siteId)[$key] ?? [] as $task) {
            if ($task['task_id'] !== $exceptTaskId) {
                return $task;
            }
        }

        return $planItemId === null ? $this->reservation($siteId, $key) : null;
    }

    /** @param array<string, mixed> $conflict */
    public static function message(array $conflict): string
    {
        return 'Từ khóa "'.$conflict['keyword'].'" '.($conflict['source'] === 'plan'
            ? 'đang được giữ trong kế hoạch '.$conflict['plan_ref'].' của website này.'
            : 'đã có bài viết mới trên website này (mục #'.$conflict['task_id'].', dự án #'.$conflict['project_id'].').');
    }

    /**
     * New-article tasks that hold a keyword on a website, by keyword identity.
     *
     * @return array<string, list<array{source: string, keyword: string, task_id: int, project_id: int, plan_ref: null, plan_item_id: null}>>
     */
    public function liveTasks(int $siteId): array
    {
        $out = [];
        foreach ($this->live()->where('site_id', $siteId)->orderBy('id')->get(['id', 'project_id', 'keyword', 'source_content']) as $row) {
            $keyword = self::keywordOf($row->keyword, $row->source_content);
            $key = self::key($keyword);
            if ($key !== '') {
                $out[$key][] = ['source' => 'task', 'keyword' => $keyword, 'task_id' => (int) $row->id, 'project_id' => (int) $row->project_id, 'plan_ref' => null, 'plan_item_id' => null];
            }
        }

        return $out;
    }

    /**
     * Locks the keyword of a website until the surrounding transaction ends, then checks it. A second request for the
     * same keyword waits here and sees the task of the first one.
     *
     * @return array<string, mixed>|null the conflict
     */
    public function claim(int $siteId, string $keyword, ?int $planItemId = null): ?array
    {
        $key = self::key($keyword);
        if ($siteId <= 0 || $key === '') {
            return null;
        }
        if ($this->claimsReady()) {
            $id = ['site_id' => $siteId, 'keyword_hash' => hash('sha256', $key)];
            DB::connection(self::C)->table(self::CLAIMS)->insertOrIgnore($id + ['created_at' => now(), 'updated_at' => now()]);
            $taskId = (int) DB::connection(self::C)->table(self::CLAIMS)->where($id)->lockForUpdate()->value('task_id');
            // Locking read by id: under MySQL REPEATABLE READ a plain read would miss a task committed while waiting.
            $task = $taskId > 0 ? $this->live()->where('id', $taskId)->where('site_id', $siteId)->lockForUpdate()->first(['id', 'project_id', 'keyword', 'source_content']) : null;
            if ($task !== null && self::key(self::keywordOf($task->keyword, $task->source_content)) === $key) {
                return ['source' => 'task', 'keyword' => self::keywordOf($task->keyword, $task->source_content), 'task_id' => (int) $task->id, 'project_id' => (int) $task->project_id, 'plan_ref' => null, 'plan_item_id' => null];
            }
        }

        return $this->conflict($siteId, $keyword, $planItemId);
    }

    /** Records the task created under claim(), in the same transaction. */
    public function bind(int $siteId, string $keyword, int $taskId): void
    {
        $key = self::key($keyword);
        if ($siteId > 0 && $key !== '' && $this->claimsReady()) {
            DB::connection(self::C)->table(self::CLAIMS)->where('site_id', $siteId)->where('keyword_hash', hash('sha256', $key))
                ->update(['task_id' => $taskId, 'updated_at' => now()]);
        }
    }

    private function live(): \Illuminate\Database\Query\Builder
    {
        return DB::connection(self::C)->table('seo_project_tasks')
            ->where('type', SeoProjectTask::TYPE_CREATE)
            ->whereNull('deleted_at')
            ->where(static function ($q): void {
                $q->whereNull('archived_at')->orWhere('article_id', '>', 0);
            })
            ->where('status', '!=', SeoProjectTask::STATUS_CANCELLED);
    }

    /** A keyword held by an open plan and not handed over yet. */
    private function reservation(int $siteId, string $key): ?array
    {
        $schema = Schema::connection(self::C);
        if (! $schema->hasTable('seo_content_plan_items') || ! $schema->hasColumn('seo_content_plan_items', 'reservation_key')) {
            return null;
        }
        $rows = DB::connection(self::C)->table('seo_content_plan_items as i')
            ->join('seo_content_plans as c', 'c.id', '=', 'i.plan_id')
            ->join('keywords as k', 'k.id', '=', 'i.object_id')
            ->where('i.site_id', $siteId)
            ->where('i.object_type', 'keyword')
            ->whereNull('i.task_id')
            ->whereNotNull('i.reservation_key')
            ->whereIn('i.state', [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA])
            ->whereNotIn('c.status', [SeoContentPlan::STATUS_CANCELLED, SeoContentPlan::STATUS_COMPLETED]);
        if ($schema->hasTable('seo_planning_sessions') && $schema->hasColumn('seo_content_plans', 'planning_session_id')) {
            // A cancelled session, or one whose period is over, holds nothing any more.
            $rows->leftJoin('seo_planning_sessions as s', 's.id', '=', 'c.planning_session_id')
                ->where(static function ($q): void {
                    $q->whereNull('c.planning_session_id')->orWhere(static function ($s): void {
                        $s->where('s.status', '!=', 'cancelled')->where('s.period_end', '>=', now()->format('Y-m'));
                    });
                });
        }
        foreach ($rows->orderBy('i.id')->get(['i.id', 'c.plan_ref', 'k.phrase']) as $row) {
            if (self::key((string) $row->phrase) === $key) {
                return ['source' => 'plan', 'keyword' => (string) $row->phrase, 'task_id' => null, 'project_id' => null, 'plan_ref' => (string) $row->plan_ref, 'plan_item_id' => (int) $row->id];
            }
        }

        return null;
    }

    private function claimsReady(): bool
    {
        return Schema::connection(self::C)->hasTable(self::CLAIMS);
    }
}
