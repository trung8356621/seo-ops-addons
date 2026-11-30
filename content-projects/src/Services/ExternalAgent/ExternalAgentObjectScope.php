<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use RuntimeException;

/**
 * Single source of the Bulk object scope (month / project) shared by Object Data and Result Write,
 * so items, index order and items_fingerprint are always identical.
 *
 * Content Projects are domain-neutral: project.site_id may be NULL and task.site_id is the canonical
 * site ownership. A project is in scope when it owns an in-scope site OR has a planned task on one;
 * only planned tasks on in-scope sites are items.
 */
final class ExternalAgentObjectScope
{
    /**
     * @param  list<int>  $siteIds
     * @return Collection<int, SeoProject>
     */
    public static function resolveProjects(string $objectType, string $objectId, array $siteIds): Collection
    {
        if ($siteIds === []) {
            throw new RuntimeException('No accessible sites in connection scope.', 403);
        }

        if ($objectType === 'month') {
            if (preg_match('/^(\d{4})-(\d{2})$/', $objectId, $m) !== 1) {
                throw new InvalidArgumentException("Invalid month object_id '{$objectId}'. Expected YYYY-MM.");
            }
            $start = Carbon::createFromDate((int) $m[1], (int) $m[2], 1)->startOfMonth()->toDateString();
            $end = Carbon::createFromDate((int) $m[1], (int) $m[2], 1)->endOfMonth()->toDateString();

            return SeoProject::query()
                ->activeProjects()
                ->whereBetween('month', [$start, $end])
                ->where(static fn (Builder $q) => self::inScope($q, $siteIds))
                ->orderBy('site_id')
                ->orderBy('id')
                ->get();
        }

        if ($objectType === 'project') {
            if (! ctype_digit($objectId) || (int) $objectId <= 0) {
                throw new InvalidArgumentException("Invalid project object_id '{$objectId}'. Expected positive integer.");
            }
            $project = SeoProject::query()->find((int) $objectId);
            if (! $project instanceof SeoProject || $project->isProjectArchived()) {
                throw new RuntimeException("Project {$objectId} was not found.", 404);
            }
            $inScope = SeoProject::query()->whereKey($project->getKey())
                ->where(static fn (Builder $q) => self::inScope($q, $siteIds))
                ->exists();
            if (! $inScope) {
                throw new RuntimeException("Project {$objectId} is outside connection site/account scope.", 403);
            }

            return new Collection([$project]);
        }

        throw new InvalidArgumentException("Unsupported object_type '{$objectType}'. Allowed: month, project.");
    }

    /**
     * Projects ordered (site_id ASC, id ASC); tasks per project ordered id ASC, planned(), in-scope sites only.
     *
     * @param  Collection<int, SeoProject>  $projects
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    public static function orderedTaskIds(Collection $projects, array $siteIds): array
    {
        $ids = [];
        foreach ($projects as $project) {
            $taskIds = SeoProjectTask::query()
                ->where('project_id', (int) $project->id)
                ->whereIn('site_id', $siteIds)
                ->planned()
                ->orderBy('id')
                ->pluck('id')
                ->all();
            foreach ($taskIds as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<int>  $orderedTaskIds
     */
    public static function fingerprint(array $orderedTaskIds): string
    {
        return hash('sha256', implode(',', $orderedTaskIds));
    }

    /**
     * @param  list<int>  $siteIds
     */
    private static function inScope(Builder $q, array $siteIds): void
    {
        $q->whereIn('site_id', $siteIds)
            ->orWhereHas('tasks', static fn (Builder $t) => $t->whereIn('site_id', $siteIds)->planned());
    }
}
