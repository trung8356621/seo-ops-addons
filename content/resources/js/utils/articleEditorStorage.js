import { cleanBlockHtmlForEditorDisplay, stripEmptyParagraphsFromHtml } from './editorHtmlUtils';
import { pruneEmptyTextBlocks } from '@media-addon/utils/blockImageUtils.js';
import { ensureH2SectionsHaveEditableBody } from './contentDocumentHelpers';

/** Schema version for the local draft (v3+: TipTap editor_document canonical + HTML compat). */
export const ARTICLE_EDITOR_DRAFT_VERSION = 3;

const DRAFT_KEY_PREFIX = 'seo-editor:draft:';
const LEGACY_DRAFT_PREFIX = 'seo_article_draft_';
const legacyDraftKey = (articleId) => `${LEGACY_DRAFT_PREFIX}${articleId}`;
const historyKey = (articleId) => `seo_article_history_${articleId}`;
const outlineKey = (articleId) => `seo_article_outline_${articleId}`;
const chatKey = (articleId) => `seo_article_chat_${articleId}`;
const faqKey = (articleId) => `seo_article_faq_${articleId}`;
const STORAGE_PREFIX = 'seo_article_';

function draftKey(articleId, connectionHash, siteId = 0, userId = 0) {
    const hash = String(connectionHash ?? '').trim() || 'default';
    const site = Math.max(0, Number(siteId) || 0);
    const user = Math.max(0, Number(userId) || 0);
    return `${DRAFT_KEY_PREFIX}${hash}:${site}:${user}:${articleId}`;
}

/** Legacy key without user segment (pre user-scoped drafts). */
function legacyUserlessDraftKey(articleId, connectionHash, siteId = 0) {
    const hash = String(connectionHash ?? '').trim() || 'default';
    const site = Math.max(0, Number(siteId) || 0);
    return `${DRAFT_KEY_PREFIX}${hash}:${site}:${articleId}`;
}

/** Legacy key without site segment (pre site-scoped drafts). */
function legacyScopedDraftKey(articleId, connectionHash) {
    const hash = String(connectionHash ?? '').trim() || 'default';
    return `${DRAFT_KEY_PREFIX}${hash}:${articleId}`;
}

/** Site of the article: an unknown site (0, NaN) falls back to the page, or a save would mark the draft of site 0. */
export function resolveArticleSiteId(explicitSiteId = null) {
    return Math.max(0, Number(explicitSiteId) || Number(window.__SEO_ARTICLE_SITE_ID__) || 0);
}

/**
 * Until 2026-12-26 a manual save recorded its acknowledgement under site 0, so the real draft stayed dirty.
 * A dirty draft with the same content as that acknowledged copy is already on the server.
 */
function wasSavedUnderSiteZero(draft, articleId, connectionHash, siteId, userId) {
    if (siteId <= 0 || draft.synced === true) {
        return false;
    }
    try {
        const saved = JSON.parse(localStorage.getItem(draftKey(articleId, connectionHash, 0, userId)) ?? 'null');

        return saved?.synced === true
            && String(saved.content ?? '').trim() !== ''
            && contentsMeaningfullyEqual(draft.content, saved.content);
    } catch {
        return false;
    }
}

function resolveDraftUserId(explicitUserId = null) {
    if (explicitUserId != null && Number(explicitUserId) > 0) {
        return Math.max(0, Number(explicitUserId) || 0);
    }

    return Math.max(0, Number(window.__SEO_EDITOR_CURRENT_USER_ID__ ?? 0) || 0);
}

let draftPersistenceEnabled = true;

export function setDraftPersistenceEnabled(enabled) {
    draftPersistenceEnabled = Boolean(enabled);
}

export function isDraftPersistenceEnabled() {
    return draftPersistenceEnabled && !window.__SEO_EDITOR_EXITING__;
}

function isQuotaExceededError(error) {
    if (!error) return false;
    return (
        error?.name === 'QuotaExceededError' ||
        error?.name === 'NS_ERROR_DOM_QUOTA_REACHED' ||
        error?.code === 22 ||
        error?.code === 1014
    );
}

function getSeoStorageKeys() {
    const keys = [];
    for (let i = 0; i < localStorage.length; i += 1) {
        const key = localStorage.key(i);
        if (key?.startsWith(STORAGE_PREFIX) || key?.startsWith(DRAFT_KEY_PREFIX)) {
            keys.push(key);
        }
    }
    return keys;
}

function storageUpdatedAt(key) {
    try {
        const raw = localStorage.getItem(key);
        if (!raw) return 0;
        const parsed = JSON.parse(raw);
        if (typeof parsed?.saved_at === 'string') {
            const ts = Date.parse(parsed.saved_at);
            if (Number.isFinite(ts)) return ts;
        }
        return Number(parsed?.updatedAt ?? 0);
    } catch {
        return 0;
    }
}

function pruneSeoStorage(currentKey, pass = 0) {
    const keys = getSeoStorageKeys().filter((key) => key !== currentKey);
    if (!keys.length) return;

    if (pass === 0) {
        keys.filter((key) => key.includes('_history_') || key.includes('_chat_')).forEach((key) => localStorage.removeItem(key));
        return;
    }

    const sorted = keys.sort((a, b) => storageUpdatedAt(a) - storageUpdatedAt(b));

    if (pass === 1) {
        sorted.slice(0, Math.ceil(sorted.length / 2)).forEach((key) => localStorage.removeItem(key));
        return;
    }

    sorted.forEach((key) => localStorage.removeItem(key));
}

