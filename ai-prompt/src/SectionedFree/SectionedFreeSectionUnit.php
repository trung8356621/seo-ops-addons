<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\SectionedFree;

/**
 * One independent generation unit for sectioned_free.
 */
final class SectionedFreeSectionUnit
{
    public const ROLE_INTRO = 'introduction';

    public const ROLE_BODY = 'body';

    public const ROLE_CONCLUSION = 'conclusion';

    public const ROLE_FAQ = 'faq';

    /**
     * @param  list<array{
     *   kind: string,
     *   heading: string,
     *   level: int,
     *   body: string,
     *   emit_heading?: bool,
     *   parent_h2?: ?string,
     *   row_id?: string,
     *   target_words?: ?int
     * }>  $outlineNodes
     * @param  list<string>  $requiredPoints
     * @param  list<string>  $includedH3s
     * @param  list<string>  $sourceRowIds
     */
    public function __construct(
        public readonly string $sectionId,
        public readonly int $order,
        public readonly string $label,
        public readonly string $role,
        public readonly array $outlineNodes,
        public readonly array $requiredPoints,
        public readonly int $targetMinWords,
        public readonly int $targetMaxWords,
        public readonly int $preferredTargetWords,
        public readonly ?string $parentH2 = null,
        public readonly bool $emitParentHeading = true,
        public readonly array $includedH3s = [],
        public readonly array $sourceRowIds = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'section_id' => $this->sectionId,
            'section_order' => $this->order,
            'label' => $this->label,
            'role' => $this->role,
            'outline_nodes' => $this->outlineNodes,
            'required_points' => $this->requiredPoints,
            'target_min_words' => $this->targetMinWords,
            'target_max_words' => $this->targetMaxWords,
            'preferred_target_words' => $this->preferredTargetWords,
            'parent_h2' => $this->parentH2,
            'emit_parent_heading' => $this->emitParentHeading,
            'included_h3s' => $this->includedH3s,
            'source_row_ids' => $this->sourceRowIds,
        ];
    }

    public function scopeMarkdown(): string
    {
        $parts = [];
        foreach ($this->outlineNodes as $node) {
            $level = max(1, min(3, (int) ($node['level'] ?? 2)));
            $heading = trim((string) ($node['heading'] ?? ''));
            $body = trim((string) ($node['body'] ?? ''));
            $targetWords = array_key_exists('target_words', $node) && $node['target_words'] !== null
                ? max(0, (int) $node['target_words'])
                : null;
            $targetGuidance = $targetWords !== null
                ? '[ROW WORD BUDGET — INPUT ONLY] '.$targetWords.' words; guidance, not a hard limit; do not output this label.'
                : '';
            if ($targetWords === 0) {
                $targetGuidance .= "\n[ROW DIRECT CONTENT — INPUT ONLY] Structural row only; do not write direct prose for this row.";
            }
            $emit = array_key_exists('emit_heading', $node) ? (bool) $node['emit_heading'] : true;
            if (! $emit && $level <= 2) {
                $continuation = trim($targetGuidance.($body !== '' ? "\n".$body : ''));
                if ($continuation !== '') {
                    $parts[] = $continuation;
                }
                continue;
            }
            $block = str_repeat('#', $level).' '.$heading;
            if ($targetGuidance !== '') {
                $block .= "\n".$targetGuidance;
            }
            if ($body !== '') {
                $block .= $targetWords !== null
                    ? "\n[ROW WRITING GUIDANCE — INPUT ONLY]\n".$body
                    : "\n".$body;
            }
            $parts[] = $block;
        }

        return implode("\n\n", $parts);
    }

    public function inputHash(string $contextFingerprint = ''): string
    {
        return hash('sha256', (string) json_encode([
            'row_ids' => $this->sourceRowIds,
            'scope' => $this->scopeMarkdown(),
            'preferred_words' => $this->preferredTargetWords,
            'context_fingerprint' => $contextFingerprint,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, array{heading: string, level: int, emit_heading: bool, target_words: ?int}> */
    public function managedRowMarkers(): array
    {
        if (count($this->outlineNodes) <= 1 || $this->role === self::ROLE_FAQ || $this->role === self::ROLE_CONCLUSION) {
            return [];
        }

        $markers = [];
        foreach ($this->outlineNodes as $node) {
            $rowId = trim((string) ($node['row_id'] ?? ''));
            if ($rowId === '') {
                continue;
            }
            $markers[$this->rowMarker($rowId)] = [
                'heading' => trim((string) ($node['heading'] ?? '')),
                'level' => max(1, min(4, (int) ($node['level'] ?? 2))),
                'emit_heading' => (bool) ($node['emit_heading'] ?? true),
                'target_words' => array_key_exists('target_words', $node) && $node['target_words'] !== null
                    ? max(0, (int) $node['target_words'])
                    : null,
            ];
        }

        return $markers;
    }

    public function rowMarker(string $rowId): string
    {
        return '<!-- omi-outline-row:'.trim($rowId).' -->';
    }
}
