/**
 * Central document version conflict recovery for Article Editor.
 *
 * Recoverable: local content hash === server actual content hash → rebase
 * version tokens and allow one silent retry (no toast).
 *
 * Unrecoverable: divergent content or missing proof → BLOCKED overlay,
 * preserve local recovery draft, stop mutations.
 */

import {
    clearDraft,
    draftHasLocalChanges,
    hashContent,
    loadDraft,
    writeConflictSnapshot,
} from './articleEditorStorage';
import { isArticleAutosaveLocked } from './articleAutosaveLock';
import {
    acknowledgeDocumentVersion,
    getBoundDocumentArticleId,
    getConfirmedDocumentVersion,
    logEditorDocumentRevision,
} from './editorDocumentRevision';

export const DOCUMENT_CONFLICT_STATE = Object.freeze({
    IDLE: 'idle',
    RECOVERING: 'recovering',
    BLOCKED: 'blocked',
});

export const DOCUMENT_CONFLICT_EVENT = 'seo-article-document-conflict-state';

/** @type {string} */
let conflictState = DOCUMENT_CONFLICT_STATE.IDLE;
/** @type {Record<string, unknown>} */
let blockedDetail = {};
/** Unsaved work of this tab when it was blocked. The stored draft is shared by all tabs of the browser. */
let blockedDraft = null;
/** @type {Promise<{ recovered: boolean, blocked: boolean }>|null} */
let inFlightRecovery = null;
let silentRetryUsed = false;

export const BOOTSTRAP_DIVERGENT_DRAFT_REASON = 'bootstrap_divergent_draft';
export const BOOTSTRAP_RECOVERY_ACTION_EVENT = 'seo-article-bootstrap-recovery-action';
/** Live: another device / system saved a newer version while this tab has unsaved changes. */
export const SERVER_ADVANCED_LOCAL_DIRTY_REASON = 'server_advanced_local_dirty';
/** Fired by observeServerDocumentVersion when the server is ahead of the confirmed revision. */
export const SERVER_VERSION_ADVANCED_EVENT = 'seo-article-server-version-advanced';

/**
 * @returns {string}
 */
export function getDocumentConflictState() {
    return conflictState;
}

/**
 * @returns {boolean}
 */
export function isDocumentConflictBlocked() {
    return conflictState === DOCUMENT_CONFLICT_STATE.BLOCKED;
}

/**
 * @returns {boolean}
 */
export function isDocumentConflictBusy() {
    return conflictState === DOCUMENT_CONFLICT_STATE.RECOVERING
        || conflictState === DOCUMENT_CONFLICT_STATE.BLOCKED;
}

/**
 * @param {string} next
 * @param {Record<string, unknown>} [detail]
 */
function setConflictState(next, detail = {}) {
    conflictState = next;
    if (next === DOCUMENT_CONFLICT_STATE.BLOCKED) {
        blockedDetail = { ...detail };
    } else if (next === DOCUMENT_CONFLICT_STATE.IDLE) {
        blockedDetail = {};
        blockedDraft = null;
    }
    if (typeof window !== 'undefined') {
        // Only BLOCKED freezes the editor. RECOVERING must stay silent/writable for retry.
        window.__SEO_EDITOR_DOCUMENT_CONFLICT__ = next === DOCUMENT_CONFLICT_STATE.BLOCKED;
        window.__SEO_EDITOR_DOCUMENT_CONFLICT_STATE__ = next;
        window.__SEO_EDITOR_DOCUMENT_CONFLICT_DETAIL__ = { ...blockedDetail };
        window.dispatchEvent(new CustomEvent(DOCUMENT_CONFLICT_EVENT, {
            detail: { state: next, ...detail },
        }));
    }
}

/**
 * @returns {Record<string, unknown>}
 */
export function getDocumentConflictBlockedDetail() {
    return { ...blockedDetail };
}

/**
 * Normalize 409 payloads — server historically flattens context; newer nests under conflict.
 *
 * @param {Record<string, unknown>|null|undefined} data
 * @returns {{
 *   actualVersion: number,
 *   expectedVersion: number,
 *   actualContentHash: string,
 *   expectedContentHash: string,
 * }}
 */