function setItemWithPrune(key, value, label, fallbackValue = null) {
    for (let pass = 0; pass < 3; pass += 1) {
        try {
            localStorage.setItem(key, value);
            return true;
        } catch (error) {
            if (!isQuotaExceededError(error)) {
                console.warn(`Không lưu được ${label} localStorage`, error);
                return false;
            }
            pruneSeoStorage(key, pass);
        }
    }

    if (fallbackValue !== null) {
        for (let pass = 0; pass < 2; pass += 1) {
            try {
                localStorage.setItem(key, fallbackValue);
                return true;
            } catch (error) {
                if (!isQuotaExceededError(error)) {
                    console.warn(`Không lưu được ${label} localStorage`, error);
                    return false;
                }
                pruneSeoStorage(key, pass + 1);
            }
        }
    }

    console.warn(`Bỏ qua lưu ${label} localStorage vì vượt quota`);
    return false;
}

function sanitizeEditorBlock(block) {
    if (!block || typeof block !== 'object') {
        return block;
    }

    if (block.type === 'image' || block.type === 'table' || block.isWp || typeof block.content !== 'string') {
        return block;
    }

    return {
        ...block,
        content: cleanBlockHtmlForEditorDisplay(block.content),
    };
}

export function sanitizeBlocksForEditor(blocks) {
    if (!Array.isArray(blocks)) {
        return blocks;
    }

    return ensureH2SectionsHaveEditableBody(pruneEmptyTextBlocks(blocks.map(sanitizeEditorBlock)));
}

function sanitizeHistorySnapshot(snapshot) {
    if (!snapshot || typeof snapshot !== 'object' || !Array.isArray(snapshot.blocks)) {
        return snapshot;
    }

    return {
        ...snapshot,
        blocks: sanitizeBlocksForEditor(snapshot.blocks),
    };
}

/* --------------------------------------------------------------------- */
/* Sync SHA-256 (pure JS) — matches PHP hash('sha256', trim($body)).     */
/* Kept sync (no await) so it can run inline on the debounced save path. */
/* --------------------------------------------------------------------- */

const SHA256_K = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
];

function sha256Rotr(x, n) {
    return (x >>> n) | (x << (32 - n));
}

/** @returns {string} lowercase hex digest */
function sha256Hex(input) {
    const bytes = new TextEncoder().encode(input);
    const bitLen = bytes.length * 8;
    const paddedLen = Math.ceil((bytes.length + 9) / 64) * 64;
    const buffer = new Uint8Array(paddedLen);
    buffer.set(bytes);
    buffer[bytes.length] = 0x80;

    const view = new DataView(buffer.buffer);
    view.setUint32(paddedLen - 4, bitLen >>> 0, false);
    view.setUint32(paddedLen - 8, Math.floor(bitLen / 0x100000000), false);

    let [h0, h1, h2, h3, h4, h5, h6, h7] = [
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
        0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
    ];

    const w = new Uint32Array(64);
    for (let offset = 0; offset < paddedLen; offset += 64) {
        for (let i = 0; i < 16; i += 1) {
            w[i] = view.getUint32(offset + i * 4, false);
        }
        for (let i = 16; i < 64; i += 1) {
            const s0 = sha256Rotr(w[i - 15], 7) ^ sha256Rotr(w[i - 15], 18) ^ (w[i - 15] >>> 3);
            const s1 = sha256Rotr(w[i - 2], 17) ^ sha256Rotr(w[i - 2], 19) ^ (w[i - 2] >>> 10);
            w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
        }

        let [a, b, c, d, e, f, g, h] = [h0, h1, h2, h3, h4, h5, h6, h7];
        for (let i = 0; i < 64; i += 1) {
            const S1 = sha256Rotr(e, 6) ^ sha256Rotr(e, 11) ^ sha256Rotr(e, 25);
            const ch = (e & f) ^ (~e & g);
            const temp1 = (h + S1 + ch + SHA256_K[i] + w[i]) | 0;
            const S0 = sha256Rotr(a, 2) ^ sha256Rotr(a, 13) ^ sha256Rotr(a, 22);
            const maj = (a & b) ^ (a & c) ^ (b & c);
            const temp2 = (S0 + maj) | 0;

            h = g; g = f; f = e; e = (d + temp1) | 0;
            d = c; c = b; b = a; a = (temp1 + temp2) | 0;
        }

        h0 = (h0 + a) | 0; h1 = (h1 + b) | 0; h2 = (h2 + c) | 0; h3 = (h3 + d) | 0;
        h4 = (h4 + e) | 0; h5 = (h5 + f) | 0; h6 = (h6 + g) | 0; h7 = (h7 + h) | 0;
    }

    return [h0, h1, h2, h3, h4, h5, h6, h7]
        .map((n) => (n >>> 0).toString(16).padStart(8, '0'))
        .join('');
}

/**
 * Normalize HTML before draft/server compare — tránh conflict giả do whitespace /
 * empty vs null / paragraph rỗng / markup tạm UI.
 * @param {string|null|undefined} html
 * @returns {string}
 */
/**
 * Strip editor-only CTA blank highlight spans → `[type]` (mirrors PHP stripBlankPlaceholderMarkup).
 * Bootstrap display HTML includes these spans; TipTap drafts / articles.body do not.
 *
 * @param {string} html
 * @returns {string}
 */
export function stripCtaBlankPlaceholderMarkup(html) {
    const value = String(html ?? '');
    if (value === '' || !value.includes('seo-cta-blank-placeholder')) {
        return value;
    }

    return value.replace(
        /<span\s+class="seo-cta-blank-placeholder"[^>]*data-cta-type="([a-z_]+)"[^>]*>[\s\S]*?<\/span>/giu,
        '[$1]',
    );
}

