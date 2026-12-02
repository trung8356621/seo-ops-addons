<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\SpecializedWorkflow;

/**
 * Outline {{input}} instruction that reserves one FAQ position when the workflow requests the
 * specialized FAQ step (article.faq.generate). Single source shared by the internal Generator
 * (CreateArticlesFromTaskService) and the External Agent input builder.
 */
final class FaqOutlineRequestInstruction
{
    public const TEXT = 'Include one FAQ position before the conclusion. Use the exact heading `## Câu hỏi thường gặp`, assign zero target words, and do not generate FAQ questions or answers.';

    /** Phase 2 FAQ flags (same gates as SpecializedWorkflowFeatureFlags::faqEnabled()). */
    public static function enabled(): bool
    {
        return (bool) config('specialized-workflow.requests_enabled', false)
            && (bool) config('specialized-workflow.faq_enabled', false);
    }

    /**
     * Append the instruction to variables['input'] (idempotent).
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function apply(array $variables): array
    {
        $input = trim((string) ($variables['input'] ?? ''));
        if (str_contains($input, self::TEXT)) {
            return $variables;
        }
        $variables['input'] = trim($input."\n\n".self::TEXT);

        return $variables;
    }

    /**
     * Apply only when the flags are on and the request map asks for FAQ.
     *
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $features  WorkflowExecutionSnapshot::specializedFeatureRequests()
     * @return array<string, mixed>
     */
    public static function applyWhenRequested(array $variables, array $features): array
    {
        if (! self::enabled() || ! (bool) ($features['faq']['requested'] ?? false)) {
            return $variables;
        }

        return self::apply($variables);
    }
}