export function extractDocumentConflictMeta(data) {
    const nested = data && typeof data.conflict === 'object' && data.conflict !== null
        ? data.conflict
        : null;

    const actualVersion = Number(
        nested?.actual_document_version
        ?? data?.actual_document_version
        ?? data?.document_version
        ?? 0,
    ) || 0;

    const expectedVersion = Number(
        nested?.expected_document_version
        ?? data?.expected_document_version
        ?? 0,
    ) || 0;

    const actualContentHash = String(
        nested?.actual_content_hash
        ?? data?.actual_content_hash
        ?? data?.content_hash
        ?? '',
    ).trim();

    const expectedContentHash = String(
        nested?.expected_content_hash
        ?? data?.expected_content_hash
        ?? '',
    ).trim();

    return {
        actualVersion,
        expectedVersion,
        actualContentHash,
        expectedContentHash,
    };
}

/**
 * @param {{
 *   localHtmlHash: string,
 *   baseContentHash: string,
 *   actualContentHash: string,
 *   actualVersion: number,
 *   confirmedVersion: number,
 * }} input
 * @returns {{ action: 'rebase_retry'|'rebase_ack_only'|'block'|'needs_refresh', reason: string }}
 */
export function classifyDocumentConflictRecovery(input) {
    const localHtmlHash = String(input.localHtmlHash || '').trim();
    const baseContentHash = String(input.baseContentHash || '').trim();
    const actualContentHash = String(input.actualContentHash || '').trim();
    const actualVersion = Number(input.actualVersion) || 0;
    const confirmedVersion = Number(input.confirmedVersion) || 0;

    // Local body already matches server body — version skew only (lost ACK / side bump).
    if (actualContentHash !== '' && localHtmlHash !== '' && localHtmlHash === actualContentHash) {
        return { action: 'rebase_retry', reason: 'content_identical' };
    }

    // Server body unchanged since our last ACK — TipTap export hash may differ from PHP
    // body hash; version alone is stale. Safe to adopt version and retry local write.
    if (
        actualContentHash !== ''
        && baseContentHash !== ''
        && baseContentHash === actualContentHash
    ) {
        return { action: 'rebase_retry', reason: 'base_matches_server' };
    }

    if (actualVersion < 1) {
        return { action: 'needs_refresh', reason: 'missing_server_version' };
    }

    if (actualContentHash === '') {
        return { action: 'needs_refresh', reason: 'missing_server_content_hash' };
    }

    // No local dirty vs last ACK, but server body advanced — do NOT overwrite with stale body.
    // Adopt authoritative tokens only (save body is a noop relative to local intent).
    if (
        baseContentHash !== ''
        && localHtmlHash === baseContentHash
        && localHtmlHash !== actualContentHash
    ) {
        return { action: 'rebase_ack_only', reason: 'server_advanced_clean_local' };
    }

    // First-save / WP-hydrate lag: client still on bind revision, server already advanced.
    // Prefer one silent rebase+retry over BLOCK (avoids washed-out conflict overlay).
    if (
        actualVersion > 0
        && confirmedVersion > 0
        && actualVersion > confirmedVersion
        && baseContentHash === ''
        && actualContentHash !== ''
    ) {
        return { action: 'rebase_retry', reason: 'version_lag_no_base' };
    }

    // Divergent: local dirty and differs from server, and base also drifted.
    if (
        localHtmlHash !== ''
        && localHtmlHash !== actualContentHash
        && (baseContentHash === '' || localHtmlHash !== baseContentHash)
    ) {
        if (baseContentHash === '') {
            return { action: 'needs_refresh', reason: 'missing_base_hash' };
        }

        return { action: 'block', reason: 'divergent_edits' };
    }

    if (confirmedVersion > 0 && actualVersion <= confirmedVersion) {
        return { action: 'needs_refresh', reason: 'stale_or_equal_server_version' };
    }

    return { action: 'needs_refresh', reason: 'unclassified' };
}

