/**
 * Internal Link Interaction UX hotfix — smart primary action + Link State / Feedback State separation.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { anchorRowState, groupCandidates } from '../utils/internalLinkRowState.js';
import { phraseAnchorsInBlocks, phraseOccurrencesInBlocks } from '../utils/editorPhraseOccurrence.js';
import { createSemanticTagFeedback, FEEDBACK_STATE } from '../utils/semanticTagFeedback.js';

const A = 'https://s.test/may-balo-a';
const B = 'https://s.test/may-balo-b';
const C = 'https://s.test/may-balo-c';
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('anchorRowState (anchor-centric, Link State only)', () => {
    const anchor = { blockId: 'b1', index: 0, href: A, matchedText: 'may balo' };

    it('unlinked phrase -> Locate, or Insert (Link Picker) when the selection is on / overlaps an occurrence', () => {
        const base = { candidateUrls: [A, B], anchors: [], unlinkedCount: 2 };
        assert.equal(anchorRowState(base).kind, 'locate');
        const focused = anchorRowState({ ...base, focusedOccurrence: { blockId: 'b1', index: 1, exact: false } });
        assert.equal(focused.kind, 'insert');
        assert.equal(focused.canRemove, false, 'remove only when a link really exists');
    });

    it('no candidates at all (empty group search) -> the anchor stays actionable: Locate / Insert', () => {
        assert.equal(anchorRowState({ candidateUrls: [], anchors: [], unlinkedCount: 1 }).kind, 'locate');
        assert.equal(anchorRowState({ candidateUrls: [], anchors: [], focusedOccurrence: { blockId: 'b1', index: 0 } }).kind, 'insert');
    });

    it('Switch Link: linked to a candidate -> Change to the next one with position/total, wraps', () => {
        let row = anchorRowState({ candidateUrls: [A, B, C], anchors: [anchor] });
        assert.deepEqual([row.kind, row.nextUrl, row.position, row.total, row.canRemove], ['change', B, 1, 3, true]);
        row = anchorRowState({ candidateUrls: [A, B, C], anchors: [{ ...anchor, href: `${C}/` }] });
        assert.deepEqual([row.kind, row.nextUrl, row.position], ['change', A, 3], 'end of list wraps; trailing slash is the same URL');
    });

    it('several linked occurrences: Switch index follows the link last applied on the row (caret gone)', () => {
        const other = { blockId: 'b2', index: 0, href: C, matchedText: 'may balo' };
        assert.equal(anchorRowState({ candidateUrls: [A, B, C], anchors: [anchor, other] }).position, 1);
        const row = anchorRowState({ candidateUrls: [A, B, C], anchors: [anchor, other], preferredHref: `${C}/` });
        assert.deepEqual([row.anchor.blockId, row.position, row.nextUrl], ['b2', 3, A]);
        const focused = anchorRowState({ candidateUrls: [A, B, C], anchors: [anchor, other], preferredHref: C, focusedAnchor: { blockId: 'b1', index: 0 } });
        assert.equal(focused.anchor.blockId, 'b1', 'the focused anchor still wins');
        assert.equal(anchorRowState({ candidateUrls: [A, B, C], anchors: [anchor], preferredHref: 'https://gone.test' }).position, 1, 'stale preference ignored');
    });

    it('single candidate -> View link', () => {
        const row = anchorRowState({ candidateUrls: [A], anchors: [anchor] });
        assert.deepEqual([row.kind, row.canRemove, row.position], ['view', true, 1]);
    });

    it('manual URL outside the candidates -> View, no Switch index; unlinked occurrences left -> Locate first', () => {
        const manual = { ...anchor, href: 'https://other.test/x' };
        const onlyManual = anchorRowState({ candidateUrls: [A, B], anchors: [manual], unlinkedCount: 0 });
        assert.deepEqual([onlyManual.kind, onlyManual.manual, onlyManual.position, onlyManual.canRemove], ['view', true, 0, true]);
        assert.equal(anchorRowState({ candidateUrls: [A, B], anchors: [manual], unlinkedCount: 1 }).kind, 'locate');
        const focusedManual = anchorRowState({ candidateUrls: [A, B], anchors: [manual], unlinkedCount: 1, focusedAnchor: { blockId: 'b1', index: 0 } });
        assert.deepEqual([focusedManual.kind, focusedManual.manual], ['view', true]);
    });

    it('several occurrences: acts on the focused one, never on all of them', () => {
        const first = { blockId: 'b1', index: 0, href: A, matchedText: 'may balo' };
        const second = { blockId: 'b2', index: 0, href: B, matchedText: 'may balo' };
        const row = anchorRowState({ candidateUrls: [A, B, C], anchors: [first, second], focusedAnchor: { blockId: 'b2', index: 0 } });
        assert.deepEqual([row.anchor, row.position, row.nextUrl], [second, 2, C]);
        // Caret on an unlinked occurrence wins over any linked one: insert there only.
        const insert = anchorRowState({ candidateUrls: [A, B], anchors: [first], focusedOccurrence: { blockId: 'b1', index: 1 }, unlinkedCount: 1 });
        assert.deepEqual([insert.kind, insert.anchor], ['insert', null]);
    });

    it('after the link is removed the row is actionable again (no memory of the past confirm)', () => {
        assert.equal(anchorRowState({ candidateUrls: [A], anchors: [anchor] }).kind, 'view');
        assert.equal(anchorRowState({ candidateUrls: [A], anchors: [], focusedOccurrence: { blockId: 'b1', index: 0 }, unlinkedCount: 1 }).kind, 'insert');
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

describe('groupCandidates (targets API -> one candidate list per group)', () => {
    // Per-target `anchors` is capped (top 3) by the API: the candidate list must not depend on it.
    const results = [
        { target_article_id: 3, url: A, title: 'A', link_state: 'linked', anchors: [], linked_anchors: [{ phrase: 'May balo', href: A, target_article_id: 3 }] },
        { target_article_id: 4, url: B, title: 'B', link_state: 'unlinked', inbound_sources: 0, anchors: [{ phrase: 'túi vải', context: 'ctx' }], linked_anchors: [] },
        { target_article_id: 5, url: C, title: 'C', link_state: 'unlinked', anchors: [], linked_anchors: [] },
        { target_article_id: 4, url: `${B}/`, title: 'B dup', anchors: [] },
        { target_article_id: 9, url: `${C}/`, title: 'C dup url', anchors: [] },
        { target_article_id: 10, url: '', title: 'no url' },
    ];

    it('keeps ranking order, dedupes by id then URL, keeps targets offering no anchor', () => {
        const list = groupCandidates(results);
        assert.deepEqual(list.map((c) => c.url), [A, B, C]);
        assert.deepEqual(list.map((c) => c.target_article_id), [3, 4, 5]);
        assert.equal(list[1].inbound_sources, 0);
        assert.equal(list[2].inbound_sources, null);
    });

    it('every anchor of the group gets the same candidates (Switch Link + Link Picker share them)', () => {
        const urls = groupCandidates(results).map((c) => c.url);
        const linked = anchorRowState({ candidateUrls: urls, anchors: [{ blockId: 'b1', index: 0, href: A, matchedText: 'may balo' }] });
        const other = anchorRowState({ candidateUrls: urls, anchors: [{ blockId: 'b3', index: 0, href: C, matchedText: 'thời trang nhanh' }] });
        assert.deepEqual([linked.kind, linked.position, linked.total, linked.nextUrl], ['change', 1, 3, B]);
        assert.deepEqual([other.position, other.total, other.nextUrl], [3, 3, A]);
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
