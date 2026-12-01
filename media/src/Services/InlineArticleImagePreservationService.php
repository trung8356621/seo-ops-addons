<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Services;

use Illuminate\Support\Str;

/**
 * Preserves existing inline image markup across article body regeneration (Rewrite / Improve).
 *
 * Placement contract (never forces an uncertain placement):
 * 1. Image already present in the generated body (same src path / media id) → keep, never duplicate.
 * 2. Intro image (before the first H2/H3) → back into the generated intro (before its first heading).
 * 3. Section image → same-level heading in the generated body, by:
 *    a. unique exact normalized heading;
 *    b. unique safe containment: the original heading is the leading entity of the new heading
 *       (or the reverse), e.g. "Sportee" → "Sportee - Điểm đến cho…"; generic/short headings never
 *       match by containment; two or more candidates = ambiguous → no placement;
 *    c. the existing token similarity (≥ 0.72 and ≥ 0.12 ahead of the runner-up).
 * 4. Everything else is returned as `unmatched` with enough data (src, alt, title, caption, markup,
 *    source heading, reason) to be retained in the article media library for manual insertion.
 */
final class InlineArticleImagePreservationService
{
    public const REASON_SECTION_NOT_MATCHED = 'section_not_matched';

    public const REASON_AMBIGUOUS_HEADING = 'ambiguous_heading';

    public const REASON_NO_INTRO_TARGET = 'no_intro_target';

    public const METHOD_EXACT = 'exact';

    public const METHOD_CONTAINMENT = 'containment';

    public const METHOD_SIMILARITY = 'similarity';

    public const METHOD_INTRO = 'intro';

    private const SIMILARITY_MIN = 0.72;

    private const SIMILARITY_MARGIN = 0.12;

    /** Tokens that never make a heading specific enough for containment matching (ASCII-normalized). */
    private const GENERIC_TOKENS = [
        'ket', 'luan', 'gioi', 'thieu', 'tong', 'quan', 'mo', 'dau', 'loi', 'cau', 'hoi', 'thuong', 'gap',
        'faq', 'buoc', 'phan', 'muc', 'chuong', 'cach', 'huong', 'dan', 'luu', 'y', 'meo', 'top', 'so', 'sanh',
        'uu', 'nhuoc', 'diem', 'kinh', 'nghiem', 'bai', 'viet', 'cua', 'hang', 'shop', 'dia', 'chi', 'va', 'cho',
        'cac', 'nhung', 'la', 'gi', 'nao', 'tai', 'sao', 'o', 'dau', 'the', 'nhu', 'khi', 'de', 'voi', 'trong',
        'intro', 'conclusion', 'summary', 'overview', 'step', 'tips', 'note', 'notes',
    ];

    /**
     * @return array{
     *     html: string,
     *     restored: int,
     *     duplicate_prevented: int,
     *     matched: list<array<string, mixed>>,
     *     unmatched: list<array<string, mixed>>
     * }
     */
    public function restore(string $originalHtml, string $generatedHtml): array
    {
        $snapshots = $this->imageSnapshots($originalHtml);
        if ($snapshots === [] || trim($generatedHtml) === '') {
            return ['html' => $generatedHtml, 'restored' => 0, 'duplicate_prevented' => 0, 'matched' => [], 'unmatched' => []];
        }

        $sections = $this->sections($generatedHtml);
        $introOffset = $this->introInsertOffset($generatedHtml);
        $generatedImages = $this->imageSnapshots($generatedHtml, deduplicate: false);
        $insertions = [];
        $replacements = [];
        $matched = [];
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

            if (trim((string) $snapshot['section']['heading']) === '') {
                if ($introOffset === null) {
                    $unmatched[] = $this->unmatchedRecord($snapshot, self::REASON_NO_INTRO_TARGET);
                    continue;
                }
                $insertions[$introOffset][] = $snapshot['html'];
                $matched[] = $this->matchedRecord($snapshot, self::METHOD_INTRO, '');
                $restored++;
                continue;
            }

            $decision = $this->decideSection($snapshot['section'], $sections);
            if ($decision['section'] === null) {
                $unmatched[] = $this->unmatchedRecord($snapshot, $decision['reason'], $decision['candidates']);
                continue;
            }

            $insertions[$decision['section']['insert_offset']][] = $snapshot['html'];
            $matched[] = $this->matchedRecord($snapshot, $decision['method'], (string) $decision['section']['heading']);
            $restored++;
        }

