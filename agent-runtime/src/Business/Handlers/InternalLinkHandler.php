<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use App\Models\Site;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\SearchFoundation\Models\SeoLinkMap;
use Omnichannel\Addons\Seo\Enums\SeoLinkMapStatus;
use Omnichannel\Addons\Seo\Enums\SeoLinkMapType;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Operations\ContentProjectSiteHealthService;
use Omnichannel\Addons\Seo\Services\SiteContext\Aggregators\SiteInternalLinkingAggregator;
use Omnichannel\Addons\Seo\Services\SiteContext\Support\EligibleContentScope;

/**
 * Batch D (Internal Link). IL03 uses the Site Intelligence linking aggregate plus the inbound link
 * graph; IL10 reads the latest Link Health run recorded by Site Sync. Nothing is re-crawled.
 */
final class InternalLinkHandler
{
    /** Below this share of resolved internal links the orphan list is only a candidate list. */
    public const MIN_RESOLVED_RATIO = 0.8;

    /** IL03 — articles with no inbound internal link (only when the link graph exists). */
    public function orphanPages(BusinessCapabilityRequest $request): AgentResponse
    {
        $site = Site::query()->find($request->siteId);
        if (! $site instanceof Site) {
            return BusinessAnswer::notice('biz.link.orphans', BusinessAnswer::MISSING_DATA, 'Không tìm thấy website.', 'SiteInternalLinkingAggregator');
        }
        $aggregate = app(SiteInternalLinkingAggregator::class)->aggregate($site);
        $orphans = [];
        if (($aggregate['source'] ?? '') === 'link_maps' && (int) ($aggregate['total_internal_links'] ?? 0) > 0) {
            // Same eligible scope as the aggregate, then the canonical orphan rule (0 inbound internal links).
            $ids = EligibleContentScope::applyToSeoArticleTarget(SeoArticle::query()->where('site_id', $request->siteId))
                ->countsTowardSeoScore()
                ->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $orphanIds = array_slice(array_keys(app(ArticleInboundLinkGraphService::class)->orphanTargetIdSet($ids)), 0, BusinessAnswer::MAX_ROWS);
            $titles = $orphanIds === [] ? [] : SeoArticle::query()->whereIn('id', $orphanIds)->pluck('title', 'id')->all();
            foreach ($orphanIds as $id) {
                $orphans[] = ['title' => trim((string) ($titles[$id] ?? '')) ?: 'Article #'.$id, 'ref' => 'article:'.$id];
            }
        }

        $unresolved = ($aggregate['source'] ?? '') === 'link_maps' ? $this->unresolvedInternalLinks($request->siteId) : 0;

        return $this->presentOrphans($aggregate, $orphans, $unresolved);
    }

    /** Internal links whose target article is not resolved; they cannot count as inbound links. */
    private function unresolvedInternalLinks(int $siteId): int
    {
        return (int) SeoLinkMap::query()
            ->where('link_type', SeoLinkMapType::Internal)
            ->where('status', '!=', SeoLinkMapStatus::Ignored)
            ->whereNull('target_article_id')
            ->whereHas('sourceArticle', static function ($query) use ($siteId): void {
                $query->where('site_id', $siteId)->where('status', '!=', 'trash')->whereNull('deleted_at');
            })
            ->count();
    }