export function normalizeContentForHash(html) {
    if (html == null) {
        return '';
    }

    let value = String(html).trim();
    if (value === '' || value === 'null' || value === 'undefined') {
        return '';
    }

    try {
        value = stripCtaBlankPlaceholderMarkup(value);
        value = stripEmptyParagraphsFromHtml(value);
    } catch {
        // keep trimmed value
    }

    return value
        .replace(/\r\n/g, '\n')
        .replace(/>\s+</g, '><')
        .replace(/[ \t\f\v]+/g, ' ')
        .replace(/\n{2,}/g, '\n')
        .trim();
}

/**
 * Sync SHA-256 hex of trimmed HTML — mirrors PHP `hash('sha256', trim($body))`.
 * @param {string} html
 * @returns {string}
 */
export function hashContent(html) {
    try {
        return sha256Hex(String(html ?? '').trim());
    } catch {
        return '';
    }
}

/**
 * Hash sau normalize — dùng so sánh draft ↔ server (không thay token conflict PHP).
 * @param {string|null|undefined} html
 * @returns {string}
 */
export function hashNormalizedContent(html) {
    try {
        return sha256Hex(normalizeContentForHash(html));
    } catch {
        return '';
    }
}

/**
 * @param {string|null|undefined} left
 * @param {string|null|undefined} right
 * @returns {boolean}
 */
export function contentsMeaningfullyEqual(left, right) {
    const leftHash = hashNormalizedContent(left);
    const rightHash = hashNormalizedContent(right);
    if (leftHash !== '' && rightHash !== '' && leftHash === rightHash) {
        return true;
    }

    return normalizeContentForHash(left) === normalizeContentForHash(right);
}

/* --------------------------------------------------------------------- */
/* Draft (schema_version 2) — HTML canonical, no blocks stored.          */
/* --------------------------------------------------------------------- */

function migrateLegacyDraft(articleId) {
    try {
        const raw = localStorage.getItem(legacyDraftKey(articleId));
        if (!raw) return null;
        const legacy = JSON.parse(raw);
        const html = typeof legacy?.html === 'string' ? legacy.html.trim() : '';
        if (!html) {
            // Không thể tái tạo HTML từ blocks trong module storage (tránh phụ thuộc render logic).
            return null;
        }

        return {
            content: html,
            savedAtMs: Number(legacy?.updatedAt ?? Date.now()) || Date.now(),
        };
    } catch {
        return null;
    }
}

/**
 * @param {number|string} articleId
 * @param {string} [connectionHash]
 * @param {{ siteId?: number|string|null }} [options]
 * @returns {{
 *   schema_version: 2,
 *   article_id: number,
 *   connection_hash: string,
 *   site_id: number,
 *   user_id: number|null,
 *   base_updated_at: string|null,
 *   base_content_hash: string|null,
 *   saved_at: string,
 *   synced?: boolean,
 *   title?: string,
 *   slug?: string,
 *   content: string,
 *   content_hash: string,
 *   dirty_fields: string[],
 * }|null}
 */
export function loadDraft(articleId, connectionHash, options = {}) {
    if (!articleId) return null;

    const siteId = Math.max(0, Number(options?.siteId ?? options?.site_id ?? 0) || 0);
    const userId = resolveDraftUserId(options?.userId ?? options?.user_id ?? null);
    const key = draftKey(articleId, connectionHash, siteId, userId);
    const legacyUserlessKey = legacyUserlessDraftKey(articleId, connectionHash, siteId);
    const legacyKey = legacyScopedDraftKey(articleId, connectionHash);

    try {
        const raw = localStorage.getItem(key)
            ?? localStorage.getItem(legacyUserlessKey)
            ?? localStorage.getItem(legacyKey);
        if (raw) {
            let data;
            try {
                data = JSON.parse(raw);
            } catch {
                [key, legacyUserlessKey, legacyKey].forEach((storageKey) => {
                    try {
                        localStorage.removeItem(storageKey);
                    } catch {
                        // ignore quota / private mode
                    }
                });

                return null;
            }
            if (data && typeof data === 'object' && Number(data.schema_version) >= 2) {
                const draftSiteId = Math.max(0, Number(data.site_id ?? 0) || 0);
                if (siteId > 0 && draftSiteId > 0 && draftSiteId !== siteId) {
                    return null;
                }
                const draftUserId = Math.max(0, Number(data.user_id ?? 0) || 0);
                if (userId > 0 && draftUserId > 0 && draftUserId !== userId) {
                    return null;
                }
                const draftArticleId = Number(data.article_id ?? articleId);
                if (Number(articleId) > 0 && Number.isFinite(draftArticleId) && draftArticleId > 0
                    && draftArticleId !== Number(articleId)) {
                    return null;
                }

                return {
                    ...data,
                    ...(wasSavedUnderSiteZero(data, articleId, connectionHash, siteId, userId)
                        ? { synced: true, dirty_fields: [], dirty: false }
                        : {}),
                    schema_version: ARTICLE_EDITOR_DRAFT_VERSION,
                    user_id: draftUserId || userId || null,
                };
            }
        }
    } catch {
        // fallthrough to legacy migration below
    }

    const migrated = migrateLegacyDraft(articleId);
    if (!migrated) {
        return null;
    }

    const draft = {
        schema_version: ARTICLE_EDITOR_DRAFT_VERSION,
        article_id: Number(articleId),
        connection_hash: String(connectionHash ?? '').trim(),
        site_id: siteId,
        user_id: userId || null,
        client_instance_id: null,
        editor_session_id: null,
        base_document_version: null,
        base_updated_at: null,
        base_content_hash: null,
        saved_at: new Date(migrated.savedAtMs).toISOString(),
        synced: false,
        content: migrated.content,
        content_hash: hashContent(migrated.content),
        dirty_fields: ['content'],
    };

    try {
        setItemWithPrune(key, JSON.stringify(draft), 'nháp');
        localStorage.removeItem(legacyDraftKey(articleId));
        if (legacyKey !== key) {
            localStorage.removeItem(legacyKey);
        }
        if (legacyUserlessKey !== key) {
            localStorage.removeItem(legacyUserlessKey);
        }
    } catch {
        // ignore quota / private mode — migrated draft still returned in-memory
    }

    return draft;
}

