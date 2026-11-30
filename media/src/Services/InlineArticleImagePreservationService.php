<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Services;

use Illuminate\Support\Str;

/** Preserves existing inline image markup across article body regeneration. */
final class InlineArticleImagePreservationService
{
    /**
     * @return array{html: string, restored: int, duplicate_prevented: int, unmatched: list<array<string, mixed>>}
     */
    public function restore(string $originalHtml, string $generatedHtml): array
    {
        $snapshots = $this->imageSnapshots($originalHtml);
        if ($snapshots === [] || trim($generatedHtml) === '') {
            return ['html' => $generatedHtml, 'restored' => 0, 'duplicate_prevented' => 0, 'unmatched' => []];
        }

        $sections = $this->sections($generatedHtml);
        $generatedImages = $this->imageSnapshots($generatedHtml, deduplicate: false);
        $insertions = [];
        $replacements = [];
        $unmatched = [];
        $restored = 0;
        $duplicates = 0;

        foreach ($snapshots as $snapshot) {
            $existing = $this->findIdentityMatch($snapshot['identities'], $generatedImages);
            if ($existing !== null) {
                $duplicates++;
                if ($existing['html'] !== $snapshot['html']) {
                    $replacements[] = [
                        'start' => $existing['start'],
                        'length' => $existing['length'],
                        'html' => $snapshot['html'],
                    ];
                    $restored++;
                }
                continue;
            }

            $section = $this->matchSection($snapshot['section'], $sections);
            if ($section === null) {
                $unmatched[] = [
                    'heading' => $snapshot['section']['heading'],
                    'parent_heading' => $snapshot['section']['parent_heading'],
                    'src' => $snapshot['src'],
                    'media_id' => $snapshot['media_id'],
                    'reason' => 'section_not_matched',
                ];
                continue;
            }

            $insertions[$section['insert_offset']][] = $snapshot['html'];
            $restored++;
        }

        $edits = $replacements;
        foreach ($insertions as $offset => $blocks) {
            $edits[] = [
                'start' => (int) $offset,
                'length' => 0,
                'html' => "\n".implode("\n", $blocks),
            ];
        }
        usort($edits, static fn (array $left, array $right): int => $right['start'] <=> $left['start']);
        foreach ($edits as $edit) {
            $generatedHtml = substr_replace(
                $generatedHtml,
                $edit['html'],
                $edit['start'],
                $edit['length'],
            );
        }

        return [
            'html' => $generatedHtml,
            'restored' => $restored,
            'duplicate_prevented' => $duplicates,
            'unmatched' => $unmatched,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function imageSnapshots(string $html, bool $deduplicate = true): array
    {
        $pattern = '~<h([23])\b[^>]*>.*?</h\1\s*>|<!--\s*wp:image\b.*?-->.*?<!--\s*/wp:image\s*-->|<figure\b[^>]*>.*?</figure\s*>|<img\b[^>]*>~isu';
        preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE);

        $currentH2 = '';
        $currentH3 = '';
        $images = [];
        $seen = [];
        foreach ($matches[0] ?? [] as [$block, $offset]) {
            if (preg_match('~^<h([23])\b~iu', $block, $headingMatch) === 1) {
                $heading = $this->headingText($block);
                if ((int) $headingMatch[1] === 2) {
                    $currentH2 = $heading;
                    $currentH3 = '';
                } else {
                    $currentH3 = $heading;
                }
                continue;
            }
            if (preg_match('~<img\b~iu', $block) !== 1) {
                continue;
            }

            $identities = $this->identities($block);
            $dedupeKey = $identities[0] ?? 'html:'.hash('sha256', $block);
            if ($deduplicate && isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;
            preg_match('~<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1~isu', $block, $srcMatch);
            preg_match('~\b(?:wp-image-|data-(?:id|attachment-id)\s*=\s*["\']?)(\d+)~iu', $block, $idMatch);

            $images[] = [
                'html' => $block,
                'start' => (int) $offset,
                'length' => strlen($block),
                'identities' => $identities,
                'src' => html_entity_decode((string) ($srcMatch[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'media_id' => isset($idMatch[1]) ? (int) $idMatch[1] : null,
                'section' => [
                    'level' => $currentH3 !== '' ? 3 : 2,
                    'heading' => $currentH3 !== '' ? $currentH3 : $currentH2,
                    'parent_heading' => $currentH3 !== '' ? $currentH2 : '',
                ],
            ];
        }

        return $images;
    }

    /** @return list<array{level: int, heading: string, parent_heading: string, insert_offset: int}> */
    private function sections(string $html): array
    {
        preg_match_all('~<h([23])\b[^>]*>.*?</h\1\s*>~isu', $html, $matches, PREG_OFFSET_CAPTURE);
        $sections = [];
        $currentH2 = '';
        foreach ($matches[0] ?? [] as [$block, $offset]) {
            preg_match('~^<h([23])\b~iu', $block, $levelMatch);
            $level = (int) ($levelMatch[1] ?? 2);
            $heading = $this->headingText($block);
            if ($level === 2) {
                $currentH2 = $heading;
            }
            $sections[] = [
                'level' => $level,
                'heading' => $heading,
                'parent_heading' => $level === 3 ? $currentH2 : '',
                'insert_offset' => (int) $offset + strlen($block),
            ];
        }

        return $sections;
    }

    /** @param array<string, mixed> $wanted @param list<array<string, mixed>> $sections */
    private function matchSection(array $wanted, array $sections): ?array
    {
        if (trim((string) ($wanted['heading'] ?? '')) === '') {
            return null;
        }
        $sameLevel = array_values(array_filter(
            $sections,
            static fn (array $section): bool => $section['level'] === $wanted['level'],
        ));
        $wantedHeading = $this->normalizeHeading((string) $wanted['heading']);
        $exact = array_values(array_filter(
            $sameLevel,
            fn (array $section): bool => $this->normalizeHeading($section['heading']) === $wantedHeading,
        ));
        if (count($exact) === 1) {
            return $exact[0];
        }

        $ranked = [];
        foreach ($sameLevel as $section) {
            $score = $this->headingSimilarity((string) $wanted['heading'], $section['heading']);
            if ((int) $wanted['level'] === 3 && trim((string) $wanted['parent_heading']) !== '') {
                $score = ($score * 0.8)
                    + ($this->headingSimilarity((string) $wanted['parent_heading'], $section['parent_heading']) * 0.2);
            }
            $ranked[] = ['score' => $score, 'section' => $section];
        }
        usort($ranked, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        $best = $ranked[0] ?? null;
        $secondScore = (float) ($ranked[1]['score'] ?? 0.0);
        if ($best === null || $best['score'] < 0.72 || ($best['score'] - $secondScore) < 0.12) {
            return null;
        }

        return $best['section'];
    }

    private function headingSimilarity(string $left, string $right): float
    {
        $leftTokens = array_values(array_unique(explode(' ', $this->normalizeHeading($left))));
        $rightTokens = array_values(array_unique(explode(' ', $this->normalizeHeading($right))));
        $leftTokens = array_values(array_filter($leftTokens));
        $rightTokens = array_values(array_filter($rightTokens));
        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }
        $intersection = count(array_intersect($leftTokens, $rightTokens));

        return (2 * $intersection) / (count($leftTokens) + count($rightTokens));
    }

    private function headingText(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function normalizeHeading(string $heading): string
    {
        $ascii = Str::ascii(mb_strtolower($heading));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    /** @return list<string> */
    private function identities(string $html): array
    {
        $identities = [];
        preg_match_all('~<img\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1~isu', $html, $srcMatches);
        foreach ($srcMatches[2] ?? [] as $src) {
            $path = strtolower((string) parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_PATH));
            if ($path !== '') {
                $identities[] = 'src:'.rtrim($path, '/');
            }
        }
        preg_match_all('~\bwp-image-(\d+)\b|\bdata-(?:id|attachment-id)\s*=\s*["\']?(\d+)~iu', $html, $idMatches, PREG_SET_ORDER);
        foreach ($idMatches as $match) {
            $id = (int) ($match[1] !== '' ? $match[1] : ($match[2] ?? 0));
            if ($id > 0) {
                $identities[] = 'media:'.$id;
            }
        }

        return array_values(array_unique($identities));
    }

    /** @param list<string> $identities @param list<array<string, mixed>> $images */
    private function findIdentityMatch(array $identities, array $images): ?array
    {
        foreach ($images as $image) {
            if (array_intersect($identities, $image['identities']) !== []) {
                return $image;
            }
        }

        return null;
    }
}
