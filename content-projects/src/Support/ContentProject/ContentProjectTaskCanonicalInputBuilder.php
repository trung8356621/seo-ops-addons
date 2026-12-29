<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use InvalidArgumentException;

/**
 * Builds the canonical Task {{input}} subject for prompts (Outline/Vocabulary/…).
 * Prompt templates stay type-agnostic; this layer owns rewrite vs create semantics.
 */
final class ContentProjectTaskCanonicalInputBuilder
{
    /** Set by stamp() for rewrites whose brief/title/keyword were approved, whichever way the task was prepared. */
    public const VAR_REWRITE_BRIEF_APPROVED = 'rewrite_brief_approved';

    /** Approved title used for execution + publish. */
    public const VAR_REWRITE_APPROVED_TITLE = 'rewrite_approved_title';

    /** Current title of the existing article (reference only — never the target title). */
    public const VAR_EXISTING_ARTICLE_TITLE = 'existing_article_title';

    /**
     * Subject for REWRITE: the existing article title carries the search intent and specific
     * entities (e.g. "TOP 8 …", a named product model); the focus keyword is the SEO anchor.
     * Only these two are used — audit-generated reasons are not planning input.
     *
     * @param  array<string, mixed>  $variables
     */
    public static function forRewrite(array $variables): string
    {
        if ((string) ($variables[self::VAR_REWRITE_BRIEF_APPROVED] ?? '') === '1') {
            return self::forApprovedRewrite($variables);
        }

        $keyword = ContentProjectItemIdentity::normalize(
            isset($variables['focus_keyword'])
                ? (string) $variables['focus_keyword']
                : (isset($variables['keyword']) ? (string) $variables['keyword'] : null),
        );
        $title = ContentProjectItemIdentity::normalize(
            isset($variables['post_title'])
                ? (string) $variables['post_title']
                : (isset($variables['title']) ? (string) $variables['title'] : null),
        );
        if ($keyword === '') {
            return $title;
        }

        $lines = [];
        if ($title !== '' && mb_strtolower($title) !== mb_strtolower($keyword)) {
            $lines[] = 'Tiêu đề bài hiện có: '.$title;
        }
        $lines[] = 'Từ khóa chính: '.$keyword;

        return implode("\n", $lines);
    }

    /**
     * Approved rewrite (SEO Audit, Agent Plan, Planning V2): same structured input as CREATE (approved title, focus keyword,
     * Content Brief, product type) + the existing article title as reference when it differs.
     * Never includes the SEO Audit reason (description / rewrite_notes).
     *
     * @param  array<string, mixed>  $variables
     */
    public static function forApprovedRewrite(array $variables): string
    {
        $lines = [];

        $title = ContentProjectItemIdentity::normalize(
            (string) ($variables[self::VAR_REWRITE_APPROVED_TITLE] ?? $variables['post_title'] ?? $variables['title'] ?? ''),
        );
        if ($title !== '') {
            $lines[] = 'Ý tưởng: '.$title;
        }

        $existingTitle = ContentProjectItemIdentity::normalize((string) ($variables[self::VAR_EXISTING_ARTICLE_TITLE] ?? ''));
        if ($existingTitle !== '' && mb_strtolower($existingTitle) !== mb_strtolower($title)) {
            $lines[] = 'Tiêu đề bài hiện có: '.$existingTitle;
        }

        $keyword = ContentProjectItemIdentity::normalize(
            isset($variables['focus_keyword'])
                ? (string) $variables['focus_keyword']
                : (isset($variables['keyword']) ? (string) $variables['keyword'] : null),
        );
        if ($keyword !== '') {
            $lines[] = 'Từ khóa chính: '.$keyword;
        }

        $brief = trim((string) ($variables['secondary_description'] ?? ''));
        if ($brief !== '') {
            $lines[] = 'Mô tả: '.$brief;
        }

        $topic = ContentProjectItemIdentity::effectiveSubject($title !== '' ? $title : null, $keyword);
        if ($topic !== '' && $topic !== $title && $topic !== $keyword) {
            $lines[] = 'Chủ đề: '.$topic;
        }

        $loaiSanPham = trim((string) ($variables['loai_san_pham'] ?? ''));
        if ($loaiSanPham !== '') {
            $lines[] = 'Loại sản phẩm: '.$loaiSanPham;
        }

        return implode("\n", $lines);
    }

