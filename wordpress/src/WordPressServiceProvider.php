<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress;

use App\Core\Capability\CapabilityRegistry;
use Illuminate\Support\ServiceProvider;
use Omnichannel\Addons\Publishing\Contracts\PublishingTaxonomyCatalog;
use Omnichannel\Addons\WordPress\Services\WordPressPublishingTaxonomyCatalog;

/**
 * Peer addon skeleton: registers capabilities into Client Core.
 * Implementation still migrating out of SeoContentAi legacy monolith.
 */
final class WordPressServiceProvider extends ServiceProvider
{
    public const SLUG = 'wordpress';

    public function register(): void
    {
        $this->app->singleton(PublishingTaxonomyCatalog::class, WordPressPublishingTaxonomyCatalog::class);
        // Per request / per queue job cache of WP Sync Exclusions.
        $this->app->scoped(\Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry::class);
        // One delivery at a time per request / queue job.
        $this->app->scoped(\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate::class);
        $this->registerCapabilities();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Omnichannel\Addons\WordPress\Console\PurgeExpiredArticleWpContentCacheCommand::class,
            ]);
        }
    }

    private function registerCapabilities(): void
    {
        if (! $this->app->bound(CapabilityRegistry::class)) {
            return;
        }

        /** @var CapabilityRegistry $caps */
        $caps = $this->app->make(CapabilityRegistry::class);
        foreach ($this->providedCapabilityIds() as $id) {
            if ($caps->has($id)) {
                continue;
            }
            $caps->register($id, new CapabilityMarker($id, self::SLUG), self::SLUG);
        }
    }

    /** @return list<string> */
    private function providedCapabilityIds(): array
    {
        $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'addon.json';
        if (! is_file($path)) {
            return [];
        }

        $meta = json_decode((string) file_get_contents($path), true);
        if (! is_array($meta) || ! is_array($meta['provides'] ?? null)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $meta['provides'])));
    }
}

final class CapabilityMarker
{
    public function __construct(
        public readonly string $id,
        public readonly string $ownerSlug,
    ) {}
}
