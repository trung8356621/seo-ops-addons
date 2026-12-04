<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

/**
 * Decides, without any AI call or data query, whether a user can open an
 * Agent in the current site context. Permission checks reuse the existing
 * SEO panel predicates through an injected gate.
 */
final class AgentAvailabilityResolver
{
    public const PERMISSIONS = [
        'seo_panel',
        'content_operations',
        'manager',
        'planner',
        'mutate',
        'wordpress_sync',
        'automation_view',
    ];

    public const AVAILABLE = 'available';

    public const NEEDS_SITE = 'needs_site';

    public const UNAUTHORIZED = 'unauthorized';

    public const DEPENDENCY_MISSING = 'dependency_missing';

    /** @var callable(string): bool */
    private $gate;

    /** @var callable(string): bool */
    private $capabilityAvailable;

    /**
     * @param  callable(string): bool  $gate  permission key → allowed
     * @param  callable(string): bool  $capabilityAvailable  capability key → status available
     */
    public function __construct(callable $gate, callable $capabilityAvailable)
    {
        $this->gate = $gate;
        $this->capabilityAvailable = $capabilityAvailable;
    }

    /** @return array{state: string, reason: string, missing: list<string>} */
    public function resolve(AgentDefinition $agent, ?int $siteId): array
    {
        foreach ($agent->permissions as $permission) {
            if (! ($this->gate)($permission)) {
                return [
                    'state' => self::UNAUTHORIZED,
                    'reason' => 'Tài khoản của bạn không có quyền dùng Agent này ('.self::permissionLabel($permission).').',
                    'missing' => [$permission],
                ];
            }
        }

        $missing = [];
        foreach ($agent->capabilities as $capability) {
            if (! ($this->capabilityAvailable)($capability)) {
                $missing[] = $capability;
            }
        }
        if ($missing !== []) {
            return [
                'state' => self::DEPENDENCY_MISSING,
                'reason' => 'Năng lực hệ thống cần cho Agent này chưa sẵn sàng: '.implode(', ', $missing).'.',
                'missing' => $missing,
            ];
        }

        if ($agent->requiresSite() && ($siteId === null || $siteId <= 0)) {
            return [
                'state' => self::NEEDS_SITE,
                'reason' => 'Chọn một website để dùng Agent này.',
                'missing' => ['site'],
            ];
        }

        return ['state' => self::AVAILABLE, 'reason' => '', 'missing' => []];
    }

    public static function permissionLabel(string $permission): string
    {
        return match ($permission) {
            'seo_panel' => 'truy cập SEO panel',
            'content_operations' => 'vận hành nội dung',
            'manager' => 'quyền Manager',
            'planner' => 'quyền Planner',
            'mutate' => 'quyền chỉnh sửa (không phải chế độ chỉ đọc)',
            'wordpress_sync' => 'đồng bộ WordPress',
            'automation_view' => 'xem Automation',
            default => $permission,
        };
    }
}