export function clearDraft(articleId, connectionHash, options = {}) {
    if (!articleId) return;
    const siteId = Math.max(0, Number(options?.siteId ?? options?.site_id ?? 0) || 0);
    const userId = resolveDraftUserId(options?.userId ?? options?.user_id ?? null);
    try {
        localStorage.removeItem(draftKey(articleId, connectionHash, siteId, userId));
        localStorage.removeItem(legacyUserlessDraftKey(articleId, connectionHash, siteId));
        localStorage.removeItem(legacyScopedDraftKey(articleId, connectionHash));
        localStorage.removeItem(legacyDraftKey(articleId));
    } catch {
        // ignore quota / private mode
    }
}

/**
 * @param {number|string} articleId
 * @param {string} connectionHash
 * @param {{
 *   content: string,
 *   title?: string,
 *   slug?: string,
 *   site_id?: number|null,
 *   user_id?: number|null,
 *   base_updated_at?: string|null,
 *   base_content_hash?: string|null,
 *   dirty_fields?: string[],
 *   synced?: boolean,
 * }} payload
 */
/**
 * The base this tab last wrote, per draft key. All tabs of one browser share one draft slot: another tab
 * replaces the stored base, and without it an untouched tab looks as if it had unsaved changes.
 *
 * @type {Map<string, { hash: string, content: string }>}
 */
const ownBase = new Map();

export function saveDraft(articleId, connectionHash, payload) {
    if (!articleId) return;
    if (!isDraftPersistenceEnabled()) return;

    const siteId = Math.max(0, Number(payload?.site_id ?? 0) || 0);
    const userId = resolveDraftUserId(payload?.user_id ?? null);
    const key = draftKey(articleId, connectionHash, siteId, userId);
    const existing = (() => {
        try {
            const raw = localStorage.getItem(key)
                ?? localStorage.getItem(legacyUserlessDraftKey(articleId, connectionHash, siteId))
                ?? localStorage.getItem(legacyScopedDraftKey(articleId, connectionHash));
            return raw ? JSON.parse(raw) : null;
        } catch {
            return null;
        }
    })();

    const content = typeof payload?.content === 'string'
        ? stripEmptyParagraphsFromHtml(payload.content)
        : String(existing?.content ?? '');
    const editorDocument = payload?.editor_document
        && typeof payload.editor_document === 'object'
        ? payload.editor_document
        : (existing?.editor_document && typeof existing.editor_document === 'object'
            ? existing.editor_document
            : null);
    const editorDocumentSchemaVersion = Number(
        payload?.editor_document_schema_version
        ?? existing?.editor_document_schema_version
        ?? 1,
    ) || 1;
    const baseEditorDocumentHash = payload?.base_editor_document_hash
        ?? existing?.base_editor_document_hash
        ?? null;
    const contentHash = hashContent(content);
    const normalizedHash = hashNormalizedContent(content);
    const baseUpdatedAt = payload?.base_updated_at ?? existing?.base_updated_at ?? null;
    const baseContentHash = payload?.base_content_hash ?? existing?.base_content_hash ?? null;
    const baseHash = String(baseContentHash ?? '').trim();
    // Base snapshot (editor export of the acknowledged server body). Kept only while the base
    // token is unchanged — lets recovery prove "no real local change" without cross-runtime hashes.
    let baseContent = null;
    if (typeof payload?.base_content === 'string') {
        baseContent = payload.base_content;
    } else if (
        typeof existing?.base_content === 'string'
        && String(existing?.base_content_hash ?? '').trim() === baseHash
    ) {
        baseContent = existing.base_content;
    } else if (baseHash !== '' && ownBase.get(key)?.hash === baseHash) {
        baseContent = ownBase.get(key).content;
    }
    if (baseContent !== null) {
        ownBase.set(key, { hash: baseHash, content: baseContent });
    }
    const contentUnchangedFromExisting = Boolean(
        existing && contentsMeaningfullyEqual(content, existing.content),
    );
    // Khi không truyền dirty_fields: giữ dirty cũ nếu HTML không đổi; tránh autosave tạo conflict giả.
    let dirtyFields;
    if (Array.isArray(payload?.dirty_fields)) {
        dirtyFields = payload.dirty_fields;
    } else if (contentUnchangedFromExisting) {
        dirtyFields = Array.isArray(existing?.dirty_fields) ? existing.dirty_fields : [];
    } else if (baseHash !== '' && (contentHash === baseHash || normalizedHash === baseHash)) {
        dirtyFields = [];
    } else {
        dirtyFields = ['content'];
    }
    const synced = payload?.synced != null
        ? Boolean(payload.synced)
        : (dirtyFields.length === 0 && (contentUnchangedFromExisting ? Boolean(existing?.synced) : false));
    if (synced) {
        payload = { ...payload, autosave_error: null };
    }

    const sessionClient = window.__seoEditorSessionClient;
    const draft = {
        schema_version: ARTICLE_EDITOR_DRAFT_VERSION,
        article_id: Number(articleId),
        connection_hash: String(connectionHash ?? '').trim(),
        site_id: siteId || Math.max(0, Number(existing?.site_id ?? 0) || 0),
        user_id: userId || payload?.user_id || existing?.user_id || null,
        client_instance_id: payload?.client_instance_id
            ?? sessionClient?.clientInstanceId
            ?? existing?.client_instance_id
            ?? null,
        editor_session_id: payload?.editor_session_id
            ?? sessionClient?.sessionId
            ?? existing?.editor_session_id
            ?? null,
        base_document_version: payload?.base_document_version
            ?? sessionClient?.documentVersion
            ?? existing?.base_document_version
            ?? null,
        base_updated_at: baseUpdatedAt,
        base_content_hash: baseContentHash,
        base_content: baseContent,
        saved_at: new Date().toISOString(),
        synced,
        version: payload?.version ?? existing?.version ?? baseContentHash ?? null,
        title: payload?.title ?? existing?.title,
        slug: payload?.slug ?? existing?.slug,
        content,
        editor_document: editorDocument,
        editor_document_schema_version: editorDocumentSchemaVersion,
        base_editor_document_hash: baseEditorDocumentHash,
        content_hash: contentHash,
        normalized_hash: normalizedHash,
        dirty_fields: dirtyFields,
        dirty: dirtyFields.length > 0,
        autosave_error: payload?.autosave_error ?? existing?.autosave_error ?? null,
    };

    try {
        setItemWithPrune(key, JSON.stringify(draft), 'nháp', JSON.stringify({
            schema_version: ARTICLE_EDITOR_DRAFT_VERSION,
            article_id: Number(articleId),
            connection_hash: draft.connection_hash,
            site_id: draft.site_id,
            user_id: draft.user_id,
            saved_at: draft.saved_at,
            content,
            content_hash: contentHash,
            normalized_hash: normalizedHash,
            dirty_fields: draft.dirty_fields,
            synced: draft.synced,
        }));
        localStorage.removeItem(legacyScopedDraftKey(articleId, connectionHash));
        localStorage.removeItem(legacyUserlessDraftKey(articleId, connectionHash, siteId));
    } catch (e) {
        console.warn('Không lưu được nháp localStorage', e);
    }
}

