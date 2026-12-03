/**
 * Semantic Behavioral Learning V1 — client feedback buffer shared by the Link Assistant.
 *
 * The client only AGGREGATES behaviour; the server validates, scopes and scores it. The buffer keeps the
 * desired STATE per learning object (not a click log), so:
 * - dismiss then undo before a flush sends nothing; clicking X ten times sends one state;
 * - add B then remove B sends nothing; replace A by B = A "neg" + B "pos" (relative to the discovered group);
 * - a state equal to what the server already has (`sent`, seeded from the article memory) is dropped;
 * - a saved-link removal waits for the next acknowledged save (Save ACK) and is dropped if the link came back.
 *
 * Flush: debounce, widget switch / panel unmount, tab hidden / pagehide (keepalive). Never on the editor's hot
 * path, never blocking autosave. A batch keeps its id until the server answers, so retries are idempotent
 * server-side. Pending state survives a panel unmount (module registry) and a reload (sessionStorage).
 */

export const FEEDBACK_EVENT_TYPES = Object.freeze({ TAG: 'tag', PHRASE: 'phrase', LINK_REMOVED: 'link_removed' });

const MAX_EVENTS_PER_BATCH = 100;
const MAX_ATTEMPTS = 8;

/** Same identity as the server (SemanticTagLabelKey::of): NFC, single spaces, lowercase, diacritics kept. */
export function feedbackLabelKey(text) {
    return String(text ?? '').normalize('NFC').replace(/\s+/g, ' ').trim().toLowerCase();
}

function hrefKey(href) {
    return String(href ?? '').trim().replace(/\/+$/, '').toLowerCase();
}

function batchId() {
    const random = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;

    return `sfb-${random}`.slice(0, 64);
}

/**
 * @param {{
 *   articleId: number,
 *   send: (payload: { batch_id: string, attempt: number, events: any[] }, options: { keepalive: boolean }) => Promise<{ ok: boolean, httpStatus: number, data?: any }>,
 *   storage?: Storage|null,
 *   target?: EventTarget|null,
 *   isLinkCurrent?: (link: { anchor_text: string, href: string }) => boolean,
 *   debounceMs?: number,
 *   maxKeys?: number,
 *   setTimer?: (fn: () => void, ms: number) => any,
 *   clearTimer?: (id: any) => void,
 * }} options
 */