        $edits = $replacements;
        foreach ($insertions as $offset => $blocks) {
            $edits[] = [
                'start' => (int) $offset,
                'length' => 0,
                'html' => "\n".implode("\n", $blocks).($offset === $introOffset ? "\n" : ''),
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
            'matched' => $matched,
            'unmatched' => $unmatched,
        ];
    }

    /**
     * Read-only placement preview against target headings (e.g. an outline artifact before Writing).
     *
     * @param  list<array{level: int, heading: string}>  $targetHeadings
     * @return list<array<string, mixed>>
     */
    public function previewDecisions(string $originalHtml, array $targetHeadings): array
    {
        $sections = [];
        $currentH2 = '';
        foreach ($targetHeadings as $index => $heading) {
            $level = (int) ($heading['level'] ?? 2) === 3 ? 3 : 2;
            $text = trim((string) ($heading['heading'] ?? ''));
            if ($level === 2) {
                $currentH2 = $text;
            }
            $sections[] = ['level' => $level, 'heading' => $text, 'parent_heading' => $level === 3 ? $currentH2 : '', 'insert_offset' => $index];
        }

        $out = [];
        foreach ($this->imageSnapshots($originalHtml) as $snapshot) {
            if (trim((string) $snapshot['section']['heading']) === '') {
                $out[] = $this->matchedRecord($snapshot, self::METHOD_INTRO, '') + ['decision' => 'matched'];
                continue;
            }
            $decision = $this->decideSection($snapshot['section'], $sections);
            $out[] = $decision['section'] !== null
                ? $this->matchedRecord($snapshot, $decision['method'], (string) $decision['section']['heading']) + ['decision' => 'matched']
                : $this->unmatchedRecord($snapshot, $decision['reason'], $decision['candidates']) + ['decision' => $decision['reason'] === self::REASON_AMBIGUOUS_HEADING ? 'ambiguous' : 'unmatched'];
        }

        return $out;
    }

