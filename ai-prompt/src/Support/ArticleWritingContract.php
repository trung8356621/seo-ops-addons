<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

/** Versioned provider-boundary contract for article.content.generate. */
final class ArticleWritingContract
{
    public const VARIABLE = 'writing_contract';

    public const BODY_ONLY_V1 = 'body_only_v1';

    public const BODY_ONLY_PROMPT = <<<'TXT'
=== WRITING RESPONSIBILITY — BODY ONLY V1 ===
Write only the article prose for the requested outline scope.
Use the supplied outline, vocabulary, tone, and evidence context.
Do not output an article title or H1.
Do not output SEO title or meta description fields or labels.
Do not generate FAQ question-and-answer pairs.
Do not generate calls to action (CTA).
Do not perform specialized prompt tasks.
Word targets are guidance, not exact hard limits.
=== END WRITING RESPONSIBILITY — BODY ONLY V1 ===
TXT;

    /** @param array<string, mixed> $variables */
    public static function fromVariables(array $variables): ?string
    {
        $value = strtolower(trim((string) ($variables[self::VARIABLE] ?? '')));

        return $value === self::BODY_ONLY_V1 ? self::BODY_ONLY_V1 : null;
    }

    /** @param array<string, mixed> $variables */
    public static function isBodyOnly(array $variables): bool
    {
        return self::fromVariables($variables) === self::BODY_ONLY_V1;
    }

    /** Remove conflicting legacy task blocks before the provider boundary. */
    public static function applyToCompiledPrompt(string $compiled): string
    {
        $out = $compiled;
        foreach (['OUTPUT FORMAT', 'SEO METADATA', 'FAQ'] as $heading) {
            $quoted = preg_quote($heading, '/');
            foreach (['/^#{1,6}[^\n]*'.$quoted.'[^\n]*\R.*?(?=^#{1,6}\s|\z)/msiu'] as $pattern) {
                $next = preg_replace($pattern, '', $out);
                if (is_string($next)) {
                    $out = $next;
                }
            }
        }

        // r4 may combine conclusion guidance and CTA in one section. Remove only
        // the specialized CTA lines so conclusion prose guidance survives.
        $next = preg_replace(
            '/^.*(?:\bCTA\b|call\s+to\s+action|kêu\s+gọi\s+hành\s+động).*$(?:\R)?/miu',
            '',
            $out,
        );
        if (is_string($next)) {
            $out = $next;
        }

        $next = preg_replace('/^(?:Meta description|SEO title)\s*:.*$(?:\R)?/miu', '', $out);
        if (is_string($next)) {
            $out = $next;
        }

        $out = trim(str_replace(self::BODY_ONLY_PROMPT, '', $out));

        return $out."\n\n".self::BODY_ONLY_PROMPT."\n";
    }

    /** Append the contract once without re-running legacy instruction cleanup. */
    public static function appendToCompiledPrompt(string $compiled): string
    {
        $out = trim(str_replace(self::BODY_ONLY_PROMPT, '', $compiled));

        return $out."\n\n".self::BODY_ONLY_PROMPT."\n";
    }
}