/**
 * Ghi snapshot local khớp server sau save/sync — dirty rỗng, synced=true.
 *
 * @param {number|string} articleId
 * @param {string} connectionHash
 * @param {{
 *   content: string,
 *   site_id?: number|null,
 *   base_updated_at?: string|null,
 *   base_content_hash?: string|null,
 *   version?: string|null,
 * }} payload
 */
export function writeSyncedLocalSnapshot(articleId, connectionHash, payload) {
    saveDraft(articleId, connectionHash, {
        ...payload,
        // Synced snapshot: content IS the acknowledged base.
        base_content: typeof payload?.base_content === 'string'
            ? payload.base_content
            : (typeof payload?.content === 'string' ? payload.content : undefined),
        dirty_fields: [],
        synced: true,
        version: payload?.version ?? payload?.base_content_hash ?? null,
    });
}

const HTML_ENTITY_MAP = { '&nbsp;': ' ', '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#39;': "'", '&#039;': "'" };

/**
 * Structural signature of HTML: tag sequence (+ href/src/alt) and collapsed text.
 * Ignores attribute order / class / style noise from editor re-serialization; any text,
 * formatting tag or link-target change still alters the signature.
 *
 * @param {string|null|undefined} html
 * @returns {string}
 */
export function contentStructureSignature(html) {
    const normalized = normalizeContentForHash(html);
    if (normalized === '') {
        return '';
    }

    const parts = [];
    const re = /<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9]*)([^>]*)>|([^<]+)/g;
    let match;
    while ((match = re.exec(normalized)) !== null) {
        if (match[2]) {
            const tag = match[2].toLowerCase();
            const attrs = [];
            if (match[1] !== '/') {
                const attrRe = /\b(href|src|alt)\s*=\s*("([^"]*)"|'([^']*)')/gi;
                let attr;
                while ((attr = attrRe.exec(match[3] || '')) !== null) {
                    attrs.push(`${attr[1].toLowerCase()}=${(attr[3] ?? attr[4] ?? '').trim()}`);
                }
                attrs.sort();
            }
            parts.push(`<${match[1]}${tag}${attrs.length ? ` ${attrs.join(' ')}` : ''}>`);
            continue;
        }
        const text = String(match[4] || '')
            .replace(/&nbsp;|&amp;|&lt;|&gt;|&quot;|&#39;|&#039;/g, (entity) => HTML_ENTITY_MAP[entity] ?? entity)
            .replace(/ /g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
        if (text !== '') {
            parts.push(text);
        }
    }

    return parts.join('|');
}

/**
 * Three-way proof of a real unsaved local delta: draft content vs the base snapshot the draft
 * was written against (independent of what the server holds now).
 *
 * @param {ReturnType<typeof loadDraft>} draft
 * @returns {boolean|null} false = no real change, true = changed, null = unknown (no base snapshot)
 */
export function draftHasLocalChanges(draft) {
    if (!draft || typeof draft !== 'object') {
        return false;
    }
    const base = typeof draft.base_content === 'string' ? draft.base_content : '';
    if (base.trim() === '') {
        return null;
    }
    const content = String(draft.content ?? '');
    if (contentsMeaningfullyEqual(content, base)) {
        return false;
    }
    const left = contentStructureSignature(content);

    return !(left !== '' && left === contentStructureSignature(base));
}

/* --------------------------------------------------------------------- */
/* Conflict hand-off to Article Revisions (compare & choose).            */
/* --------------------------------------------------------------------- */

export const CONFLICT_SNAPSHOT_PREFIX = 'seo-article-conflict:';

export function conflictSnapshotKey(articleId) {
    return `${CONFLICT_SNAPSHOT_PREFIX}${Number(articleId) || 0}`;
}

