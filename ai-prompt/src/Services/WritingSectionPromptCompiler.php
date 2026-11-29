<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeKeywordSuggester;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionPromptBuilder;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Support\ArticleGenerationStrategy;
use Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract;
use Omnichannel\Addons\AiPrompt\Support\WritingSectionScopeInstructions;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;

/**
 * Compile SAME Writing SeoPrompt for one MULTIPLE_PASS section slice.
 * Temporarily clears sectioned shape so compilePrompt does not throw.
 * Scope instructions are prepended into input/outline so they always appear in compiled text.
 *
 * Isolation contract:
 * - outline/input = CURRENT SECTION SUBTREE only (not full article Outline)
 * - article_length = section target words (not whole-article budget)
 * - whole-article allocation / OUTPUT FORMAT / SEO metadata contracts are stripped after compile
 * - article title aliases are INPUT context only (never H1/output requirement)
 */
final class WritingSectionPromptCompiler
{
    public const SECTION_OUTPUT_FORMAT_BLOCK = <<<'TXT'
## OUTPUT FORMAT — CURRENT SECTION ONLY

Return ONLY the content body for the CURRENT OUTLINE SLICE in `{{language}}`.
Do NOT output:
- SEO metadata fields (meta description / SEO title labels)
- article title / H1
- metadata label lines
- content belonging to another section
- a complete-article body wrapper

Structural headings are owned by the deterministic assembler.
Do not invent article-level SEO metadata for this section.
TXT;

    public function __construct(
        private readonly PromptRunnerService $promptRunner,
        private readonly ?SectionedFreeKeywordSuggester $keywordSuggester = null,
    ) {}

    /**
     * @param  array<string, mixed>  $baseVariables
     */
    public function compile(
        SeoPrompt $prompt,
        array $baseVariables,
        SectionedFreeSectionUnit $unit,
    ): string {
        $slice = $unit->scopeMarkdown();
        $kind = $this->kindForUnit($unit);
        // Contract SSOT: assembler owns structural H2/H3 for non-intro units.
        // Must stay aligned with SectionedFreeAssembleArticle::renderUnit().
        $assemblerOwnsStructuralHeadings = $unit->emitParentHeading
            || $unit->role !== SectionedFreeSectionUnit::ROLE_INTRO;

        $vars = $this->normalizeArticleTitleAliases($baseVariables);
        $canonicalTitle = trim((string) ($vars['article_title'] ?? ''));

        $scoped = WritingSectionScopeInstructions::wrapSlice(
            $slice,
            $kind,
            $assemblerOwnsStructuralHeadings,
            $canonicalTitle !== '' ? $canonicalTitle : null,
        );
        $suggestedVocabulary = $this->suggestedVocabularyForUnit($unit, $baseVariables);
        if ($suggestedVocabulary !== []) {
            $scoped = trim($scoped)."\n\n".$this->suggestedVocabularyBlock($suggestedVocabulary);
        }
        $markerInstructions = $this->managedMarkerInstructions($unit);

        // Allow compilePrompt while parent run is sectioned.
        $vars['generation_shape'] = ArticleGenerationStrategy::SinglePass->value;
        $vars['generation_strategy'] = ArticleGenerationStrategy::SinglePass->value;
        $vars['_item_generation_strategy'] = ArticleGenerationStrategy::SinglePass->value;
        $vars['resolved_generation_strategy'] = ArticleGenerationStrategy::SinglePass->value;
        unset($vars['generation_strategy_override']);

        $vars['writing_scope'] = WritingSectionScopeInstructions::SCOPE_SECTION;
        $vars['hook_key'] = 'article.content.generate';
        $vars[ArticleWritingContract::VARIABLE] = ArticleWritingContract::BODY_ONLY_V1;
        $vars['writing_section_kind'] = $kind;
        $vars['writing_section_id'] = $unit->sectionId;
        $vars['writing_parent_h2_title'] = $unit->parentH2;
        $vars['pass_mode'] = 'multiple_pass';
        // Never expose the raw whole-article Vocabulary artifact to one section.
        $vars['article_vocabulary'] = '';

        // Single-owner payload: render $scoped (which already embeds writing_scope_instructions
        // + article context + current outline slice) in ONE referenced placeholder only.
        $referenced = $this->referencedPromptPlaceholders($prompt);
        $primaryAlias = $this->resolvePrimarySectionPlaceholder($referenced);

        $allOutlineAliases = [
            'input',
            'article_outline',
            'outline',
            'article_writing_raw_input',
            'section_outline',
            'outline_markdown',
            'direct_publish_outline_markdown',
            'reused_outline_markdown',
            'original_outline',
            'full_outline',
            'article_outline_full',
        ];
        foreach ($allOutlineAliases as $alias) {
            if ($alias === $primaryAlias) {
                $vars[$alias] = $scoped;
            } elseif (array_key_exists($alias, $vars) || isset($referenced[$alias])) {
                $vars[$alias] = '';
            }
        }

        // Scope instructions are already embedded in $scoped; clear standalone placeholder
        // when $primaryAlias carries $scoped so scope block is never rendered twice.
        $vars['writing_scope_instructions'] = '';

        // Section budget — never whole-article length in section child.
        $sectionWords = max(1, (int) $unit->preferredTargetWords);
        $vars['article_length'] = (string) $sectionWords;
        $vars['target_article_length'] = (string) $sectionWords;
        $vars['resolved_article_length'] = (string) $sectionWords;
        $vars['target_words'] = (string) $sectionWords;

        $language = SectionedFreeSectionPromptBuilder::resolveCanonicalLanguage($vars);
        $languageLabel = SectionedFreeSectionPromptBuilder::formatLanguageLabel($language);
        $vars['language'] = $language;

        $compiledWithContract = $this->promptRunner->compilePrompt($prompt, $this->stringifyVars($vars));
        $compiled = $this->stripWholeArticleAllocationBlocks(
            str_replace(ArticleWritingContract::BODY_ONLY_PROMPT, '', $compiledWithContract),
            $languageLabel,
        );
        // stripWholeArticleAllocationBlocks() owns legacy whole-article cleanup.
        // Append the versioned responsibility contract afterwards without
        // re-running legacy cleanup against section-only technical instructions.
        $compiled = ArticleWritingContract::appendToCompiledPrompt($compiled);
        if (! str_contains($compiled, '=== CURRENT OUTLINE SLICE ===')) {
            throw new \Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException(
                'WRITING_SPLIT_MISSING_SECTION_SLICE: compiled section prompt lost current outline slice.',
                0,
                null,
                [
                    'failure_code' => 'WRITING_SPLIT_MISSING_SECTION_SLICE',
                    'section_id' => $unit->sectionId,
                    'primary_alias' => $primaryAlias,
                    'retryable' => false,
                ],
            );
        }
        $compiled = SectionedFreeSectionPromptBuilder::ensureLanguagePolicy($compiled, $language);
        if ($markerInstructions !== '') {
            // The shared Writing prompt may render input/outline aliases more than once.
            // Append this contract after compilation so each technical marker occurs once.
            $compiled = trim($compiled)."\n\n".$markerInstructions."\n";
        }

        return $compiled;
    }

