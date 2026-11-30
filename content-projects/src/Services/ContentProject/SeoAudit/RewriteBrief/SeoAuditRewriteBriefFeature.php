<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

/**
 * Activation switch for the AI Rewrite brief flow on "Tạo nháp cải thiện".
 *
 * OFF by default: Prompt #25 V1 is Create-only, so no Rewrite batch may call it until
 * Prompt Definition V2 is accepted. When OFF, SEO Audit draft creation behaves exactly as before
 * (no state, no gate, no job). Enable in host config: seo-content-ai.rewrite_brief.enabled = true.
 */
final class SeoAuditRewriteBriefFeature
{
    public const CONFIG_KEY = 'seo-content-ai.rewrite_brief.enabled';

    public static function enabled(): bool
    {
        if (! function_exists('config')) {
            return false;
        }

        try {
            return (bool) config(self::CONFIG_KEY, false);
        } catch (\Throwable) {
            return false;
        }
    }
}
