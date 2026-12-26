<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\Releases;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Hash of what the text of an article says, whichever way its HTML is written. The editor rewrites the HTML of an
 * article that somebody only opened and saved: a paragraph inside a list item, no <thead>, a plain paragraph for a
 * managed CTA. That is not an edit and must not end an approval.
 *
 * Only the rewrites listed here are ignored. Anything unknown counts as a change, so a doubt asks for a new approval.
 */
final class ArticleContentMeaning
{
    private const MARKS = ['b' => 'strong', 'strong' => 'strong', 'i' => 'em', 'em' => 'em', 'u' => 'u', 's' => 's', 'del' => 's', 'strike' => 's', 'sub' => 'sub', 'sup' => 'sup', 'code' => 'code', 'mark' => 'mark', 'span' => 'span', 'a' => 'a'];

    /** Wrappers that change nothing for a reader. */
    private const TRANSPARENT = ['thead', 'tbody', 'tfoot', 'colgroup', 'col'];

    /** Holders in which a single paragraph is the same as the bare text. */
    private const HOLDERS = ['li', 'td', 'th', 'blockquote'];

    private const VOID = ['br', 'hr', 'img'];

    private string $out = '';

    private string $marks = '';

    /** @param  list<string>  $imageKeys  identity of each <img> of the body, in order */
    public static function hash(string $body, array $imageKeys = []): string
    {
        $at = 0;
        $html = (string) preg_replace_callback('/<img\b[^>]*>/iu', static function (array $m) use ($imageKeys, &$at): string {
            $alt = preg_match('/\salt\s*=\s*(["\'])(.*?)\1/isu', $m[0], $a) === 1 ? html_entity_decode($a[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $key = $imageKeys[$at++] ?? $m[0];

            return '<img data-key="'.htmlspecialchars($key, ENT_QUOTES).'" alt="'.htmlspecialchars(trim($alt), ENT_QUOTES).'">';
        }, $body);
        $dom = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $read = $dom->loadHTML('<?xml encoding="utf-8"?><html><body>'.$html.'</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $root = $read ? $dom->getElementsByTagName('body')->item(0) : null;
        if ($root === null) {
            return hash('sha256', 'raw:'.$html);
        }
        $self = new self;
        $self->children($root, []);

        return hash('sha256', trim((string) preg_replace('/ *(\n) */', '$1', (string) preg_replace('/ +/', ' ', $self->out))));
    }

    /** @param  array<string, string>  $marks */
    private function children(DOMNode $node, array $marks): void
    {
        foreach ($node->childNodes as $child) {
            $this->node($child, $marks);
        }
    }

    /** @param  array<string, string>  $marks */
    private function node(DOMNode $node, array $marks): void
    {
        if ($node instanceof DOMText) {
            $this->text($node->data, $marks);

            return;
        }
        if ($node instanceof DOMComment) {
            $this->tag('!'.trim($node->data));

            return;
        }
        if (! $node instanceof DOMElement) {
            return;
        }
        $name = strtolower($node->tagName);
        if (isset(self::MARKS[$name])) {
            $attributes = $this->attributes($node);
            if ($name !== 'span' || $attributes !== '') {
                // The order of nested marks says nothing; two different spans or links inside each other do.
                $mark = self::MARKS[$name];
                $marks[$mark] = ($name === 'span' && isset($marks[$mark]) ? $marks[$mark].'+' : '').$mark.$attributes;
                ksort($marks);
            }
            $this->children($node, $marks);

            return;
        }
        if (in_array($name, self::VOID, true)) {
            // An image or a line break can carry a link.
            $this->tag($name.$this->attributes($node).(isset($marks['a']) && $name === 'img' ? ' in '.$marks['a'] : ''));

            return;
        }
        $cta = $name === 'div' && in_array('seo-managed-cta', $this->classes($node), true);
        $bare = in_array($name, self::TRANSPARENT, true) || ($cta && $node->getElementsByTagName('p')->length > 0)
            || ($name === 'p' && $this->isOnlyParagraph($node));
        if ($name === 'p' && ! $bare && trim(str_replace("\u{a0}", ' ', $node->textContent)) === '' && $node->getElementsByTagName('*')->length === 0) {
            return; // An empty line of the editor.
        }
        if ($bare) {
            $this->children($node, $marks);

            return;
        }
        $this->tag($cta ? 'p' : $name.$this->attributes($node));
        $this->children($node, $marks);
        $this->tag('/'.($cta ? 'p' : $name));
    }

    private function isOnlyParagraph(DOMElement $p): bool
    {
        $holder = $p->parentNode;
        if (! $holder instanceof DOMElement || ! in_array(strtolower($holder->tagName), self::HOLDERS, true) || $this->attributes($p) !== '') {
            return false;
        }
        foreach ($holder->childNodes as $c) {
            // Text beside the paragraph would run into it.
            if ($c !== $p && (($c instanceof DOMElement && strtolower($c->tagName) === 'p') || ($c instanceof DOMText && trim($c->data) !== ''))) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, string>  $marks */
    private function text(string $text, array $marks): void
    {
        $with = implode(' ', $marks);
        // Spaces carry no mark: the editor moves them in and out of bold and links.
        foreach (preg_split('/([\s\x{a0}]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (trim(str_replace("\u{a0}", ' ', $part)) === '') {
                $this->out .= ' ';

                continue;
            }
            if ($with !== $this->marks) {
                $this->out .= "\x01".$with."\x02";
                $this->marks = $with;
            }
            $this->out .= $part;
        }
    }

    private function tag(string $tag): void
    {
        $this->out .= "\n<".$tag.">\n";
        $this->marks = "\x00"; // The next text says its marks again.
    }

    private function attributes(DOMElement $e): string
    {
        $name = strtolower($e->tagName);
        $kept = [];
        foreach ($e->attributes as $a) {
            $key = strtolower($a->name);
            $value = trim((string) preg_replace('/\s+/u', ' ', $a->value));
            if ($key === 'class') {
                $value = implode(' ', $this->classes($e));
            } elseif ($key === 'rel') {
                // The browser protection of a new tab; nofollow and sponsored do matter.
                $words = array_diff(preg_split('/\s+/', strtolower($value)) ?: [], ['noopener', 'noreferrer', '']);
                sort($words);
                $value = implode(' ', $words);
            }
            if (($value === '' && $key !== 'alt') || $key === 'data-omi-faq' || (in_array($key, ['colspan', 'rowspan'], true) && $value === '1')
                || ($name === 'a' && $key === 'target') || ($name === 'table' && $key === 'style' && preg_match('/^min-width:\s*[\d.]+px;?$/', $value) === 1)) {
                continue;
            }
            $kept[$key] = $key.'='.json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        ksort($kept);

        return $kept === [] ? '' : ' '.implode(' ', $kept);
    }

    /** @return list<string> */
    private function classes(DOMElement $e): array
    {
        $classes = array_values(array_filter(preg_split('/\s+/', $e->getAttribute('class')) ?: []));
        sort($classes);

        return $classes;
    }
}
