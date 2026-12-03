<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyPhraseKey;

/**
 * Task 1B.2 — result of ONE Internal Vocabulary assembly for one Generate turn: what Internal already
 * fills, which External groups still have free slots, and whether External must be called at all.
 * Shared by the Generator split executor and the Native Agent (which carries it as a signed snapshot).
 */
final class VocabularySupplementPlan
{
    /** The six groups Prompt #23 (External) is allowed to fill — no Holonymy/Entity expansion. */
    public const ASSIGNED_GROUPS = [
        'Synonyms',
        'Long-tail keywords',
        'Semantic keywords',
        'Relevant entities',
        'Related topics',
        'Business Context Keywords',
    ];

    public const EMPTY_TEXT = '(Không có)';

    /** Conditional group: filled only with business evidence, never required (2026-12-03 hotfix). */
    public const BUSINESS_CONTEXT_GROUP = 'Business Context Keywords';

    /** Avoid-duplicate list sent to External is bounded (prompt size). */
    private const EXISTING_LIMIT = 150;

    /**
     * @param  array<string, list<string>>  $internalGroups
     * @param  array<string, int>  $gaps  assigned group → free slots (only > 0)
     * @param  array<string, int>  $sources  per-source internal candidate counts
     * @param  array{total: int, kept: int, business_evidence?: list<string>}  $domainLinks
     * @param  list<string>  $businessEvidence  verified business facts (internal Business Context items +
     *                                         Domain Link List offerings passing BusinessEvidenceFilter); empty → group not eligible
     */
    public function __construct(
        public readonly array $internalGroups,
        public readonly bool $sufficient,
        public readonly array $gaps,
        public readonly int $candidates,
        public readonly array $sources = [],
        public readonly array $domainLinks = ['total' => 0, 'kept' => 0],
        public readonly bool $businessContextEligible = true,
        public readonly array $businessEvidence = [],
    ) {}

    /**
     * The Sufficiency Gate alone decides (unchanged contract): External is skipped ONLY when the Gate
     * says Internal is sufficient. Gaps never skip External on their own — when the Gate fails, External
     * runs even if the six assigned groups were full (their items are then rejected as slot_full).
     */
    public function externalRequired(): bool
    {
        return ! $this->sufficient;
    }

    /** internal_sufficient | null when External is called. */
    public function skipReason(): ?string
    {
        return $this->sufficient ? 'internal_sufficient' : null;
    }

    /** Canonical assigned label for a parsed External heading, or null when not assigned. */
    public static function assignedHeading(string $heading): ?string
    {
        $needle = mb_strtolower(trim($heading));
        foreach (self::ASSIGNED_GROUPS as $assigned) {
            if (mb_strtolower($assigned) === $needle) {
                return $assigned;
            }
        }

        return null;
    }

    /**
     * Group External output may fill: the six Prompt #23 groups, plus any other canonical Writing Codec
     * group (a 19-group Vocabulary prompt must not lose groups Writing needs). Unknown headings → null.
     */
    public static function fillableHeading(string $heading): ?string
    {
        $assigned = self::assignedHeading($heading);
        if ($assigned !== null) {
            return $assigned;
        }
        $needle = mb_strtolower(trim($heading));
        foreach (VocabularyMarkdownCodec::CANONICAL_GROUP_HEADINGS as $canonical) {
            if (mb_strtolower($canonical) === $needle) {
                return $canonical;
            }
        }

        return null;
    }

    /** External may not add Business Context Keywords without business evidence. */
    public function acceptsExternal(string $heading): bool
    {
        return $heading !== self::BUSINESS_CONTEXT_GROUP || $this->businessContextEligible;
    }

    /** Free slots of a group after Internal (Codec cap 5 per group); 0 for a non-eligible conditional group. */
    public function freeSlots(string $heading): int
    {
        if (! $this->acceptsExternal($heading)) {
            return 0;
        }

        return VocabularyMarkdownCodec::ITEMS_PER_GROUP
            - min(VocabularyMarkdownCodec::ITEMS_PER_GROUP, count($this->internalGroups[$heading] ?? []));
    }

    public function internalMarkdown(): string
    {
        $rendered = (new VocabularyMarkdownCodec)->render($this->internalGroups);

        return $rendered !== '' ? $rendered : self::EMPTY_TEXT;
    }

    public function gapsText(): string
    {
        $lines = [];
        foreach (self::ASSIGNED_GROUPS as $group) {
            if (($this->gaps[$group] ?? 0) > 0) {
                $lines[] = "- {$group}: {$this->gaps[$group]}";
            }
        }

        return $lines !== [] ? implode("\n", $lines) : self::EMPTY_TEXT;
    }

    public function existingText(): string
    {
        $seen = [];
        $lines = [];
        foreach ($this->internalGroups as $items) {
            foreach ($items as $item) {
                $key = VocabularyPhraseKey::exact($item);
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $lines[] = '- '.trim($item);
                if (count($lines) >= self::EXISTING_LIMIT) {
                    break 2;
                }
            }
        }

        return $lines !== [] ? implode("\n", $lines) : self::EMPTY_TEXT;
    }

    /** Verified business facts External may use for Business Context Keywords. */
    public function businessEvidenceText(): string
    {
        if (! $this->businessContextEligible || $this->businessEvidence === []) {
            return self::EMPTY_TEXT;
        }

        return implode("
", array_map(static fn (string $e): string => '- '.$e, $this->businessEvidence));
    }

    /**
     * Prompt variables for the (new) Prompt #23 version; the active prompt ignores unknown variables.
     *
     * @return array{internal_vocabulary: string, vocabulary_gaps: string, vocabulary_existing: string, vocabulary_business_evidence: string}
     */
    public function promptVariables(): array
    {
        return [
            'internal_vocabulary' => $this->internalMarkdown(),
            'vocabulary_gaps' => $this->gapsText(),
            'vocabulary_existing' => $this->existingText(),
            'vocabulary_business_evidence' => $this->businessEvidenceText(),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'groups' => $this->internalGroups,
            'candidates' => $this->candidates,
            'sources' => $this->sources,
            'domain_links' => $this->domainLinks,
            'sufficient' => $this->sufficient,
            'gaps' => $this->gaps,
            'external_required' => $this->externalRequired(),
            'business_context_eligible' => $this->businessContextEligible,
            'business_evidence' => $this->businessEvidence,
        ];
    }
}