/**
 * Apply server version + hash without writing body (rebase base only).
 *
 * @param {{ actualVersion: number, actualContentHash: string }} meta
 * @param {{ source?: string, requestId?: string|null }} [options]
 */
export function rebaseDocumentConflictTokens(meta, options = {}) {
    const version = Number(meta.actualVersion) || 0;
    if (version > 0) {
        acknowledgeDocumentVersion(version, {
            source: options.source ?? 'conflict_rebase',
            requestId: options.requestId ?? null,
        });
        if (typeof window !== 'undefined') {
            window.__seoEditorSessionClient?.setDocumentVersion?.(version, {
                source: options.source ?? 'conflict_rebase',
                requestId: options.requestId ?? null,
            });
            window.__SEO_EDITOR_DOCUMENT_VERSION__ = version;
        }
    }

    const hash = String(meta.actualContentHash || '').trim();
    if (hash !== '' && typeof window !== 'undefined') {
        const tokens = window.__SEO_EDITOR_CONFLICT__ && typeof window.__SEO_EDITOR_CONFLICT__ === 'object'
            ? window.__SEO_EDITOR_CONFLICT__
            : {};
        window.__SEO_EDITOR_CONFLICT__ = {
            ...tokens,
            expected_content_hash: hash,
        };
    }
}

/**
 * Enter BLOCKED: preserve draft (caller), freeze mutations, show overlay.
 *
 * @param {Record<string, unknown>} [detail]
 */
export function enterDocumentConflictBlocked(detail = {}) {
    // Callers write the draft just before this, in the same turn: it is still this tab's own.
    const scope = typeof window !== 'undefined' ? editorDraftScope() : { articleId: 0 };
    const draft = scope.articleId > 0
        ? loadDraft(scope.articleId, scope.connectionHash, { siteId: scope.siteId, userId: scope.userId })
        : null;
    blockedDraft = draft?.synced === true ? null : draft;
    setConflictState(DOCUMENT_CONFLICT_STATE.BLOCKED, detail);
    logEditorDocumentRevision('document_conflict_blocked', detail);
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('article-editor-save-finished', {
            detail: { conflict: true, blocked: true },
        }));
    }
}

/**
 * Clear recovering/blocked after successful silent rebase (+ optional retry).
 */
export function clearDocumentConflictRecovery() {
    silentRetryUsed = false;
    inFlightRecovery = null;
    setConflictState(DOCUMENT_CONFLICT_STATE.IDLE, { cleared: true });
}

/**
 * One controlled refresh of server version/hash before BLOCK (lease renew / acquire article).
 *
 * @returns {Promise<{ actualVersion: number, actualContentHash: string }|null>}
 */
export async function refreshServerDocumentAuthority() {
    if (typeof window === 'undefined') {
        return null;
    }
    const client = window.__seoEditorSessionClient;
    if (!client || typeof client.refreshDocumentAuthority !== 'function') {
        return null;
    }
    try {
        const snap = await client.refreshDocumentAuthority();
        if (!snap || typeof snap !== 'object') {
            return null;
        }
        return {
            actualVersion: Number(snap.document_version ?? snap.actualVersion ?? 0) || 0,
            actualContentHash: String(snap.content_hash ?? snap.actualContentHash ?? '').trim(),
        };
    } catch {
        return null;
    }
}

/**
 * @param {{
 *   error: Error & { data?: Record<string, unknown>, conflict?: boolean, code?: string },
 *   getExportHtml?: () => string,
 *   persistLocalRecovery?: () => void,
 *   setSaveStatus?: (status: string) => void,
 *   retrySave?: () => Promise<unknown>,
 *   requestId?: string|null,
 * }} options
 * @returns {Promise<{ recovered: boolean, blocked: boolean, reason?: string, result?: unknown }>}
 */