/**
 * Copy the unsaved local draft into a stable hand-off record read by the Article Revisions page.
 * The original draft is NOT removed — both are cleared only after the conflict is resolved.
 *
 * @param {number|string} articleId
 * @param {string} connectionHash
 * @param {{ siteId?: number, userId?: number|null, serverDocumentVersion?: number|null, reason?: string|null, draft?: ReturnType<typeof loadDraft> }} [options]
 *   draft: the draft this tab held when it was blocked; the stored one may belong to another tab by now.
 * @returns {Record<string, unknown>|null}
 */
export function writeConflictSnapshot(articleId, connectionHash, options = {}) {
    if (!articleId) {
        return null;
    }
    const siteId = Math.max(0, Number(options?.siteId ?? 0) || 0);
    const userId = resolveDraftUserId(options?.userId ?? null);
    const draft = options?.draft ?? loadDraft(articleId, connectionHash, { siteId, userId });
    if (!draft || String(draft.content ?? '').trim() === '') {
        return null;
    }

    const snapshot = {
        schema_version: 1,
        article_id: Number(articleId),
        site_id: Math.max(0, Number(draft.site_id ?? siteId) || 0),
        user_id: Number(draft.user_id ?? userId) || null,
        source: 'local_draft',
        client_instance_id: draft.client_instance_id ?? null,
        saved_at: draft.saved_at ?? null,
        captured_at: new Date().toISOString(),
        base_document_version: Number(draft.base_document_version ?? 0) || null,
        server_document_version: Number(options?.serverDocumentVersion ?? 0) || null,
        reason: options?.reason ?? null,
        title: typeof draft.title === 'string' ? draft.title : null,
        slug: typeof draft.slug === 'string' ? draft.slug : null,
        content: String(draft.content ?? ''),
        draft_keys: [
            draftKey(articleId, connectionHash, siteId, userId),
            legacyUserlessDraftKey(articleId, connectionHash, siteId),
            legacyScopedDraftKey(articleId, connectionHash),
            legacyDraftKey(articleId),
        ],
    };

    try {
        // No prune here: pruning could evict the very draft this snapshot protects.
        localStorage.setItem(conflictSnapshotKey(articleId), JSON.stringify(snapshot));
    } catch (error) {
        console.warn('Không lưu được bản nháp xung đột localStorage', error);
        return null;
    }

    return snapshot;
}

export function loadConflictSnapshot(articleId) {
    try {
        const raw = localStorage.getItem(conflictSnapshotKey(articleId));
        const data = raw ? JSON.parse(raw) : null;

        return data && typeof data === 'object' && typeof data.content === 'string' ? data : null;
    } catch {
        return null;
    }
}

/**
 * @param {string|null|undefined} iso
 * @returns {number}
 */
function parseTimestampMs(iso) {
    if (!iso) {
        return 0;
    }

    const ms = Date.parse(String(iso));

    return Number.isFinite(ms) ? ms : 0;
}

/**
 * Bootstrap recovery classifier (silent by default).
 *
 * - use_server: Case A/B — clear redundant snapshot, open editor
 * - restore_local: Case C — safe silent apply of unsaved local edits
 * - block: Case D — keep snapshot, blocking overlay (no 3-button modal)
 *
 * @param {ReturnType<typeof loadDraft>} draft
 * @param {{
 *   content_hash?: string,
 *   expected_content_hash?: string,
 *   site_id?: number,
 *   updated_at?: string|null,
 *   content?: string|null,
 *   version?: string|null,
 *   document_version?: number|string|null,
 * }} server
 * @returns {'use_server'|'restore_local'|'block'}
 */
/**
 * Alternate hashes of current server HTML (raw / CTA-stripped / normalized / tokens).
 * Legacy drafts may store pre-canonical CTA display hashes as base_content_hash.
 *
 * @param {string} serverContent
 * @param {{ content_hash?: string, expected_content_hash?: string }} server
 * @returns {Set<string>}
 */
export function serverContentAlternateHashes(serverContent, server = {}) {
    const raw = String(serverContent ?? '');
    const stripped = stripCtaBlankPlaceholderMarkup(raw);
    const hashes = [
        hashContent(raw),
        hashContent(stripped),
        hashNormalizedContent(raw),
        hashNormalizedContent(stripped),
        String(server?.content_hash ?? '').trim(),
        String(server?.expected_content_hash ?? '').trim(),
    ];

    return new Set(hashes.filter((h) => h !== ''));
}