    /**
     * @param  array<string, mixed>  $aggregate  SiteInternalLinkingAggregator::aggregate()
     * @param  list<array{title: string, ref: string}>  $orphans
     */
    public function presentOrphans(array $aggregate, array $orphans, int $unresolved = 0): AgentResponse
    {
        $key = 'biz.link.orphans';
        $service = 'SiteInternalLinkingAggregator + ArticleInboundLinkGraphService::orphanTargetIdSet';
        $source = (string) ($aggregate['source'] ?? 'unavailable');
        $total = $aggregate['total_internal_links'] ?? null;
        if (($aggregate['available'] ?? false) !== true || $source === 'unavailable') {
            return BusinessAnswer::notice($key, BusinessAnswer::NOT_SYNCED,
                'Chưa có dữ liệu link map nội bộ cho website này, nên không xác định được trang mồ côi. Không có kết luận "mồ côi" nào được đưa ra.', $service);
        }
        if ($source !== 'link_maps') {
            return BusinessAnswer::make($key, BusinessAnswer::MISSING_DATA, 'Trang mồ côi', $service)
                ->line(sprintf('Chỉ có tổng số internal link từ snapshot phân tích (%s link); cần link map theo từng bài để xác định trang mồ côi.', $total === null ? 'không rõ' : (string) $total))
                ->toResponse();
        }
        if ((int) $total === 0) {
            return BusinessAnswer::make($key, BusinessAnswer::NOT_SYNCED, 'Trang mồ côi', $service)
                ->line(sprintf('Link map nội bộ của website đang trống (%d bài đủ điều kiện). Khi link map chưa được đồng bộ, mọi bài sẽ trông như "mồ côi", nên Agent không kết luận.', (int) ($aggregate['eligible_articles'] ?? 0)))
                ->note('Đồng bộ link map (Internal Link) trước khi rà trang mồ côi.')
                ->toResponse();
        }
        $without = (int) ($aggregate['articles_without_internal_links'] ?? 0);
        $resolvedRatio = ((int) $total + $unresolved) > 0 ? (int) $total / ((int) $total + $unresolved) : 1.0;
        $reliable = $resolvedRatio >= self::MIN_RESOLVED_RATIO;
        $state = ! $reliable ? BusinessAnswer::MISSING_DATA : ($without > 0 ? BusinessAnswer::OK : BusinessAnswer::EMPTY);
        $answer = BusinessAnswer::make($key, $state, 'Trang mồ côi', $service)
            ->line(sprintf('%d/%d bài đủ điều kiện chưa có internal link trỏ tới; %d bài chỉ có đúng 1 link trỏ tới. Tổng %d internal link đã xác định bài đích.',
                $without, (int) ($aggregate['eligible_articles'] ?? 0), (int) ($aggregate['articles_single_internal_link'] ?? 0), (int) $total));
        if (! $reliable) {
            $answer->line(sprintf('Link map mới xác định được bài đích cho %d/%d internal link (%s%%), chưa đủ để kết luận trang mồ côi. Danh sách dưới đây chỉ là ứng viên cần kiểm tra.',
                (int) $total, (int) $total + $unresolved, number_format($resolvedRatio * 100, 1)));
        }
        $answer->summary([
            'eligible_articles' => (int) ($aggregate['eligible_articles'] ?? 0),
            'articles_without_inbound_links' => $without,
            'articles_single_inbound_link' => (int) ($aggregate['articles_single_internal_link'] ?? 0),
            'resolved_internal_links' => (int) $total,
            'unresolved_internal_links' => $unresolved,
            'resolved_ratio' => round($resolvedRatio, 4),
            'confirmed' => $reliable,
        ])->dataset('orphan_page_finding', 'finding', array_map(static fn (array $o): array => [
            'subject_ref' => (string) ($o['ref'] ?? '') !== '' ? (string) $o['ref'] : null,
            'title' => (string) ($o['title'] ?? ''),
            'confirmed' => $reliable,
        ], $orphans), $without);
        if ($orphans !== []) {
            $answer->table($reliable ? 'Bài chưa có internal link trỏ tới' : 'Ứng viên (chưa xác nhận)', ['title' => 'Bài viết', 'ref' => 'Mã'], $orphans, $without);
        }
        if ($unresolved > 0) {
            $answer->note(sprintf('%d internal link chưa xác định được bài đích nên không được tính là link trỏ tới; số bài "chưa có link trỏ tới" có thể cao hơn thực tế cho tới khi link map được đối chiếu đủ.', $unresolved));
        }

        return $answer->note('Dựa trên link map đã đồng bộ (không gồm link bị bỏ qua). Agent không tự chèn link.')->toResponse();
    }

    /** IL10 — broken link candidates from the latest Link Health run. */
    public function brokenLinks(BusinessCapabilityRequest $request): AgentResponse
    {
        $rows = app(ContentProjectSiteHealthService::class)->snapshot([$request->siteId]);

        return $this->presentBrokenLinks($rows[0] ?? []);
    }

    /** @param array<string, mixed> $health  ContentProjectSiteHealthService::snapshot() row */
    public function presentBrokenLinks(array $health): AgentResponse
    {
        $key = 'biz.link.broken';
        $service = 'ContentProjectSiteHealthService (seo_link_health_runs)';
        $status = $health['link_health_status'] ?? null;
        if ($status === null) {
            return BusinessAnswer::notice($key, BusinessAnswer::NOT_SYNCED,
                'Website chưa có lần kiểm tra Link Health nào, nên chưa biết có link hỏng hay không (không phải là 0 link hỏng).', $service);
        }
        $finished = $health['link_health_last_finished_at'] ?? null;
        $broken = $health['link_health_broken_candidates'] ?? null;
        $answer = BusinessAnswer::make($key, (int) $broken > 0 ? BusinessAnswer::OK : BusinessAnswer::EMPTY, 'Link hỏng', $service)
            ->dataset('link_health_report', 'report', [[
                'status' => (string) $status,
                'finished_at' => $finished !== null ? (string) $finished : null,
                'broken_candidates' => $broken === null ? null : (int) $broken,
            ]])
            ->line(sprintf('Lần kiểm tra Link Health gần nhất: trạng thái "%s"%s, %d link nghi hỏng.',
                (string) $status, $finished !== null ? ', kết thúc '.$finished : ' (chưa kết thúc)', (int) $broken));
        if ((string) $status !== 'completed') {
            $answer->note('Lần kiểm tra chưa hoàn tất (đang chạy, lỗi hoặc bị hủy); số liệu có thể chưa đầy đủ.');
        }

        return $answer
            ->note('Đây là ứng viên link hỏng theo lần kiểm tra đã lưu, cần xác nhận trước khi sửa. Agent không tự chạy kiểm tra hay sửa link.')
            ->toResponse();
    }
}
