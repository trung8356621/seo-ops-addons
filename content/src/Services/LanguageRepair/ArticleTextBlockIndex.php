<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Single source of truth for BLR text blocks: which HTML elements are blocks, their
 * `tag[ordinal]` locators and their whitespace-normalized text. Shared by detection
 * (BLR-A scan), dispatch revalidation (BLR-B) and apply verification (BLR-C).
 */
final class ArticleTextBlockIndex
{
    public const BLOCK_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'td', 'th'];

    private const HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /**
     * @return list<array{locator: string, tag: string, text: string, heading: string, text_nodes: list<string>}>
     */
    public function blocks(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="blr-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded !== true) {
            return [];
        }
        $root = $document->getElementById('blr-root');
        if (! $root instanceof DOMElement) {
            return [];
        }

        $nodes = (new DOMXPath($document))->query(
            './/*[self::p or self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::li or self::td or self::th]',
            $root,
        );
        if ($nodes === false) {
            return [];
        }

        $blocks = [];
        $ordinals = [];
        $heading = '';
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || $this->insideNestedBlock($node, $root)) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (! in_array($tag, self::BLOCK_TAGS, true)) {
                continue;
            }
            $ordinals[$tag] = (int) ($ordinals[$tag] ?? 0) + 1;
            $text = self::normalize((string) ($node->textContent ?? ''));
            if (in_array($tag, self::HEADING_TAGS, true) && $text !== '') {
                $heading = $text;
            }
            $blocks[] = [
                'locator' => $tag.'['.$ordinals[$tag].']',
                'tag' => $tag,
                'text' => $text,
                'heading' => in_array($tag, self::HEADING_TAGS, true) ? '' : $heading,
                'text_nodes' => $this->textNodes($node),
            ];
        }

        return $blocks;
    }

    /**
     * @param list<array{locator: string, tag: string, text: string}> $blocks
     * @return array{locator: string, tag: string, text: string, heading: string, text_nodes: list<string>}|null
     */
    public function find(array $blocks, string $locator): ?array
    {
        foreach ($blocks as $block) {
            if ($block['locator'] === $locator) {
                return $block;
            }
        }

        return null;
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @return list<string> */
    private function textNodes(DOMNode $node): array
    {
        $out = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out[] = (string) $child->data;
            } elseif ($child->hasChildNodes()) {
                array_push($out, ...$this->textNodes($child));
            }
        }

        return $out;
    }

    private function insideNestedBlock(DOMElement $node, DOMElement $root): bool
    {
        $parent = $node->parentNode;
        while ($parent instanceof DOMNode && $parent !== $root) {
            if ($parent instanceof DOMElement && in_array(strtolower($parent->tagName), self::BLOCK_TAGS, true)) {
                return true;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }
}
