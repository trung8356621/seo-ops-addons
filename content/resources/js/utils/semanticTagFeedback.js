/**
 * Task 2B — Vocabulary feedback after an Internal Link insert.
 *
 * Contract:
 * - confirm is sent only after the server acknowledged a save whose document_version is newer than the version
 *   current at insert time (`seo-article-document-version-acknowledged`, emitted by acknowledgeDocumentVersion);
 *   a local saveDraft never triggers it;
 * - save conflict / save failure => no confirm (the conflict guard stays in charge; nothing is overwritten);
 * - the link already in the article is never rolled back; a failed confirm is retried (server is idempotent)
 *   and a retry never inserts the link again;
 * - pending items survive a panel remount (sessionStorage, per article).
 */

export const FEEDBACK_STATE = Object.freeze({
    WAITING_SAVE: 'waiting_save',
    CONFIRMING: 'confirming',
    CONFIRMED: 'confirmed',
    SAVE_CONFLICT: 'save_conflict',
    SAVE_FAILED: 'save_failed',
    CONFIRM_FAILED: 'confirm_failed',
});

/** Errors where the next acknowledged save may still carry the link (autosave raced the insert). */
const WAIT_NEXT_ACK = new Set(['link_not_persisted', 'document_version_behind']);
const MAX_ACK_ATTEMPTS = 3;

/**
 * @param {{
 *   articleId: number,
 *   confirm: (payload: Record<string, unknown>) => Promise<{ ok: boolean, httpStatus: number, error: string|null, data: any }>,
 *   getConfirmedVersion: () => number|null,
 *   target?: EventTarget,
 *   storage?: Storage|null,
 * }} options
 */
