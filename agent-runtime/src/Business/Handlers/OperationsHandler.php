<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Handlers;

use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Operations\ContentProjectSiteHealthService;

/**
 * Batch E (Operations). Reads the Site Health evidence of the Content Project Operations Center
 * (handshake, token, sync run, heartbeat, capability gaps, publish queue). Read-only.
 */
final class OperationsHandler
{
    private const VALUE_LABELS = [
        'yes' => 'Có', 'no' => 'Không', 'configured' => 'Đã cấu hình', 'stale' => 'Cũ (quá hạn kiểm tra)',
        'never_checked' => 'Chưa kiểm tra', 'unknown_due_to_missing_data' => 'Không rõ (thiếu dữ liệu)',
        'healthy' => 'Tốt', 'unhealthy' => 'Có lỗi', 'unknown' => 'Không rõ',
    ];

    /** OS08 — SEO data / connection quality of one site. */
    public function dataQuality(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentDataQuality(app(ContentProjectSiteHealthService::class)->snapshot([$request->siteId])[0] ?? []);
    }

    /** OS04 — WordPress sync state of one site (site-level, not per-article queue). */
    public function wordpressSync(BusinessCapabilityRequest $request): AgentResponse
    {
        return $this->presentWordPressSync(app(ContentProjectSiteHealthService::class)->snapshot([$request->siteId])[0] ?? []);
    }

    /** @param array<string, mixed> $health */
    public function presentDataQuality(array $health): AgentResponse
    {
        $key = 'biz.ops.data_quality';
        $service = 'ContentProjectSiteHealthService::snapshot';
        if ($health === [] || ! array_key_exists('wp_reachable', $health)) {
            return BusinessAnswer::notice($key, BusinessAnswer::UNAVAILABLE, 'Không đọc được dữ liệu sức khỏe của website lúc này.', $service);
        }
        $gaps = array_values(array_filter(array_map('strval', (array) ($health['capability_gaps'] ?? []))));
        $rows = [
            ['check' => 'Tình trạng tổng', 'value' => $this->label($health['health'] ?? 'unknown')],
            ['check' => 'WordPress kết nối được', 'value' => $this->label($health['wp_reachable'] ?? null)],
            ['check' => 'Token plugin', 'value' => $this->label($health['token_ok'] ?? null)],
            ['check' => 'Snapshot dữ liệu đã nhận', 'value' => $this->bool($health['snapshot_received'] ?? null)],
            ['check' => 'Capability plugin đã nạp', 'value' => $this->bool($health['capabilities_loaded'] ?? null)],
            ['check' => 'Heartbeat gần nhất', 'value' => $this->when($health['last_heartbeat_at'] ?? null, $health['heartbeat_status'] ?? null)],
            ['check' => 'Đồng bộ gần nhất', 'value' => $this->when($health['last_sync'] ?? null, $health['sync_status'] ?? null)],
            ['check' => 'Link Health', 'value' => $this->when($health['link_health_last_finished_at'] ?? null, $health['link_health_status'] ?? null)],
            ['check' => 'Thiếu năng lực plugin', 'value' => $gaps === [] ? 'Không' : implode(', ', array_slice($gaps, 0, 8))],
        ];
        $state = in_array($health['health'] ?? null, ['unknown', 'never_checked'], true) ? BusinessAnswer::NOT_SYNCED : BusinessAnswer::OK;

        $raw = [];
        foreach (['health', 'wp_reachable', 'token_ok', 'snapshot_received', 'capabilities_loaded', 'last_heartbeat_at', 'heartbeat_status', 'last_sync', 'sync_status', 'link_health_last_finished_at', 'link_health_status'] as $check) {
            $value = $health[$check] ?? null;
            $raw[] = ['check' => $check, 'value' => is_scalar($value) || $value === null ? $value : json_encode($value, JSON_UNESCAPED_UNICODE)];
        }
        $raw[] = ['check' => 'capability_gaps', 'value' => $gaps];

        return BusinessAnswer::make($key, $state, 'Chất lượng dữ liệu website', $service)
            ->summary(['health' => $health['health'] ?? null])
            ->dataset('site_health_report', 'report', $raw, null, PHP_INT_MAX)
            ->line(isset($health['wp_reachable_reason']) ? (string) $health['wp_reachable_reason'] : '')
            ->table('Kiểm tra', ['check' => 'Hạng mục', 'value' => 'Kết quả'], $rows)
            ->note('Tổng hợp từ bằng chứng đã lưu (handshake, heartbeat, sync run); Agent không gọi WordPress hay chạy đồng bộ.')
            ->toResponse();
    }

