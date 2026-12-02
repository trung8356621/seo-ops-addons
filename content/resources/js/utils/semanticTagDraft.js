/**
 * Task 2B — temporary (draft) Semantic Tag groups in the Internal Link panel.
 *
 * Pure state helpers: nothing here writes the database or edits the article. A group edit only changes the
 * draft; the database is written by confirm after a saved link (semanticTagFeedback).
 */
import { phraseOccurrenceKey, phraseOccurrencesInBlocks } from './editorPhraseOccurrence.js';

export const CHIP_PREVIEW_COUNT = 6;

/**
 * Discovery payload -> draft tags (all groups kept; order = server rank: specific before generic).
 *
 * @param {{ candidates?: any[], tags?: any[] }} data
 * @returns {Array<{ ref: string, label: string, rankScore: number, persistedTagId: number|null, edited: boolean,
 *   members: Array<{ key: string, phrase: string, ref: string|null, sources: string[], keywordId: number|null, origin: 'discovered'|'user' }> }>}
 */
export function draftTagsFromDiscovery(data) {
    const byRef = new Map();
    for (const candidate of Array.isArray(data?.candidates) ? data.candidates : []) {
        byRef.set(String(candidate?.ref ?? ''), candidate);
    }

    return (Array.isArray(data?.tags) ? data.tags : []).map((tag) => {
        const seen = new Set();
        const members = [];
        for (const ref of Array.isArray(tag?.member_refs) ? tag.member_refs : []) {
            const candidate = byRef.get(String(ref));
            const phrase = String(candidate?.phrase ?? '').trim();
            const key = phraseOccurrenceKey(phrase);
            if (key === '' || seen.has(key)) {
                continue;
            }
            seen.add(key);
            members.push({
                key,
                phrase,
                ref: String(ref),
                sources: Array.isArray(candidate?.sources) ? candidate.sources : [],
                keywordId: candidate?.keyword_id != null ? Number(candidate.keyword_id) : null,
                origin: 'discovered',
            });
        }

        return {
            ref: String(tag?.ref ?? ''),
            label: String(tag?.persisted_tag_label ?? tag?.label ?? members[0]?.phrase ?? '').trim(),
            rankScore: Number(tag?.rank_score ?? 0) || 0,
            persistedTagId: tag?.persisted_tag_id != null ? Number(tag.persisted_tag_id) : null,
            edited: false,
            members,
        };
    }).filter((tag) => tag.ref !== '' && tag.members.length > 0);
}

/**
 * Occurrence check for a phrase against the CURRENT article blocks.
 *
 * @param {Array<{ id?: string, type?: string, content?: string }>} blocks
 * @param {string} phrase
 * @returns {{ ok: boolean, key: string, unlinked: number, linked: number, reason: string|null }}
 */
export function verifyMemberPhrase(blocks, phrase) {
    const text = String(phrase ?? '').replace(/\s+/g, ' ').trim();
    const key = phraseOccurrenceKey(text);
    if (key === '') {
        return { ok: false, key, unlinked: 0, linked: 0, reason: 'empty' };
    }
    if (key.split(' ').length > 8 || key.length > 120) {
        return { ok: false, key, unlinked: 0, linked: 0, reason: 'too_long' };
    }
    const found = phraseOccurrencesInBlocks(blocks, text);
    if (found.unlinked + found.linked === 0) {
        return { ok: false, key, unlinked: 0, linked: 0, reason: 'not_in_article' };
    }

    return { ok: true, key, unlinked: found.unlinked, linked: found.linked, reason: null };
}

/**
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {string} tagRef
 * @param {(tag: any) => any} fn
 */
function patchTag(tags, tagRef, fn) {
    return tags.map((tag) => (tag.ref === tagRef ? { ...fn(tag), edited: true } : tag));
}

/**
 * Inline edit of one member. Returns { tags, error }; tags unchanged when invalid.
 *
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {string} tagRef
 * @param {string} memberKey
 * @param {string} nextPhrase
 * @param {Array<{ id?: string, type?: string, content?: string }>} blocks
 */
