<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Vocabulary;

use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;

/**
 * Task 1B.2 — one Internal Vocabulary assembly (one Semantic retrieval) per Generate turn, then exact
 * free slots per assigned External group. No ratio, no group/slot expansion, Sufficiency Gate unchanged.
 */
final class VocabularySupplementPlanner
{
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
     * @param  array{total: int, kept: int}  $domainLinks
     */
    public function fromGroups(array $groups, int $candidates = 0, array $sources = [], array $domainLinks = ['total' => 0, 'kept' => 0]): VocabularySupplementPlan
    {
        $gaps = [];
        foreach (VocabularySupplementPlan::ASSIGNED_GROUPS as $group) {
            $free = VocabularyMarkdownCodec::ITEMS_PER_GROUP
                - min(VocabularyMarkdownCodec::ITEMS_PER_GROUP, count($groups[$group] ?? []));
            if ($free > 0) {
                $gaps[$group] = $free;
            }
        }

        return new VocabularySupplementPlan(
            $groups, $this->gate->isSufficient($groups), $gaps, $candidates, $sources, $domainLinks,
        );
    }
}