    /**
     * Structured Planning context for CREATE. Empty fields are omitted (no empty labels).
     *
     * @param  array<string, mixed>  $variables
     */
    public static function forCreate(array $variables, ?SeoProjectTask $task = null): string
    {
        $lines = [];

        $idea = ContentProjectItemIdentity::normalize(
            isset($variables['post_title'])
                ? (string) $variables['post_title']
                : (isset($variables['title']) ? (string) $variables['title'] : null),
        );
        if ($idea === '' && $task !== null) {
            $idea = ContentProjectItemIdentity::normalize(
                isset($task->title) ? (string) $task->title : null,
            );
        }
        if ($idea !== '') {
            $lines[] = 'Ý tưởng: '.$idea;
        }

        $keyword = ContentProjectItemIdentity::normalize(
            isset($variables['focus_keyword'])
                ? (string) $variables['focus_keyword']
                : (isset($variables['keyword']) ? (string) $variables['keyword'] : null),
        );
        if ($keyword === '' && $task !== null) {
            $keyword = ContentProjectGenerationKeyword::effective($task);
        }
        if ($keyword !== '') {
            $lines[] = 'Từ khóa chính: '.$keyword;
        }

        $brief = trim((string) ($variables['secondary_description'] ?? $variables['description'] ?? ''));
        if ($brief === '' && $task !== null) {
            $brief = trim((string) ($task->secondary_description ?? ''));
        }
        if ($brief !== '') {
            $lines[] = 'Mô tả: '.$brief;
        }

        $productDescription = trim((string) ($variables['gallery_description'] ?? ''));
        if ($productDescription === '' && $task !== null) {
            $postType = SeoProjectTask::normalizePostType($task->post_type);
            if ($postType === SeoProjectTask::POST_TYPE_PRODUCT) {
                $productDescription = trim((string) ($task->description ?? ''));
            }
        }
        if ($productDescription !== '') {
            $lines[] = 'Mô tả sản phẩm: '.$productDescription;
        }

        $topic = ContentProjectItemIdentity::normalize(
            isset($variables['topic']) ? (string) $variables['topic'] : null,
        );
        if ($topic === '') {
            $topic = ContentProjectItemIdentity::effectiveSubject($idea !== '' ? $idea : null, $keyword);
        }
        if ($topic !== '' && $topic !== $idea && $topic !== $keyword) {
            $lines[] = 'Chủ đề: '.$topic;
        }

        $loaiSanPham = trim((string) ($variables['loai_san_pham'] ?? $variables['LOAI_SAN_PHAM'] ?? ''));
        if ($loaiSanPham === '' && $task !== null) {
            $loaiSanPham = trim((string) ($task->loai_san_pham ?? ''));
        }
        if ($loaiSanPham !== '') {
            $lines[] = 'Loại sản phẩm: '.$loaiSanPham;
        }

        return implode("\n", $lines);
    }

    /**
     * Stamp variables['input'] for project-task contexts (does not touch Improve body input).
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function stamp(array $variables, string $projectTaskType, ?SeoProjectTask $task = null): array
    {
        $type = SeoProjectTask::normalizeType($projectTaskType);

        if ($type === SeoProjectTask::TYPE_IMPROVE) {
            return $variables;
        }

        if ($type === SeoProjectTask::TYPE_REWRITE) {
            $variables = self::applyRewriteBriefGate($variables, $task);
            $input = self::forRewrite($variables);
        } else {
            $input = self::forCreate($variables, $task);
        }

        $links = self::embedLinks(self::publishedLinks($task));
        if ($links !== []) {
            $variables['embed_links'] = $links;
            $input = trim($input."\n".self::embedLinksBlock($links));
        }

        if ($input !== '') {
            $variables['input'] = $input;
        }

        return $variables;
    }

    /** The task's links whose page is still published, at its current address (a task can wait for weeks). */
    private static function publishedLinks(?SeoProjectTask $task): mixed
    {
        $raw = $task?->getAttribute('embed_links');
        if (! is_array($raw) || $raw === []) {
            return $raw;
        }
        try {
            return app(\Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkTargetService::class)->current((int) $task->site_id, $raw, (int) ($task->article_id ?? 0));
        } catch (\Throwable) {
            return $raw;
        }
    }

    /**
     * Embed Links requested for this item (Internal Link Pool → Idea → task.embed_links). The generator receives them
     * in its writing input so the links are placed while the article is written; nothing inserts links afterwards.
     *
     * @return list<array{url: string, anchor: string, target_ref: string|null}>
     */
    public static function embedLinks(mixed $source): array
    {
        // Project task (stamp) or the already-stamped variables value (generator path; legacy SeoTask has no links).
        $raw = $source instanceof SeoProjectTask ? $source->getAttribute('embed_links') : $source;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $row) {
            $url = is_array($row) ? trim((string) ($row['target_url'] ?? $row['url'] ?? '')) : '';
            if ($url === '' || ! preg_match('#^https?://#i', $url) || isset($seen[strtolower(rtrim($url, '/'))])) {
                continue;
            }
            $seen[strtolower(rtrim($url, '/'))] = true;
            $out[] = [
                'url' => $url,
                'anchor' => trim((string) ($row['anchor'] ?? $row['anchor_hint'] ?? $row['keyword'] ?? '')),
                'target_ref' => isset($row['target_ref']) ? (string) $row['target_ref'] : null,
            ];
        }

