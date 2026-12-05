<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\Seo\Models\SeoFinding;
use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\SeoAuditAgentReadService;

/**
 * Batch C (On-page). OP05 reads the same audit ranking as the SEO Audit page and the External
 * high_score task; OP07 reads the stored SEO findings written by SeoFindingSyncService.
 */
final class OnPageHandler
{
    public const METADATA_TYPES = ['missing_seo_title', 'missing_meta_description', 'unexpected_noindex'];

    /** OP05 — highest-scoring published posts (stored seo_score, never recomputed). */
    public function highScoreAssets(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentHighScore(app(SeoAuditAgentReadService::class)->auditRanking($request->siteId, 15, true));
    }

    /** @param array{items: list<array<string, mixed>>, universe: array<string, mixed>} $ranking */
    public function presentHighScore(array $ranking): AgentResponse
    {
        $key = 'biz.onpage.high_score';
        $service = 'SeoAuditAgentReadService::auditRanking(highest)';
        $universe = (array) ($ranking['universe'] ?? []);
        $scope = (int) ($universe['audit_scope_total'] ?? 0);
        $audited = (int) ($universe['audited_total'] ?? 0);
        $eligible = (int) ($universe['eligible_total'] ?? 0);
        if ($scope === 0) {
            return BusinessAnswer::notice($key, BusinessAnswer::EMPTY,
                'Website chưa có bài đăng nào nằm trong phạm vi SEO Audit, nên chưa có bài để xếp hạng.', $service);
        }
        if ($eligible === 0) {
            return BusinessAnswer::make($key, $audited === 0 ? BusinessAnswer::NOT_SYNCED : BusinessAnswer::MISSING_DATA, 'Bài điểm SEO cao', $service)
                ->summary(['audit_scope_total' => $scope, 'audited_total' => $audited, 'eligible_total' => 0])
                ->line(sprintf('%d bài trong phạm vi Audit, %d bài đã được chấm, nhưng chưa có bài nào đủ điều kiện xếp hạng (cần focus keyword và điểm đã lưu).', $scope, $audited))
                ->toResponse();
        }
        $rows = [];
        $articles = [];
        $results = [];
        foreach ((array) ($ranking['items'] ?? []) as $i => $item) {
            $ref = (string) ($item['article_ref'] ?? '') !== '' ? (string) $item['article_ref'] : null;
            $articles[] = ['ref' => $ref, 'title' => (string) ($item['title'] ?? ''), 'focus_keyword' => $item['focus_keyword'] ?? null];
            $results[] = ['subject_ref' => $ref, 'seo_score' => $item['seo_score'] ?? null, 'rank' => $i + 1];
            $rows[] = [
                'rank' => $i + 1,
                'title' => (string) ($item['title'] ?? ''),
                'focus_keyword' => (string) ($item['focus_keyword'] ?? ''),
                'seo_score' => $item['seo_score'] ?? null,
                'ref' => (string) ($item['article_ref'] ?? ''),
            ];
        }

        return BusinessAnswer::make($key, BusinessAnswer::OK, 'Bài điểm SEO cao', $service)
            ->line(sprintf('Xếp hạng trên %d bài đủ điều kiện (đã chấm %d/%d bài trong phạm vi Audit).', $eligible, $audited, $scope))
            ->summary(['audit_scope_total' => $scope, 'audited_total' => $audited, 'eligible_total' => $eligible, 'order' => 'seo_score_desc'])
            ->dataset('article', 'entity', $articles, $eligible)
            ->dataset('seo_audit_result', 'metric', $results, $eligible)
            ->table('Bài điểm SEO cao nhất', ['rank' => '#', 'title' => 'Bài viết', 'focus_keyword' => 'Focus keyword', 'seo_score' => 'SEO score', 'ref' => 'Mã'], $rows, $eligible)
            ->note('Điểm là seo_score đã lưu của SEO Audit; không phải traffic hay thứ hạng Google.')
            ->toResponse();
    }

    /** OP07 — metadata findings (missing SEO title / meta description, unexpected noindex). */
    public function metadataAudit(BusinessCapabilityRequest $request): AgentResponse
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_findings')) {
            return BusinessAnswer::notice('biz.onpage.metadata', BusinessAnswer::UNSUPPORTED, 'Chưa có bảng SEO findings trên hệ thống này.', 'SeoFinding');
        }
        $synced = SeoFinding::query()->where('site_id', $request->siteId)->max('updated_at');
        $open = SeoFinding::query()
            ->where('site_id', $request->siteId)
            ->where('status', SeoFinding::STATUS_OPEN)
            ->whereIn('type', self::METADATA_TYPES)
            ->get(['type', 'severity', 'evidence', 'updated_at'])
            ->map(static fn (SeoFinding $f): array => [
                'type' => (string) $f->type,
                'severity' => (string) $f->severity,
                'count' => (int) (((array) $f->evidence)['count'] ?? 0),
                'updated_at' => $f->updated_at !== null ? (string) $f->updated_at : null,
            ])->all();

        return $this->presentMetadata($synced !== null ? (string) $synced : null, array_values($open));
    }

    /** @param list<array{type: string, severity: string, count: int, updated_at: ?string}> $open */
    public function presentMetadata(?string $lastSync, array $open): AgentResponse
    {
        $key = 'biz.onpage.metadata';
        $service = 'SeoFindingSyncService (seo_findings)';
        if ($lastSync === null) {
            return BusinessAnswer::make($key, BusinessAnswer::NOT_SYNCED, 'Metadata bài viết', $service)
                ->line('Website chưa có lần đồng bộ SEO findings nào, nên chưa biết bao nhiêu bài thiếu SEO title hay meta description (không phải là 0).')
                ->toResponse();
        }
        $labels = [
            'missing_seo_title' => 'Thiếu SEO title',
            'missing_meta_description' => 'Thiếu meta description',
            'unexpected_noindex' => 'Đang noindex',
        ];
        $rows = [];
        $items = [];
        foreach (self::METADATA_TYPES as $type) {
            $found = array_values(array_filter($open, static fn (array $f): bool => $f['type'] === $type));
            $rows[] = ['issue' => $labels[$type], 'count' => $found !== [] ? $found[0]['count'] : 0, 'severity' => $found[0]['severity'] ?? '—'];
            $items[] = ['code' => $type, 'label' => $labels[$type], 'affected_articles' => $found !== [] ? $found[0]['count'] : 0, 'severity' => $found[0]['severity'] ?? null];
        }
        $total = array_sum(array_column($rows, 'count'));

        return BusinessAnswer::make($key, $total > 0 ? BusinessAnswer::OK : BusinessAnswer::EMPTY, 'Metadata bài viết', $service)
            ->line(sprintf('Theo lần đồng bộ SEO findings gần nhất (%s):', $lastSync))
            ->summary(['last_sync' => $lastSync, 'affected_total' => $total])
            ->dataset('metadata_finding', 'finding', $items)
            ->table('Vấn đề metadata', ['issue' => 'Vấn đề', 'count' => 'Số bài', 'severity' => 'Mức độ'], $rows)
            ->note('Số liệu lấy từ SEO findings đã lưu, có thể cũ hơn dữ liệu bài viết hiện tại. Agent không sửa meta.')
            ->toResponse();
    }
}