    /**
     * @param  array<string, mixed>  $baseVariables
     * @return list<string>
     */
    public function suggestedVocabularyForUnit(SectionedFreeSectionUnit $unit, array $baseVariables): array
    {
        if ($unit->role === SectionedFreeSectionUnit::ROLE_FAQ) {
            return [];
        }

        $raw = trim((string) ($baseVariables['article_vocabulary'] ?? ''));
        if ($raw === '') {
            return [];
        }

        return ($this->keywordSuggester ?? new SectionedFreeKeywordSuggester)
            ->suggestForSection($unit, $raw);
    }

    /** @param list<string> $keywords */
    private function suggestedVocabularyBlock(array $keywords): string
    {
        $lines = [
            '=== SUGGESTED VOCABULARY — GUIDANCE ONLY ===',
            'Use these terms naturally only when relevant. Do not force keyword usage.',
        ];
        foreach ($keywords as $keyword) {
            $lines[] = '- '.$keyword;
        }
        $lines[] = '=== END SUGGESTED VOCABULARY ===';

        return implode("\n", $lines);
    }

    /**
     * Stamp title / post_title / article_title from the first non-empty alias.
     *
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    public function normalizeArticleTitleAliases(array $vars): array
    {
        $canonical = '';
        foreach (['article_title', 'post_title', 'title'] as $key) {
            $candidate = trim((string) ($vars[$key] ?? ''));
            if ($candidate !== '') {
                $canonical = $candidate;
                break;
            }
        }

        if ($canonical === '') {
            return $vars;
        }

        $vars['title'] = $canonical;
        $vars['post_title'] = $canonical;
        $vars['article_title'] = $canonical;

        return $vars;
    }

    /**
     * Remove whole-article allocation / length-plan / OUTPUT FORMAT SEO contracts
     * from the shared Writing SeoPrompt. Inject section-only OUTPUT FORMAT.
     *
     * Must also clear markers enforced by SectionedFreePromptIsolationGuard at the provider boundary.
     */
    public function stripWholeArticleAllocationBlocks(string $compiled, string $languageLabel = 'Vietnamese (vi)'): string
    {
        $sectionHeadings = [
            'DYNAMIC WORD ALLOCATION',
            'ROLE & GOAL',
            'STRICT LENGTH REQUIREMENT',
            'ARTICLE BODY ONLY',
            'OUTPUT FORMAT',
        ];

        $out = $compiled;
        foreach ($sectionHeadings as $heading) {
            $quoted = preg_quote($heading, '/');
            $patterns = [
                '/^##[^\n]*'.$quoted.'[^\n]*\R.*?(?=^##\s|\z)/msu',
                '/^[^\n]*'.$quoted.'[^\n]*\R.*?(?=^##\s|\z)/msu',
            ];
            foreach ($patterns as $pattern) {
                $next = preg_replace($pattern, '', $out);
                if (is_string($next)) {
                    $out = $next;
                }
            }
        }

        // Residual inline markers (non-heading) — neutralize without deleting unrelated guidance.
        foreach ([
            'DYNAMIC WORD ALLOCATION',
            'STRICT LENGTH REQUIREMENT',
            'ARTICLE BODY ONLY',
            'ROLE & GOAL',
            'target 1000 words',
            '80% of 1000',
            '1900–2100',
            '1900-2100',
            'target = 2000',
            'Target word count = 2000',
            'target word count = 2000',
            'Complete Article Body',
            'Meta description:',
            'SEO title:',
        ] as $marker) {
            if ($marker !== '' && str_contains($out, $marker)) {
                $out = str_replace($marker, '[section-scope]', $out);
            }
        }

        $out = trim($out);
        if (! str_contains($out, 'OUTPUT FORMAT — CURRENT SECTION ONLY')) {
            $outputBlock = str_replace('{{language}}', $languageLabel, self::SECTION_OUTPUT_FORMAT_BLOCK);
            $out = $out."\n\n".$outputBlock;
        }

        return trim($out)."\n";
    }

