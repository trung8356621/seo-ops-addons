<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Editor HTML -> ordered blocks of text pieces.
 *
 * - Block boundaries follow block elements (p, li, td, h1–h6, …); phrases never span two blocks.
 * - Text inside <a> is kept as a linked piece (counts as linked_occurrences, never as an anchor candidate).
 * - WordPress shortcodes are stripped ([caption]…[/caption] and [gallery]/[embed] fully), captions,
 *   figures, scripts, styles and media are skipped.
 */
final class ArticleBlockParser
{
    private const BLOCK = [
        'p', 'li', 'td', 'th', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'blockquote', 'dd', 'dt',
        'pre', 'section', 'article', 'ul', 'ol', 'table', 'caption', 'br', 'hr', 'header', 'footer', 'aside',
    ];

    private const HEADING = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    private const SKIP = [
        'script', 'style', 'noscript', 'figcaption', 'img', 'svg', 'iframe', 'video', 'audio', 'object',
        'embed', 'picture', 'source', 'button', 'form', 'input', 'select', 'textarea', 'template',
    ];

    /** @var list<array{heading: bool, pieces: list<array{text: string, linked: bool, href: string}>}> */
    private array $blocks = [];

    /** @var list<array{text: string, linked: bool, href: string}> */
    private array $pieces = [];

    private bool $heading = false;

    /**
     * @return list<array{heading: bool, pieces: list<array{text: string, linked: bool, href: string}>}>
     */
    public function parse(string $html): array
    {
        $this->blocks = [];
        $this->pieces = [];
        $this->heading = false;
        $html = self::stripShortcodes($html);
        if (trim(strip_tags($html)) === '') {
            return [];
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>'.$html.'</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body instanceof DOMNode) {
            $this->walk($body, false, '');
        }
        $this->flush();

        return $this->blocks;
    }

    public static function stripShortcodes(string $html): string
    {
        $html = (string) preg_replace('~\[(caption|gallery|embed|video|audio|playlist)\b[^\]]*\].*?\[/\1\]~isu', ' ', $html);
        $html = (string) preg_replace('~\[(gallery|embed|video|audio|playlist)\b[^\]]*/?\]~iu', ' ', $html);

        return (string) preg_replace('~\[/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?/?\]~iu', ' ', $html);
    }

    private function walk(DOMNode $node, bool $linked, string $href): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text = $child->wholeText;
                if (trim($text) !== '') {
                    $this->pieces[] = ['text' => $text, 'linked' => $linked, 'href' => $href];
                }

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::SKIP, true) || self::isCaption($child)) {
                continue;
            }
            if ($tag === 'figure') {
                // figure keeps only non-caption text blocks (tables inside figures)
                $this->flush();
                $this->walk($child, $linked, $href);
                $this->flush();

                continue;
            }
            $isBlock = in_array($tag, self::BLOCK, true);
            $isHeading = in_array($tag, self::HEADING, true);
            if ($isBlock) {
                $this->flush();
            }
            if ($isHeading) {
                $this->heading = true;
            }
            if ($tag === 'a') {
                $this->walk($child, true, trim($child->getAttribute('href')));
            } else {
                $this->walk($child, $linked, $href);
            }
            if ($isBlock) {
                $this->flush();
            }
            if ($isHeading) {
                $this->heading = false;
            }
        }
    }

    private static function isCaption(DOMElement $el): bool
    {
        $class = ' '.strtolower($el->getAttribute('class')).' ';

        return str_contains($class, ' wp-caption-text ') || str_contains($class, ' wp-element-caption ')
            || str_contains($class, ' gallery-caption ');
    }

    private function flush(): void
    {
        if ($this->pieces !== []) {
            $this->blocks[] = ['heading' => $this->heading, 'pieces' => $this->pieces];
        }
        $this->pieces = [];
    }
}
