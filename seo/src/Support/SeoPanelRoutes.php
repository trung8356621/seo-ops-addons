<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Support;

use Illuminate\Support\Str;

/**
 * Short Main Service panel uses id "seo-main" (path /seo/...).
 * Hash/secondary panel keeps id "seo" (path /seo/{connection_hash}/...).
 * Route-name checks must accept both.
 *
 * Sidebar active state should call the dedicated is*Nav*() helpers — never
 * broad path wildcards like seo/content-projects*.
 */
final class SeoPanelRoutes
{
    /**
     * @param  string  ...$patterns  Prefer filament.seo.* patterns; seo-main aliases are added automatically.
     */
    public static function is(string ...$patterns): bool
    {
        $current = request()->route()?->getName();

        if (! is_string($current) || $current === '') {
            return false;
        }

        return self::matches($current, ...$patterns);
    }

    /**
     * Testable matcher: compare a concrete route name against patterns.
     *
     * @param  string  ...$patterns  Prefer filament.seo.* patterns.
     */
    public static function matches(string $currentRoute, string ...$patterns): bool
    {
        foreach (self::expand($patterns) as $pattern) {
            if (Str::is($pattern, $currentRoute)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public static function expand(array $patterns): array
    {
        $expanded = [];

        foreach ($patterns as $pattern) {
            $expanded[] = $pattern;

            if (str_starts_with($pattern, 'filament.seo-main.')) {
                continue;
            }

            if (str_starts_with($pattern, 'filament.seo.')) {
                $expanded[] = 'filament.seo-main.'.substr($pattern, strlen('filament.seo.'));
            }
        }

        return array_values(array_unique($expanded));
    }

    // ─── Dự án ───────────────────────────────────────────────────────────

    public static function isProjectsModule(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.content-projects.*',
            'filament.seo.pages.content-projects.*',
            'filament.seo.pages.publishing-queue',
        );
    }

    /** List + project detail/workspace (not create / planner / archive vault / publishing queue). */
    public static function isProjectsListNav(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.content-projects.index',
            'filament.seo.resources.content-projects.view',
            'filament.seo.resources.content-projects.edit',
            'filament.seo.resources.content-projects.run-history',
            'filament.seo.resources.content-projects.view-run',
            'filament.seo.resources.content-projects.view-run-step',
        );
    }

    public static function isProjectsArchiveNav(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.content-projects.archive',
            'filament.seo.resources.content-projects.archive-preview',
        );
    }

