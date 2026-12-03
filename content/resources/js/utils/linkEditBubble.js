/**
 * Open the editor's existing LinkEditBubble on one anchor (same path as clicking the link).
 *
 * Shared by the Internal Link panel (UX Hotfix) and the Internal / External Links lists. The block is
 * revealed (section expanded + TipTap mounted) through the host action when needed, then the
 * `seo-editor-open-link-bubble` event is retried until the block's ActiveBlockEditor handles it.
 * No new modal, no new locate logic.
 */
import { getEditorCommandHost } from './editorCommands';

export const OPEN_LINK_BUBBLE_EVENT = 'seo-editor-open-link-bubble';

/** Same href comparison as the lists / scroll helpers (trim, no trailing slash, case-insensitive). */
export function linkHrefKey(href) {
    return String(href ?? '').trim().replace(/\/+$/, '').toLowerCase();
}

/**
 * @param {{ blockId: string, href: string, text?: string, index?: number, maxTries?: number, delayMs?: number }} target
 *   index = ordinal among the block's anchors with this href (+ this text, when given).
 */
export function openLinkEditBubble({ blockId, href, text = '', index = 0, maxTries = 40, delayMs = 60 }) {
    if (typeof window === 'undefined' || !blockId || !href) {
        return;
    }
    const selector = `[data-seo-block-id="${CSS.escape(String(blockId))}"]`;
    if (!document.querySelector(`${selector} .ProseMirror`)) {
        getEditorCommandHost()?.actions?.revealBlock?.({ blockId });
    }
    let tries = 0;
    const attempt = () => {
        const detail = { blockId, href, text, index: Math.max(0, Number(index) || 0), handled: false };
        window.dispatchEvent(new CustomEvent(OPEN_LINK_BUBBLE_EVENT, { detail }));
        tries += 1;
        if (!detail.handled && tries < maxTries) {
            window.setTimeout(attempt, delayMs);
        }
    };
    window.setTimeout(attempt, 0);
}
