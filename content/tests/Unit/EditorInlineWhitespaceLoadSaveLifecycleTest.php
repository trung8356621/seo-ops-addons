<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentHtmlIngest;
use Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentWriter;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Tests\Support\ProjectRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Owner decision 2026-12-08: opening an article never rewrites inline whitespace by heuristic.
 *
 * Lifecycle per round: stored body → editor bootstrap (resolveForBootstrap) → editor JSON → save request
 * (real TrimStrings middleware) → server render + persist canonicalization → stored body → reload.
 */
final class EditorInlineWhitespaceLoadSaveLifecycleTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function bodies(): array
    {
        return [
            'intentional glue Wi<strong>Fi</strong>' => ['<p>Kết nối Wi<strong>Fi</strong> ổn định cho balo<a href="https://example.com/s/" target="_blank" rel="noopener noreferrer">s</a> laptop.</p>'],
            'valid spacing around link / strong / em' => ['<p>Vải oxford <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">tốt hơn</a> vải canvas, <strong>bền</strong> và <em>nhẹ</em>.</p>'],
            'suspected old loss stays as stored' => ['<p>Vải oxford<a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">tốt hơn</a>vải canvas và<strong>bền</strong>hơn.</p>'],
            // One editor block each (the editor never stores two block elements in one text block).
            'table cell' => ['<table><tr><td><p><a href="https://example.com/b/" target="_blank" rel="noopener noreferrer">Vải oxford</a> rất bền</p></td></tr></table>'],
            'list item' => ['<ul><li><p>Dùng Wi<strong>Fi</strong> và <em>Bluetooth</em></p></li></ul>'],
        ];
    }

    #[DataProvider('bodies')]
    public function test_open_save_reload_never_changes_inline_whitespace(string $storedBody): void
    {
        $body = $storedBody;
        for ($round = 1; $round <= 3; $round++) {
            $boot = $this->bootstrap($body);
            self::assertSame($body, $boot['body_html'], "Round {$round}: bootstrap rewrote the stored body.");
            self::assertNotSame('body_html_repaired', $boot['source']);
            self::assertArrayNotHasKey('inline_whitespace_repaired', $boot);

            $body = $this->save($this->editorJsonFromLoadedHtml($boot['body_html']));
            self::assertSame($storedBody, $body, "Round {$round}: open + save changed the content.");
        }
    }

    public function test_manual_whitespace_edit_is_saved_and_kept(): void
    {
        $stored = self::bodies()['suspected old loss stays as stored'][0];
        $envelope = $this->editorJsonFromLoadedHtml($this->bootstrap($stored)['body_html']);

        // User types the missing spaces by hand around the link.
        $runs = &$envelope['blocks'][0]['document']['content'][0]['content'];
        $runs[0]['text'] = 'Vải oxford ';
        $runs[2]['text'] = ' vải canvas và';

        $saved = $this->save($envelope);
        self::assertStringContainsString('Vải oxford <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">tốt hơn</a> vải canvas và<strong>bền</strong>hơn.', $saved);

        $reloaded = $this->save($this->editorJsonFromLoadedHtml($this->bootstrap($saved)['body_html']));
        self::assertSame($saved, $reloaded);
    }

    public function test_client_bootstrap_detects_and_warns_without_rewriting(): void
    {
        $bootstrap = (string) file_get_contents(ProjectRoot::addonsPath().'/content/resources/js/hooks/useArticleEditorBootstrap.js');
        $editArticle = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Filament/Resources/ArticleResource/Pages/EditArticle.php');

        self::assertStringNotContainsString('repairGluedInlineMarkBoundaryWhitespace', $bootstrap);
        self::assertStringContainsString('countGluedInlineMarkBoundaries(html)', $bootstrap);
        self::assertStringContainsString("t('editor_inline_whitespace_suspect_title')", $bootstrap);
        self::assertStringContainsString('let effectiveInitialHtml = initialHtml;', $bootstrap);
        self::assertStringNotContainsString('repairWithReport', $editArticle);
        self::assertStringNotContainsString('body_html_repaired', $editArticle);
    }

    /** @return array<string, mixed> */
    private function bootstrap(string $body): array
    {
        $article = new SeoArticle;
        $article->forceFill(['id' => 1, 'body' => $body]);

        return app(ArticleEditorDocumentWriter::class)->resolveForBootstrap($article);
    }

    /** @return array<string, mixed> */
    private function editorJsonFromLoadedHtml(string $html): array
    {
        return app(ArticleEditorDocumentHtmlIngest::class)->ingestHtmlToEnvelope($html, 'b1');
    }

    /** @param array<string, mixed> $envelope */
    private function save(array $envelope): string
    {
        $request = Request::create('/api/seo/articles/1/editor-sessions/s/document', 'PUT', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['editor_document' => $envelope], JSON_UNESCAPED_UNICODE));
        $received = (new TrimStrings)->handle($request, static fn (Request $r) => $r->json()->all());

        $html = app(ArticleEditorDocumentWriter::class)->prepareCanonicalDocument($received['editor_document'])['html'];

        return str_replace(['<tbody>', '</tbody>'], '', app(ArticleEditorPersistService::class)->canonicalizeBodyForPersist($html));
    }
}