export async function recoverFromDocumentVersionConflict(options = {}) {
    if (conflictState === DOCUMENT_CONFLICT_STATE.BLOCKED) {
        options.persistLocalRecovery?.();
        return { recovered: false, blocked: true, reason: 'already_blocked' };
    }

    if (inFlightRecovery) {
        return inFlightRecovery;
    }

    inFlightRecovery = (async () => {
        let settled = false;
        setConflictState(DOCUMENT_CONFLICT_STATE.RECOVERING);
        options.persistLocalRecovery?.();
        // Keep UI on "saving" — never flash conflict until BLOCK is proven.
        options.setSaveStatus?.('saving');

        try {
            const data = options.error?.data && typeof options.error.data === 'object'
                ? options.error.data
                : {};
            let meta = extractDocumentConflictMeta(data);
            const localHtml = typeof options.getExportHtml === 'function'
                ? String(options.getExportHtml() ?? '')
                : String(typeof window !== 'undefined' ? (window.__SEO_EDITOR_LAST_SAVE_HTML__ ?? '') : '');
            const localHtmlHash = hashContent(localHtml);
            let baseContentHash = String(
                (typeof window !== 'undefined'
                    ? (window.__SEO_EDITOR_CONFLICT__?.expected_content_hash ?? '')
                    : '')
                || meta.expectedContentHash
                || '',
            ).trim();
            const confirmedVersion = getConfirmedDocumentVersion() || 0;

            const classify = (currentMeta, currentBase) => classifyDocumentConflictRecovery({
                localHtmlHash,
                baseContentHash: currentBase,
                actualContentHash: currentMeta.actualContentHash,
                actualVersion: currentMeta.actualVersion,
                confirmedVersion,
            });

            let decision = classify(meta, baseContentHash);

            logEditorDocumentRevision('document_conflict_classified', {
                reason: decision.reason,
                action: decision.action,
                base_revision: confirmedVersion,
                server_revision: meta.actualVersion || null,
                local_hash: localHtmlHash.slice(0, 12) || null,
                server_hash: meta.actualContentHash.slice(0, 12) || null,
                request_id: options.requestId ?? null,
            });

            if (decision.action === 'needs_refresh') {
                const refreshed = await refreshServerDocumentAuthority();
                if (refreshed && (refreshed.actualVersion > 0 || refreshed.actualContentHash !== '')) {
                    meta = {
                        ...meta,
                        actualVersion: refreshed.actualVersion || meta.actualVersion,
                        actualContentHash: refreshed.actualContentHash || meta.actualContentHash,
                    };
                    decision = classify(meta, baseContentHash);
                    logEditorDocumentRevision('document_conflict_reclassified_after_refresh', {
                        reason: decision.reason,
                        action: decision.action,
                        server_revision: meta.actualVersion || null,
                        server_hash: meta.actualContentHash.slice(0, 12) || null,
                    });
                }
                if (decision.action === 'needs_refresh') {
                    decision = { action: 'block', reason: decision.reason };
                }
            }

            if (decision.action === 'rebase_ack_only') {
                // Local body == last ACK base, server advanced. Adopting the new version while the
                // editor still shows the OLD body would let the next edit overwrite the newer server
                // content. Receive the server body instead (local proven clean -> nothing is lost).
                settled = true;
                clearDocumentConflictRecovery();
                options.setSaveStatus?.('saved');
                scheduleServerContentReload(decision.reason, { provenClean: true });
                return {
                    recovered: true,
                    blocked: false,
                    reason: decision.reason,
                    result: {
                        success: true,
                        noop: true,
                        reconciled: true,
                        document_version: meta.actualVersion || null,
                        content_hash: meta.actualContentHash || null,
                    },
                };
            }

            if (decision.action === 'rebase_retry') {
                rebaseDocumentConflictTokens(meta, {
                    source: 'conflict_rebase',
                    requestId: options.requestId ?? null,
                });

                if (!silentRetryUsed && typeof options.retrySave === 'function') {
                    silentRetryUsed = true;
                    try {
                        const result = await options.retrySave();
                        settled = true;
                        clearDocumentConflictRecovery();
                        options.setSaveStatus?.('saved');
                        return {
                            recovered: true,
                            blocked: false,
                            reason: decision.reason,
                            result,
                        };
                    } catch (retryError) {
                        const retryCode = String(
                            retryError?.code
                            ?? retryError?.sessionError?.code
                            ?? '',
                        );
                        const stillConflict = Boolean(retryError?.conflict)
                            || retryCode.includes('conflict')
                            || retryCode.includes('revision');
                        if (stillConflict) {
                            const refreshed = await refreshServerDocumentAuthority();
                            if (refreshed?.actualContentHash || refreshed?.actualVersion) {
                                const retryMeta = {
                                    actualVersion: refreshed.actualVersion || meta.actualVersion,
                                    actualContentHash: refreshed.actualContentHash || meta.actualContentHash,
                                    expectedVersion: meta.expectedVersion,
                                    expectedContentHash: meta.expectedContentHash,
                                };
                                const redecision = classify(retryMeta, baseContentHash);
                                if (redecision.action === 'rebase_retry') {
                                    rebaseDocumentConflictTokens(retryMeta, {
                                        source: 'conflict_rebase_after_retry',
                                        requestId: options.requestId ?? null,
                                    });
                                    try {
                                        const result = await options.retrySave();
                                        settled = true;
                                        clearDocumentConflictRecovery();
                                        options.setSaveStatus?.('saved');
                                        return {
                                            recovered: true,
                                            blocked: false,
                                            reason: 'retry_after_refresh',
                                            result,
                                        };
                                    } catch {
                                        // fall through to block
                                    }
                                }
                                if (redecision.action === 'rebase_ack_only') {
                                    settled = true;
                                    clearDocumentConflictRecovery();
                                    options.setSaveStatus?.('saved');
                                    scheduleServerContentReload('ack_only_after_refresh', { provenClean: true });
                                    return {
                                        recovered: true,
                                        blocked: false,
                                        reason: 'ack_only_after_refresh',
                                        result: {
                                            success: true,
                                            noop: true,
                                            reconciled: true,
                                            document_version: retryMeta.actualVersion || null,
                                            content_hash: retryMeta.actualContentHash || null,
                                        },
                                    };
                                }
                            }
                            options.persistLocalRecovery?.();
                            settled = true;
                            enterDocumentConflictBlocked({
                                reason: 'retry_still_conflict',
                                prior_reason: decision.reason,
                            });
                            options.setSaveStatus?.('conflict');
                            return { recovered: false, blocked: true, reason: 'retry_still_conflict' };
                        }
                        settled = true;
                        clearDocumentConflictRecovery();
                        options.setSaveStatus?.('failed');
                        throw retryError;
                    }
                }

                settled = true;
                clearDocumentConflictRecovery();
                options.setSaveStatus?.('pending');
                return { recovered: true, blocked: false, reason: decision.reason };
            }

            options.persistLocalRecovery?.();
            settled = true;
            enterDocumentConflictBlocked({ reason: decision.reason });
            options.setSaveStatus?.('conflict');
            return { recovered: false, blocked: true, reason: decision.reason };
        } catch (error) {
            if (!settled && conflictState === DOCUMENT_CONFLICT_STATE.RECOVERING) {
                clearDocumentConflictRecovery();
                options.setSaveStatus?.('failed');
            }
            throw error;
        }
    })().finally(() => {
        inFlightRecovery = null;
        // Never leave RECOVERING stuck (rejected promise / unexpected exit).
        if (conflictState === DOCUMENT_CONFLICT_STATE.RECOVERING) {
            clearDocumentConflictRecovery();
        }
    });

    return inFlightRecovery;
}