        return array_slice($out, 0, 10);
    }

    /**
     * @param  list<array{url: string, anchor: string, target_ref: string|null}>  $links
     */
    public static function embedLinksBlock(array $links): string
    {
        $lines = ['Liên kết nội bộ cần chèn trong bài (đặt tự nhiên trong câu nói về đúng nội dung của trang đích, mỗi URL một lần, dùng đúng URL; bài đã có sẵn liên kết tới URL đó thì giữ, không chèn thêm; không có đoạn nào phù hợp thì bỏ qua, không viết câu gượng ép và không tự tạo URL khác):'];
        foreach ($links as $l) {
            $lines[] = '- '.$l['url'].($l['anchor'] !== '' ? ' — anchor gợi ý: '.$l['anchor'] : '');
        }

        return implode("\n", $lines);
    }

    public static function isAgentPlanTask(SeoProjectTask $task): bool
    {
        return self::hasOrigin($task, SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN);
    }

    private static function hasOrigin(SeoProjectTask $task, string $source): bool
    {
        return SeoContentProjectItemOrigin::query()
            ->where('project_task_id', (int) $task->getKey())
            ->where('source_type', $source)
            ->exists();
    }

    /**
     * The Plan Item this rewrite was handed over from is approved. planning_reviewed_at of the task is no proof: the
     * hand-over fills it in for every item, also before it refused items without approval.
     */
    private static function planItemApproved(SeoProjectTask $task): bool
    {
        return SeoContentPlanItem::query()
            ->where('task_id', (int) $task->getKey())
            ->where('kind', SeoContentPlanItem::KIND_REWRITE)
            ->where('object_type', 'article')
            ->where('object_id', (int) $task->article_id)
            ->whereNotNull('approved_at')
            ->exists();
    }

    /**
     * A brief nobody approved is not writing input, and its title is not the title of the page.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private static function withoutPlannedBrief(array $variables, SeoProjectTask $task): array
    {
        unset($variables['secondary_description'], $variables['description']);
        $existingTitle = ContentProjectItemIdentity::normalize((string) ($task->article?->title ?? ''));
        if ($existingTitle !== '') {
            $variables['post_title'] = $existingTitle;
            $variables['title'] = $existingTitle;
            $variables['topic'] = $existingTitle;
        }

        return $variables;
    }

    /**
     * Stamps the approved title / existing title / brief markers of a rewrite. Who approved it depends on how the task
     * was prepared: SEO Audit brief flow (fails closed without approval), Agent Plan (Ideas kept by the Manager) or
     * Planning V2 (approved Plan Item; without approval the task is written as before, from the page alone).
     * Other tasks are returned unchanged.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function applyRewriteBriefGate(array $variables, ?SeoProjectTask $task, ?SeoAuditRewriteBriefState $state = null): array
    {
        if (! $task instanceof SeoProjectTask || ! $task->exists || (int) $task->getKey() <= 0) {
            return $variables;
        }

        $state ??= new SeoAuditRewriteBriefState;
        if (! $state->isFlowTask($task)) {
            if (self::hasOrigin($task, SeoContentProjectItemOrigin::SOURCE_PLANNING_V2)) {
                if (! self::planItemApproved($task)) {
                    return self::withoutPlannedBrief($variables, $task);
                }
            } elseif (! self::isAgentPlanTask($task)) {
                return $variables;
            }
        } elseif (! $state->isApproved($task)) {
            throw new InvalidArgumentException((string) $state->blockingReason($task));
        }

        $approvedTitle = ContentProjectItemIdentity::normalize(isset($task->title) ? (string) $task->title : null);
        $variables[self::VAR_REWRITE_BRIEF_APPROVED] = '1';
        if ($approvedTitle !== '') {
            $variables[self::VAR_REWRITE_APPROVED_TITLE] = $approvedTitle;
            $variables['post_title'] = $approvedTitle;
            $variables['title'] = $approvedTitle;
        }
        $article = $task->article;
        $existingTitle = $article !== null ? ContentProjectItemIdentity::normalize((string) ($article->title ?? '')) : '';
        if ($existingTitle !== '') {
            $variables[self::VAR_EXISTING_ARTICLE_TITLE] = $existingTitle;
        }
        $brief = trim((string) ($task->secondary_description ?? ''));
        $variables['secondary_description'] = $brief;
        $variables['description'] = $brief;
        if (SeoProjectTask::normalizePostType($task->post_type ?? null) === SeoProjectTask::POST_TYPE_PRODUCT) {
            $loai = trim((string) ($task->loai_san_pham ?? ''));
            if ($loai !== '') {
                $variables['loai_san_pham'] = $loai;
            }
        }

        return $variables;
    }
}
