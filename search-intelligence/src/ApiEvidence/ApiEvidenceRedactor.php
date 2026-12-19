<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

/**
 * Removes credentials from any text that may leave the backend or reach a log, ledger note, capability last_error
 * or API response: the connection's own key (literal and URL-encoded) and common credential patterns.
 */
final class ApiEvidenceRedactor
{
    private const PATTERNS = [
        '/(api[_-]?key|apikey|access[_-]?token|token|key|password|secret)(=|%3D)[^&\s"\'<>]+/i' => '$1$2[redacted]',
        '/("(?:api[_-]?key|apikey|access_token|token|password|secret)"\s*:\s*")[^"]*"/i' => '$1[redacted]"',
        '/(Authorization:\s*(?:Bearer|Basic)\s+)[^\s"\']+/i' => '$1[redacted]',
    ];

    /** @param list<string|null> $secrets known secret values (e.g. the connection api key) */
    public static function redact(?string $text, array $secrets = [], int $max = 500): ?string
    {
        if ($text === null) {
            return null;
        }
        foreach ($secrets as $s) {
            $s = (string) $s;
            if (mb_strlen($s) >= 6) {
                $text = str_replace([$s, rawurlencode($s), urlencode($s)], '[redacted]', $text);
            }
        }
        $text = (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);

        return mb_substr($text, 0, $max);
    }
}
