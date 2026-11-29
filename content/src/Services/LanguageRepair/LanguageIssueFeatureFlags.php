<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\Schema;

final class LanguageIssueFeatureFlags
{
    public function detectionEnabled(): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return false;
        }

        return (bool) config('language-repair.detection_enabled', false);
    }

    public function shadowMode(): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return true;
        }

        return (bool) config('language-repair.shadow_mode', true);
    }

    public function nonBlockingEnabled(): bool
    {
        return $this->detectionEnabled()
            && (bool) config('language-repair.non_blocking', false)
            && $this->storageReady();
    }

    public function storageReady(): bool
    {
        if (! function_exists('app') || ! app()->bound('db')) {
            return false;
        }

        try {
            return Schema::connection('omi_seo_ai')->hasTable('seo_article_language_issues');
        } catch (\Throwable) {
            return false;
        }
    }
}
