<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Rewrite never changes article ownership (articles.user_id).
 *
 * A Rewrite task's article_id is the existing source article; the task writer / the user who runs
 * the generator only executes the rewrite. Every writer of articles.user_id (project owner sync,
 * workflow body publish, editor persist, edit form save) must consult this policy.
 * Create / Improve are unaffected.
 */
final class RewriteArticleOwnershipPolicy
{
    /** Stored type values that mean Rewrite (incl. legacy label). */
    public const REWRITE_TYPES = [SeoProjectTask::TYPE_REWRITE, 'Viết lại (Sửa bài lỗi)'];

    public static function preservesOwner(int $articleId): bool
    {
        if ($articleId <= 0) {
            return false;
        }

        return SeoProjectTask::query()
            ->where('article_id', $articleId)
            ->whereIn('type', self::REWRITE_TYPES)
            ->exists();
    }

    /**
     * Adds `user_id => $actorId` to an articles row payload only when ownership may change.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function withOwner(array $payload, int $articleId, ?int $actorId): array
    {
        if (self::preservesOwner($articleId)) {
            unset($payload['user_id']);

            return $payload;
        }

        $payload['user_id'] = $actorId;

        return $payload;
    }
}