    /**
     * Stable identities (src path / media id) of every image in the HTML.
     *
     * @return list<string>
     */
    public function imageIdentities(string $html): array
    {
        $identities = [];
        foreach ($this->imageSnapshots($html, deduplicate: false) as $image) {
            foreach ($image['identities'] as $identity) {
                $identities[$identity] = true;
            }
        }

        return array_keys($identities);
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    private function matchedRecord(array $snapshot, string $method, string $targetHeading): array
    {
        return [
            'heading' => $snapshot['section']['heading'],
            'parent_heading' => $snapshot['section']['parent_heading'],
            'level' => $snapshot['section']['level'],
            'target_heading' => $targetHeading,
            'method' => $method,
            'src' => $snapshot['src'],
            'media_id' => $snapshot['media_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $candidates
     * @return array<string, mixed>
     */
    private function unmatchedRecord(array $snapshot, string $reason, array $candidates = []): array
    {
        return [
            'heading' => $snapshot['section']['heading'],
            'parent_heading' => $snapshot['section']['parent_heading'],
            'level' => $snapshot['section']['level'],
            'src' => $snapshot['src'],
            'media_id' => $snapshot['media_id'],
            'alt' => $snapshot['alt'],
            'title' => $snapshot['title'],
            'caption' => $snapshot['caption'],
            'html' => $snapshot['html'],
            'identities' => $snapshot['identities'],
            'reason' => $reason,
            'candidates' => $candidates,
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
                'alt' => $this->imgAttribute($block, 'alt'),
                'title' => $this->imgAttribute($block, 'title'),
                'caption' => preg_match('~<figcaption\b[^>]*>(.*?)</figcaption\s*>~isu', $block, $captionMatch) === 1
                    ? $this->headingText($captionMatch[1])
                    : '',
                'section' => [
                    'level' => $currentH3 !== '' ? 3 : 2,
                    'heading' => $currentH3 !== '' ? $currentH3 : $currentH2,
                    'parent_heading' => $currentH3 !== '' ? $currentH2 : '',
                ],
            ];
        }

        return $images;
    }

    private function imgAttribute(string $block, string $name): string
    {
        if (preg_match('~<img\b[^>]*\b'.$name.'\s*=\s*(["\'])(.*?)\1~isu', $block, $match) !== 1) {
            return '';
        }

        return trim(html_entity_decode((string) $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Offset just before the first H2/H3 of the generated body (end of intro); null when no heading. */
    private function introInsertOffset(string $html): ?int
    {
        if (preg_match('~<h[23]\b~iu', $html, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return (int) $match[0][1];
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
        return $this->decideSection($wanted, $sections)['section'];
    }

    /**
     * @param  array<string, mixed>  $wanted
     * @param  list<array<string, mixed>>  $sections
     * @return array{section: ?array, method: ?string, reason: string, candidates: list<string>}
     */
    private function decideSection(array $wanted, array $sections): array
    {
        $none = static fn (string $reason, array $candidates = []): array => [
            'section' => null, 'method' => null, 'reason' => $reason, 'candidates' => $candidates,
        ];
        if (trim((string) ($wanted['heading'] ?? '')) === '') {
            return $none(self::REASON_SECTION_NOT_MATCHED);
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
            return ['section' => $exact[0], 'method' => self::METHOD_EXACT, 'reason' => '', 'candidates' => []];
        }

        if ($exact === [] && $this->eligibleForContainment($wantedHeading)) {
            $contained = array_values(array_filter(
                $sameLevel,
                fn (array $section): bool => $this->leadingEntityContains($wantedHeading, $this->normalizeHeading($section['heading'])),
            ));
            if (count($contained) === 1) {
                return ['section' => $contained[0], 'method' => self::METHOD_CONTAINMENT, 'reason' => '', 'candidates' => []];
            }
            if (count($contained) > 1) {
                return $none(
                    self::REASON_AMBIGUOUS_HEADING,
                    array_values(array_map(static fn (array $section): string => (string) $section['heading'], $contained)),
                );
            }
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
        if ($best === null || $best['score'] < self::SIMILARITY_MIN || ($best['score'] - $secondScore) < self::SIMILARITY_MARGIN) {
            return $none(self::REASON_SECTION_NOT_MATCHED);
        }

        return ['section' => $best['section'], 'method' => self::METHOD_SIMILARITY, 'reason' => '', 'candidates' => []];
    }

    /** A heading may match by containment only when it names something specific (not generic/short). */
    private function eligibleForContainment(string $normalized): bool
    {
        if (mb_strlen(str_replace(' ', '', $normalized)) < 4) {
            return false;
        }
        foreach (explode(' ', $normalized) as $token) {
            if ($token !== '' && ! ctype_digit($token) && strlen($token) >= 3 && ! in_array($token, self::GENERIC_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whole-token leading containment in either direction: "sportee" ⊂ "sportee diem den cho balo…"
     * (or the reverse when the original heading was the longer, descriptive one).
     */
    private function leadingEntityContains(string $wanted, string $candidate): bool
    {
        if ($wanted === '' || $candidate === '' || $wanted === $candidate) {
            return false;
        }
        [$short, $long] = mb_strlen($wanted) <= mb_strlen($candidate) ? [$wanted, $candidate] : [$candidate, $wanted];
        if ($short === $candidate && ! $this->eligibleForContainment($candidate)) {
            return false;
        }

        return str_starts_with($long.' ', $short.' ');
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
