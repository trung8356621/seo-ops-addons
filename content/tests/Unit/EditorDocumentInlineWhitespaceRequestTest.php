<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Omnichannel\Addons\Content\ContentServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentHtmlIngest;
use Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentWriter;
use Tests\TestCase;

/**
 * P-1: spaces around inline marks (link / bold / italic) were lost on save.
 *
 * Root cause: the global TrimStrings middleware trimmed every TipTap text node of `editor_document`
 * (" vải canvas" → "vải canvas"), and the body HTML is re-rendered from that JSON on save.
 */
final class EditorDocumentInlineWhitespaceRequestTest extends TestCase
{
    private const LINK = ['type' => 'link', 'attrs' => ['href' => 'https://example.com/a/']];

    protected function tearDown(): void
    {
        TrimStrings::flushState();
        parent::tearDown();
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: string}> */
    public static function inlineCases(): array
    {
        $t = static fn (string $text, array $marks = []): array => $marks === []
            ? ['type' => 'text', 'text' => $text]
            : ['type' => 'text', 'text' => $text, 'marks' => $marks];
        $p = static fn (array ...$runs): array => ['type' => 'paragraph', 'content' => $runs];
        $link = self::LINK;
        $bold = ['type' => 'bold'];
        $italic = ['type' => 'italic'];

        return [
            'link mid sentence (vi)' => [
                [$p($t('Vải oxford '), $t('tốt hơn', [$link]), $t(' vải canvas.'))],
                '<p>Vải oxford <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">tốt hơn</a> vải canvas.</p>',
            ],
            'link at start and end of sentence (en)' => [
                [$p($t('Oxford', [$link]), $t(' is durable and so is '), $t('canvas', [$link]))],
                '<p><a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">Oxford</a> is durable and so is <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">canvas</a></p>',
            ],
            'link before punctuation keeps no invented space' => [
                [$p($t('Chọn '), $t('vải oxford', [$link]), $t(', vải canvas.'))],
                '<p>Chọn <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">vải oxford</a>, vải canvas.</p>',
            ],
            'intentional glue stays glued' => [
                [$p($t('Wi'), $t('Fi', [$bold]), $t(' and balo'), $t('s', [$link]))],
                '<p>Wi<strong>Fi</strong> and balo<a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">s</a></p>',
            ],
            'link inside bold and bold inside link' => [
                [$p($t('Xem '), $t('balo ', [$bold]), $t('laptop', [$bold, $link]), $t(' rồi '), $t('đọc ', [$link]), $t('kỹ', [$link, $italic]), $t(' nhé'))],
                '<p>Xem <strong>balo </strong><strong><a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">laptop</a></strong> rồi <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">đọc <em>kỹ</em></a> nhé</p>',
            ],
            'spaces around strong and em' => [
                [$p($t('Text '), $t('đậm', [$bold]), $t(' và '), $t('nghiêng', [$italic]), $t(' nữa.'))],
                '<p>Text <strong>đậm</strong> và <em>nghiêng</em> nữa.</p>',
            ],
            'list item' => [
                [['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$p($t('Dùng '), $t('vải oxford', [$link]), $t(' cho balo'))]]]]],
                '<ul><li><p>Dùng <a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">vải oxford</a> cho balo</p></li></ul>',
            ],
            'table cell' => [
                [['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [$p($t('Vải oxford', [$link]), $t(' rất bền'))]]]]]]],
                '<table><tr><td><p><a href="https://example.com/a/" target="_blank" rel="noopener noreferrer">Vải oxford</a> rất bền</p></td></tr></table>',
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $content
     */
    #[DataProvider('inlineCases')]
    public function test_editor_document_survives_request_middleware_and_server_render(array $content, string $expectedHtml): void
    {
        $envelope = $this->envelope($content);
        $received = $this->throughTrimStrings(['html' => '  <p>x</p>  ', 'editor_document' => $envelope]);

        self::assertSame($envelope, $received['editor_document'], 'TipTap text nodes must reach the server untouched.');
        self::assertSame('<p>x</p>', $received['html'], 'Other inputs are still trimmed.');

        $html = app(ArticleEditorDocumentWriter::class)->prepareCanonicalDocument($received['editor_document'])['html'];
        self::assertSame($expectedHtml, $this->withoutTableWrapperNoise($html));
    }

    public function test_save_reload_save_is_stable(): void
    {
        $writer = app(ArticleEditorDocumentWriter::class);
        $ingest = app(ArticleEditorDocumentHtmlIngest::class);
        $cases = self::inlineCases();
        foreach (['link mid sentence (vi)', 'link before punctuation keeps no invented space', 'spaces around strong and em', 'list item', 'table cell', 'link inside bold and bold inside link'] as $name) {
            $nestedMarks = $name === 'link inside bold and bold inside link';
            $expectedText = html_entity_decode(strip_tags($cases[$name][1]));
            $html = null;
            $envelope = $this->envelope($cases[$name][0]);

            for ($round = 0; $round < 3; $round++) {
                $received = $this->throughTrimStrings(['editor_document' => $envelope]);
                $next = $writer->prepareCanonicalDocument($received['editor_document'])['html'];
                self::assertSame($expectedText, html_entity_decode(strip_tags($next)), "{$name}: round {$round} changed text or whitespace.");
                // Nested link+bold: server HTML ingest flips mark nesting order (pre-existing, text unaffected).
                if ($html !== null && ! $nestedMarks) {
                    self::assertSame($html, $next, "{$name}: round {$round} changed the saved HTML.");
                }
                $html = $next;
                $envelope = $ingest->ingestHtmlToEnvelope($html, 'p1');
            }
        }
    }

    public function test_content_provider_boot_registers_the_exemption(): void
    {
        self::assertNotNull($this->app->getProvider(ContentServiceProvider::class), 'Content addon provider must be booted.');
        $received = $this->throughTrimStrings(['editor_document' => ['blocks' => [['text' => ' a ']]], 'title' => ' t ']);

        self::assertSame(' a ', $received['editor_document']['blocks'][0]['text']);
        self::assertSame('t', $received['title']);
    }

    public function test_without_the_exemption_trim_strings_eats_mark_boundary_spaces(): void
    {
        TrimStrings::flushState();
        $received = $this->throughTrimStrings(['editor_document' => $this->envelope(self::inlineCases()['link mid sentence (vi)'][0])]);
        $runs = $received['editor_document']['blocks'][0]['document']['content'][0]['content'];

        self::assertSame('Vải oxford', $runs[0]['text']);
        self::assertSame('vải canvas.', $runs[2]['text']);
    }

    /**
     * @param  list<array<string, mixed>>  $content
     * @return array<string, mixed>
     */
    private function envelope(array $content): array
    {
        return [
            'schema_version' => 1,
            'type' => 'article_document',
            'blocks' => [['id' => 'p1', 'type' => 'text', 'document' => ['type' => 'doc', 'content' => $content]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function throughTrimStrings(array $payload): array
    {
        $request = Request::create('/api/seo/articles/1/editor-sessions/s/document', 'PUT', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload, JSON_UNESCAPED_UNICODE));

        return (new TrimStrings)->handle($request, static fn (Request $r) => $r->json()->all());
    }

    private function withoutTableWrapperNoise(string $html): string
    {
        return (string) preg_replace('#<tbody>|</tbody>#', '', $html);
    }
}
