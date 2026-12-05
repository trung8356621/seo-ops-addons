<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\ClipboardCopyHandler;
use PHPUnit\Framework\TestCase;

/** B-19: copy buttons must copy the exact value, fall back when the Clipboard API is refused, and never report a false success. */
final class ClipboardCopyHandlerTest extends TestCase
{
    public function test_handler_embeds_the_exact_value_once_with_fallback_and_failure_message(): void
    {
        $value = 'ext_agent_0a1b2c3d_FakeValueForUnitTestOnly0123456789';
        $js = ClipboardCopyHandler::make($value, 'Copied', 'Copy failed');

        self::assertSame(1, substr_count($js, $value));
        self::assertStringContainsString('navigator.clipboard.writeText(v)', $js);
        self::assertStringContainsString("document.execCommand('copy')", $js);
        self::assertStringContainsString("\$tooltip(done ? 'Copied' : 'Copy failed'", $js);
        self::assertStringNotContainsString('console.', $js, 'the value must never be logged');
        // The Clipboard API rejection is caught; an unhandled rejection was the B-19 failure mode.
        self::assertMatchesRegularExpression('/try \{[^}]*navigator\.clipboard\.writeText\(v\); done = true; \} \} catch/', $js);
    }

    public function test_hostile_characters_are_escaped_for_html_attribute_and_javascript_contexts(): void
    {
        $js = ClipboardCopyHandler::make("x'\"</script><b>&", "Đã sao chép", "Không");

        foreach (['</script>', '<b>', '"', "'x'"] as $raw) {
            self::assertStringNotContainsString($raw, $js);
        }
        self::assertStringContainsString("'x\u0027\u0022\u003C\/script\u003E", $js);
    }
}
