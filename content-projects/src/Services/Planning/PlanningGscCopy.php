<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/** Vietnamese labels for Planning GSC connection, mapping, coverage, and sync errors. */
final class PlanningGscCopy
{
    public static function connection(string $state): string
    {
        return match ($state) {
            'connected' => 'Đã kết nối Google Search Console',
            'token_expired' => 'Đã kết nối, token sẽ được làm mới khi đồng bộ',
            'reauthorization_required' => 'Cần kết nối lại Google Search Console',
            'not_configured' => 'Chưa lưu đủ thông tin kết nối Google Search Console',
            'missing' => 'Chưa kết nối Google Search Console',
            'unavailable' => 'Không đọc được kết nối Google Search Console',
            default => 'Chưa xác định trạng thái kết nối',
        };
    }

    public static function mapping(string $state): string
    {
        return match ($state) {
            'mapped' => 'Đã cấu hình property cho website',
            'missing' => 'Chưa cấu hình property cho website',
            'unavailable' => 'Không đọc được mapping website',
            default => 'Chưa xác định mapping website',
        };
    }

    public static function permission(string $state): string
    {
        return match ($state) {
            'missing' => 'Chưa kết nối Google Search Console',
            'permission_error' => 'Cần kết nối lại Google Search Console',
            'mapping_required' => 'Chưa cấu hình property cho website',
            'connected', 'configured', 'token_expired' => 'Đã kết nối',
            'sync_required' => 'Đã kết nối, chưa đồng bộ',
            'reauthorization_required' => 'Cần kết nối lại Google Search Console',
            'not_configured' => 'Chưa kết nối Google Search Console',
            'unavailable' => 'Không đọc được quyền Google Search Console',
            default => 'Chưa xác định quyền Google Search Console',
        };
    }

    public static function coverage(string $status, bool $blank = false): string
    {
        if ($blank) {
            return 'Blank';
        }

        return match ($status) {
            'ready' => 'Đủ dữ liệu 12 tháng',
            'error' => 'Lỗi đồng bộ',
            'unsynced' => 'Chưa đồng bộ',
            'snapshot_only' => 'Chỉ có snapshot cũ, chưa có số liệu theo ngày',
            'partial' => 'Thiếu một phần dữ liệu 12 tháng',
            'short' => 'Dữ liệu ngắn hơn 12 tháng',
            'blank' => 'Blank',
            default => 'Chưa xác định trạng thái dữ liệu',
        };
    }

    public static function syncStatus(?string $status): string
    {
        return match ($status) {
            'ok' => 'Đồng bộ xong',
            'error' => 'Đồng bộ lỗi',
            'queued' => 'Đang chờ máy chủ đồng bộ',
            'running' => 'Đang đồng bộ',
            'partial' => 'Đồng bộ hoàn thành một phần',
            'stale' => 'Lần đồng bộ bị dừng giữa chừng',
            'idle' => 'Không có lần đồng bộ đang chạy',
            'skipped' => 'Bỏ qua',
            'skipped_duplicate' => 'Website này đang có lần đồng bộ khác',
            default => $status ? 'Chưa xác định kết quả đồng bộ' : 'Chưa đồng bộ',
        };
    }

    public static function error(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        $raw = trim($message);
        if ($raw === '') {
            return null;
        }

        $known = [
            'Map a Search Console property to the current domain before syncing.' => 'Hãy cấu hình property Search Console cho website này trước khi đồng bộ.',
            'Hãy map property Search Console cho domain hiện tại trước khi đồng bộ.' => 'Hãy cấu hình property Search Console cho website này trước khi đồng bộ.',
            'GSC sync service unavailable' => 'Dịch vụ đồng bộ Google Search Console chưa sẵn sàng.',
            'Unknown planning action.' => 'Thao tác Planning không được hỗ trợ.',
            'site_id is required.' => 'Cần chọn website.',
            'Use POST.' => 'Yêu cầu không đúng phương thức.',
            'Use GET.' => 'Yêu cầu không đúng phương thức.',
        ];
        if (isset($known[$raw])) {
            return $known[$raw];
        }

        $lower = mb_strtolower($raw);
        if (str_contains($lower, 'mapping') || str_contains($lower, 'map property') || str_contains($lower, 'cấu hình property')) {
            return 'Hãy cấu hình property Search Console cho website này trước khi đồng bộ.';
        }
        if (str_contains($lower, 'reauth') || str_contains($lower, 'credential') || str_contains($lower, 'token')) {
            return 'Cần kết nối lại Google Search Console trước khi đồng bộ.';
        }
        if (str_contains($lower, 'not configured') || str_contains($lower, 'not_configured') || str_contains($lower, 'chưa cấu hình') || str_contains($lower, 'chưa kết nối')) {
            return 'Chưa kết nối Google Search Console.';
        }
        if (str_contains($lower, 'permission') || str_contains($lower, '403')) {
            return 'Google Search Console từ chối quyền truy cập website này.';
        }
        if (str_contains($raw, 'Website này đang có job sync GSC')) {
            return 'Website này đang được đồng bộ. Thử lại sau.';
        }

        return $raw;
    }
}