/**
 * Safe reload after BLOCKED — draft already persisted by recovery path.
 */
export function reloadArticleAfterDocumentConflict() {
    if (typeof window === 'undefined') {
        return;
    }
    try {
        window.__seoFlushArticleRecoveryDraft?.();
    } catch {
        // ignore
    }
    window.location.reload();
}

function editorDraftScope() {
    return {
        articleId: getBoundDocumentArticleId() || Number(window.__SEO_ARTICLE_ID__ ?? 0) || 0,
        connectionHash: typeof window.__SEO_EDITOR_CONNECTION_HASH__ === 'string'
            ? window.__SEO_EDITOR_CONNECTION_HASH__
            : (typeof window.__SEO_CONNECTION_HASH__ === 'string' ? window.__SEO_CONNECTION_HASH__ : ''),
        siteId: Number(window.__SEO_ARTICLE_SITE_ID__ ?? 0) || 0,
        userId: Number(window.__SEO_EDITOR_CURRENT_USER_ID__ ?? 0) || 0,
    };
}

let serverReloadScheduled = false;

/**
 * Receive the newer server body (only when local has no unsaved delta). Bootstrap then takes the
 * server version; a proven-clean draft is cleared first so it can never be "restored" over it.
 *
 * @param {string} reason
 * @param {{ provenClean?: boolean }} [options]
 */
