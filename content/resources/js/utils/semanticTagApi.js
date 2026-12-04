/**
 * Task 2B — Semantic Tag endpoints (Task 2A backend). Thin fetch wrappers; no business logic here.
 */
import { csrfToken, seoArticleApiFetch } from '@seo-addon/utils/seoArticleApi.js';

/**
 * @param {number} articleId
 * @param {'discover'|'targets'|'confirm'|'feedback'} action
 */
function endpoint(articleId, action) {
    const id = Number(articleId ?? 0);
    if (!Number.isFinite(id) || id <= 0) {
        throw new Error('Invalid article id');
    }

    return `/api/seo/articles/${id}/editor/links/semantic-tags/${action}`;
}

/**
 * @param {string} url
 * @param {Record<string, unknown>} body
 * @param {AbortSignal|undefined} signal
 * @returns {Promise<{ ok: boolean, httpStatus: number, data: any }>}
 */
async function postJson(url, body, signal) {
    const { response, data } = await seoArticleApiFetch(url, {
        method: 'POST',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(csrfToken() ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
        },
        body: JSON.stringify(body),
    });

    return { ok: Boolean(response?.ok) && data?.success !== false, httpStatus: Number(response?.status ?? 0), data };
}

/**
 * @param {number} articleId
 * @param {{ content: string, refresh?: boolean, signal?: AbortSignal }} options
 */
export async function discoverSemanticTags(articleId, { content, refresh = false, signal } = {}) {
    const result = await postJson(endpoint(articleId, 'discover'), { content, refresh }, signal);
    if (!result.ok) {
        throw Object.assign(new Error('semantic_tags_discover_failed'), { httpStatus: result.httpStatus });
    }

    return {
        status: String(result.data?.status ?? 'unavailable'),
        reason: result.data?.reason ?? null,
        data: result.data?.data ?? {},
    };
}

/**
 * Coverage-only refresh for tags restored from the session (no extraction, no Semantic call).
 *
 * @param {number} articleId
 * @param {number[]} keywordIds
 * @returns {Promise<object|null>} discovery-shaped `coverage`, or null when the request failed
 */
export async function refreshSemanticTagCoverage(articleId, keywordIds) {
    try {
        const result = await postJson(endpoint(articleId, 'discover'), { coverage_keyword_ids: keywordIds }, undefined);
        return result.ok ? (result.data?.data?.coverage ?? null) : null;
    } catch {
        return null;
    }
}

/**
 * @param {number} articleId
 * @param {{ content: string, tag: { label: string, phrases: Array<{ phrase: string }> }, existingInternal?: unknown[], signal?: AbortSignal }} options
 */
export async function findSemanticTagTargets(articleId, { content, tag, existingInternal = [], signal } = {}) {
    const result = await postJson(endpoint(articleId, 'targets'), {
        content,
        tag,
        existing_internal: existingInternal,
    }, signal);
    if (!result.ok) {
        throw Object.assign(new Error('semantic_tags_targets_failed'), { httpStatus: result.httpStatus });
    }

    return {
        status: String(result.data?.status ?? 'unavailable'),
        reason: result.data?.reason ?? null,
        data: result.data?.data ?? {},
    };
}

/**
 * Idempotent server-side; never throws for HTTP errors (caller decides retry).
 *
 * @param {number} articleId
 * @param {{ document_version: number, link: Record<string, unknown>, tag: Record<string, unknown> }} payload
 * @returns {Promise<{ ok: boolean, httpStatus: number, error: string|null, data: any }>}
 */
export async function confirmSemanticTag(articleId, payload) {
    try {
        const result = await postJson(endpoint(articleId, 'confirm'), payload, undefined);

        return {
            ok: result.ok,
            httpStatus: result.httpStatus,
            error: result.ok ? null : String(result.data?.error ?? 'confirm_failed'),
            data: result.data?.data ?? result.data ?? null,
        };
    } catch (error) {
        return { ok: false, httpStatus: 0, error: 'network_error', data: null };
    }
}

/**
 * Behavioral Learning V1 feedback batch. Never throws; `keepalive` lets a tab-hide / pagehide flush finish.
 *
 * @param {number} articleId
 * @param {{ batch_id: string, attempt: number, events: unknown[] }} payload
 * @param {{ keepalive?: boolean }} options
 * @returns {Promise<{ ok: boolean, httpStatus: number, data: any }>}
 */
export async function sendSemanticFeedback(articleId, payload, { keepalive = false } = {}) {
    try {
        const { response, data } = await seoArticleApiFetch(endpoint(articleId, 'feedback'), {
            method: 'POST',
            keepalive,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...(csrfToken() ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
            },
            body: JSON.stringify(payload),
        });

        return { ok: Boolean(response?.ok) && data?.success !== false, httpStatus: Number(response?.status ?? 0), data };
    } catch {
        return { ok: false, httpStatus: 0, data: null };
    }
}
