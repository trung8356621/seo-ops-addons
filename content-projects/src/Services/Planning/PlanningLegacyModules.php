<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Hide legacy navigation only when Planning replacements are ready.
 * SEO_PLANNING_LEGACY_NAV=true restores legacy menus without deleting source.
 */
final class PlanningLegacyModules
{
    public static function restoreLegacyNav(): bool
    {
        $raw = env('SEO_PLANNING_LEGACY_NAV');
        if ($raw !== null && $raw !== '') {
            return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
        }
        $configured = config('seo-content-ai.planning_v2.legacy_nav');

        return $configured !== null && $configured !== '' && filter_var($configured, FILTER_VALIDATE_BOOLEAN);
    }

    public static function hideProjectPlanner(): bool
    {
        return self::safeHide(static fn (): bool => PlanningFeature::enabled() && ! self::restoreLegacyNav() && self::flag('hide_project_planner', true), 'project_planner');
    }

    public static function hideIdeaManager(): bool
    {
        return self::safeHide(static fn (): bool => PlanningFeature::enabled() && ! self::restoreLegacyNav() && self::flag('hide_idea_manager', true), 'idea_manager');
    }

    public static function hidePerformanceHub(): bool
    {
        return self::safeHide(static fn (): bool => PlanningFeature::enabled() && ! self::restoreLegacyNav() && self::flag('hide_performance_hub', true), 'performance_hub');
    }

    /** Navigation must keep rendering if a flag read fails. Fallback keeps the legacy item visible. */
    private static function safeHide(callable $check, string $module): bool
    {
        try {
            return (bool) $check();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.legacy_nav.flag_failed', [
                'module' => $module,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public static function hideDesktopSeoAudit(): bool
    {
        return PlanningFeature::enabled() && ! self::restoreLegacyNav();
    }

    public static function hideDesktopPlans(): bool
    {
        return PlanningFeature::enabled() && ! self::restoreLegacyNav();
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'restore_legacy_nav' => self::restoreLegacyNav(),
            'hide_project_planner' => self::hideProjectPlanner(),
            'hide_idea_manager' => self::hideIdeaManager(),
            'hide_performance_hub' => self::hidePerformanceHub(),
            'hide_desktop_seo_audit' => self::hideDesktopSeoAudit(),
            'hide_desktop_plans' => self::hideDesktopPlans(),
            'legacy_urls_remain' => true,
            'preserved' => [
                'Technical SEO Audit in Article',
                'Keyword inventory',
                'Topic Core',
                'GSC sync and intelligence',
                'API Connections',
                'URL Inspection',
                'Index Health',
                'Rank tracking',
                'Content Project execution',
                'Article Editor',
                'Archive',
                'Prepare',
                'Market Research 1.5',
            ],
        ];
    }

    private static function flag(string $key, bool $default): bool
    {
        $configured = config('seo-content-ai.planning_v2.'.$key);
        if ($configured === null || $configured === '') {
            return $default;
        }

        return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
    }
}