export function createSemanticTagFeedback({ articleId, confirm, getConfirmedVersion, target, storage }) {
    const events = target ?? (typeof window !== 'undefined' ? window : null);
    const store = storage === undefined ? (typeof sessionStorage !== 'undefined' ? sessionStorage : null) : storage;
    const storageKey = `seo-semantic-tag-feedback:${Number(articleId) || 0}`;
    /** @type {Map<string, any>} */
    const items = new Map();
    const listeners = new Set();

    const persist = () => {
        if (!store) {
            return;
        }
        try {
            const open = [...items.values()].filter((item) => item.state !== FEEDBACK_STATE.CONFIRMED);
            if (open.length === 0) {
                store.removeItem(storageKey);
            } else {
                store.setItem(storageKey, JSON.stringify(open.map((item) => ({ ...item, state: item.state === FEEDBACK_STATE.CONFIRMING ? FEEDBACK_STATE.CONFIRM_FAILED : item.state }))));
            }
        } catch {
            // storage full / disabled: in-memory only
        }
    };

    const emit = () => {
        persist();
        const snapshot = [...items.values()].map((item) => ({ ...item }));
        listeners.forEach((listener) => listener(snapshot));
    };

    const update = (id, patch) => {
        const current = items.get(id);
        if (current) {
            items.set(id, { ...current, ...patch });
            emit();
        }
    };

    const send = async (id, version) => {
        const item = items.get(id);
        if (!item || item.state === FEEDBACK_STATE.CONFIRMING || item.state === FEEDBACK_STATE.CONFIRMED) {
            return;
        }
        update(id, { state: FEEDBACK_STATE.CONFIRMING, ackAttempts: (item.ackAttempts ?? 0) + 1 });
        const result = await confirm({
            document_version: version,
            link: item.link,
            tag: item.tag,
        });
        const latest = items.get(id);
        if (!latest) {
            return;
        }
        if (result.ok) {
            update(id, { state: FEEDBACK_STATE.CONFIRMED, error: null, result: result.data ?? null, confirmedVersion: version });
            return;
        }
        if (WAIT_NEXT_ACK.has(String(result.error)) && (latest.ackAttempts ?? 0) < MAX_ACK_ATTEMPTS) {
            update(id, { state: FEEDBACK_STATE.WAITING_SAVE, baseVersion: version, error: result.error });
            return;
        }
        update(id, { state: FEEDBACK_STATE.CONFIRM_FAILED, error: result.error ?? 'confirm_failed' });
    };

    const onAck = (event) => {
        const version = Number(event?.detail?.version ?? 0);
        const eventArticle = Number(event?.detail?.articleId ?? 0);
        if (!Number.isFinite(version) || version < 1 || (eventArticle > 0 && eventArticle !== Number(articleId))) {
            return;
        }
        for (const item of items.values()) {
            if (item.state === FEEDBACK_STATE.WAITING_SAVE && version > Number(item.baseVersion ?? 0)) {
                void send(item.id, version);
            }
        }
    };

    const failWaiting = (state) => {
        let changed = false;
        for (const item of items.values()) {
            if (item.state === FEEDBACK_STATE.WAITING_SAVE) {
                items.set(item.id, { ...item, state, error: state });
                changed = true;
            }
        }
        if (changed) {
            emit();
        }
    };

    const onSaveFinished = (event) => {
        if (event?.detail?.conflict) {
            failWaiting(FEEDBACK_STATE.SAVE_CONFLICT);
        } else if (event?.detail?.failed) {
            failWaiting(FEEDBACK_STATE.SAVE_FAILED);
        }
    };

    const onSaveStatus = (event) => {
        const status = String(event?.detail?.status ?? '');
        if (status === 'conflict') {
            failWaiting(FEEDBACK_STATE.SAVE_CONFLICT);
        }
    };

    events?.addEventListener('seo-article-document-version-acknowledged', onAck);
    events?.addEventListener('article-editor-save-finished', onSaveFinished);
    events?.addEventListener('article-editor:save-status', onSaveStatus);

    if (store) {
        try {
            const restored = JSON.parse(store.getItem(storageKey) ?? '[]');
            if (Array.isArray(restored)) {
                restored.forEach((item) => item?.id && items.set(item.id, item));
            }
        } catch {
            // ignore corrupt entry
        }
    }

    return {
        /**
         * Register feedback for a link that was just inserted (before its save is acknowledged).
         *
         * @param {{ link: Record<string, unknown>, tag: Record<string, unknown>, baseVersion: number|null, label?: string }} entry
         * @returns {string} feedback id
         */
        enqueue(entry) {
            const id = `fb-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`;
            items.set(id, {
                id,
                state: FEEDBACK_STATE.WAITING_SAVE,
                baseVersion: Number(entry.baseVersion ?? 0) || 0,
                link: entry.link,
                tag: entry.tag,
                label: String(entry.label ?? entry.link?.anchor_text ?? ''),
                ackAttempts: 0,
                error: null,
                createdAt: Date.now(),
            });
            emit();

            return id;
        },
        /**
         * Retry feedback only (never re-inserts the link). Uses the current acknowledged version when it is newer
         * than the insert-time version; otherwise waits for the next acknowledged save.
         *
         * @param {string} id
         */
        retry(id) {
            const item = items.get(id);
            if (!item || item.state === FEEDBACK_STATE.CONFIRMED || item.state === FEEDBACK_STATE.CONFIRMING) {
                return;
            }
            const current = Number(getConfirmedVersion?.() ?? 0) || 0;
            items.set(id, { ...item, ackAttempts: 0 });
            if (current > Number(item.baseVersion ?? 0) && item.state !== FEEDBACK_STATE.SAVE_CONFLICT && item.state !== FEEDBACK_STATE.SAVE_FAILED) {
                void send(id, current);
                return;
            }
            update(id, { state: FEEDBACK_STATE.WAITING_SAVE, error: null });
        },
        dismiss(id) {
            if (items.delete(id)) {
                emit();
            }
        },
        list() {
            return [...items.values()].map((item) => ({ ...item }));
        },
        subscribe(listener) {
            listeners.add(listener);
            listener([...items.values()].map((item) => ({ ...item })));

            return () => listeners.delete(listener);
        },
        destroy() {
            events?.removeEventListener('seo-article-document-version-acknowledged', onAck);
            events?.removeEventListener('article-editor-save-finished', onSaveFinished);
            events?.removeEventListener('article-editor:save-status', onSaveStatus);
            listeners.clear();
        },
    };
}
