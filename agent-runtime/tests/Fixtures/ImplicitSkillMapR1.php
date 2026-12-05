<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Fixtures;

use Omnichannel\Addons\AgentRuntime\Routing\LocalToolRoute;

/**
 * FROZEN COPY of R-1 (commit 7a277908) ImplicitSkillMap, kept only as a regression oracle.
 * R-1: the implicit skill a routed turn belongs to. Derived from the route the Semantic Router already
 * chose (module + capability); never chosen by the user and never by a second classifier. Native
 * providers receive it with the prepared context; the matching guidance lives in the published
 * `seo-analysis/SKILL.md` section named here.
 */
final class ImplicitSkillMapR1
{
    /** module => [skill id, label, SKILL.md section] */
    private const BY_MODULE = [
        'keywords' => ['keyword-intelligence', 'Keyword Intelligence', 'Keyword Intelligence'],
        'articles' => ['content-inventory', 'Content inventory', 'Articles'],
        'seo_audit' => ['seo-audit', 'SEO audit', 'SEO audit'],
        'onpage' => ['seo-audit', 'SEO audit', 'SEO audit'],
        'gsc' => ['search-performance', 'Search performance (GSC)', 'Search Console'],
        'content_projects' => ['content-projects', 'Content projects', 'Content projects'],
        'links' => ['internal-linking', 'Internal linking', 'Links'],
        'topics' => ['keyword-intelligence', 'Keyword Intelligence', 'Keyword Intelligence'],
        'operations' => ['operations', 'Site operations', 'Operations'],
        'work' => ['work-history', 'Work history', 'Work history'],
    ];

    /** capability prefix => module, for routes that carry no module. */
    private const BY_CAPABILITY_PREFIX = [
        'keywords.' => 'keywords',
        'content.topic' => 'keywords',
        'biz.keyword.' => 'keywords',
        'biz.topic.' => 'keywords',
        'articles.' => 'articles',
        'seo_audit.' => 'seo_audit',
        'biz.onpage.' => 'seo_audit',
        'gsc.' => 'gsc',
        'content_projects.' => 'content_projects',
        'links.' => 'links',
        'biz.link.' => 'links',
        'biz.ops.' => 'operations',
        'work.' => 'work',
    ];

    /** @return array{id: string, label: string, skill_section: string, source: string}|null */
    public static function forRoute(?LocalToolRoute $route): ?array
    {
        if (! $route instanceof LocalToolRoute) {
            return null;
        }
        $module = is_string($route->module) && $route->module !== '' ? $route->module : null;
        if ($module === null && is_string($route->capability)) {
            foreach (self::BY_CAPABILITY_PREFIX as $prefix => $candidate) {
                if (str_starts_with($route->capability, $prefix)) {
                    $module = $candidate;
                    break;
                }
            }
        }
        if ($module === null || ! isset(self::BY_MODULE[$module])) {
            return null;
        }
        [$id, $label, $section] = self::BY_MODULE[$module];

        return ['id' => $id, 'label' => $label, 'skill_section' => $section, 'source' => 'semantic_router'];
    }
}