    public static function isProjectsCreateNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.content-projects.create');
    }

    public static function isProjectPlannerNav(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.pages.content-projects.seo-audit',
            'filament.seo.pages.content-projects.planner-runs',
            'filament.seo.pages.content-projects.new-content',
            'filament.seo.pages.content-projects.ai-history',
            'filament.seo.pages.content-projects.idea-manager',
        );
    }

    /** Kế hoạch: month plan, Ideas, hand-over and Prepare status. */
    public static function isPlanningNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.content-projects.planning');
    }

    public static function isIdeaManagerNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.content-projects.idea-manager');
    }

    /** Canonical Project Planner (/content-projects/seo-audit) — domain-scoped via Global bar. */
    public static function isProjectPlannerSeoAudit(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.content-projects.seo-audit');
    }

    public static function isProjectPlannerSeoAuditPath(?string $path = null): bool
    {
        $path = strtolower(trim((string) ($path ?? self::resolveUiPath()), '/'));
        if ($path === '') {
            return false;
        }

        return (bool) preg_match('#(?:^|/)content-projects/seo-audit(?:/|$)#', $path);
    }

    public static function isPublishingQueueNav(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.pages.publishing-queue',
            'filament.seo.resources.content-projects.publishing-queue',
        );
    }

    /**
     * Path-based Projects/Runs module check (Livewire update / referer fallback).
     */
    public static function isProjectsModulePath(?string $path = null): bool
    {
        $path = strtolower(trim((string) ($path ?? self::resolveUiPath()), '/'));
        if ($path === '') {
            return false;
        }

        return (bool) preg_match('#(?:^|/)content-projects(?:/|$)#', $path)
            || (bool) preg_match('#(?:^|/)publishing-queue(?:/|$)#', $path);
    }

    public static function resolveUiPath(): string
    {
        if (! app()->bound('request')) {
            return '';
        }

        $path = trim((string) request()->path(), '/');
        if ($path !== '' && ! str_starts_with($path, 'livewire/')) {
            return $path;
        }

        $referer = (string) request()->headers->get('referer', '');
        if ($referer === '') {
            return $path;
        }

        $fromReferer = (string) parse_url($referer, PHP_URL_PATH);

        return trim($fromReferer, '/');
    }

    // ─── Bài viết ────────────────────────────────────────────────────────

    public static function isArticlesModule(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.articles.*',
            'filament.seo.pages.articles.*',
        );
    }

    /**
     * Categories shares articles.index — only the intentional `tab` discriminator
     * is read (site_id / filters ignored). Other article routes never match.
     */
    public static function isArticlesCategoriesNav(?string $route = null, ?string $tab = null): bool
    {
        if (! self::check($route, 'filament.seo.resources.articles.index')) {
            return false;
        }

        return self::resolveArticlesIndexTab($tab) === 'categories';
    }

    /** All-posts entry: index (non-categories) + editor/detail/queue/trash/…. */
    public static function isArticlesListNav(?string $route = null, ?string $tab = null): bool
    {
        if (self::isArticlesCategoriesNav($route, $tab)) {
            return false;
        }

        return self::isArticlesModule($route);
    }

    // ─── Từ khóa ─────────────────────────────────────────────────────────

    public static function isKeywordsModule(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.keywords.*',
            'filament.seo.pages.keywords.*',
        );
    }

    public static function isKeywordsDictionaryNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.keywords.index');
    }

    public static function isKeywordsFocusNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.keywords.focus');
    }

    public static function isKeywordsGroupsNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.keywords.groups');
    }

    public static function isKeywordsClustersNav(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.resources.keywords.clusters',
            'filament.seo.resources.keywords.cluster',
        );
    }

    public static function isKeywordsBrokenLinksNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.keywords.anchor-audit');
    }

    public static function isKeywordsExternalNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.resources.keywords.external');
    }

    // ─── SEO ─────────────────────────────────────────────────────────────

    public static function isSeoModule(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.pages.performance-hub',
        );
    }

    public static function isSeoPerformanceNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.performance-hub');
    }

    /**
     * @deprecated SEO Social Profiles page retired — social accounts live in Seeding.
     */
    public static function isSocialNav(?string $route = null): bool
    {
        return false;
    }

    /**
     * Seeding lives on its own panel (/seeding). Not part of the SEO module;
     * SEO sidebar may still expose a top-level shortcut owned by the Seeding addon.
     */
    public static function isSeedingTopicsNav(?string $route = null): bool
    {
        if ($route === null && app()->bound('request')) {
            $req = request();
            if ($req->is('seeding') || $req->is('seeding/*')) {
                return true;
            }
        }

        return self::check($route,
            'filament.seeding.pages.workspace',
            'filament.seeding.pages.topic-manage',
            // Legacy SEO-hosted route names (pre-extraction); kept for string checks only.
            'filament.seo.pages.seeding-topics',
            'filament.seo.pages.seeding-topic-manage',
        );
    }

    // ─── Hệ thống ────────────────────────────────────────────────────────

    public static function isSystemModule(?string $route = null): bool
    {
        return self::check($route,
            'filament.seo.pages.content-operations',
            'filament.seo.pages.product-gallery-canary',
        );
    }

    public static function isOperationCenterNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.content-operations');
    }

    public static function isPgCanaryNav(?string $route = null): bool
    {
        return self::check($route, 'filament.seo.pages.product-gallery-canary');
    }

    public static function isLandingDashboard(?string $route = null): bool
    {
        if (self::check($route, 'filament.seo.pages.dashboard')) {
            return true;
        }

        if (! app()->bound('request')) {
            return false;
        }

        $path = trim((string) request()->path(), '/');

        // /seo or /seo/{connection_hash} — Filament home Dashboard only.
        if ((bool) preg_match('#^seo(?:/[a-zA-Z0-9]{32,64})?$#', $path)) {
            return true;
        }

        // Livewire POSTs hit /livewire/update — resolve from Referer when available.
        if ($path === 'livewire/update' || str_starts_with($path, 'livewire/')) {
            $referer = (string) request()->headers->get('referer', '');
            if ($referer === '') {
                return false;
            }

            $refererPath = trim((string) (parse_url($referer, PHP_URL_PATH) ?? ''), '/');

            return (bool) preg_match('#^seo(?:/[a-zA-Z0-9]{32,64})?$#', $refererPath);
        }

        return false;
    }

    public static function isStatisticsPage(?string $route = null): bool
    {
        if (self::check($route, 'filament.seo.pages.statistics')) {
            return true;
        }

        if (! app()->bound('request')) {
            return false;
        }

        $path = trim((string) request()->path(), '/');

        if ((bool) preg_match('#^seo(?:/[a-zA-Z0-9]{32,64})?/statistics$#', $path)) {
            return true;
        }

        if ($path === 'livewire/update' || str_starts_with($path, 'livewire/')) {
            $referer = (string) request()->headers->get('referer', '');
            if ($referer === '') {
                return false;
            }

            $refererPath = trim((string) (parse_url($referer, PHP_URL_PATH) ?? ''), '/');

            return (bool) preg_match('#^seo(?:/[a-zA-Z0-9]{32,64})?/statistics$#', $refererPath);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function shortLoginUrl(array $parameters = []): string
    {
        return route('login');
    }

    private static function check(?string $route, string ...$patterns): bool
    {
        if ($route !== null) {
            return self::matches($route, ...$patterns);
        }

        return self::is(...$patterns);
    }

    private static function resolveArticlesIndexTab(?string $tab = null): string
    {
        if (is_string($tab) && $tab !== '') {
            return $tab;
        }

        if (! app()->bound('request')) {
            return 'posts';
        }

        $queryTab = request()->query('tab');

        return is_string($queryTab) && $queryTab !== '' ? $queryTab : 'posts';
    }
}
