<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyPhraseKey;

/**
 * Task 1B.2 — one Internal Vocabulary assembly (one Semantic retrieval) per Generate turn, then exact
 * free slots per assigned External group. No ratio, no group/slot expansion, Sufficiency Gate unchanged.
 */
final class VocabularySupplementPlanner
{
    private const EVIDENCE_LIMIT = 30;

    public function __construct(
        private readonly InternalVocabularyAssembler $assembler,
        private readonly VocabularySufficiencyGate $gate = new VocabularySufficiencyGate,
    ) {}

    /**
     * @param  array<string, mixed>  $contextExtras
     * @param  array<string, mixed>  $variables
     */
    public function plan(array $contextExtras, array $variables, string $outlineMarkdown = ''): VocabularySupplementPlan
    {
        $detailed = $this->assembler->assembleDetailed($contextExtras, $variables, $outlineMarkdown);

        return $this->fromGroups(
            $detailed['groups'], $detailed['candidates'], $detailed['sources'], $detailed['domain_links'],
        );
    }

    /**
     * Rebuild a plan from already assembled groups (Native snapshot reuse) — no data access.
     *
     * @param  array<string, list<string>>  $groups
     * @param  array<string, int>  $sources
     * @param  array{total: int, kept: int, business_evidence?: list<string>}  $domainLinks
     */
    public function fromGroups(array $groups, int $candidates = 0, array $sources = [], array $domainLinks = ['total' => 0, 'kept' => 0]): VocabularySupplementPlan
    {
        $evidence = self::businessEvidence($groups, $domainLinks);
        $eligible = $evidence !== [];

        $gaps = [];
        foreach (VocabularySupplementPlan::ASSIGNED_GROUPS as $group) {
            // Business Context is conditional: without business evidence it is not a missing group.
            if ($group === VocabularySupplementPlan::BUSINESS_CONTEXT_GROUP && ! $eligible) {
                continue;
            }
            $free = VocabularyMarkdownCodec::ITEMS_PER_GROUP
                - min(VocabularyMarkdownCodec::ITEMS_PER_GROUP, count($groups[$group] ?? []));
            if ($free > 0) {
                $gaps[$group] = $free;
            }
        }

        return new VocabularySupplementPlan(
            $groups, $this->gate->isSufficient($groups), $gaps, $candidates, $sources, $domainLinks, $eligible, $evidence,
        );
    }

    /**
     * Business evidence = facts SEO-OPS already holds, never "the site sells something": verified internal
     * Business Context items + Domain Link List offerings that passed BusinessEvidenceFilter at assembly.
     * Company identity / short description alone are not evidence for sales policies or offerings.
     *
     * @param  array<string, list<string>>  $groups
     * @param  array<string, mixed>  $domainLinks
     * @return list<string>
     */
    public static function businessEvidence(array $groups, array $domainLinks): array
    {
        $out = [];
        $seen = [];
        $phrases = is_array($domainLinks['business_evidence'] ?? null) ? $domainLinks['business_evidence'] : [];
        foreach ([...($groups[VocabularySupplementPlan::BUSINESS_CONTEXT_GROUP] ?? []), ...$phrases] as $item) {
            $item = is_scalar($item) ? trim((string) $item) : '';
            $key = VocabularyPhraseKey::exact($item);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $item;
            if (count($out) >= self::EVIDENCE_LIMIT) {
                break;
            }
        }

        return $out;
    }
}
