<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence;

/**
 * Centralized Vocabulary → KI group policy (no Settings UI).
 */
final class VocabularyKeywordIngestionPolicy
{
    public const GROUP_RELATED_TOPICS = 'related_topics';

    public const GROUP_LONG_TAIL = 'long_tail_keywords';

    public const GROUP_SEMANTIC = 'semantic_keywords';

    public const GROUP_SEMANTIC_ENTITIES = 'semantic_entities';

    public const GROUP_RELEVANT_ENTITIES = 'relevant_entities';

    public const GROUP_HOLONYMY = 'holonymy';

    public const GROUP_RELATIONAL_ENTITIES = 'relational_entities';

    public const GROUP_CLOSE_ENTITIES = 'close_entities';

    public const GROUP_SALIENT_ENTITIES = 'salient_entities';

    public const GROUP_SALIENT_KEYWORDS = 'salient_keywords';

    /**
     * Task 1B.1: phrases listed under an article outline heading (H2/H3) in the Vocabulary output.
     * Heading is provenance, not a classification: no Keyword Group, no vocabulary group override.
     */
    public const GROUP_HEADING = 'heading';

    /**
     * Known Vocabulary / Codec section names that stay out of ingestion. They are never treated as
     * heading provenance.
     *
     * @var list<string>
     */
    private const NON_INGESTED_SECTIONS = [
        'synonyms', 'antonyms', 'n-grams', 'ngrams', 'lsi', 'lsi keywords',
        'salient lsi keywords', 'semantic lsi entities', 'business context keywords',
        'unigrams', 'bigrams', 'trigrams', 'quadgrams', 'quadrigrams', 'quinquigrams', 'quintgrams',
        'vocabulary', 'keywords', 'entities', 'other',
    ];

    /**
     * Strong + supporting Vocabulary groups → Suggest pool.
     * Synonyms / Antonyms / N-grams / LSI legacy stay out.
     *
     * @var array<string, bool>
     */
    private const ENABLED = [
        self::GROUP_RELATED_TOPICS => true,
        self::GROUP_LONG_TAIL => true,
        self::GROUP_SEMANTIC => true,
        self::GROUP_SEMANTIC_ENTITIES => true,
        self::GROUP_RELEVANT_ENTITIES => true,
        self::GROUP_HOLONYMY => true,
        self::GROUP_RELATIONAL_ENTITIES => true,
        self::GROUP_CLOSE_ENTITIES => true,
        self::GROUP_SALIENT_ENTITIES => true,
        self::GROUP_SALIENT_KEYWORDS => true,
        self::GROUP_HEADING => true,
    ];

    public function isEnabled(string $canonicalGroup): bool
    {
        return (bool) (self::ENABLED[$canonicalGroup] ?? false);
    }

    /**
     * Map raw Vocabulary heading → canonical group key, or null if unknown/disabled path.
     */
    public function resolveCanonicalGroup(string $groupName): ?string
    {
        $name = $this->normalizeHeading($groupName);

        return match (true) {
            $name === 'related topics' => self::GROUP_RELATED_TOPICS,
            $name === 'long-tail keywords', $name === 'long tail keywords' => self::GROUP_LONG_TAIL,
            $name === 'semantic keywords' => self::GROUP_SEMANTIC,
            $name === 'semantic entities' => self::GROUP_SEMANTIC_ENTITIES,
            $name === 'relevant entities' => self::GROUP_RELEVANT_ENTITIES,
            $name === 'holonymy' => self::GROUP_HOLONYMY,
            $name === 'relational entities' => self::GROUP_RELATIONAL_ENTITIES,
            $name === 'close entities' => self::GROUP_CLOSE_ENTITIES,
            $name === 'salient entities' => self::GROUP_SALIENT_ENTITIES,
            $name === 'salient keywords' => self::GROUP_SALIENT_KEYWORDS,
            default => null,
        };
    }

    /**
     * Ingestion group for a raw Vocabulary section name: canonical group, GROUP_HEADING for an outline
     * heading section, or null when the section stays out (Synonyms, Antonyms, LSI, n-grams, ...).
     */
    public function resolveIngestionGroup(string $groupName): ?string
    {
        $canonical = $this->resolveCanonicalGroup($groupName);
        if ($canonical !== null) {
            return $canonical;
        }

        return $this->isHeadingProvenance($groupName) ? self::GROUP_HEADING : null;
    }

    public function isHeadingProvenance(string $groupName): bool
    {
        $name = $this->normalizeHeading($groupName);
        if ($name === '' || mb_strlen($name) > 200 || $this->resolveCanonicalGroup($groupName) !== null) {
            return false;
        }
        if (in_array($name, self::NON_INGESTED_SECTIONS, true)) {
            return false;
        }

        // Any other Codec/LSI/n-gram style label stays out.
        return preg_match('/(^|\s)(lsi|n-?grams?|(uni|bi|tri|quad|quadri|quinqui|quint)grams?)(\s|$)/u', $name) !== 1;
    }

    public function normalizeHeading(string $groupName): string
    {
        $name = trim($groupName);
        $name = preg_replace('/^#+\s*/u', '', $name) ?? $name;
        $name = trim(str_replace(['**', '*'], '', $name));

        return mb_strtolower($name);
    }

    /**
     * Site-scoped keyword_meta suffix for vocabulary discovery provenance (not coverage).
     */
    public function evidenceMetaSuffix(string $canonicalGroup): string
    {
        return 'vocab_evidence.'.$canonicalGroup;
    }
}