export function createSemanticFeedbackBuffer({
    articleId,
    send,
    storage,
    target,
    isLinkCurrent,
    debounceMs = 4000,
    maxKeys = 100,
    setTimer = (fn, ms) => setTimeout(fn, ms),
    clearTimer = (id) => clearTimeout(id),
}) {
    const store = storage === undefined ? (typeof sessionStorage !== 'undefined' ? sessionStorage : null) : storage;
    const events = target === undefined ? (typeof window !== 'undefined' ? window : null) : target;
    const storageKey = `seo-semantic-feedback-buffer:${Number(articleId) || 0}`;
    /** @type {Map<string, any>} key -> { key, event, state, needsAck?, baseVersion? } */
    const pending = new Map();
    /** @type {Map<string, string>} key -> state the server has */
    const sent = new Map();
    let outbox = null; // { batch_id, attempt, events, keys: [[key, state]] }
    let inFlight = false;
    let timer = null;
    let ackedVersion = 0;
    const stats = { batches: 0, failures: 0, dropped: 0 };

    const persist = () => {
        if (!store) {
            return;
        }
        try {
            if (pending.size === 0 && sent.size === 0 && !outbox) {
                store.removeItem(storageKey);
                return;
            }
            store.setItem(storageKey, JSON.stringify({ pending: [...pending.values()], sent: [...sent.entries()], outbox, ackedVersion }));
        } catch {
            // storage full / disabled: memory only
        }
    };

    try {
        const saved = store ? JSON.parse(store.getItem(storageKey) ?? 'null') : null;
        if (saved && typeof saved === 'object') {
            (Array.isArray(saved.pending) ? saved.pending : []).forEach((entry) => entry?.key && pending.set(entry.key, entry));
            (Array.isArray(saved.sent) ? saved.sent : []).forEach(([key, state]) => key && sent.set(key, state));
            outbox = saved.outbox && Array.isArray(saved.outbox.events) ? saved.outbox : null;
            ackedVersion = Number(saved.ackedVersion ?? 0) || 0;
        }
    } catch {
        // corrupt entry: start clean
    }

    const schedule = (ms = debounceMs) => {
        if (timer !== null) {
            clearTimer(timer);
        }
        timer = setTimer(() => {
            timer = null;
            void flush();
        }, ms);
    };

    /** Desired state relative to what the server has: equal => nothing to send. */
    const setState = (key, state, event, extra = {}) => {
        const baseline = sent.get(key) ?? 'none';
        if (state === baseline) {
            pending.delete(key);
        } else {
            pending.set(key, { key, state, event: { ...event, state }, ...extra });
        }
        persist();
        if (pending.size >= maxKeys) {
            void flush();
        } else {
            schedule();
        }
    };

    const eligible = (entry) => !entry.needsAck || ackedVersion > Number(entry.baseVersion ?? 0);

    async function flush({ keepalive = false } = {}) {
        if (inFlight) {
            return;
        }
        if (timer !== null) {
            clearTimer(timer);
            timer = null;
        }
        if (!outbox) {
            const batch = [];
            for (const entry of pending.values()) {
                if (batch.length >= MAX_EVENTS_PER_BATCH) {
                    break;
                }
                if (!eligible(entry)) {
                    continue;
                }
                if (entry.event.type === FEEDBACK_EVENT_TYPES.LINK_REMOVED) {
                    // Undo / re-insert brought the link back before the save: not a removal.
                    if (typeof isLinkCurrent === 'function' && isLinkCurrent({ anchor_text: entry.event.anchor_text, href: entry.event.href })) {
                        pending.delete(entry.key);
                        continue;
                    }
                    batch.push({ entry, event: { ...entry.event, document_version: ackedVersion } });
                    continue;
                }
                batch.push({ entry, event: entry.event });
            }
            if (batch.length === 0) {
                persist();
                return;
            }
            batch.forEach(({ entry }) => pending.delete(entry.key));
            outbox = {
                batch_id: batchId(),
                attempt: 0,
                events: batch.map(({ event }) => {
                    const { state, ...rest } = event;
                    return event.type === FEEDBACK_EVENT_TYPES.LINK_REMOVED ? rest : { ...rest, state };
                }),
                keys: batch.map(({ entry }) => [entry.key, entry.state]),
            };
        }
        outbox.attempt = Number(outbox.attempt ?? 0) + 1;
        persist();
        inFlight = true;
        let result;
        try {
            result = await send({ batch_id: outbox.batch_id, attempt: outbox.attempt, events: outbox.events }, { keepalive });
        } catch {
            result = { ok: false, httpStatus: 0 };
        }
        inFlight = false;
        const status = Number(result?.httpStatus ?? 0);
        if (result?.ok) {
            stats.batches += 1;
            for (const [key, state] of outbox.keys) {
                sent.set(key, state);
                const later = pending.get(key);
                if (later && later.state === state) {
                    pending.delete(key);
                }
            }
            outbox = null;
        } else if (status >= 400 && status < 500 && status !== 408 && status !== 429) {
            // Rejected (validation / permission): retrying cannot succeed.
            stats.dropped += outbox.events.length;
            outbox = null;
        } else {
            stats.failures += 1;
            if (outbox.attempt >= MAX_ATTEMPTS) {
                persist(); // keep it for the next page load; stop hammering now
                return;
            }
            persist();
            schedule(Math.min(60000, 1000 * 2 ** outbox.attempt));
            return;
        }
        persist();
        if ([...pending.values()].some(eligible)) {
            schedule(0);
        }
    }

    const onAck = (event) => {
        const version = Number(event?.detail?.version ?? 0);
        const eventArticle = Number(event?.detail?.articleId ?? 0);
        if (!Number.isFinite(version) || version <= ackedVersion || (eventArticle > 0 && eventArticle !== Number(articleId))) {
            return;
        }
        ackedVersion = version;
        persist();
        if ([...pending.values()].some((entry) => entry.needsAck)) {
            schedule(500);
        }
    };
    const onHidden = () => {
        if (typeof document === 'undefined' || document.visibilityState === 'hidden') {
            void flush({ keepalive: true });
        }
    };
    const onPageHide = () => void flush({ keepalive: true });
    events?.addEventListener?.('seo-article-document-version-acknowledged', onAck);
    events?.addEventListener?.('pagehide', onPageHide);
    if (typeof document !== 'undefined' && events === (typeof window !== 'undefined' ? window : null)) {
        document.addEventListener('visibilitychange', onHidden);
    }
    if (outbox || pending.size > 0) {
        schedule(1000); // left over from a previous page
    }

    return {
        /** Tag fits / does not fit this article: dismissed | custom | none (undo / restore). */
        setTag(label, state) {
            const key = feedbackLabelKey(label);
            if (key !== '') {
                setState(`t:${key}`, state, { type: FEEDBACK_EVENT_TYPES.TAG, tag_label: String(label).trim() });
            }
        },
        /** Phrase belongs / does not belong to the tag: pos | neg | none. */
        setPhrase(tagLabel, phrase, state) {
            const tagKey = feedbackLabelKey(tagLabel);
            const phraseKey = feedbackLabelKey(phrase);
            if (tagKey !== '' && phraseKey !== '') {
                setState(`p:${tagKey}|${phraseKey}`, state, {
                    type: FEEDBACK_EVENT_TYPES.PHRASE,
                    tag_label: String(tagLabel).trim(),
                    phrase: String(phrase).replace(/\s+/g, ' ').trim(),
                });
            }
        },
        /** A link was removed in the editor; sent only after the next acknowledged save. */
        linkRemoved({ anchor_text: anchorText, href, baseVersion }) {
            const key = `r:${feedbackLabelKey(anchorText)}|${hrefKey(href)}`;
            pending.set(key, {
                key,
                state: 'removed',
                needsAck: true,
                baseVersion: Number(baseVersion ?? 0) || 0,
                event: { type: FEEDBACK_EVENT_TYPES.LINK_REMOVED, anchor_text: String(anchorText ?? ''), href: String(href ?? '') },
            });
            persist();
        },
        /** The same link was inserted again before the removal was flushed. */
        cancelLinkRemoved({ anchor_text: anchorText, href }) {
            if (pending.delete(`r:${feedbackLabelKey(anchorText)}|${hrefKey(href)}`)) {
                persist();
            }
        },
        /** Server memory of this article = what the server already has (avoids resending, enables retracts). */
        seed(memory) {
            for (const tag of Array.isArray(memory?.dismissed_tags) ? memory.dismissed_tags : []) {
                sent.set(`t:${feedbackLabelKey(tag?.key ?? tag?.label)}`, 'dismissed');
            }
            for (const tag of Array.isArray(memory?.custom_tags) ? memory.custom_tags : []) {
                sent.set(`t:${feedbackLabelKey(tag?.key ?? tag?.label)}`, 'custom');
            }
            for (const edit of Array.isArray(memory?.phrase_edits) ? memory.phrase_edits : []) {
                if (edit?.state === 'pos' || edit?.state === 'neg') {
                    sent.set(`p:${feedbackLabelKey(edit.tag_key)}|${feedbackLabelKey(edit.phrase)}`, edit.state);
                }
            }
            for (const [key, entry] of [...pending.entries()]) {
                if ((sent.get(key) ?? 'none') === entry.state) {
                    pending.delete(key);
                }
            }
            persist();
        },
        /** Effective local state of a tag (pending wins over what the server has). */
        tagState(label) {
            const key = `t:${feedbackLabelKey(label)}`;
            return pending.get(key)?.state ?? sent.get(key) ?? 'none';
        },
        flush,
        pendingEvents() {
            return [...pending.values()].map((entry) => ({ ...entry.event }));
        },
        stats() {
            return { ...stats, pending: pending.size, outbox: outbox ? outbox.events.length : 0 };
        },
        destroy() {
            if (timer !== null) {
                clearTimer(timer);
                timer = null;
            }
            events?.removeEventListener?.('seo-article-document-version-acknowledged', onAck);
            events?.removeEventListener?.('pagehide', onPageHide);
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', onHidden);
            }
        },
    };
}
