<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Planning V2 flag. Production default off. Local/testing default on so Owner can nghiệm thu.
 * Explicit SEO_PLANNING_V2_ENABLED always wins.
 */
final class PlanningFeature
{
    public static function enabled(): bool
    {
        $configured = config('seo-content-ai.planning_v2.enabled');
        if ($configured !== null && $configured !== '') {
            return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        }

        $env = env('SEO_PLANNING_V2_ENABLED');
        if ($env !== null && $env !== '') {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }

        return app()->environment(['local', 'testing']);
    }

    /** @return array{enabled: bool, env_key: string, production_default: bool} */
    public static function describe(): array
    {
        return [
            'enabled' => self::enabled(),
            'env_key' => 'SEO_PLANNING_V2_ENABLED',
            'production_default' => false,
        ];
    }
}
