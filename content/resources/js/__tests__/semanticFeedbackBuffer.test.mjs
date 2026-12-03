import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { createSemanticFeedbackBuffer, feedbackLabelKey } from '../utils/semanticFeedbackBuffer.js';
import {
    applyArticleMemory,
    createCustomDraftTag,
    draftTagPayload,
    draftTagsFromDiscovery,
    findTagByLabel,
    phraseFeedbackState,
} from '../utils/semanticTagDraft.js';

function memoryStorage() {
    const map = new Map();
    return {
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => map.set(k, String(v)),
        removeItem: (k) => map.delete(k),
        map,
    };
}

function harness({ responses = [], storage = memoryStorage(), linkCurrent = () => false } = {}) {
    const calls = [];
    const timers = [];
    const target = new EventTarget();
    const buffer = createSemanticFeedbackBuffer({
        articleId: 7,
        storage,
        target,
        isLinkCurrent: (link) => linkCurrent(link),
        send: async (payload, options) => {
            calls.push({ payload: JSON.parse(JSON.stringify(payload)), options });
            return responses.length ? responses.shift() : { ok: true, httpStatus: 200, data: { status: 'ok' } };
        },
        setTimer: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        clearTimer: () => {},
    });
    const ack = (version) => target.dispatchEvent(Object.assign(new Event('seo-article-document-version-acknowledged'), { detail: { version, articleId: 7 } }));
    return { buffer, calls, timers, storage, ack, target };
}

describe('semantic feedback buffer', () => {
    it('identity matches the server label key (NFC, spaces, case)', () => {
        assert.equal(feedbackLabelKey('  Kim   Loại '), 'kim loại');
    });

    it('dismiss then undo before a flush sends nothing; repeated X sends one state', async () => {
        const { buffer, calls } = harness();
        buffer.setTag('Kim loại', 'dismissed');
        buffer.setTag('Kim loại', 'none');
        await buffer.flush();
        assert.equal(calls.length, 0);
        for (let i = 0; i < 5; i += 1) {
            buffer.setTag('kim loại', 'dismissed');
        }
        await buffer.flush();
        assert.equal(calls.length, 1);
        assert.deepEqual(calls[0].payload.events, [{ type: 'tag', tag_label: 'kim loại', state: 'dismissed' }]);
        // already on the server: the same state again is not resent; a later restore is a retract
        buffer.setTag('Kim Loại', 'dismissed');
        await buffer.flush();
        assert.equal(calls.length, 1);
        buffer.setTag('kim loại', 'none');
        await buffer.flush();
        assert.deepEqual(calls[1].payload.events, [{ type: 'tag', tag_label: 'kim loại', state: 'none' }]);
    });

    it('add B then remove B before a flush creates no feedback pair; replace = neg + pos', async () => {
        const tag = { originKeys: ['khóa kéo', 'đầu khóa'] };
        const { buffer, calls } = harness();
        buffer.setPhrase('Khóa kéo', 'răng cưa', phraseFeedbackState(tag, 'răng cưa', true));
        buffer.setPhrase('Khóa kéo', 'răng cưa', phraseFeedbackState(tag, 'răng cưa', false));
        await buffer.flush();
        assert.equal(calls.length, 0);
        buffer.setPhrase('Khóa kéo', 'đầu khóa', phraseFeedbackState(tag, 'đầu khóa', false));
        buffer.setPhrase('Khóa kéo', 'đầu khóa kéo', phraseFeedbackState(tag, 'đầu khóa kéo', true));
        await buffer.flush();
        assert.deepEqual(calls[0].payload.events.map((e) => `${e.phrase}:${e.state}`), ['đầu khóa:neg', 'đầu khóa kéo:pos']);
        // removing a discovered phrase and adding it back = nothing learned
        buffer.setPhrase('Khóa kéo', 'khóa kéo', 'neg');
        buffer.setPhrase('Khóa kéo', 'khóa kéo', phraseFeedbackState(tag, 'khóa kéo', true));
        await buffer.flush();
        assert.equal(calls.length, 1);
    });

    it('retries a failed batch with the SAME batch id (server idempotency) and backs off', async () => {
        const { buffer, calls, timers } = harness({ responses: [{ ok: false, httpStatus: 503 }, { ok: false, httpStatus: 0 }] });
        buffer.setTag('kim loại', 'dismissed');
        await buffer.flush();
        await buffer.flush();
        await buffer.flush();
        assert.equal(calls.length, 3);
        assert.equal(new Set(calls.map((c) => c.payload.batch_id)).size, 1);
        assert.deepEqual(calls.map((c) => c.payload.attempt), [1, 2, 3]);
        assert.ok(timers.some((t) => t.ms >= 2000));
        assert.equal(buffer.stats().outbox, 0);
        assert.equal(buffer.stats().failures, 2);
    });

    it('a validation rejection is dropped, not retried forever', async () => {
        const { buffer, calls } = harness({ responses: [{ ok: false, httpStatus: 422 }] });
        buffer.setTag('kim loại', 'dismissed');
        await buffer.flush();
        await buffer.flush();
        assert.equal(calls.length, 1);
        assert.equal(buffer.stats().dropped, 1);
    });

    it('survives a panel unmount / reload through storage and resends the pending outbox', async () => {
        const storage = memoryStorage();
        const first = harness({ storage, responses: [{ ok: false, httpStatus: 0 }] });
        first.buffer.setTag('kim loại', 'dismissed');
        first.buffer.setPhrase('kim loại', 'đầu khóa', 'pos');
        await first.buffer.flush();
        first.buffer.destroy();
        const second = harness({ storage });
        await second.buffer.flush();
        assert.equal(second.calls[0].payload.batch_id, first.calls[0].payload.batch_id);
        assert.equal(second.calls[0].payload.attempt, 2);
        assert.equal(second.calls[0].payload.events.length, 2);
    });

    it('link removal waits for the next Save ACK and is dropped if the link came back', async () => {
        let linkBack = false;
        const { buffer, calls, ack } = harness({ linkCurrent: () => linkBack });
        buffer.linkRemoved({ anchor_text: 'vải oxford', href: 'https://s.test/a/', baseVersion: 5 });
        await buffer.flush();
        assert.equal(calls.length, 0); // no acknowledged save yet
        ack(6);
        await buffer.flush();
        assert.deepEqual(calls[0].payload.events, [{ type: 'link_removed', anchor_text: 'vải oxford', href: 'https://s.test/a/', document_version: 6 }]);
        buffer.linkRemoved({ anchor_text: 'vải canvas', href: 'https://s.test/c', baseVersion: 6 });
        linkBack = true; // undo restored the link before the save
        ack(7);
        await buffer.flush();
        assert.equal(calls.length, 1);
        buffer.linkRemoved({ anchor_text: 'vải canvas', href: 'https://s.test/c', baseVersion: 7 });
        buffer.cancelLinkRemoved({ anchor_text: 'Vải Canvas', href: 'https://s.test/c/' });
        assert.equal(buffer.pendingEvents().length, 0);
    });

    it('server memory seeds the baseline: no resend, restore becomes a retract', async () => {
        const { buffer, calls } = harness();
        buffer.setTag('kim loại', 'dismissed');
        buffer.seed({ dismissed_tags: [{ key: 'kim loại', label: 'kim loại' }], custom_tags: [], phrase_edits: [] });
        assert.equal(buffer.tagState('Kim loại'), 'dismissed');
        await buffer.flush();
        assert.equal(calls.length, 0);
        buffer.setTag('kim loại', 'none');
        assert.equal(buffer.tagState('kim loại'), 'none');
    });

    it('flushes immediately when the buffer reaches its size limit and caps a batch at 100 events', async () => {
        const { buffer, calls } = harness();
        for (let i = 0; i < 99; i += 1) {
            buffer.setPhrase('nhóm', `cụm ${i} x`, 'pos');
        }
        assert.equal(calls.length, 0);
        buffer.setPhrase('nhóm', 'cụm cuối x', 'pos');
        await new Promise((r) => setTimeout(r, 0));
        assert.equal(calls.length, 1);
        assert.equal(calls[0].payload.events.length, 100);
    });
});

