<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroup;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupAnalysisDispatcher;
use Omnichannel\Addons\SearchIntelligence\Enums\KeywordGroup\KeywordGroupSource;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * V0.4 owner corrections (item 7): Topic Group readiness for the Native Manager and idempotent preparation
 * through the existing keyword-group analysis pipeline (KeywordGroupAnalysisDispatcher → local semantic
 * service → KeywordGroupAnalysisFinalizer). The dispatcher already holds a per-site/language lock and refuses a
 * second active run, so a concurrent request reports "already_running" instead of queueing a duplicate job.
 * Manual and locked groups are owned by the existing publisher and never touched here. No paid route.
 */
final class TopicGroupReadinessService
{
    public function __construct(private readonly KeywordGroupAnalysisDispatcher $dispatcher) {}

    /** @return array<string, mixed> */
    public function status(int $siteId, ?string $dataLanguage): array
    {
        $language = $this->language($dataLanguage);
        $groups = SeoKeywordGroup::query()->where('site_id', $siteId);
        $total = (clone $groups)->count();
        $manualOrLocked = (clone $groups)->where(static fn ($q) => $q->where('is_locked', true)->orWhere('source', '!=', KeywordGroupSource::SEMANTIC))->count();
        $keywords = app(KeywordUiInventoryQuery::class)->count($siteId, $language !== null ? [$language] : null);
        $run = $this->dispatcher->status($siteId, $language);
        $state = match (true) {
            $run['active'] => 'preparing',
            $keywords === 0 => 'no_keywords',
            $total > 0 => 'ready',
            in_array($run['phase'], ['failed', 'stale', 'superseded'], true) || $run['retry'] => 'failed',
            default => 'not_prepared',
        };

        return [
            'site_id' => $siteId,
            'data_language' => $language ?? 'all',
            'state' => $state,
            'ready' => $state === 'ready',
            'groups' => $total,
            'manual_or_locked_groups' => $manualOrLocked,
            'keywords' => $keywords,
            'run' => [
                'phase' => $run['phase'], 'active' => $run['active'], 'group_count' => $run['group_count'],
                'member_count' => $run['member_count'], 'error' => $run['error'], 'retry' => $run['retry'], 'worker_late' => $run['worker_warning'],
            ],
            'route' => 'local_semantic_service',
            'paid' => false,
        ];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function prepare(int $siteId, ?string $dataLanguage, bool $refresh): array
    {
        $before = $this->status($siteId, $dataLanguage);
        if ($before['state'] === 'preparing') {
            return ['status' => 200, 'body' => ['result' => 'already_running', 'readiness' => $before]];
        }
        if ($before['state'] === 'no_keywords') {
            return ['status' => 422, 'body' => ['error' => ['code' => 'no_keywords', 'message' => 'Website chưa có từ khóa trong phạm vi ngôn ngữ này nên chưa thể tạo Topic Group.'], 'readiness' => $before]];
        }
        if ($before['state'] === 'ready' && ! $refresh) {
            return ['status' => 200, 'body' => ['result' => 'already_ready', 'readiness' => $before]];
        }
        $result = $this->dispatcher->enqueue($siteId, $this->language($dataLanguage));
        $after = $this->status($siteId, $dataLanguage);

        return match ($result) {
            'queued' => ['status' => 200, 'body' => ['result' => 'queued', 'readiness' => $after]],
            'busy' => ['status' => 200, 'body' => ['result' => 'already_running', 'readiness' => $after]],
            'sync_driver' => ['status' => 409, 'body' => ['error' => ['code' => 'blocked_sync_queue', 'message' => 'Hệ thống đang dùng queue đồng bộ (sync) nên không thể chuẩn bị Topic Group ở nền. Cần ops cấu hình queue worker.'], 'readiness' => $after]],
            default => ['status' => 422, 'body' => ['error' => ['code' => 'prepare_failed', 'message' => 'Không thể bắt đầu chuẩn bị Topic Group.'], 'readiness' => $after]],
        };
    }

    private function language(?string $dataLanguage): ?string
    {
        $language = trim((string) $dataLanguage);

        return $language === '' || $language === 'all' ? null : $language;
    }
}
