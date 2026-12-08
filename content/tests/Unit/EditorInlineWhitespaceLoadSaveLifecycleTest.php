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
 * Inline whitespace compatibility (restored 2026-12-08 after the 5922beef regression).
 *
 * Bodies saved while TrimStrings ate editor_document text nodes (fixed 6edf3bd1) have words glued to
 * strong/em/a. The load-time Whitespace Guard repairs them on open; because the save path no longer trims,
 * the first save persists the repair and later rounds are byte-stable.
 *
 * Lifecycle per round: stored body → editor bootstrap (resolveForBootstrap) → editor JSON → save request
 * (real TrimStrings middleware) → server render + persist canonicalization → stored body → reload.
 */
final class EditorInlineWhitespaceLoadSaveLifecycleTest extends TestCase
{
    private const A = ' target="_blank" rel="noopener noreferrer"';

    /** @return array<string, array{0: string, 1: string}> stored legacy body → expected body after first open + save */
    public static function legacyBodies(): array
    {
        $a = self::A;

        return [
            'vi bold / link glued (owner article 11754 shape)' => [
                '<p>Một chiếc<strong>túi tote dây rút</strong>chất lượng phụ thuộc vào<a href="https://example.com/a/"'.$a.'>độ bền</a>và giá.</p>',
                '<p>Một chiếc <strong>túi tote dây rút</strong> chất lượng phụ thuộc vào <a href="https://example.com/a/"'.$a.'>độ bền</a> và giá.</p>',
            ],
            'punctuation inside mark, then glued word' => [
                '<p><strong>Vải canvas (vải bố):</strong>Đây là<strong>chất liệu</strong>được đánh giá cao.</p>',
                '<p><strong>Vải canvas (vải bố):</strong> Đây là <strong>chất liệu</strong> được đánh giá cao.</p>',
            ],
            'italic glued, punctuation after mark untouched' => [
                '<p>Chất liệu<em>Cotton</em>mang lại cảm giác <em>mềm mại</em>.</p>',
                '<p>Chất liệu <em>Cotton</em> mang lại cảm giác <em>mềm mại</em>.</p>',
            ],
            'nested marks (canonical em>strong order)' => [
                '<p>Chọn<em><strong>vải bố</strong></em>cho túi nặng.</p>',
                '<p>Chọn <em><strong>vải bố</strong></em> cho túi nặng.</p>',
            ],
            'adjacent marks (owner example Vảicanvas)' => [
                '<p><strong>Vải</strong><strong><em>canvas</em></strong><strong>(vải bố):</strong>Đây là chất liệu bền; liên hệ <em>một</em><em><strong>xưởng may</strong></em>uy tín.</p>',
                '<p><strong>Vải</strong> <strong><em>canvas</em></strong><strong>(vải bố):</strong> Đây là chất liệu bền; liên hệ <em>một</em> <em><strong>xưởng may</strong></em> uy tín.</p>',
            ],
            'english' => [
                '<p>Pick a<strong>heavy canvas</strong>bag with<a href="https://example.com/e/"'.$a.'>reinforced seams</a>for groceries.</p>',
                '<p>Pick a <strong>heavy canvas</strong> bag with <a href="https://example.com/e/"'.$a.'>reinforced seams</a> for groceries.</p>',
            ],
            'list item' => [
                '<ul><li><p><strong>Vải không dệt:</strong>Thường dùng cho<strong>quà tặng</strong>vì rẻ.</p></li></ul>',
                '<ul><li><p><strong>Vải không dệt:</strong> Thường dùng cho <strong>quà tặng</strong> vì rẻ.</p></li></ul>',
            ],
            'table cell (Featured Snippet table link)' => [
                '<table><tr><td><p>Dùng<a href="https://example.com/b/"'.$a.'>vải oxford</a>khi cần chống nước</p></td></tr></table>',
                '<table><tr><td><p>Dùng <a href="https://example.com/b/"'.$a.'>vải oxford</a> khi cần chống nước</p></td></tr></table>',
            ],
        ];
    }

