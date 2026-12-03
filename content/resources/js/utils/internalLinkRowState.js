/**
 * Internal Link — smart primary action for one (target, anchor phrase) row.
 *
 * Decided ONLY from the editor's real Link State (phrase anchors currently in the document) and the
 * selection; never from Feedback State (save/confirm), so a past confirm can never lock the row.
 *
 *  - no candidate link on the phrase, selection not on an unlinked occurrence -> 'locate'
 *  - no candidate link on the phrase, selection on an unlinked occurrence     -> 'insert'
 *  - phrase linked to THIS target, several candidate targets                 -> 'change' (to the next one, wraps)
 *  - phrase linked to THIS target, single candidate                          -> 'view'
 *  - phrase linked to ANOTHER candidate target                               -> 'change' (to this row's target)
 * "Remove" is enabled only when the phrase is linked to this row's target.
 */

import { phraseOccurrenceKey } from './editorPhraseOccurrence.js';

export function hrefKey(href) {
    return String(href ?? '').trim().replace(/\/+$/, '').toLowerCase();
}

/**
 * @param {{
 *   targetUrl: string,
 *   candidateUrls: string[],
 *   anchors: Array<{ blockId: string, index: number, href: string, matchedText: string }>,
 *   focused: { blockId: string, index: number }|null,
 * }} input
 * @returns {{
 *   kind: 'locate'|'insert'|'change'|'view',
 *   anchor: { blockId: string, index: number, href: string, matchedText: string }|null,
 *   nextUrl: string,
 *   position: number,
 *   total: number,
 *   canRemove: boolean,
 * }}
 */
export function internalLinkRowState({ targetUrl, candidateUrls, anchors, focused }) {
    const candidates = [];
    for (const url of [...(candidateUrls ?? []), targetUrl]) {
        const clean = String(url ?? '').trim();
        if (clean !== '' && !candidates.some((c) => hrefKey(c) === hrefKey(clean))) {
            candidates.push(clean);
        }
    }
    const total = candidates.length;
    const anchor = (anchors ?? []).find((a) => candidates.some((c) => hrefKey(c) === hrefKey(a.href))) ?? null;

    if (!anchor) {
        return { kind: focused ? 'insert' : 'locate', anchor: null, nextUrl: '', position: 0, total, canRemove: false };
    }
    const currentAt = candidates.findIndex((c) => hrefKey(c) === hrefKey(anchor.href));
    if (hrefKey(anchor.href) !== hrefKey(targetUrl)) {
        return { kind: 'change', anchor, nextUrl: String(targetUrl ?? '').trim(), position: currentAt + 1, total, canRemove: false };
    }
    if (total <= 1) {
        return { kind: 'view', anchor, nextUrl: '', position: 1, total, canRemove: true };
    }

    return { kind: 'change', anchor, nextUrl: candidates[(currentAt + 1) % total], position: currentAt + 1, total, canRemove: true };
}

function phraseKey(phrase) {
    return phraseOccurrenceKey(String(phrase ?? ''));
}

/**
 * Phrase rows of one target from the targets API contract:
 *  - `anchors`        = members with an UNLINKED occurrence (insertable);
 *  - `linked_anchors` = members whose occurrence is already an Internal Link of the group (view / change / remove).
 * A linked-only phrase is listed so the row survives a reload; whether the row may insert is still decided
 * by the live editor (internalLinkRowState), never by this list.
 *
 * @param {{ anchors?: Array<{ phrase: string, context?: string }>, linked_anchors?: Array<{ phrase: string }> }} target
 * @returns {Array<{ phrase: string, context: string, linked: boolean }>}
 */
export function targetPhraseRows(target) {
    const rows = [];
    const seen = new Set();
    for (const anchor of target?.anchors ?? []) {
        const key = phraseKey(anchor?.phrase);
        if (key !== '' && !seen.has(key)) {
            seen.add(key);
            rows.push({ phrase: String(anchor.phrase), context: String(anchor.context ?? ''), linked: false });
        }
    }
    for (const anchor of target?.linked_anchors ?? []) {
        const key = phraseKey(anchor?.phrase);
        if (key !== '' && !seen.has(key)) {
            seen.add(key);
            rows.push({ phrase: String(anchor.phrase), context: '', linked: true });
        }
    }

    return rows;
}

/** Targets that offer this phrase (unlinked or linked) — the cycle order of "Đổi link". */
export function targetsOfferingPhrase(results, phrase) {
    const key = phraseKey(phrase);
    return (results ?? []).filter((target) => targetPhraseRows(target).some((row) => phraseKey(row.phrase) === key));
}
