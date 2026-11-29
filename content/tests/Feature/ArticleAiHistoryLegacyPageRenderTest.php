<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Tests\Support\LegacyAddonPath;
use Tests\TestCase;

final class ArticleAiHistoryLegacyPageRenderTest extends TestCase
{
    public function test_full_ai_history_page_renders_legacy_provider_execution_without_resolving_replay_service(): void
    {
        $article = new SeoArticle();
        $article->forceFill(['id' => 14327, 'title' => 'Legacy article']);
        $groups = [[
            'prompt_key' => 'article.content.section.generate',
            'title' => 'Writing',
            'stage' => 'writing',
            'latest_status' => 'completed',
            'prompts' => [[
                'artifact_ref' => 'prompt_result:5433',
                'type' => 'Writing Unit #5433',
                'status' => 'completed',
                'canonical_prompt_key' => 'article.content.section.generate',
                'model_display' => 'Legacy Free Model',
                'is_free_candidate' => true,
                // Deliberately no replay metadata: production rows predate Prompt Replay.
            ]],
        ]];

        $component = new class($article, $groups)
        {
            public array $selectedRefs = [];
            public ?string $pendingConfirmAction = null;
            public bool $latestOnly = true;

            public function __construct(
                public SeoArticle $articleRecord,
                private readonly array $groups,
            ) {}

            public function getAiCallGroups(): array { return $this->groups; }
            public function getExecutionRuns(): array { return []; }
            public function getPromptsForWorkflowCanvas(): array { return []; }
            public function getArticleId(): int { return 14327; }
            public function getArticleEditUrl(): string { return '/seo/articles/14327/edit?site_id=4'; }
        };

        $blade = (string) file_get_contents(LegacyAddonPath::resolve(
            'resources/views/filament/resources/article-resource/pages/view-article-prompts.blade.php',
        ));
        // Render the complete page body without Filament's outer page layout, which requires
        // a real Livewire component stack unrelated to this regression.
        $renderableBlade = preg_replace(
            ['/^<x-filament-panels::page>\s*/', '/\s*<\/x-filament-panels::page>\s*$/'],
            '',
            $blade,
        );
        $compiled = Blade::compileString((string) $renderableBlade);
        $render = \Closure::bind(function () use ($compiled): string {
            $activeTab = 'ai_calls';
            $filterType = 'all';
            $filterStatus = 'all';
            $previewRef = null;
            $__env = app('view');
            ob_start();
            try {
                eval('?>'.$compiled);

                return (string) ob_get_clean();
            } catch (\Throwable $error) {
                ob_end_clean();
                throw $error;
            }
        }, $component, $component);

        $html = $render();

        self::assertStringContainsString('Writing Unit #5433', $html);
        self::assertStringContainsString('Test lại Prompt', $html);
        self::assertStringContainsString('loadPromptReplayBootstrap', $html);
        self::assertStringNotContainsString('getPromptReplayModelOptions()', $blade);
    }
}