    /** @param array<string, mixed> $health */
    public function presentWordPressSync(array $health): AgentResponse
    {
        $key = 'biz.ops.wp_sync';
        $service = 'ContentProjectSiteHealthService::snapshot';
        if ($health === [] || ! array_key_exists('sync_status', $health)) {
            return BusinessAnswer::notice($key, BusinessAnswer::UNAVAILABLE, 'Không đọc được trạng thái đồng bộ của website lúc này.', $service);
        }
        if (($health['sync_status'] ?? null) === null && ($health['last_sync'] ?? null) === null) {
            return BusinessAnswer::notice($key, BusinessAnswer::NOT_SYNCED,
                'Website chưa có lần đồng bộ WordPress nào được ghi nhận.', $service);
        }
        $rows = [
            ['item' => 'Trạng thái lần đồng bộ gần nhất', 'value' => (string) ($health['sync_status'] ?? '—')],
            ['item' => 'Bắt đầu', 'value' => (string) ($health['sync_started_at'] ?? '—')],
            ['item' => 'Kết thúc', 'value' => (string) ($health['sync_finished_at'] ?? '—')],
            ['item' => 'Heartbeat', 'value' => $this->when($health['last_heartbeat_at'] ?? null, $health['heartbeat_status'] ?? null)],
            ['item' => 'Bài chờ đăng (Content Project)', 'value' => (int) ($health['waiting_articles'] ?? 0)],
            ['item' => 'Đang đăng', 'value' => (int) ($health['publishing'] ?? 0)],
            ['item' => 'Đăng lỗi', 'value' => (int) ($health['publish_failed'] ?? 0)],
        ];

        return BusinessAnswer::make($key, BusinessAnswer::OK, 'Đồng bộ WordPress', $service)
            ->dataset('sync_run', 'report', [[
                'sync_status' => $health['sync_status'] ?? null,
                'started_at' => $health['sync_started_at'] ?? null,
                'finished_at' => $health['sync_finished_at'] ?? null,
                'heartbeat_status' => $health['heartbeat_status'] ?? null,
                'last_heartbeat_at' => $health['last_heartbeat_at'] ?? null,
                'waiting_articles' => (int) ($health['waiting_articles'] ?? 0),
                'publishing' => (int) ($health['publishing'] ?? 0),
                'publish_failed' => (int) ($health['publish_failed'] ?? 0),
            ]])
            ->table('Đồng bộ', ['item' => 'Hạng mục', 'value' => 'Giá trị'], $rows)
            ->note('Trạng thái cấp website; hàng đợi đồng bộ từng bài xem tại trang Bài viết → Hàng đợi. Agent không retry hay hủy đồng bộ.')
            ->toResponse();
    }

    private function label(mixed $value): string
    {
        return self::VALUE_LABELS[(string) $value] ?? ($value === null ? 'Không rõ' : (string) $value);
    }

    private function bool(mixed $value): string
    {
        return $value === null ? 'Không rõ' : ((bool) $value ? 'Có' : 'Không');
    }

    private function when(mixed $at, mixed $status): string
    {
        if ($at === null && $status === null) {
            return 'Chưa có';
        }

        return trim(($status !== null ? (string) $status : '').($at !== null ? ' · '.(string) $at : ''), ' ·');
    }
}
