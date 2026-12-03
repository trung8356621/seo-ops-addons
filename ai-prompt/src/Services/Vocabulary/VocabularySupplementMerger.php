<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyPhraseKey;

/**
 * Task 1B.2 — Internal-first merge. Internal groups are kept as assembled (never replaced or dropped);
 * External only fills free slots (5 − Internal) of its six assigned groups — or of another canonical
 * Writing group when the active Vocabulary prompt outputs it. External items are rejected when under an
 * unknown heading (unassigned), an exact duplicate (NFC + lowercase + whitespace) or near duplicate (punctuation-insensitive)
 * of anything already in the Vocabulary — across all groups — or when the group has no free slot.
 * Diacritics are never removed, so "may" and "mây" phrases both survive.
 *
 * Output stays in the Writing Codec format; statistics describe the final Vocabulary (after cap).
 */
final class VocabularySupplementMerger
{
    public function __construct(
        private readonly VocabularyMarkdownCodec $codec = new VocabularyMarkdownCodec,
    ) {}

    /** External not called (Internal sufficient / no free slot). */
    public function internalOnly(VocabularySupplementPlan $plan): VocabularySupplementResult
    {
        return $this->finish($plan, $plan->internalGroups, [], $this->emptyCounters(), false, false);
    }

    public function merge(VocabularySupplementPlan $plan, string $externalMarkdown): VocabularySupplementResult
    {
        $external = $this->codec->parse($externalMarkdown);
        $counters = $this->emptyCounters();

        if ($external === [] && $plan->internalGroups === []) {
            // Unparseable External output and nothing internal: keep the legacy verbatim behaviour.
            $result = $this->finish($plan, [], [], $counters, true, true);

            return new VocabularySupplementResult([], trim($externalMarkdown), $result->stats);
        }

        $exact = [];
        $near = [];
        foreach ($plan->internalGroups as $items) {
            foreach ($items as $item) {
                $exact[VocabularyPhraseKey::exact($item)] = true;
                $near[VocabularyPhraseKey::near($item)] = true;
            }
        }

        $accepted = [];
        foreach ($external as $heading => $items) {
            $assigned = VocabularySupplementPlan::fillableHeading((string) $heading);
            foreach ($items as $raw) {
                $item = $this->clean((string) $raw);
                if ($item === '') {
                    continue;
                }
                $counters['external_generated']++;
                if ($assigned === null) {
                    $counters['unassigned_rejected']++;

                    continue;
                }
                // Defense in depth: never trust the prompt — a non-eligible conditional group takes no External item.
                if (! $plan->acceptsExternal($assigned)) {
                    $counters['business_context_ineligible_rejected']++;

                    continue;
                }
                $exactKey = VocabularyPhraseKey::exact($item);
                $nearKey = VocabularyPhraseKey::near($item);
                if (isset($exact[$exactKey])) {
                    $counters['exact_duplicate_rejected']++;

                    continue;
                }
                if ($nearKey === '' || isset($near[$nearKey])) {
                    $counters['near_duplicate_rejected']++;

                    continue;
                }
                if (count($accepted[$assigned] ?? []) >= $plan->freeSlots($assigned)) {
                    $counters['slot_full_rejected']++;

                    continue;
                }
                $accepted[$assigned][] = $item;
                $exact[$exactKey] = true;
                $near[$nearKey] = true;
            }
        }

        return $this->finish($plan, $plan->internalGroups, $accepted, $counters, true, false);
    }

    /**
     * @param  array<string, list<string>>  $internal
     * @param  array<string, list<string>>  $accepted
     * @param  array<string, int>  $counters
     */
    private function finish(VocabularySupplementPlan $plan, array $internal, array $accepted, array $counters, bool $called, bool $unparsed): VocabularySupplementResult
    {
        $final = [];
        $internalKept = 0;
        $externalKept = 0;
        $headings = array_unique([...array_keys($internal), ...array_keys($accepted)]);
        foreach ($headings as $heading) {
            $own = $this->codec->dedupeItems($internal[$heading] ?? []);
            $items = array_slice($this->codec->dedupeItems([...$own, ...($accepted[$heading] ?? [])]), 0, VocabularyMarkdownCodec::ITEMS_PER_GROUP);
            if ($items === []) {
                continue;
            }
            $final[$heading] = $items;
            $ownCount = min(count($own), count($items));
            $internalKept += $ownCount;
            $externalKept += count($items) - $ownCount;
        }
        $final = $this->codec->orderGroups($final);

        $missing = [];
        foreach (VocabularySupplementPlan::ASSIGNED_GROUPS as $group) {
            if (! $plan->acceptsExternal($group)) {
                continue; // conditional group without evidence is not "missing"
            }
            $free = VocabularyMarkdownCodec::ITEMS_PER_GROUP - count($final[$group] ?? []);
            if ($free > 0) {
                $missing[$group] = $free;
            }
        }
        $total = $internalKept + $externalKept;

        $stats = [
            'internal_candidates' => $plan->candidates,
            'internal_accepted' => $internalKept,
            'external_generated' => $counters['external_generated'],
            'external_accepted' => $externalKept,
            'exact_duplicate_rejected' => $counters['exact_duplicate_rejected'],
            'near_duplicate_rejected' => $counters['near_duplicate_rejected'],
            'unassigned_rejected' => $counters['unassigned_rejected'],
            'slot_full_rejected' => $counters['slot_full_rejected'],
            'business_context_ineligible_rejected' => $counters['business_context_ineligible_rejected'],
            'business_context_eligible' => $plan->businessContextEligible,
            'business_evidence_count' => count($plan->businessEvidence),
            'final_count' => $total,
            'internal_ratio' => $total > 0 ? round($internalKept / $total, 3) : 0.0,
            'external_ratio' => $total > 0 ? round($externalKept / $total, 3) : 0.0,
            'external_called' => $called,
            'external_skipped' => ! $called,
            'external_skip_reason' => $called ? null : $plan->skipReason(),
            'external_unparsed' => $unparsed,
            'internal_sufficient' => $plan->sufficient,
            'gaps_before_merge' => $plan->gaps,
            'missing_slots_after_merge' => $missing,
            'missing_slots_after_merge_total' => array_sum($missing),
            'internal_sources' => $plan->sources,
            'domain_links' => $plan->domainLinks,
        ];

        return new VocabularySupplementResult($final, $this->codec->render($final), $stats);
    }

    /** Strip list numbering, wrapping quotes and trailing punctuation an LLM may add. */
    private function clean(string $item): string
    {
        $item = trim(preg_replace('/\s+/u', ' ', VocabularyPhraseKey::nfc($item)) ?? $item);
        $item = preg_replace('/^\d+[.)]\s+/u', '', $item) ?? $item;
        // Unicode-aware (trim() charlists are byte based and would cut UTF-8 sequences).
        $item = preg_replace('/^["\'“”‘’`\s]+|["\'“”‘’`\s.;,]+$/u', '', $item) ?? $item;

        return trim($item);
    }

    /** @return array<string, int> */
    private function emptyCounters(): array
    {
        return [
            'external_generated' => 0,
            'exact_duplicate_rejected' => 0,
            'near_duplicate_rejected' => 0,
            'unassigned_rejected' => 0,
            'slot_full_rejected' => 0,
            'business_context_ineligible_rejected' => 0,
        ];
    }
}
