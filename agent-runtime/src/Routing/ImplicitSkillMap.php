<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * R-1: the implicit skill a routed turn belongs to. Derived from the route the Semantic Router already
 * chose (capability, then module); never chosen by the user and never by a second classifier. Native
 * providers receive it with the prepared context; the matching guidance lives in the published
 * `seo-analysis/SKILL.md` section named here.
 *
 * Skill Retrieval V1 fix: the capability decides first. The module alone was wrong for
 * work.* (module content_projects -> content-projects instead of work history), seo_audit.improve via
 * module articles (-> content-inventory instead of seo-audit) and biz.link.* (module internal_links
 * was not mapped at all).
 */
final class ImplicitSkillMap
{
    /** skill key => [skill id, label, SKILL.md section] */
    private const SKILLS = [
        'keywords' => ['keyword-intelligence', 'Keyword Intelligence', 'Keyword Intelligence'],
        'articles' => ['content-inventory', 'Content inventory', 'Articles'],
        'seo_audit' => ['seo-audit', 'SEO audit', 'SEO audit'],
        'gsc' => ['search-performance', 'Search performance (GSC)', 'Search Console'],
        'content_projects' => ['content-projects', 'Content projects', 'Content projects'],
        'links' => ['internal-linking', 'Internal linking', 'Links'],
        'operations' => ['operations', 'Site operations', 'Operations'],
        'work' => ['work-history', 'Work history', 'Work history'],
    ];

    /** module => skill key (used only when no capability prefix matches). */
    private const BY_MODULE = [
        'keywords' => 'keywords',
        'topics' => 'keywords',
        'articles' => 'articles',
        'seo_audit' => 'seo_audit',
        'onpage' => 'seo_audit',
        'gsc' => 'gsc',
        'content_projects' => 'content_projects',
        'links' => 'links',
        'internal_links' => 'links',
        'operations' => 'operations',
        'work' => 'work',
    ];

    /** capability prefix => skill key; checked first, most specific prefixes first. */
    private const BY_CAPABILITY_PREFIX = [
        'work.' => 'work',
        'seo_audit.' => 'seo_audit',
        'articles.improve' => 'seo_audit',
        'biz.onpage.' => 'seo_audit',
        'keywords.' => 'keywords',
        'content.topic' => 'keywords',
        'biz.keyword.' => 'keywords',
        'biz.topic.' => 'keywords',
        'articles.' => 'articles',
        'gsc.' => 'gsc',
        'content_projects.' => 'content_projects',
        'links.' => 'links',
        'biz.link.' => 'links',
        'biz.ops.' => 'operations',
    ];

    /** @return array{id: string, label: string, skill_section: string, source: string}|null */
    public static function forRoute(?LocalToolRoute $route): ?array
    {
        if (! $route instanceof LocalToolRoute) {
            return null;
        }
        $key = null;
        if (is_string($route->capability) && $route->capability !== '') {
            foreach (self::BY_CAPABILITY_PREFIX as $prefix => $candidate) {
                if (str_starts_with($route->capability, $prefix)) {
                    $key = $candidate;
                    break;
                }
            }
        }
        if ($key === null && is_string($route->module) && $route->module !== '') {
            $key = self::BY_MODULE[$route->module] ?? null;
        }
        if ($key === null) {
            return null;
        }
        [$id, $label, $section] = self::SKILLS[$key];

        return ['id' => $id, 'label' => $label, 'skill_section' => $section, 'source' => 'semantic_router'];
    }
}
