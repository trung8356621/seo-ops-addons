<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Support\PublishingQueue;

use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Canonical idempotency tenant for one publish item: the item's own site (the WordPress
 * domain it publishes to), falling back to the project site. The command bus actor
 * (PublishDueItemService) and the scheduled-publish handler acquire under this scope, and every
 * release uses it too, so acquire and release always meet.
 *
 * Before 2026-12-10 the handler acquired under the PROJECT site; multi-domain projects
 * (item site 5, project site 6) then kept a "succeeded" row nobody released and every retry
 * replayed it. legacyHandlerTenant() lets releases clean those rows up — exact operation key
 * only, so no other operation is touched.
 */
final class PublishIdempotencyScope
{
    public static function siteId(SeoProjectTask $task, ?SeoProject $project = null): int
    {
        $project ??= self::project($task);

        return (int) ($task->site_id ?? $project?->site_id ?? 0);
    }

    public static function handlerTenant(SeoProjectTask $task, ?SeoProject $project = null): string
    {
        return 'site:'.self::siteId($task, $project).':queue';
    }

    public static function actorTenant(SeoProjectTask $task, ?SeoProject $project = null): string
    {
        return 'site:'.self::siteId($task, $project).':actor:queue';
    }

    public static function legacyHandlerTenant(SeoProjectTask $task, ?SeoProject $project = null): ?string
    {
        $project ??= self::project($task);
        $legacy = 'site:'.(string) ($project?->site_id ?? 0).':queue';

        return $legacy === self::handlerTenant($task, $project) ? null : $legacy;
    }

    /**
     * @return list<string>
     */
    public static function releaseTenants(SeoProjectTask $task, ?SeoProject $project = null): array
    {
        $project ??= self::project($task);

        return array_values(array_filter([
            self::handlerTenant($task, $project),
            self::actorTenant($task, $project),
            self::legacyHandlerTenant($task, $project),
        ]));
    }

    private static function project(SeoProjectTask $task): ?SeoProject
    {
        if ($task->relationLoaded('project')) {
            return $task->project;
        }

        return (int) ($task->project_id ?? 0) > 0 ? $task->project()->first() : null;
    }
}
