<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;

/**
 * Where an Idea of the store went after it was saved. The reference is the evidence; the name only adds caution, because
 * the Web also lets people carry an Idea on by its words. Used by the undo: an Idea that is used stays.
 */
final class IdeaUsage
{
    private const C = 'omi_seo_ai';

    public function __construct(private readonly ContentProjectKeywordGuard $guard) {}

    /**
     * @param  array<string, string>  $ideas  reference => name
     * @return array<string, string> reference => where it is used, in words for people
     */
    public function of(int $siteId, array $ideas, Carbon $since): array
    {
        if ($ideas === []) {
            return [];
        }
        $keys = array_map(ContentProjectKeywordGuard::key(...), $ideas);
        $used = [];
        $mark = static function (string $ref, string $where) use (&$used): void {
            $used[$ref] ??= $where;
        };
        // The timestamps have whole seconds: one second of overlap, so nothing of the same second is missed.
        $from = $since->copy()->subSecond();

        // An Idea can be used for another website too: there its reference counts, its name does not.
        foreach ($this->rows('seo_content_plan_items', static fn ($q) => $q->where('created_at', '>=', $from), ['id', 'site_id', 'original', 'proposal', 'evidence']) as $row) {
            $this->match($row, $ideas, (int) $row->site_id === $siteId ? $keys : [], static fn (string $ref) => $mark($ref, 'đã vào kế hoạch nội dung'));
        }
        foreach ($this->rows('seo_planning_idea_runs', static fn ($q) => $q->where('created_at', '>=', $from), ['id', 'site_id', 'source_ideas', 'proposals']) as $row) {
            $this->match($row, $ideas, (int) $row->site_id === $siteId ? $keys : [], static fn (string $ref) => $mark($ref, 'đã dùng để lập đề xuất kế hoạch'));
        }
        foreach ($this->rows('seo_content_project_planner_runs', static fn ($q) => $q->where('created_at', '>=', $from), ['id', 'configuration_snapshot', 'result_summary']) as $row) {
            $this->match($row, $ideas, [], static fn (string $ref) => $mark($ref, 'đã dùng trong một lần phân bổ trên Web'));
        }
        foreach ($this->rows('seo_content_project_idea_workspaces', static fn ($q) => $q->where('site_id', '<>', $siteId), ['id', 'note_items']) as $row) {
            $this->match($row, $ideas, [], static fn (string $ref) => $mark($ref, 'đã được chuyển sang Kho Idea của website khác'));
        }
        foreach ($this->rows('seo_content_project_task_planning_attributions', static fn ($q) => $q->whereIn('cluster_ref', array_map('strval', array_keys($ideas))), ['id', 'cluster_ref']) as $row) {
            $mark((string) $row->cluster_ref, 'đã có bài được giao từ Idea này');
        }
        foreach ($this->rows('seo_content_project_consumed_ideas', static fn ($q) => $q->where('site_id', $siteId)->where('created_at', '>=', $from), ['id', 'phrase_snapshot']) as $row) {
            foreach (array_keys($keys, ContentProjectKeywordGuard::key((string) $row->phrase_snapshot), true) as $ref) {
                $mark((string) $ref, 'đã được đánh dấu là đã dùng');
            }
        }
        $tasks = $this->guard->liveTasks($siteId);
        foreach ($keys as $ref => $key) {
            $ids = array_column($tasks[$key] ?? [], 'task_id');
            if ($ids !== [] && DB::connection(self::C)->table('seo_project_tasks')->whereIn('id', $ids)->where('created_at', '>=', $from)->exists()) {
                $mark((string) $ref, 'đã có bài viết dùng đúng từ khóa này');
            }
        }

        return $used;
    }

    /**
     * @param  array<string, string>  $ideas
     * @param  array<string, string>  $keys  names looked for as whole values; empty = references only
     * @param  \Closure(string): mixed  $hit
     */
    private function match(object $row, array $ideas, array $keys, \Closure $hit): void
    {
        $values = [];
        foreach ((array) $row as $column => $json) {
            if (! in_array($column, ['id', 'site_id'], true) && is_string($json) && is_array($decoded = json_decode($json, true))) {
                array_walk_recursive($decoded, static function ($v) use (&$values): void {
                    if (is_string($v)) {
                        $values[$v] = true;
                    }
                });
            }
        }
        $words = $keys === [] ? [] : array_flip(array_map(static fn ($v): string => ContentProjectKeywordGuard::key((string) $v), array_filter(array_keys($values), static fn ($v): bool => mb_strlen((string) $v) <= 300)));
        foreach (array_keys($ideas) as $ref) {
            if (isset($values[$ref]) || (isset($keys[$ref]) && isset($words[$keys[$ref]]))) {
                $hit((string) $ref);
            }
        }
    }

    /** @param \Closure $where @param list<string> $columns @return iterable<object> */
    private function rows(string $table, \Closure $where, array $columns): iterable
    {
        if (! Schema::connection(self::C)->hasTable($table)) {
            return [];
        }

        return DB::connection(self::C)->table($table)->tap($where)->select($columns)->orderBy('id')->lazy(500);
    }
}