export function renameDraftMember(tags, tagRef, memberKey, nextPhrase, blocks) {
    const check = verifyMemberPhrase(blocks, nextPhrase);
    if (!check.ok) {
        return { tags, error: check.reason };
    }
    const tag = tags.find((row) => row.ref === tagRef);
    if (!tag) {
        return { tags, error: 'tag_missing' };
    }
    if (check.key !== memberKey && tag.members.some((m) => m.key === check.key)) {
        return { tags, error: 'duplicate' };
    }
    const phrase = String(nextPhrase).replace(/\s+/g, ' ').trim();

    return {
        tags: patchTag(tags, tagRef, (row) => ({
            ...row,
            members: row.members.map((m) => (m.key === memberKey
                ? { ...m, key: check.key, phrase, ref: check.key === m.key ? m.ref : null, keywordId: check.key === m.key ? m.keywordId : null, origin: check.key === m.key ? m.origin : 'user' }
                : m)),
        })),
        error: null,
    };
}

/**
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {string} tagRef
 * @param {string} memberKey
 */
export function removeDraftMember(tags, tagRef, memberKey) {
    return patchTag(tags, tagRef, (row) => ({ ...row, members: row.members.filter((m) => m.key !== memberKey) }));
}

/**
 * Add a phrase selected in the article. Returns { tags, error }.
 *
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {string} tagRef
 * @param {string} phrase
 * @param {Array<{ id?: string, type?: string, content?: string }>} blocks
 */
export function addDraftMember(tags, tagRef, phrase, blocks) {
    const check = verifyMemberPhrase(blocks, phrase);
    if (!check.ok) {
        return { tags, error: check.reason };
    }
    const tag = tags.find((row) => row.ref === tagRef);
    if (!tag) {
        return { tags, error: 'tag_missing' };
    }
    if (tag.members.some((m) => m.key === check.key)) {
        return { tags, error: 'duplicate' };
    }
    const text = String(phrase).replace(/\s+/g, ' ').trim();

    return {
        tags: patchTag(tags, tagRef, (row) => ({
            ...row,
            members: [...row.members, { key: check.key, phrase: text, ref: null, sources: ['user'], keywordId: null, origin: 'user' }],
        })),
        error: null,
    };
}

/**
 * Search + preview window. Search matches label or any member; nothing is dropped from state.
 *
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {{ query?: string, expanded?: boolean, previewCount?: number }} options
 * @returns {{ visible: ReturnType<typeof draftTagsFromDiscovery>, total: number, hidden: number }}
 */
export function visibleDraftTags(tags, { query = '', expanded = false, previewCount = CHIP_PREVIEW_COUNT } = {}) {
    const needle = phraseOccurrenceKey(query);
    const matched = needle === ''
        ? tags
        : tags.filter((tag) => phraseOccurrenceKey(tag.label).includes(needle)
            || tag.members.some((m) => m.key.includes(needle)));
    const limit = expanded || needle !== '' ? matched.length : Math.min(previewCount, matched.length);

    return { visible: matched.slice(0, limit), total: matched.length, hidden: matched.length - limit };
}

/**
 * Payload for targets/confirm: always the CURRENT draft members (never the discovery snapshot).
 *
 * @param {ReturnType<typeof draftTagsFromDiscovery>[number]} tag
 */
export function draftTagPayload(tag) {
    return {
        label: tag.label,
        persisted_tag_id: tag.persistedTagId,
        phrases: tag.members.map((m) => ({ phrase: m.phrase, source: m.origin === 'user' ? 'user' : 'discovered' })),
    };
}

/**
 * FNV-1a over the editor HTML — client cache identity (server keeps its own sha256 content_hash).
 *
 * @param {string} text
 * @returns {string}
 */
export function clientContentHash(text) {
    const source = String(text ?? '');
    let hash = 2166136261;
    for (let i = 0; i < source.length; i += 1) {
        hash ^= source.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }

    return `${source.length}:${(hash >>> 0).toString(16)}`;
}
