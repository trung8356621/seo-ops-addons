/**
 * Internal Link Interaction UX hotfix — smart primary action + Link State / Feedback State separation.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { internalLinkRowState } from '../utils/internalLinkRowState.js';
import { phraseAnchorsInBlocks, phraseOccurrencesInBlocks } from '../utils/editorPhraseOccurrence.js';
import { createSemanticTagFeedback, FEEDBACK_STATE } from '../utils/semanticTagFeedback.js';

const A = 'https://s.test/may-balo-a';
const B = 'https://s.test/may-balo-b';
const C = 'https://s.test/may-balo-c';
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('internalLinkRowState (Link State only)', () => {
    it('A/B: unlinked phrase -> Locate, or Insert when the selection is on an occurrence', () => {
        const base = { targetUrl: A, candidateUrls: [A, B], anchors: [] };
        assert.equal(internalLinkRowState({ ...base, focused: null }).kind, 'locate');
        const focused = internalLinkRowState({ ...base, focused: { blockId: 'b1', index: 0 } });
        assert.equal(focused.kind, 'insert');
        assert.equal(focused.canRemove, false, 'remove only when a link really exists');
    });

    it('C: linked to this target with several candidates -> Change to the next one, wraps to the first', () => {
        const anchor = { blockId: 'b1', index: 0, href: A, matchedText: 'may balo' };
        let row = internalLinkRowState({ targetUrl: A, candidateUrls: [A, B, C], anchors: [anchor], focused: null });
        assert.deepEqual([row.kind, row.nextUrl, row.position, row.total, row.canRemove], ['change', B, 1, 3, true]);
        row = internalLinkRowState({ targetUrl: C, candidateUrls: [A, B, C], anchors: [{ ...anchor, href: `${C}/` }], focused: null });
        assert.deepEqual([row.kind, row.nextUrl, row.position], ['change', A, 3], 'end of list wraps; trailing slash is the same URL');
    });

    it('C: linked to another candidate -> this row switches the link to its own target, remove stays on the linked row', () => {
        const row = internalLinkRowState({ targetUrl: B, candidateUrls: [A, B], anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }], focused: null });
        assert.deepEqual([row.kind, row.nextUrl, row.canRemove], ['change', B, false]);
    });

    it('D: linked with a single candidate -> View link', () => {
        const row = internalLinkRowState({ targetUrl: A, candidateUrls: [A], anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }], focused: null });
        assert.deepEqual([row.kind, row.canRemove], ['view', true]);
    });

    it('E: after the link is removed the row is actionable again (no memory of the past confirm)', () => {
        const linked = internalLinkRowState({ targetUrl: A, candidateUrls: [A], anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }], focused: null });
        assert.equal(linked.kind, 'view');
        const removed = internalLinkRowState({ targetUrl: A, candidateUrls: [A], anchors: [], focused: { blockId: 'b1', index: 0 } });
        assert.equal(removed.kind, 'insert');
    });

    it('a manual / external link on the phrase is not treated as an Internal Link candidate', () => {
        const row = internalLinkRowState({ targetUrl: A, candidateUrls: [A], anchors: [{ blockId: 'b1', index: 0, href: 'https://other.test/x', matchedText: 'may balo' }], focused: null });
        assert.equal(row.kind, 'locate');
    });
});

describe('phraseAnchorsInBlocks (Link State SSOT)', () => {
    const blocks = [
        { id: 'b1', content: `<p>Xưởng <a href="${A}"><strong>may balo</strong></a> uy tín, <a href="${B}">may balo giá rẻ</a>.</p>` },
        { id: 'b2', content: `<p>Lại nói <a href="${C}">May  Balo</a> và may balo chưa link.</p>` },
    ];

    it('only anchors whose whole text is the phrase; formatting inside the anchor is fine', () => {
        const anchors = phraseAnchorsInBlocks(blocks, 'may balo');
        assert.deepEqual(anchors.map((a) => [a.blockId, a.index, a.href]), [['b1', 0, A], ['b2', 0, C]]);
        assert.equal(anchors[0].matchedText, 'may balo');
    });

    it('unlinkedIndex = the occurrence index the text gets back after Remove (selection is restored there)', () => {
        const html = `<p>may balo một, <a href="${A}">may balo</a> hai, may balo ba.</p>`;
        const [anchor] = phraseAnchorsInBlocks([{ id: 'b1', content: html }], 'may balo');
        assert.equal(anchor.unlinkedIndex, 1);
        const removed = html.replace(`<a href="${A}">may balo</a>`, 'may balo');
        assert.equal(phraseOccurrencesInBlocks([{ id: 'b1', content: removed }], 'may balo').occurrences[1].matchedText, 'may balo');
    });

    it('unlinked occurrences and phrase anchors are disjoint (a linked occurrence is never an insert target)', () => {
        const found = phraseOccurrencesInBlocks(blocks, 'may balo');
        assert.equal(found.unlinked, 1);
        assert.equal(found.occurrences[0].blockId, 'b2');
    });
});

function feedbackSetup({ linkPresent = () => true } = {}) {
    const target = new EventTarget();
    const calls = [];
    let version = 7;
    const feedback = createSemanticTagFeedback({
        articleId: 42,
        target,
        storage: null,
        getConfirmedVersion: () => version,
        isLinkCurrent: (link) => linkPresent(link),
        confirm: async (payload) => {
            calls.push(payload);
            return { ok: true, httpStatus: 200, error: null, data: {} };
        },
    });
    const ack = (v) => {
        version = v;
        target.dispatchEvent(new CustomEvent('seo-article-document-version-acknowledged', { detail: { version: v, articleId: 42 } }));
    };
    const entry = (href, id) => ({
        baseVersion: 7,
        link: { href, anchor_text: 'may balo', target_article_id: id },
        tag: { label: 'may balo', phrases: [{ phrase: 'may balo' }] },
    });

    return { calls, feedback, ack, entry };
}

describe('semanticTagFeedback — Link State changes', () => {
    it('switching targets before the save: only the final URL is confirmed', async () => {
        let current = A;
        const { calls, feedback, ack, entry } = feedbackSetup({ linkPresent: (link) => link.href === current });
        feedback.enqueue(entry(A, 1));
        feedback.supersede({ href: A, anchor_text: 'may balo' });
        current = B;
        feedback.enqueue(entry(B, 2));
        feedback.supersede({ href: B, anchor_text: 'May Balo' });
        current = C;
        feedback.enqueue(entry(C, 3));
        ack(8);
        await tick();
        assert.deepEqual(calls.map((c) => c.link.href), [C]);
        assert.equal(feedback.list().length, 1);
    });

    it('an URL replaced in the editor (e.g. Link Modal) without supersede is still never confirmed', async () => {
        const { calls, feedback, ack, entry } = feedbackSetup({ linkPresent: () => false });
        feedback.enqueue(entry(A, 1));
        ack(8);
        await tick();
        assert.equal(calls.length, 0);
        assert.equal(feedback.list().length, 0);
    });

    it('removing a confirmed link keeps the confirmed membership (no un-confirm, item stays)', async () => {
        const { calls, feedback, ack, entry } = feedbackSetup();
        feedback.enqueue(entry(A, 1));
        ack(8);
        await tick();
        assert.equal(feedback.supersede({ href: A, anchor_text: 'may balo' }).removed, 0);
        assert.equal(feedback.list()[0].state, FEEDBACK_STATE.CONFIRMED);
        assert.equal(calls.length, 1);
    });

    it('re-inserting / rapid repeated enqueue of the same link never creates a duplicate confirm', async () => {
        const { calls, feedback, ack, entry } = feedbackSetup();
        const first = feedback.enqueue(entry(A, 1));
        assert.equal(feedback.enqueue(entry(A, 1)), first);
        ack(8);
        await tick();
        assert.equal(feedback.enqueue(entry(A, 1)), first, 'already confirmed: no new item');
        ack(9);
        await tick();
        assert.equal(calls.length, 1);
    });

    it('conflict still never confirms', async () => {
        const target = new EventTarget();
        const calls = [];
        const feedback = createSemanticTagFeedback({
            articleId: 42, target, storage: null, getConfirmedVersion: () => 7, isLinkCurrent: () => true,
            confirm: async (p) => { calls.push(p); return { ok: true, httpStatus: 200, error: null, data: {} }; },
        });
        feedback.enqueue({ baseVersion: 7, link: { href: A, anchor_text: 'may balo', target_article_id: 1 }, tag: {} });
        target.dispatchEvent(new CustomEvent('article-editor-save-finished', { detail: { conflict: true } }));
        target.dispatchEvent(new CustomEvent('seo-article-document-version-acknowledged', { detail: { version: 8, articleId: 42 } }));
        await tick();
        assert.equal(calls.length, 0);
        assert.equal(feedback.list()[0].state, FEEDBACK_STATE.SAVE_CONFLICT);
    });
});

describe('Link State after reload (targets API: anchors vs linked_anchors)', async () => {
    const { targetPhraseRows, targetsOfferingPhrase } = await import('../utils/internalLinkRowState.js');
    const results = [
        { target_article_id: 3, url: A, link_state: 'linked', anchors: [], linked_anchors: [{ phrase: 'May balo', href: A, target_article_id: 3 }] },
        { target_article_id: 4, url: B, link_state: 'unlinked', anchors: [{ phrase: 'túi vải', context: 'ctx' }], linked_anchors: [{ phrase: 'may balo', href: A, target_article_id: 3 }] },
        { target_article_id: 5, url: C, link_state: 'unlinked', anchors: [{ phrase: 'túi vải', context: '' }], linked_anchors: [] },
    ];

    it('rows = unlinked anchors + linked phrases (deduped, flagged)', () => {
        assert.deepEqual(targetPhraseRows(results[1]).map((r) => [r.phrase, r.linked]), [['túi vải', false], ['may balo', true]]);
        assert.deepEqual(targetPhraseRows(results[0]).map((r) => r.linked), [true]);
        assert.deepEqual(targetPhraseRows({ anchors: [{ phrase: 'x' }], linked_anchors: [{ phrase: 'X' }] }).length, 1);
    });

    it('the linked phrase is recognised: current target -> Đổi link (cycle) / remove; others -> switch to them', () => {
        const anchors = [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }];
        const candidates = targetsOfferingPhrase(results, 'may balo').map((t) => t.url);
        assert.deepEqual(candidates, [A, B]);
        const current = internalLinkRowState({ targetUrl: A, candidateUrls: candidates, anchors, focused: null });
        assert.deepEqual([current.kind, current.nextUrl, current.canRemove], ['change', B, true]);
        const other = internalLinkRowState({ targetUrl: B, candidateUrls: candidates, anchors, focused: null });
        assert.deepEqual([other.kind, other.nextUrl, other.canRemove], ['change', B, false]);
    });

    it('linked occurrence is never an insert candidate; after Remove the same row can insert again', () => {
        const candidates = targetsOfferingPhrase(results, 'may balo').map((t) => t.url);
        const linked = internalLinkRowState({ targetUrl: A, candidateUrls: candidates, anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }], focused: { blockId: 'b1', index: 0 } });
        assert.notEqual(linked.kind, 'insert');
        const removed = internalLinkRowState({ targetUrl: A, candidateUrls: candidates, anchors: [], focused: { blockId: 'b1', index: 0 } });
        assert.equal(removed.kind, 'insert');
    });

    it('single linked target with no alternative -> Xem link', () => {
        const only = [results[0]];
        const row = internalLinkRowState({ targetUrl: A, candidateUrls: targetsOfferingPhrase(only, 'may balo').map((t) => t.url), anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }], focused: null });
        assert.equal(row.kind, 'view');
    });
});

describe('Link Assistant workspace layout (active widget state)', async () => {
    const { installLinkWorkspaceLayout, isLinkWorkspacePanel, LINK_WORKSPACE_CLASS } = await import('../editor/runtime/linkWorkspaceLayout.js');

    it('links -> 50/50 class; any other widget or close -> default layout; uninstall restores', () => {
        const classes = new Set();
        const body = { classList: { toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)), remove: (c) => classes.delete(c) } };
        let listener = null;
        const uninstall = installLinkWorkspaceLayout({ body }, (fn) => { listener = fn; return () => { listener = null; }; }, () => 'seo');
        assert.equal(classes.has(LINK_WORKSPACE_CLASS), false);
        listener('links');
        assert.equal(classes.has(LINK_WORKSPACE_CLASS), true);
        listener('images');
        assert.equal(classes.has(LINK_WORKSPACE_CLASS), false);
        listener('links');
        listener(null);
        assert.equal(classes.has(LINK_WORKSPACE_CLASS), false);
        listener('links');
        uninstall();
        assert.equal(classes.has(LINK_WORKSPACE_CLASS), false);
        assert.equal(listener, null);
        assert.equal(isLinkWorkspacePanel('cta'), false);
        assert.equal(isLinkWorkspacePanel('faq'), false);
    });
});
