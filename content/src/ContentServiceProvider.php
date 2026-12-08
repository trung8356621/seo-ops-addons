<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content;

use App\Core\Capability\CapabilityRegistry;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Support\ServiceProvider;

/**
 * Peer addon skeleton: registers capabilities into Client Core.
 * Implementation still migrating out of SeoContentAi legacy monolith.
 */
final class ContentServiceProvider extends ServiceProvider
{
    public const SLUG = 'content';

    /**
     * Request keys whose nested strings are content, not form values.
     *
     * The global TrimStrings middleware trims every nested string of JSON input. In the TipTap/ProseMirror
     * editor document each text node is a run between marks (" vải canvas" after a link), so trimming it
     * deletes the spaces around every link / bold / italic. The body HTML is re-rendered from this JSON on save.
     */
    public const UNTRIMMED_INPUT_KEYS = ['editor_document', 'editor_document.*'];

    public static function registerUntrimmedInputKeys(): void
    {
        TrimStrings::except(self::UNTRIMMED_INPUT_KEYS);
    }

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/language-repair.php', 'language-repair');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/specialized-workflow.php', 'specialized-workflow');
        $this->mergeConfigFrom(dirname(__DIR__).'/config/semantic-tags.php', 'semantic_tags');
        // Extra early provider (seo-content-ai compat). WordPress addon is DB-gated
        // and may not bind the catalog before EditArticle resolves this port.
        $this->app->singleton(
            \Omnichannel\Addons\Publishing\Contracts\PublishingTaxonomyCatalog::class,
            \Omnichannel\Addons\WordPress\Services\WordPressPublishingTaxonomyCatalog::class,
        );
        $this->registerCapabilities();
    }

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'content');
        self::registerUntrimmedInputKeys();
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Omnichannel\Addons\Content\Console\RescanArticleLanguageIssuesCommand::class,
                \Omnichannel\Addons\Content\Console\RunLanguageRepairCommand::class,
                \Omnichannel\Addons\Content\Console\ApplyLanguageRepairBatchCommand::class,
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
