<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;

/**
 * Required internal links for NEW items. Growth URL is not required to have fewer than one inbound link.
 * Rank check/comparison is preview-only unless Owner confirms a paid dispatch.
 */
final class PlanningLinkKeywordService
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function attachRequiredLink(SeoContentPlanItem $item, array $input): array
    {
        $targetUrl = trim((string) ($input['target_url'] ?? ''));
        $targetArticleId = (int) ($input['target_article_id'] ?? 0);
        $anchor = trim((string) ($input['anchor_hint'] ?? ''));
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw new \InvalidArgumentException('Liên kết bắt buộc cần lý do.');
        }
        if ($targetUrl === '' && $targetArticleId <= 0) {
            throw new \InvalidArgumentException('Cần URL hoặc bài đích.');
        }
        if ($targetUrl !== '' && filter_var($targetUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('URL không hợp lệ.');
        }
        if ($item->kind === SeoContentPlanItem::KIND_REWRITE && ($input['force'] ?? false) !== true) {
            throw new \InvalidArgumentException('Improve/Rewrite legacy giữ nguyên; không gắn link pool bắt buộc trừ khi Owner yêu cầu.');
        }
        if ($targetArticleId > 0 && $item->kind === SeoContentPlanItem::KIND_REWRITE && (int) $item->object_id === $targetArticleId) {
            throw new \InvalidArgumentException('Không tự link vào chính bài.');
        }
        if ($targetArticleId > 0 && Schema::connection('omi_seo_ai')->hasTable('articles')) {
            $site = (int) DB::connection('omi_seo_ai')->table('articles')->where('id', $targetArticleId)->value('site_id');
            if ($site !== (int) $item->site_id) {
                throw new \InvalidArgumentException('Liên kết khác website bị chặn.');
            }
        }
        $link = [
            'target_article_id' => $targetArticleId ?: null,
            'target_url' => $targetUrl !== '' ? $targetUrl : null,
            'anchor_hint' => $anchor !== '' ? $anchor : null,
            'reason' => $reason,
            'evidence' => $input['evidence'] ?? null,
            'required' => true,
        ];
        $links = is_array($item->required_links) ? $item->required_links : [];
        $links[] = $link;
        $payload = ['required_links' => $links];
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_content_plan_items', 'embed_links')) {
            $payload['embed_links'] = [...(array) ($item->embed_links ?? []), $link];
        }
        $item->forceFill($payload)->save();

        return ['item_id' => (int) $item->id, 'required_links' => $links];
    }

    /**
     * Only for work of this Owner on the websites of the caller. Anything else gets one answer, whether it exists or not.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function validateTaskLinks(int $ownerId, array $siteIds, int $taskId): array
    {
        $task = $taskId > 0 ? DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)->first() : null;
        $record = $task !== null ? DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('task_id', $taskId)->first() : null;
        // An old task may carry no website of its own: then the one it was handed over for, or the one of its project.
        $site = (int) ($task->site_id ?? $record->site_id ?? ($task !== null ? DB::connection('omi_seo_ai')->table('seo_projects')->where('id', $task->project_id)->value('site_id') : 0));
        $mine = in_array($site, $siteIds, true) && ($record === null || ((int) $record->owner_user_id === $ownerId && in_array((int) $record->site_id, $siteIds, true)));
        if (! $mine) {
            throw new \InvalidArgumentException('Không tìm thấy bài này trong phạm vi của bạn.');
        }
        if ($record === null) {
            return ['ok' => true, 'skipped' => true];
        }
        $item = SeoContentPlanItem::query()->find($record->plan_item_id);
        $required = $item && is_array($item->required_links) ? $item->required_links : [];
        if ($required === []) {
            return ['ok' => true, 'required' => 0];
        }
        $articleId = (int) ($task->article_id ?? $record->article_id ?? 0);
        $missing = [];
        foreach ($required as $link) {
            $href = (string) ($link['target_url'] ?? '');
            $found = false;
            if ($articleId > 0 && Schema::connection('omi_seo_ai')->hasTable('seo_link_maps')) {
                $q = DB::connection('omi_seo_ai')->table('seo_link_maps')->where('source_article_id', $articleId);
                if (! empty($link['target_article_id'])) {
                    $found = $q->where('target_article_id', (int) $link['target_article_id'])->exists();
                } elseif ($href !== '') {
                    $found = $q->where('target_external_url', $href)->exists();
                }
            }
            if (! $found) {
                $missing[] = $link;
            }
        }

        return [
            'ok' => $missing === [],
            'required' => count($required),
            'missing' => $missing,
            'auto_publish' => false,
            'auto_fix' => false,
        ];
    }

    /**
     * Preview rank check. Dispatch only when confirm=true. Never auto-dispatch.
     *
     * @return array<string, mixed>
     */
    public function rankPreview(int $groupId, bool $confirm, int $actorId, string $provider = ''): array
    {
        $preview = [
            'group_id' => $groupId,
            'paid' => true,
            'confirm_required' => true,
            'dispatched' => false,
        ];
        if (! $confirm) {
            return $preview + ['message' => 'Xác nhận trước khi chạy Rank Check có phí.'];
        }
        if (! class_exists(\Omnichannel\Addons\SearchIntelligence\Services\KeywordRankCheckService::class)) {
            throw new \RuntimeException('Rank Check service chưa sẵn sàng.');
        }
        if ($provider === '') {
            throw new \InvalidArgumentException('Chọn SERP provider trước khi dispatch.');
        }
        $result = app(\Omnichannel\Addons\SearchIntelligence\Services\KeywordRankCheckService::class)
            ->dispatchForGroup($groupId, $actorId, $provider);

        return $preview + ['dispatched' => true, 'result' => $result];
    }

    /** @return array<string, mixed> */
    public function comparisonPreview(int $groupId, bool $confirm, int $actorId): array
    {
        $preview = [
            'group_id' => $groupId,
            'paid' => true,
            'confirm_required' => true,
            'dispatched' => false,
        ];
        if (! $confirm) {
            return $preview + ['message' => 'Xác nhận trước khi chạy Comparison có phí.'];
        }
        if (! class_exists(\Omnichannel\Addons\SearchIntelligence\Services\KeywordRankComparisonService::class)) {
            throw new \RuntimeException('Rank Comparison service chưa sẵn sàng.');
        }
        $svc = app(\Omnichannel\Addons\SearchIntelligence\Services\KeywordRankComparisonService::class);
        $providers = [];
        if (class_exists(\Omnichannel\Addons\SearchIntelligence\Support\SerpProviderKeys::class)) {
            $providers = \Omnichannel\Addons\SearchIntelligence\Support\SerpProviderKeys::all();
        }
        $keywordIds = null;
        $group = null;
        if ($groupId > 0 && class_exists(\Omnichannel\Addons\SearchIntelligence\Services\SeoRankKeywordGroupService::class)) {
            $group = app(\Omnichannel\Addons\SearchIntelligence\Services\SeoRankKeywordGroupService::class)->findAccessibleGroup($groupId, $actorId);
            if ($group === null) {
                throw new \InvalidArgumentException('Nhóm Rank ngoài phạm vi.');
            }
            $keywordIds = \Omnichannel\Addons\SearchIntelligence\Models\SeoRankKeywordGroupItem::query()
                ->where('group_id', $groupId)->pluck('keyword_id')->map(static fn ($id): int => (int) $id)->all();
        }
        $result = $svc->dispatchComparison(
            userId: $actorId,
            providers: $providers,
            keywordIds: $keywordIds,
            country: $group?->country_code,
            location: $group?->location,
            language: $group?->language_code,
            device: $group?->device,
            trackedDomain: $group?->target_domain,
        );

        return $preview + ['dispatched' => true, 'group_id' => $groupId, 'result' => $result];
    }
}
