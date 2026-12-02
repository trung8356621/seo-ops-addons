<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

/**
 * Who owns the Meta Description of one article generation (pure, no I/O).
 *
 * When the Publish workflow requests the specialized Meta step (article.meta_description_suggestion)
 * and the Article has no Meta Description yet, that step is the only source: Writing is told not to
 * output the "Meta description:" line (compile) and its line is never persisted (backend), whatever
 * the model returns. An existing Meta Description stays protected: the specialized step is not run.
 * Shared by the internal Generator, the shared compiler and External Agent.
 */
final class MetaDescriptionOwnership
{
    /** Variable stamped on Writing variables when the specialized Meta step owns the Meta Description. */
    public const VAR_OWNER = '_meta_description_owner';

    public const OWNER_SPECIALIZED = 'specialized_meta';

    /** Prompt #5 contract: "output any missing SEO fields … unless the input explicitly says another step will supply them". */
    public const WRITING_INSTRUCTION = 'Metadata ownership: another step will supply the Meta description for this article. Do not output the `Meta description:` line; output only the other missing SEO fields before the body.';

    public const DECISION_GENERATE = 'generate';

    public const DECISION_NOT_REQUESTED = 'not_requested';

    public const DECISION_PROTECTED_EXISTING = 'protected_existing';

    public const DECISION_PROMPT_NOT_BOUND = 'prompt_not_bound';

    /** Result status when a value was produced but not written because a Meta Description exists. */
    public const STATUS_APPLIED = 'applied';

    public const STATUS_PROTECTED = 'protected';

    /**
     * @param  bool  $enabled  SpecializedWorkflowFeatureFlags::metadataEnabled()
     * @param  bool  $requested  request map: meta_description.requested
     * @param  string  $existingMeta  current seo_meta_description / meta_description
     * @param  bool  $allowUpdate  explicit workflow action allowing metadata replacement
     * @param  bool  $promptBound  Settings prompt bound to article.meta_description_suggestion
     */
    public static function decide(bool $enabled, bool $requested, string $existingMeta, bool $allowUpdate, bool $promptBound): string
    {
        if (! $enabled || ! $requested) {
            return self::DECISION_NOT_REQUESTED;
        }
        if (trim($existingMeta) !== '' && ! $allowUpdate) {
            return self::DECISION_PROTECTED_EXISTING;
        }

        return $promptBound ? self::DECISION_GENERATE : self::DECISION_PROMPT_NOT_BOUND;
    }

    /**
     * Stamp (or clear) the ownership marker. Only DECISION_GENERATE transfers ownership: when the step
     * is not requested, protected or unbound, Writing keeps its current behaviour.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function stamp(array $variables, string $decision): array
    {
        if ($decision === self::DECISION_GENERATE) {
            $variables[self::VAR_OWNER] = self::OWNER_SPECIALIZED;
        } else {
            unset($variables[self::VAR_OWNER]);
        }

        return $variables;
    }

    /** @param array<string, mixed> $variables */
    public static function ownedBySpecialized(array $variables): bool
    {
        return (string) ($variables[self::VAR_OWNER] ?? '') === self::OWNER_SPECIALIZED;
    }

    /**
     * Append the Writing instruction to {{input}} (idempotent) when the specialized step owns the meta.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function applyWritingInstruction(array $variables): array
    {
        if (! self::ownedBySpecialized($variables)) {
            return $variables;
        }
        $input = trim((string) ($variables['input'] ?? ''));
        if (str_contains($input, self::WRITING_INSTRUCTION)) {
            return $variables;
        }
        $variables['input'] = trim($input."\n\n".self::WRITING_INSTRUCTION);

        return $variables;
    }

    /** Meta Description candidate Writing may persist (null when the specialized step owns it). */
    public static function writingCandidate(?string $candidate, array $variables): ?string
    {
        return self::ownedBySpecialized($variables) ? null : $candidate;
    }

    public static function persistStatus(bool $written): string
    {
        return $written ? self::STATUS_APPLIED : self::STATUS_PROTECTED;
    }
}