describe('custom tags and article memory', () => {
    const discovery = {
        candidates: [
            { ref: 'c1', phrase: 'khóa kéo' }, { ref: 'c2', phrase: 'đầu khóa' }, { ref: 'c3', phrase: 'kim loại' }, { ref: 'c4', phrase: 'inox' },
        ],
        tags: [{ ref: 't1', label: 'Khóa kéo', member_refs: ['c1', 'c2'] }, { ref: 't2', label: 'kim loại', member_refs: ['c3', 'c4'] }],
    };

    it('custom tag: normalized label, no member from the label, reuse by key', () => {
        const tags = draftTagsFromDiscovery(discovery);
        const custom = createCustomDraftTag('  Chất  tẩy OXY ');
        assert.equal(custom.label, 'Chất tẩy OXY');
        assert.equal(custom.key, 'chất tẩy oxy');
        assert.deepEqual(custom.members, []);
        assert.equal(draftTagPayload(custom).custom, true);
        assert.equal(draftTagPayload(tags[0]).custom, undefined);
        assert.equal(findTagByLabel(tags, 'KHÓA  KÉO')?.ref, 't1');
        assert.equal(findTagByLabel(tags, 'khoa keo'), null); // diacritics are meaning
    });

    it('memory restores custom tags + phrase edits and returns hidden tag keys', () => {
        const { tags, dismissedKeys } = applyArticleMemory(draftTagsFromDiscovery(discovery), {
            dismissed_tags: [{ key: 'kim loại', label: 'kim loại' }],
            custom_tags: [{ key: 'chất tẩy oxy', label: 'Chất tẩy oxy', phrases: ['bột tẩy', 'Bột tẩy'] }],
            phrase_edits: [{ tag_key: 'khóa kéo', phrase: 'đầu khóa', state: 'neg' }, { tag_key: 'khóa kéo', phrase: 'răng cưa', state: 'pos' }],
        });
        assert.deepEqual(dismissedKeys, ['kim loại']);
        assert.equal(tags.length, 3); // nothing deleted: hidden tags stay in state
        assert.deepEqual(tags[0].members.map((m) => m.key), ['khóa kéo', 'răng cưa']);
        assert.deepEqual(tags[0].originKeys, ['khóa kéo', 'đầu khóa']);
        assert.deepEqual(tags[2].members.map((m) => m.phrase), ['bột tẩy']);
        assert.equal(tags[2].custom, true);
    });
});