export function classifyBootstrapDraftRecovery(draft, server) {
    if (!draft || typeof draft !== 'object') {
        return 'use_server';
    }

    if (draft.synced === true) {
        return 'use_server';
    }

    const dirtyFields = Array.isArray(draft.dirty_fields) ? draft.dirty_fields : [];
    if (dirtyFields.length === 0 || !dirtyFields.includes('content')) {
        return 'use_server';
    }

    const draftContent = String(draft.content ?? '');
    if (draftContent.trim() === '') {
        return 'use_server';
    }

    const draftSiteId = Math.max(0, Number(draft.site_id ?? 0) || 0);
    const serverSiteId = Math.max(0, Number(server?.site_id ?? 0) || 0);
    if (draftSiteId > 0 && serverSiteId > 0 && draftSiteId !== serverSiteId) {
        return 'use_server';
    }

    const serverContent = server?.content != null ? String(server.content) : '';
    const draftStripped = stripCtaBlankPlaceholderMarkup(draftContent);
    const draftNormHash = hashNormalizedContent(draftContent)
        || String(draft.normalized_hash ?? '').trim();
    const serverNormHash = hashNormalizedContent(serverContent)
        || String(server?.content_hash ?? '').trim()
        || String(server?.expected_content_hash ?? '').trim();
    const draftCanonicalHash = hashContent(draftStripped)
        || String(draft.content_hash ?? '').trim();
    const serverExpectedHash = String(server?.expected_content_hash ?? server?.content_hash ?? '').trim();

    // Hollow local draft must not win over richer server body.
    const draftPlainLen = normalizeContentForHash(draftContent).length;
    const serverPlainLen = normalizeContentForHash(serverContent).length;
    if (
        serverPlainLen >= 80
        && (
            draftPlainLen * 2 < serverPlainLen
            || (serverPlainLen - draftPlainLen) >= 120
        )
    ) {
        return 'use_server';
    }

    // Case A — recovery snapshot matches server content scope (CTA highlight spans ignored).
    if (
        contentsMeaningfullyEqual(draftContent, serverContent)
        || (draftNormHash !== '' && serverNormHash !== '' && draftNormHash === serverNormHash)
        || (
            draftCanonicalHash !== ''
            && serverExpectedHash !== ''
            && draftCanonicalHash === serverExpectedHash
        )
        || (
            String(draft.content_hash ?? '').trim() !== ''
            && String(server?.content_hash ?? '').trim() !== ''
            && String(draft.content_hash).trim() === String(server.content_hash).trim()
        )
        || (
            String(draft.content_hash ?? '').trim() !== ''
            && serverExpectedHash !== ''
            && String(draft.content_hash).trim() === serverExpectedHash
        )
    ) {
        return 'use_server';
    }

    const draftBaseHash = String(draft.base_content_hash ?? '').trim();
    const draftContentHash = String(draft.content_hash ?? '').trim() || draftCanonicalHash;
    const draftContentHashes = new Set(
        [draftContentHash, draftCanonicalHash, draftNormHash].filter((h) => h !== ''),
    );

    // Case B — marked dirty but body still equals last ACK base (no real unsaved delta).
    if (draftBaseHash !== '' && draftContentHashes.has(draftBaseHash)) {
        return 'use_server';
    }

    // Case B' — draft equals its base snapshot (e.g. beforeunload flush of a clean editor):
    // only the server changed, so take the newer server body instead of raising a conflict.
    if (draftHasLocalChanges(draft) === false) {
        return 'use_server';
    }

    const draftDocVersion = String(draft.base_document_version ?? '').trim();
    const serverDocVersion = String(server?.document_version ?? '').trim();
    const serverAlts = serverContentAlternateHashes(serverContent, server);

    // Case C — server still on the same base the draft was written against.
    // Includes legacy bases that hash an alternate representation of the *current*
    // server body (CTA display HTML / pre-canonical) — not proof the server advanced.
    if (draftBaseHash !== '' && serverAlts.has(draftBaseHash)) {
        return 'restore_local';
    }

    // Case E — the server document advanced past the version this draft was written against
    // (AI / External Agent / system writer / another tab saved newer content). The local delta is
    // kept, but never auto-restored over the newer body: the user decides (restore or keep server).
    const draftVersionNumber = Number(draftDocVersion) || 0;
    const serverVersionNumber = Number(serverDocVersion) || 0;
    if (draftVersionNumber > 0 && serverVersionNumber > draftVersionNumber) {
        return 'block';
    }
    if (
        draftDocVersion !== ''
        && serverDocVersion !== ''
        && draftDocVersion === serverDocVersion
    ) {
        return 'restore_local';
    }

    // Case D — only when we can prove server advanced past draft base AND local diverged.
    if (
        draftBaseHash !== ''
        && serverExpectedHash !== ''
        && draftBaseHash !== serverExpectedHash
        && !serverAlts.has(draftBaseHash)
    ) {
        return 'block';
    }

    // Proof incomplete, but the server reports an AI/system body newer than the last Editor save:
    // the draft may predate it, so ask instead of silently restoring.
    if (server?.system_content_newer === true) {
        return 'block';
    }

    // Proof incomplete (missing base/server hash): never force BLOCK on clean F5.
    // Prefer silent local restore so dirty WIP survives; synced/equal paths already returned.
    return 'restore_local';
}

/**
 * Quyết định hydrate: dùng server hay restore local.
 * Compat wrapper — bootstrap prefers classifyBootstrapDraftRecovery (includes block).
 *
 * @param {ReturnType<typeof loadDraft>} draft
 * @param {{
 *   content_hash?: string,
 *   expected_content_hash?: string,
 *   site_id?: number,
 *   updated_at?: string|null,
 *   content?: string|null,
 *   version?: string|null,
 *   document_version?: number|string|null,
 * }} server
 * @returns {'use_server'|'restore_local'}
 */
export function resolveLocalDraftDecision(draft, server) {
    const decision = classifyBootstrapDraftRecovery(draft, server);

    return decision === 'restore_local' ? 'restore_local' : 'use_server';
}

/**
 * True khi local draft và server khác thật — đủ điều kiện hiện nút ! / modal chọn lại
 * (kể cả khi hệ thống đã tự chọn bản gần nhất).
 *
 * @param {ReturnType<typeof loadDraft>} draft
 * @param {{ content_hash?: string, expected_content_hash?: string, site_id?: number, updated_at?: string|null, content?: string|null }} server
 * @returns {boolean}
 */
