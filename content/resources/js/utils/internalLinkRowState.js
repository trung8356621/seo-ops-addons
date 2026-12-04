/**
 * Internal Link — anchor-centric row state (Link Assistant refactor 2026-12-04).
 *
 * Link Assistant manages anchors (group members + occurrences), Link Picker manages URLs, the editor manages
 * the selection. One row = one anchor phrase of the Keyword Group. Its URL candidates are the GROUP's target
 * search results (shared by every anchor of the group, ranking order kept), never "the top 3 anchors of a URL".
 *
 * The row action is decided ONLY from the editor's real Link State (phrase anchors in the document) and the
 * selection; never from Feedback State (save/confirm), so a past confirm can never lock the row.
 *
 *  - selection on / overlapping an unlinked occurrence            -> 'insert' (Link Picker on the selection)
 *  - phrase linked to a group candidate, several candidates        -> 'change' (Switch Link to the next, wraps)
 *  - phrase linked to a group candidate, single candidate          -> 'view'
 *  - phrase linked to a URL outside the candidates (manual URL)    -> 'view', no Switch index (`manual`)
 *  - otherwise                                                     -> 'locate'
 * Occurrence precedence: the focused anchor (caret in that link) wins, so with several linked occurrences the
 * row acts on the one the user is on, never on all of them.
 */

import { phraseOccurrenceKey } from './editorPhraseOccurrence.js';

export function hrefKey(href) {
    return String(href ?? '').trim().replace(/\/+$/, '').toLowerCase();
}

/**
 * Group URL candidates from the targets API results: deduplicated by target article id, then URL; ranking
 * order kept (linked-now targets first, as returned). Per-target data the UI may show is kept.
 *
 * @param {Array<{ target_article_id?: number|string, url?: string, title?: string, inbound_sources?: number|null, link_state?: string }>} results
 * @returns {Array<{ target_article_id: number, url: string, title: string, inbound_sources: number|null, link_state: string }>}
 */
export function groupCandidates(results) {
    const out = [];
    const ids = new Set();
    const urls = new Set();
    for (const row of results ?? []) {
        const url = String(row?.url ?? '').trim();
        const id = Number(row?.target_article_id ?? 0);
        if (url === '' || urls.has(hrefKey(url)) || (id > 0 && ids.has(id))) {
            continue;
        }
        urls.add(hrefKey(url));
        if (id > 0) {
            ids.add(id);
        }
        out.push({
            target_article_id: id,
            url,
            title: String(row?.title ?? ''),
            inbound_sources: Number.isFinite(row?.inbound_sources) ? row.inbound_sources : null,
            link_state: String(row?.link_state ?? 'unlinked'),
        });
    }

    return out;
}

/**
 * @param {{
 *   candidateUrls: string[],
 *   anchors: Array<{ blockId: string, index: number, href: string, matchedText: string, unlinkedIndex?: number }>,
 *   focusedOccurrence?: { blockId: string, index: number }|null,
 *   focusedAnchor?: { blockId: string, index: number }|null,
 *   unlinkedCount?: number,
 *   preferredHref?: string,
 * }} input  `preferredHref`: the URL last applied / switched on this row, so with several linked occurrences
 *   the Switch index keeps following the link the user just worked on (after the caret has left it).
 * @returns {{
 *   kind: 'locate'|'insert'|'change'|'view',
 *   anchor: { blockId: string, index: number, href: string, matchedText: string, unlinkedIndex?: number }|null,
 *   nextUrl: string,
 *   position: number,
 *   total: number,
 *   canRemove: boolean,
 *   manual: boolean,
 * }}
 */
export function anchorRowState({ candidateUrls, anchors, focusedOccurrence = null, focusedAnchor = null, unlinkedCount = 0, preferredHref = '' }) {
    const candidates = [];
    for (const url of candidateUrls ?? []) {
        const clean = String(url ?? '').trim();
        if (clean !== '' && !candidates.some((c) => hrefKey(c) === hrefKey(clean))) {
            candidates.push(clean);
        }
    }
    const total = candidates.length;
    const none = { anchor: null, nextUrl: '', position: 0, total, canRemove: false, manual: false };
    if (focusedOccurrence) {
        return { ...none, kind: 'insert' };
    }
    const list = anchors ?? [];
    const isCandidate = (a) => candidates.some((c) => hrefKey(c) === hrefKey(a.href));
    const anchor = (focusedAnchor
        ? list.find((a) => a.blockId === focusedAnchor.blockId && a.index === focusedAnchor.index)
        : null)
        ?? (preferredHref ? list.find((a) => hrefKey(a.href) === hrefKey(preferredHref)) : null)
        ?? list.find(isCandidate)
        // Only manual links left and nothing unlinked to locate: still offer to view / re-pick that link.
        ?? (Number(unlinkedCount) === 0 ? list[0] : null)
        ?? null;
    if (!anchor) {
        return { ...none, kind: 'locate' };
    }
    const at = candidates.findIndex((c) => hrefKey(c) === hrefKey(anchor.href));
    if (at < 0) {
        return { ...none, kind: 'view', anchor, canRemove: true, manual: true };
    }
    if (total <= 1) {
        return { ...none, kind: 'view', anchor, position: 1, canRemove: true };
    }

    return { kind: 'change', anchor, nextUrl: candidates[(at + 1) % total], position: at + 1, total, canRemove: true, manual: false };
}

/** Anchor key of a phrase / anchor text (feedback rows, applied links). */
export function anchorKey(text) {
    return phraseOccurrenceKey(String(text ?? ''));
}