    private function kindForUnit(SectionedFreeSectionUnit $unit): string
    {
        $nodeKinds = array_values(array_unique(array_map(
            static fn (array $node): string => (string) ($node['kind'] ?? ''),
            $unit->outlineNodes,
        )));
        if (in_array(OutlineStructuredRowsNormalizer::KIND_INTRO, $nodeKinds, true) && count($nodeKinds) > 1) {
            return 'mixed_intro_body';
        }

        return match ($unit->role) {
            SectionedFreeSectionUnit::ROLE_INTRO => OutlineStructuredRowsNormalizer::KIND_INTRO,
            SectionedFreeSectionUnit::ROLE_FAQ => OutlineStructuredRowsNormalizer::KIND_FAQ,
            SectionedFreeSectionUnit::ROLE_CONCLUSION => OutlineStructuredRowsNormalizer::KIND_CONCLUSION,
            default => OutlineStructuredRowsNormalizer::KIND_H3,
        };
    }

    private function managedMarkerInstructions(SectionedFreeSectionUnit $unit): string
    {
        $markers = $unit->managedRowMarkers();
        if ($markers === []) {
            return '';
        }

        $lines = [
            '=== OUTLINE ROW CONTENT MARKERS ===',
            'Output every marker below exactly once, in this order.',
            'Write the content for that outline row immediately after its marker.',
            'Do not group markers together. Do not output H2/H3 headings; the assembler inserts them.',
        ];
        foreach ($markers as $marker => $meta) {
            $lines[] = $marker;
            $lines[] = '[ROW TOPIC — INPUT ONLY] '.($meta['heading'] !== '' ? $meta['heading'] : '(no heading)');
            if ($meta['target_words'] !== null) {
                $lines[] = '[ROW WORD BUDGET — INPUT ONLY] '.$meta['target_words'].' words; guidance only; do not output this label.';
            }
            if ($meta['target_words'] === 0) {
                $lines[] = '[ROW DIRECT CONTENT — INPUT ONLY] Emit the marker, but no direct prose for this structural row.';
            }
        }
        $lines[] = '=== END OUTLINE ROW CONTENT MARKERS ===';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return array<string, string>
     */
    private function stringifyVars(array $vars): array
    {
        $out = [];
        foreach ($vars as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            if (is_array($value) || is_object($value)) {
                continue;
            }
            if ($value === null) {
                $out[$key] = '';

                continue;
            }
            if (is_bool($value)) {
                $out[$key] = $value ? '1' : '0';

                continue;
            }
            $out[$key] = (string) $value;
        }

        return $out;
    }

    /**
     * @return array<string, true>
     */
    private function referencedPromptPlaceholders(SeoPrompt $prompt): array
    {
        $found = [];
        $texts = [
            (string) ($prompt->system_prompt ?? ''),
            (string) ($prompt->prompt_template ?? ''),
            (string) ($prompt->markdown_content ?? ''),
        ];
        foreach ($prompt->resolvedParts() as $part) {
            $meta = is_array($part->meta ?? null) ? $part->meta : [];
            array_push($texts,
                (string) ($part->content ?? ''),
                (string) ($meta['rules'] ?? ''),
                (string) ($meta['specific_constraints'] ?? ''),
            );
        }
        foreach ($texts as $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches) > 0) {
                foreach ($matches[1] as $key) {
                    $found[$key] = true;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, true>  $referenced
     */
    private function resolvePrimarySectionPlaceholder(array $referenced): string
    {
        foreach ([
            'input',
            'article_outline',
            'outline',
            'section_outline',
            'article_writing_raw_input',
            'outline_markdown',
            'direct_publish_outline_markdown',
            'reused_outline_markdown',
            'original_outline',
            'full_outline',
            'article_outline_full',
        ] as $candidate) {
            if (isset($referenced[$candidate])) {
                return $candidate;
            }
        }

        return 'input';
    }
}
