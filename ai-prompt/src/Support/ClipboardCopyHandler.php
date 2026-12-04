<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

use Illuminate\Support\Js;

/**
 * Alpine click handler that copies an exact text value to the clipboard.
 *
 * navigator.clipboard.writeText() can be rejected (permission denied, document not focused, embedded
 * browsers). The previous inline handlers had no fallback and swallowed the rejection, so the clipboard kept
 * whatever was copied before and the user pasted the wrong content (B-19). This handler tries the Clipboard
 * API, falls back to a temporary read-only textarea + execCommand('copy'), and shows an explicit failure
 * tooltip instead of a false "copied". The value is never logged.
 */
final class ClipboardCopyHandler
{
    public static function make(string $text, string $copiedMessage, string $failedMessage): string
    {
        $value = Js::from($text);
        $ok = Js::from($copiedMessage);
        $fail = Js::from($failedMessage);

        return '(async () => {'
            .' const v = '.$value.'; let done = false;'
            .' try { if (v !== \'\' && navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(v); done = true; } } catch (e) { done = false; }'
            .' if (! done && v !== \'\') { try { const t = document.createElement(\'textarea\'); t.value = v; t.setAttribute(\'readonly\', \'\');'
            .' t.style.position = \'fixed\'; t.style.top = \'-1000px\'; t.style.opacity = \'0\'; document.body.appendChild(t); t.focus(); t.select();'
            .' t.setSelectionRange(0, v.length); done = document.execCommand(\'copy\'); t.remove(); } catch (e) { done = false; } }'
            .' $tooltip(done ? '.$ok.' : '.$fail.', { timeout: done ? 1500 : 4000 });'
            .' })()';
    }
}