export function scheduleServerContentReload(reason, options = {}) {
    if (typeof window === 'undefined' || serverReloadScheduled) {
        return;
    }
    serverReloadScheduled = true;
    logEditorDocumentRevision('remote_change_auto_reload', { reason });
    window.setTimeout(() => {
        if (options.provenClean === true) {
            const scope = editorDraftScope();
            if (scope.articleId > 0) {
                clearDraft(scope.articleId, scope.connectionHash, { siteId: scope.siteId, userId: scope.userId });
            }
        }
        window.__seoMarkIntentionalEditorClose?.();
        window.location.reload();
    }, 0);
}

let remoteCheckTimer = null;

/**
 * Server document is ahead of this tab (another device / tab / system writer saved).
 * - No real local change -> reload and take the server version (no conflict UI).
 * - Real unsaved local change -> keep the draft and block with "compare and choose".
 *
 * @param {{ incoming?: number, source?: string }} [detail]
 * @param {number} [delayMs]
 */
export function scheduleRemoteChangeCheck(detail = {}, delayMs = 1200) {
    if (typeof window === 'undefined') {
        return;
    }
    if (remoteCheckTimer) {
        window.clearTimeout(remoteCheckTimer);
    }
    remoteCheckTimer = window.setTimeout(() => {
        remoteCheckTimer = null;
        void evaluateRemoteChange(detail, 0);
    }, Math.max(0, Number(delayMs) || 0));
}

async function evaluateRemoteChange(detail, attempt) {
    if (typeof window === 'undefined' || window.__SEO_EDITOR_EXITING__ || serverReloadScheduled) {
        return;
    }
    if (conflictState !== DOCUMENT_CONFLICT_STATE.IDLE) {
        return;
    }
    // Session not writable yet (lease being re-acquired), own save in flight or editor mutation:
    // check again shortly — the ACK / re-acquire may still explain or confirm the newer version.
    if (window.__SEO_EDITOR_READ_ONLY__ || window.__seoEditorSaveInFlight || isArticleAutosaveLocked()) {
        if (attempt < 5) {
            window.setTimeout(() => { void evaluateRemoteChange(detail, attempt + 1); }, 1500);
        }
        return;
    }

    const refreshed = await refreshServerDocumentAuthority();
    if (!refreshed && attempt < 5) {
        // Lease renew failed (expired lease being re-acquired): retry after the session recovers.
        window.setTimeout(() => { void evaluateRemoteChange(detail, attempt + 1); }, 1500);
        return;
    }
    const confirmed = getConfirmedDocumentVersion() || 0;
    const serverVersion = Number(refreshed?.actualVersion || detail?.incoming || 0) || 0;
    if (confirmed <= 0 || serverVersion <= confirmed || conflictState !== DOCUMENT_CONFLICT_STATE.IDLE) {
        return;
    }

    try {
        window.__seoFlushArticleRecoveryDraft?.();
    } catch {
        // ignore
    }
    const scope = editorDraftScope();
    const draft = scope.articleId > 0
        ? loadDraft(scope.articleId, scope.connectionHash, { siteId: scope.siteId, userId: scope.userId })
        : null;
    const localChanged = !draft || draft.synced === true ? false : draftHasLocalChanges(draft);

    logEditorDocumentRevision('remote_change_detected', {
        source: detail?.source ?? null,
        server_revision: serverVersion,
        base_revision: confirmed,
        local_changed: localChanged,
    });

    if (localChanged === false) {
        scheduleServerContentReload('server_advanced_clean_local');
        return;
    }

    // Unknown (no base snapshot) is treated as changed: never discard possibly unsaved work.
    enterDocumentConflictBlocked({
        reason: SERVER_ADVANCED_LOCAL_DIRTY_REASON,
        server_document_version: serverVersion,
    });
    window.dispatchEvent(new CustomEvent('article-editor:save-status', {
        detail: { status: 'conflict', label: 'Bài viết cần đồng bộ lại' },
    }));
}

