<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

/**
 * Small deterministic extractors for Wave 2 phrases (no model call).
 */
final class BusinessMessageInput
{
    /** Quoted phrase, or the text after "cho/của/về" at the end of the message. */
    public static function subject(string $message): ?string
    {
        if (preg_match('/["“”\'‘’«]([^"“”\'‘’«»]{2,120})["“”\'‘’»]/u', $message, $m) === 1) {
            return trim($m[1]);
        }
        if (preg_match('/(?:cho|của|về|for)\s+(?:keyword|từ khóa|từ khoá|chủ đề|topic)?\s*:?\s*([^?.!\n]{2,120})[?.!]?\s*$/iu', $message, $m) === 1) {
            $value = trim($m[1]);
            if (preg_match('/^(?:website|site|trang)\b/iu', $value) === 1) {
                return null;
            }

            return $value !== '' ? $value : null;
        }

        return null;
    }
}