    #[DataProvider('legacyBodies')]
    public function test_legacy_glued_body_is_repaired_on_open_and_stable_after_save(string $stored, string $expected): void
    {
        $boot = $this->bootstrap($stored);
        self::assertSame('body_html_repaired', $boot['source']);
        self::assertTrue($boot['inline_whitespace_repaired']);
        self::assertSame($expected, $boot['body_html']);

        $body = $this->save($this->editorJsonFromLoadedHtml($boot['body_html']));
        self::assertSame(self::spacing($expected), self::spacing($body), 'First save must persist the repaired spacing (TrimStrings exempt).');

        for ($round = 2; $round <= 4; $round++) {
            $boot = $this->bootstrap($body);
            self::assertNotSame('body_html_repaired', $boot['source'], "Round {$round}: repaired body re-flagged.");
            self::assertSame($body, $boot['body_html']);
            $body = $this->save($this->editorJsonFromLoadedHtml($boot['body_html']));
            self::assertSame(self::spacing($expected), self::spacing($body), "Round {$round}: load + save changed the content.");
        }
    }

    /**
     * Whitespace/text identity, ignoring the order of directly nested strong/em (a separate, known
     * serializer quirk that is out of scope here).
     */
    private static function spacing(string $html): string
    {
        return str_replace(['<strong><em>', '</em></strong>'], ['<em><strong>', '</strong></em>'], $html);
    }

    /** @return array<string, array{0: string}> */
    public static function cleanBodies(): array
    {
        $a = self::A;

        return [
            'valid spacing around link / strong / em' => ['<p>Vải oxford <a href="https://example.com/a/"'.$a.'>tốt hơn</a> vải canvas, <strong>bền</strong> và <em>nhẹ</em>.</p>'],
            'new AI article never saved in editor' => ['<p>Túi <strong>canvas</strong> bền, <em>cotton</em> mềm; xem <a href="https://example.com/c/"'.$a.'>bảng giá</a>.</p>'],
            'english punctuation' => ['<p>Use <strong>canvas</strong>, <em>cotton</em> or <a href="https://example.com/p/"'.$a.'>polyester</a>!</p>'],
            'table cell' => ['<table><tr><td><p><a href="https://example.com/b/"'.$a.'>Vải oxford</a> rất bền</p></td></tr></table>'],
        ];
    }

    #[DataProvider('cleanBodies')]
    public function test_clean_body_is_never_changed_by_open_save_reload(string $stored): void
    {
        $body = $stored;
        for ($round = 1; $round <= 3; $round++) {
            $boot = $this->bootstrap($body);
            self::assertNotSame('body_html_repaired', $boot['source']);
            self::assertSame($stored, $boot['body_html']);
            $body = $this->save($this->editorJsonFromLoadedHtml($boot['body_html']));
            self::assertSame($stored, $body, "Round {$round}: open + save changed clean content.");
        }
    }

    public function test_intentional_glue_trade_off_is_spaced_once_then_stable(): void
    {
        // Accepted compatibility trade-off (pre-regression behaviour): the guard cannot tell Wi<strong>Fi</strong>
        // from lost spacing, so it is spaced on first open. The user can remove the space; it is not re-added
        // unless the glue is saved again.
        $boot = $this->bootstrap('<p>Kết nối Wi<strong>Fi</strong> ổn định.</p>');
        self::assertSame('<p>Kết nối Wi <strong>Fi</strong> ổn định.</p>', $boot['body_html']);
        $body = $this->save($this->editorJsonFromLoadedHtml($boot['body_html']));
        self::assertSame($body, $this->save($this->editorJsonFromLoadedHtml($this->bootstrap($body)['body_html'])));
    }

    public function test_load_guard_and_trimstrings_exemption_are_both_active(): void
    {
        $bootstrap = (string) file_get_contents(ProjectRoot::addonsPath().'/content/resources/js/hooks/useArticleEditorBootstrap.js');
        $editArticle = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Filament/Resources/ArticleResource/Pages/EditArticle.php');
        $provider = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/ContentServiceProvider.php');

        self::assertStringContainsString('repairGluedInlineMarkBoundaryWhitespaceWithReport(initialHtml)', $bootstrap);
        self::assertStringContainsString('serverHtmlRepair.repaired', $bootstrap);
        self::assertStringContainsString('repairWithReport($this->bootstrapEditorHtml)', $editArticle);
        self::assertStringContainsString("'editor_document.*'", $provider);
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