/**
 * "So sánh và chọn phiên bản": hand the local draft to Article Revisions and open it.
 * The local draft stays in storage until the revisions page reports a successful resolution.
 *
 * @returns {Promise<boolean>} false when no compare page / no local draft (caller falls back)
 */
export async function openConflictCompare() {
    if (typeof window === 'undefined') {
        return false;
    }
    const url = String(window.__SEO_EDITOR_REVISIONS_COMPARE_URL__ ?? '').trim();
    const scope = editorDraftScope();
    if (url === '' || scope.articleId <= 0) {
        return false;
    }
    const detail = getDocumentConflictBlockedDetail();
    const snapshot = writeConflictSnapshot(scope.articleId, scope.connectionHash, {
        siteId: scope.siteId,
        userId: scope.userId,
        serverDocumentVersion: Number(detail?.server_document_version ?? 0) || null,
        reason: String(detail?.reason ?? '') || null,
        draft: blockedDraft,
    });
    if (!snapshot) {
        return false;
    }
    logEditorDocumentRevision('conflict_compare_opened', { reason: detail?.reason ?? null });

    // Leaving the editor: freeze draft writes (the hand-off copy is final) and drop the lease.
    window.__SEO_EDITOR_EXITING__ = true;
    window.__seoMarkIntentionalEditorClose?.();
    try {
        const release = window.__seoEditorSessionClient?.release?.();
        if (release && typeof release.then === 'function') {
            await Promise.race([release, new Promise((resolve) => { window.setTimeout(resolve, 1500); })]);
        }
    } catch {
        // best-effort
    }
    const joiner = url.includes('?') ? '&' : '?';
    window.location.assign(`${url}${joiner}conflict=1`);

    return true;
}

export function resetDocumentConflictRecoveryForTests() {
    conflictState = DOCUMENT_CONFLICT_STATE.IDLE;
    blockedDetail = {};
    blockedDraft = null;
    inFlightRecovery = null;
    silentRetryUsed = false;
    serverReloadScheduled = false;
    if (typeof window !== 'undefined') {
        delete window.__SEO_EDITOR_DOCUMENT_CONFLICT__;
        delete window.__SEO_EDITOR_DOCUMENT_CONFLICT_STATE__;
        delete window.__SEO_EDITOR_DOCUMENT_CONFLICT_DETAIL__;
    }
}

export default {
    DOCUMENT_CONFLICT_STATE,
    DOCUMENT_CONFLICT_EVENT,
    BOOTSTRAP_DIVERGENT_DRAFT_REASON,
    BOOTSTRAP_RECOVERY_ACTION_EVENT,
    SERVER_ADVANCED_LOCAL_DIRTY_REASON,
    SERVER_VERSION_ADVANCED_EVENT,
    scheduleRemoteChangeCheck,
    scheduleServerContentReload,
    openConflictCompare,
    getDocumentConflictState,
    getDocumentConflictBlockedDetail,
    isDocumentConflictBlocked,
    isDocumentConflictBusy,
    extractDocumentConflictMeta,
    classifyDocumentConflictRecovery,
    rebaseDocumentConflictTokens,
    enterDocumentConflictBlocked,
    clearDocumentConflictRecovery,
    refreshServerDocumentAuthority,
    recoverFromDocumentVersionConflict,
    reloadArticleAfterDocumentConflict,
    resetDocumentConflictRecoveryForTests,
};