export function draftOffersManualChoice(draft, server) {
    if (!draft || typeof draft !== 'object') {
        return false;
    }

    if (draft.synced === true) {
        return false;
    }

    const dirtyFields = Array.isArray(draft.dirty_fields) ? draft.dirty_fields : [];
    if (dirtyFields.length === 0 || !dirtyFields.includes('content')) {
        return false;
    }

    const draftContent = String(draft.content ?? '');
    if (draftContent.trim() === '') {
        return false;
    }

    const draftSiteId = Math.max(0, Number(draft.site_id ?? 0) || 0);
    const serverSiteId = Math.max(0, Number(server?.site_id ?? 0) || 0);
    if (draftSiteId > 0 && serverSiteId > 0 && draftSiteId !== serverSiteId) {
        return false;
    }

    const serverContent = server?.content != null ? String(server.content) : '';
    if (contentsMeaningfullyEqual(draftContent, serverContent)) {
        return false;
    }

    const draftContentHash = String(draft.content_hash ?? '').trim() || hashContent(draftContent);
    const serverContentHash = String(server?.content_hash ?? '').trim()
        || String(server?.expected_content_hash ?? '').trim()
        || hashContent(serverContent);

    if (draftContentHash !== '' && serverContentHash !== '' && draftContentHash === serverContentHash) {
        return false;
    }

    return true;
}

/**
 * @deprecated Dùng resolveLocalDraftDecision — giữ tương thích test/call cũ.
 * @param {ReturnType<typeof loadDraft>} draft
 * @param {{ content_hash?: string, expected_content_hash?: string, site_id?: number, updated_at?: string|null, content?: string|null }} server
 */
export function draftNeedsRestore(draft, server) {
    return resolveLocalDraftDecision(draft, server) === 'restore_local';
}

export function loadHistory(articleId) {
    if (!articleId) return { past: [], future: [] };
    try {
        const raw = localStorage.getItem(historyKey(articleId));
        if (!raw) return { past: [], future: [] };
        const data = JSON.parse(raw);
        const past = Array.isArray(data?.past) ? data.past.map(sanitizeHistorySnapshot) : [];
        const future = Array.isArray(data?.future) ? data.future.map(sanitizeHistorySnapshot) : [];

        return { past, future };
    } catch {
        return { past: [], future: [] };
    }
}

export function saveHistory(articleId, past, future) {
    if (!articleId) return;
    try {
        setItemWithPrune(
            historyKey(articleId),
            JSON.stringify({
                past: past ?? [],
                future: future ?? [],
                updatedAt: Date.now(),
            }),
            'lịch sử',
        );
    } catch (e) {
        console.warn('Không lưu được lịch sử localStorage', e);
    }
}

export function loadOutline(articleId) {
    if (!articleId) return null;
    try {
        const raw = localStorage.getItem(outlineKey(articleId));
        if (raw === null) return null;
        const data = JSON.parse(raw);
        return typeof data?.markdown === 'string' ? data.markdown : null;
    } catch {
        return null;
    }
}

export function saveOutline(articleId, markdown) {
    if (!articleId) return;
    try {
        setItemWithPrune(
            outlineKey(articleId),
            JSON.stringify({
                markdown: markdown ?? '',
                updatedAt: Date.now(),
            }),
            'dàn ý',
        );
    } catch (e) {
        console.warn('Không lưu được dàn ý localStorage', e);
    }
}

/**
 * @returns {{ faqs: array|null, aiPreviewPending: boolean, updatedAt: number|null }}
 */
export function loadFaqDraftState(articleId) {
    if (!articleId) {
        return { faqs: null, aiPreviewPending: false, updatedAt: null };
    }
    try {
        const raw = localStorage.getItem(faqKey(articleId));
        if (!raw) {
            return { faqs: null, aiPreviewPending: false, updatedAt: null };
        }
        const data = JSON.parse(raw);
        return {
            faqs: Array.isArray(data?.faqs) ? data.faqs : null,
            aiPreviewPending: data?.aiPreviewPending === true,
            updatedAt: Number.isFinite(Number(data?.updatedAt)) ? Number(data.updatedAt) : null,
        };
    } catch {
        return { faqs: null, aiPreviewPending: false, updatedAt: null };
    }
}

export function loadFaqDraft(articleId) {
    return loadFaqDraftState(articleId).faqs;
}

/**
 * @param {number|string} articleId
 * @param {unknown} faqs
 * @param {{ aiPreviewPending?: boolean }} [options]
 */
export function saveFaqDraft(articleId, faqs, options = {}) {
    if (!articleId) return;
    try {
        const prev = loadFaqDraftState(articleId);
        setItemWithPrune(
            faqKey(articleId),
            JSON.stringify({
                faqs: Array.isArray(faqs) ? faqs : [],
                aiPreviewPending: options.aiPreviewPending === true
                    || (options.aiPreviewPending === undefined && prev.aiPreviewPending),
                updatedAt: Date.now(),
            }),
            'FAQ',
        );
    } catch (error) {
        console.warn('Không lưu được FAQ vào localStorage', error);
    }
}

/** Phase 2C: FAQ localStorage is not canonical — discard so it cannot overwrite server. */
export function clearFaqDraft(articleId) {
    if (!articleId) return;
    try {
        localStorage.removeItem(faqKey(articleId));
    } catch {
        // ignore
    }
}

export function clearArticleEditorStorage(articleId) {
    const id = Number(articleId ?? 0);
    if (!Number.isFinite(id) || id <= 0) {
        return;
    }

    [legacyDraftKey(id), historyKey(id), outlineKey(id), chatKey(id), faqKey(id)].forEach((key) => {
        localStorage.removeItem(key);
    });

    // connection_hash không xác định tại call site này — xóa mọi draft theo articleId, bất kể hash.
    const suffix = `:${id}`;
    getSeoStorageKeys()
        .filter((key) => key.startsWith(DRAFT_KEY_PREFIX) && key.endsWith(suffix))
        .forEach((key) => localStorage.removeItem(key));
}
