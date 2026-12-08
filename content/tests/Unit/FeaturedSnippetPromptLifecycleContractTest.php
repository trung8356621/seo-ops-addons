<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Featured Snippet prompt modal lifecycle: idle → generating → preview, Generate ≠ Insert,
 * every execution ends (failure event + client timeout), insert once, visible buttons.
 */
final class FeaturedSnippetPromptLifecycleContractTest extends TestCase
{
    private function src(string $relative): string
    {
        $path = dirname(__DIR__, 3).'/'.$relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_modal_footer_states_and_owned_button_classes(): void
    {
        $modal = $this->src('seo/resources/js/components/FeaturedSnippetPromptModal.jsx');

        self::assertStringContainsString("featured_snippet_prompt_rerun", $modal);
        self::assertStringContainsString("featured_snippet_prompt_run", $modal);
        self::assertMatchesRegularExpression('/\{hasPreview \? \(\s*<button[\s\S]*data-seo-fs-insert="1"/', $modal);
        self::assertStringContainsString('disabled={generating || !canGenerate}', $modal);
        self::assertStringContainsString("article-featured-snippet-failed", $modal);
        // Filament app.css has no bg-emerald-600 → the old insert button rendered invisible.
        self::assertStringNotContainsString('bg-emerald-600', $modal);
        self::assertStringContainsString('seo-fs-prompt-modal__btn--primary', $modal);

        $css = $this->src('content/resources/css/article-editor.css');
        self::assertStringContainsString('.seo-fs-prompt-modal__btn--primary {', $css);
    }

    public function test_generate_never_mutates_blocks_and_always_terminates(): void
    {
        $outline = $this->src('content/resources/js/hooks/useArticleEditorOutline.js');
        $start = (int) strpos($outline, 'const runFeaturedSnippetPromptGenerate');
        $generate = substr($outline, $start, (int) strpos($outline, 'const confirmFeaturedSnippetPromptInsert') - $start);

        self::assertStringContainsString("mode: 'prompt-preview'", $generate);
        self::assertStringContainsString('requestId', $generate);
        self::assertStringContainsString('FEATURED_SNIPPET_CLIENT_TIMEOUT_MS', $generate);
        self::assertStringContainsString("'article-featured-snippet-failed'", $generate);
        self::assertStringNotContainsString('setBlocks', $generate);
        self::assertStringNotContainsString('insertFeaturedSnippetAsNewSectionAfter', $generate);
        self::assertStringNotContainsString('scheduleAutosave', $generate);

        $search = $this->src('content/resources/js/hooks/useArticleEditorSearch.js');
        self::assertStringContainsString("addEventListener('article-featured-snippet-failed'", $search);
    }

    public function test_insert_is_single_shot(): void
    {
        $outline = $this->src('content/resources/js/hooks/useArticleEditorOutline.js');
        $start = (int) strpos($outline, 'const confirmFeaturedSnippetPromptInsert');
        $insert = substr($outline, $start, 2500);

        self::assertStringContainsString('featuredSnippetInsertingRef.current || featuredSnippetGenerating', $insert);
        self::assertStringContainsString('featuredSnippetInsertingRef.current = true', $insert);
        self::assertStringContainsString('featuredSnippetTargetRef.current = null', $insert);
        self::assertStringContainsString('setFeaturedSnippetPromptOpen(false)', $insert);
    }

    public function test_server_handler_dispatches_terminal_failure_and_bounds(): void
    {
        $page = $this->src('content/src/Filament/Resources/ArticleResource/Pages/EditArticle.php');
        $start = (int) strpos($page, 'public function generateFeaturedSnippetFromEditor');
        $handler = substr($page, $start, 1800);
        self::assertStringContainsString('catch (\Throwable $exception)', $handler);
        self::assertStringContainsString("'article-featured-snippet-failed'", $page);

        $service = $this->src('content/src/Services/ArticleFeaturedSnippetGeneratorService.php');
        self::assertStringContainsString("\$variables['_execution_bounds_key'] = self::EXECUTION_BOUNDS_KEY", $service);
        self::assertStringContainsString('$exception->userMessage()', $service);
    }
}
