<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

/**
 * SeoPrompt markdown_content → Prompt Parts.
 *
 * A part starts ONLY at a top-level `# <Role>` heading whose label maps to a known role
 * (Vai trò, Bối cảnh, Nhiệm vụ, …; optional `: name`). Every other `#` line — a free-form
 * prompt title, an H1 inside an output example, or anything inside a fenced code block —
 * is prompt content and is kept verbatim in the current part.
 *
 * Lossless rules:
 *  - Text before the first role heading becomes a leading `context` part (never dropped).
 *  - A prompt with `#` lines but no role heading is one `context` part (same bucket the
 *    previous parser assigned to unknown headings), with its headings preserved.
 *  - A prompt without any `#` heading keeps the single `task` fallback.
 */
final class PromptMarkdownParser
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function parse(string $markdown): array
    {
        $markdown = trim($markdown);
        if ($markdown === '') {
            return [];
        }

        $sections = self::splitOnRoleHeadings($markdown);
        if ($sections === null) {
            return self::singlePartFallback($markdown);
        }

        $parts = [];
        $position = 0;

        foreach ($sections as $section) {
            $role = $section['role'];
            $content = trim($section['content']);
            if ($content === '') {
                continue;
            }

            [$content, $meta] = self::extractMeta($role, $content);

            if ($content === '') {
                continue;
            }

            $parts[] = [
                'role' => $role,
                'name' => $section['name'],
                'content' => $content,
                'meta' => $meta,
                'position' => $position++,
            ];
        }

        if ($parts !== []) {
            return $parts;
        }

        return self::singlePartFallback($markdown);
    }

    /**
     * Line scanner (fence-aware). Returns null when the markdown has no top-level `#` heading at all.
     *
     * @return list<array{role: string, name: ?string, content: string}>|null
     */
    private static function splitOnRoleHeadings(string $markdown): ?array
    {
        $lines = preg_split('/\R/u', $markdown) ?: [];
        $sections = [];
        $current = ['role' => 'context', 'name' => null, 'lines' => []];
        $fence = null;
        $sawHeading = false;

        foreach ($lines as $line) {
            $fenceMarker = self::fenceMarker($line);
            if ($fence !== null) {
                $current['lines'][] = $line;
                if ($fenceMarker !== null && str_starts_with($fenceMarker, $fence) && self::isFenceClose($line)) {
                    $fence = null;
                }

                continue;
            }
            if ($fenceMarker !== null) {
                $fence = $fenceMarker[0] === '`' ? '```' : '~~~';
                $current['lines'][] = $line;

                continue;
            }

            if (preg_match('/^#\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                $sawHeading = true;
                [$label, $name] = self::extractHeaderAndName(trim($m[1]));
                $role = self::roleForHeader($label);
                if ($role !== null) {
                    $sections[] = $current;
                    $current = ['role' => $role, 'name' => $name, 'lines' => []];

                    continue;
                }
            }

            $current['lines'][] = $line;
        }
        $sections[] = $current;

        if (! $sawHeading) {
            return null;
        }

        $out = [];
        foreach ($sections as $section) {
            $out[] = [
                'role' => $section['role'],
                'name' => $section['name'],
                'content' => implode("\n", $section['lines']),
            ];
        }

        return $out;
    }

    /**
     * Opening/closing fence run (``` or ~~~, up to 3 leading spaces), or null.
     */
    private static function fenceMarker(string $line): ?string
    {
        if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private static function isFenceClose(string $line): bool
    {
        return preg_match('/^ {0,3}(`{3,}|~{3,})\s*$/', $line) === 1;
    }

    /**
     * Prompt không dùng tiêu đề # — gộp toàn bộ markdown thành một khối nhiệm vụ.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function singlePartFallback(string $markdown): array
    {
        $markdown = trim($markdown);
        if ($markdown === '') {
            return [];
        }

        return [
            [
                'role' => 'task',
                'name' => null,
                'content' => $markdown,
                'meta' => [],
                'position' => 0,
            ],
        ];
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private static function extractHeaderAndName(string $header): array
    {
        if (! str_contains($header, ':')) {
            return [trim($header), null];
        }

        [$head, $name] = array_map(
            static fn (string $value): string => trim($value),
            explode(':', $header, 2),
        );

        return [$head, $name !== '' ? $name : null];
    }

    /**
     * Known role label → role; null for any other heading (kept as content).
     */
    private static function roleForHeader(string $header): ?string
    {
        $header = mb_strtolower(trim($header));

        return match ($header) {
            'vai trò', 'role' => 'role',
            'bối cảnh', 'context' => 'context',
            'ràng buộc', 'constraints' => 'constraints',
            'định dạng đầu ra', 'định dạng', 'formatting' => 'formatting',
            'ràng buộc tổng', 'ràng buộc tổng (global)', 'global_constraints', 'global constraints' => 'global_constraints',
            'nhiệm vụ', 'task' => 'task',
            'nhiệm vụ phụ thuộc', 'nhiệm vụ con', 'sub_task', 'sub-task' => 'sub_task',
            default => null,
        };
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private static function extractMeta(string $role, string $content): array
    {
        $meta = [];

        [$content, $rules] = self::splitByMarker($content, ['Quy tắc', 'Rules']);
        if ($rules !== null && $rules !== '') {
            $meta['rules'] = $rules;
        }

        if ($role === 'sub_task') {
            [$content, $specific] = self::splitByMarker($content, ['Ràng buộc riêng (sub-prompt)', 'Specific constraints']);
            if ($specific !== null && $specific !== '') {
                $meta['specific_constraints'] = $specific;
            }
        }

        return [trim($content), $meta];
    }

    /**
     * Split at the first line (outside fenced code, not the first line) that is a meta marker:
     * `<Marker>:` optionally followed by text on the same line, or `<Marker>` alone on its line.
     * A sentence that merely starts with the marker word ("Quy tắc viết …") is NOT a marker.
     *
     * @param  list<string>  $markers
     * @return array{0: string, 1: ?string}
     */
    private static function splitByMarker(string $content, array $markers): array
    {
        $alternatives = implode('|', array_map(static fn (string $m): string => preg_quote($m, '/'), $markers));
        $pattern = '/^[ \t]*(?:'.$alternatives.')[ \t]*(?::[ \t]*(.*)|)$/iu';

        $lines = preg_split('/\R/u', $content) ?: [];
        $fence = null;
        foreach ($lines as $index => $line) {
            $fenceMarker = self::fenceMarker($line);
            if ($fence !== null) {
                if ($fenceMarker !== null && str_starts_with($fenceMarker, $fence) && self::isFenceClose($line)) {
                    $fence = null;
                }

                continue;
            }
            if ($fenceMarker !== null) {
                $fence = $fenceMarker[0] === '`' ? '```' : '~~~';

                continue;
            }
            if ($index === 0 || preg_match($pattern, $line, $m) !== 1) {
                continue;
            }

            $main = trim(implode("\n", array_slice($lines, 0, $index)));
            $tailLines = array_slice($lines, $index + 1);
            $sameLine = trim((string) ($m[1] ?? ''));
            if ($sameLine !== '') {
                array_unshift($tailLines, $sameLine);
            }
            $tail = trim(implode("\n", $tailLines));

            return [$main, $tail !== '' ? $tail : null];
        }

        return [$content, null];
    }
}
