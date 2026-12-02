/**
 * Task 2B — feedback is confirmed only after a server-acknowledged save; conflict/failed saves never confirm;
 * retry is confirm-only (idempotent server) and never re-inserts.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { createSemanticTagFeedback, FEEDBACK_STATE } from '../utils/semanticTagFeedback.js';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

function setup(responses = []) {
    const target = new EventTarget();
    const calls = [];
    let version = 7;
    const feedback = createSemanticTagFeedback({
        articleId: 42,
        target,
        storage: null,
        getConfirmedVersion: () => version,
        confirm: async (payload) => {
            calls.push(payload);
            return responses.shift() ?? { ok: true, httpStatus: 200, error: null, data: { tag_id: 1 } };
        },
    });
    const ack = (v, articleId = 42) => {
        version = v;
        target.dispatchEvent(new CustomEvent('seo-article-document-version-acknowledged', { detail: { version: v, articleId } }));
    };
    const entry = {
        baseVersion: 7,
        link: { href: 'https://s.test/vali', anchor_text: 'vali kéo', target_article_id: 9 },
        tag: { label: 'vali', phrases: [{ phrase: 'vali kéo' }, { phrase: 'vali nhựa' }] },
    };

    return { target, calls, feedback, ack, entry };
}

describe('semanticTagFeedback', () => {
    it('does not confirm before a newer server ack; confirms once with that version', async () => {
        const { calls, feedback, ack, entry } = setup();
        const id = feedback.enqueue(entry);
        ack(7); // same version (e.g. noop ack) -> no confirm
        await tick();
        assert.equal(calls.length, 0);
        ack(8);
        await tick();
        assert.equal(calls.length, 1);
        assert.equal(calls[0].document_version, 8);
        assert.deepEqual(calls[0].tag.phrases.map((p) => p.phrase), ['vali kéo', 'vali nhựa']);
        assert.equal(feedback.list().find((i) => i.id === id).state, FEEDBACK_STATE.CONFIRMED);
        ack(9);
        await tick();
        assert.equal(calls.length, 1, 'confirmed items are not re-sent');
    });

    it('save conflict / failure never confirms', async () => {
        const { target, calls, feedback, ack, entry } = setup();
        const a = feedback.enqueue(entry);
        target.dispatchEvent(new CustomEvent('article-editor-save-finished', { detail: { conflict: true } }));
        ack(8);
        await tick();
        assert.equal(calls.length, 0);
        assert.equal(feedback.list().find((i) => i.id === a).state, FEEDBACK_STATE.SAVE_CONFLICT);

        const b = feedback.enqueue({ ...entry, baseVersion: 8 });
        target.dispatchEvent(new CustomEvent('article-editor-save-finished', { detail: { failed: true } }));
        ack(9);
        await tick();
        assert.equal(calls.length, 0);
        assert.equal(feedback.list().find((i) => i.id === b).state, FEEDBACK_STATE.SAVE_FAILED);
    });

    it('link_not_persisted waits for the next ack; other errors are retryable without re-insert', async () => {
        const { calls, feedback, ack, entry } = setup([
            { ok: false, httpStatus: 422, error: 'link_not_persisted', data: null },
            { ok: false, httpStatus: 500, error: 'confirm_failed', data: null },
            { ok: true, httpStatus: 200, error: null, data: { tag_id: 3 } },
        ]);
        const id = feedback.enqueue(entry);
        ack(8);
        await tick();
        assert.equal(feedback.list()[0].state, FEEDBACK_STATE.WAITING_SAVE);
        ack(9);
        await tick();
        assert.equal(feedback.list()[0].state, FEEDBACK_STATE.CONFIRM_FAILED);
        feedback.retry(id);
        await tick();
        assert.equal(calls.length, 3);
        assert.equal(calls[2].document_version, 9);
        assert.equal(feedback.list()[0].state, FEEDBACK_STATE.CONFIRMED);
        // same link payload every time: retry is confirm-only (server membership upsert is idempotent)
        assert.deepEqual(calls.map((c) => c.link.anchor_text), ['vali kéo', 'vali kéo', 'vali kéo']);
    });

    it('ignores acks of another article', async () => {
        const { calls, feedback, ack, entry } = setup();
        feedback.enqueue(entry);
        ack(8, 99);
        await tick();
        assert.equal(calls.length, 0);
    });
});
