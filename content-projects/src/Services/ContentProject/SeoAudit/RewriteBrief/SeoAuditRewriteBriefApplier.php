<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionParser;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Illuminate\Support\Facades\DB;

/**
 * Rewrite persistence (separate from Create persistCreateItems): UPDATE the existing Draft task only.
 *
 * Writes title / keyword / secondary_description (+ loai_san_pham for product pages).
 * Never creates tasks, never touches the article, never overwrites the SEO Audit reason
 * (description / rewrite_notes) nor source_content (dedup identity = original article title).
 */
final class SeoAuditRewriteBriefApplier
{
    public const MAX_BRIEF_CHARS = 2000;

    public const IMAGES_LABEL = 'Gợi ý hình ảnh:';

    /**
     * @param  array<string, mixed>  $candidate  parsed row (keyword, title, description, product_type, …)
     * @return string SeoAuditRewriteBriefState::ITEM_READY | ITEM_USER_OVERRIDE | ITEM_SKIPPED
     */
    public function apply(int $taskId, string $expectedSnapshotHash, array $candidate): string
    {
        $outcome = SeoAuditRewriteBriefState::ITEM_SKIPPED;

        DB::connection('omi_seo_ai')->transaction(function () use ($taskId, $expectedSnapshotHash, $candidate, &$outcome): void {
            /** @var SeoProjectTask|null $task */
            $task = SeoProjectTask::query()->whereKey($taskId)->lockForUpdate()->first();
            if (! $task instanceof SeoProjectTask || ! $this->isStillDraftRewrite($task)) {
                $outcome = SeoAuditRewriteBriefState::ITEM_SKIPPED;

                return;
            }

            if (! hash_equals($expectedSnapshotHash, SeoAuditRewriteBriefState::taskSnapshotHash($task))) {
                // User edited title/keyword/brief while AI was running — user content wins.
                $outcome = SeoAuditRewriteBriefState::ITEM_USER_OVERRIDE;

                return;
            }

            $keyword = $this->clip(ContentProjectItemIdentity::normalize((string) ($candidate['keyword'] ?? '')), NewContentSuggestionParser::MAX_KEYWORD_CHARS);
            $title = $this->clip(ContentProjectItemIdentity::normalize((string) ($candidate['title'] ?? '')), NewContentSuggestionParser::MAX_KEYWORD_CHARS);
            $brief = self::briefText($candidate, (string) $task->post_type);
            if ($keyword === '' || $title === '' || $brief === '') {
                $outcome = SeoAuditRewriteBriefState::ITEM_SKIPPED;

                return;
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
            $outcome = SeoAuditRewriteBriefState::ITEM_READY;
        });

        return $outcome;
    }

    private function isStillDraftRewrite(SeoProjectTask $task): bool
    {
        if ($task->archived_at !== null || SeoProjectTask::normalizeType($task->type) !== SeoProjectTask::TYPE_REWRITE) {
            return false;
        }
        $status = strtolower(trim((string) ($task->status ?? '')));
        if (! in_array($status, [SeoProjectTask::STATUS_PENDING, SeoProjectTask::STATUS_DRAFT], true)) {
            return false;
        }
        $project = SeoProject::query()->find((int) $task->project_id);
        if (! $project instanceof SeoProject || ! $project->isDraftPlanning()) {
            return false;
        }

        return ! SeoProjectRunItem::query()->where('task_id', (int) $task->getKey())->exists();
    }

    /**
     * The brief a writer gets. The image direction of a product page goes with it, under its own label: `description` of
     * a rewrite is the reason of the audit, and the page itself only changes when a person saves it.
     *
     * @param  array<string, mixed>  $candidate
     */
    public static function briefText(array $candidate, string $postType): string
    {
        $cut = static fn (string $text, int $max): string => mb_strlen($text) > $max ? mb_substr($text, 0, max(0, $max - 3)).'…' : $text;
        $brief = trim((string) ($candidate['description'] ?? ''));
        $images = SeoProjectTask::normalizePostType($postType) === SeoProjectTask::POST_TYPE_PRODUCT ? trim((string) ($candidate['gallery_description'] ?? '')) : '';
        if ($brief === '' || $images === '') {
            return $cut($brief, self::MAX_BRIEF_CHARS);
        }
        $images = "\n".self::IMAGES_LABEL.' '.$cut($images, 600);

        return $cut($brief, self::MAX_BRIEF_CHARS - mb_strlen($images)).$images;
    }

    private function clip(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
