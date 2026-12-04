/**
 * Task 2B — temporary (draft) Semantic Tag groups in the Internal Link panel.
 *
 * Pure state helpers: nothing here writes the database or edits the article. A group edit only changes the
 * draft; the database is written by confirm after a saved link (semanticTagFeedback).
 */
import { phraseInBlocksText, phraseOccurrenceKey, phraseOccurrencesInBlocks } from './editorPhraseOccurrence.js';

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

        const label = String(tag?.persisted_tag_label ?? tag?.label ?? members[0]?.phrase ?? '').trim();

        return {
            ref: String(tag?.ref ?? ''),
            key: tagLabelKey(label),
            label,
            rankScore: Number(tag?.rank_score ?? 0) || 0,
            persistedTagId: tag?.persisted_tag_id != null ? Number(tag.persisted_tag_id) : null,
            edited: false,
            custom: false,
            // Discovered members: baseline for phrase feedback (remove = neg, add of a new phrase = pos).
            originKeys: members.map((m) => m.key),
            members,
        };
    }).filter((tag) => tag.ref !== '' && tag.members.length > 0);
}

/** Tag identity = server SemanticTagLabelKey::of (NFC, single spaces, lowercase, diacritics kept). */
export function tagLabelKey(label) {
    return String(label ?? '').normalize('NFC').replace(/\s+/g, ' ').trim().toLowerCase();
}

/** @param {ReturnType<typeof draftTagsFromDiscovery>} tags */
export function findTagByLabel(tags, label) {
    const key = tagLabelKey(label);
    return key === '' ? null : tags.find((tag) => (tag.key ?? tagLabelKey(tag.label)) === key) ?? null;
}

/**
 * Custom Semantic Tag from the editor's own knowledge. The label is a topic, not an anchor: it is never added
 * as a member automatically and needs no occurrence. Members are added from the editor selection.
 *
 * @param {string} label
 */
export function createCustomDraftTag(label) {
    const text = String(label ?? '').normalize('NFC').replace(/\s+/g, ' ').trim().slice(0, 120);
    const key = tagLabelKey(text);

    return { ref: `c:${key}`, key, label: text, rankScore: 0, persistedTagId: null, edited: true, custom: true, originKeys: [], members: [] };
}

/**
 * Phrase feedback state relative to the discovered group: a discovered member removed = "neg", a new phrase
 * added = "pos", anything back to its discovered state = "none" (nothing learned, nothing sent).
 *
 * @param {{ originKeys?: string[] }} tag
 * @param {string} phraseKey
 * @param {boolean} present
 * @returns {'pos'|'neg'|'none'}
 */
export function phraseFeedbackState(tag, phraseKey, present) {
    const original = (tag?.originKeys ?? []).includes(phraseKey);
    if (present && !original) {
        return 'pos';
    }
    if (!present && original) {
        return 'neg';
    }
    return 'none';
}

/**
 * Re-apply this article's saved decisions (server memory) to fresh discovery: custom tags come back with their
 * phrases, phrase edits are replayed on discovered groups. Dismissed tags are returned as keys (hidden, not
 * deleted, so the editor can restore them).
 *
 * @param {ReturnType<typeof draftTagsFromDiscovery>} tags
 * @param {{ dismissed_tags?: Array<{ key: string }>, custom_tags?: Array<{ label: string, phrases?: string[] }>, phrase_edits?: Array<{ tag_key: string, phrase: string, state: string }> }|null|undefined} memory
 * @returns {{ tags: ReturnType<typeof draftTagsFromDiscovery>, dismissedKeys: string[] }}
 */
export function applyArticleMemory(tags, memory) {
    let next = [...tags];
    for (const custom of Array.isArray(memory?.custom_tags) ? memory.custom_tags : []) {
        if (findTagByLabel(next, custom?.label)) {
            continue;
        }
        const tag = createCustomDraftTag(custom?.label);
        if (tag.key === '') {
            continue;
        }
        const seen = new Set();
        tag.members = (Array.isArray(custom?.phrases) ? custom.phrases : []).map((phrase) => String(phrase ?? '').trim())
            .filter((phrase) => {
                const key = phraseOccurrenceKey(phrase);
                if (key === '' || seen.has(key)) {
                    return false;
                }
                seen.add(key);
                return true;
            })
            .map((phrase) => ({ key: phraseOccurrenceKey(phrase), phrase, ref: null, sources: ['user'], keywordId: null, origin: 'user' }));
        next.push(tag);
    }
    for (const edit of Array.isArray(memory?.phrase_edits) ? memory.phrase_edits : []) {
        const tag = next.find((row) => !row.custom && row.key === tagLabelKey(edit?.tag_key));
        const phrase = String(edit?.phrase ?? '').trim();
        const key = phraseOccurrenceKey(phrase);
        if (!tag || key === '') {
            continue;
        }
        const has = tag.members.some((m) => m.key === key);
        if (edit.state === 'neg' && has) {
            next = next.map((row) => (row === tag ? { ...row, edited: true, members: row.members.filter((m) => m.key !== key) } : row));
        } else if (edit.state === 'pos' && !has) {
            next = next.map((row) => (row === tag
                ? { ...row, edited: true, members: [...row.members, { key, phrase, ref: null, sources: ['user'], keywordId: null, origin: 'user' }] }
                : row));
        }
    }
    const dismissedKeys = (Array.isArray(memory?.dismissed_tags) ? memory.dismissed_tags : [])
        .map((tag) => tagLabelKey(tag?.key ?? tag?.label)).filter((key) => key !== '');

    return { tags: next, dismissedKeys };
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
    // Presence only: linked, heading or split by inline markup still counts as "in the article".
    if (found.unlinked + found.linked + found.heading === 0 && !phraseInBlocksText(blocks, text)) {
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
        ...(tag.custom ? { custom: true } : {}),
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

const PRIORITY_RANK = { high: 0, medium: 1, normal: 2 };

/**
 * Internal Link coverage priority of one tag (UI order + colour only; never filters a tag or a target).
 *
 * Relevance decides the candidates, coverage only ranks inside them:
 * - searched tag (results for the CURRENT members): the Semantic target results, with `inbound_sources` from the
 *   targets endpoint;
 * - otherwise: the focus articles of the members' Keywords from discovery `coverage.keyword_targets`.
 * A target the LIVE editor already links (`isLinked(url)`, saved or not) is not a candidate; counts never include
 * this article, so inserting / removing a link updates the priority at once without a new request.
 * Level from the least-covered candidate: 0 distinct linking articles = high, ≤ medium_max = medium.
 * `reason`: 'no_data' (no Internal Link data — never shown as 0) or 'no_candidate' (no relevant target known).
 *
 * @param {{ members: Array<{ keywordId?: number|null }> }} tag
 * @param {{ available?: boolean|null, medium_max?: number, keyword_targets?: Record<string, number[]>, inbound?: Record<string, number> }|null|undefined} coverage
 * @param {{ results?: any[], coverageAvailable?: boolean|null, loading?: boolean, error?: string|null }|null|undefined} searched  only when its signature matches the tag
 * @param {(url: string) => boolean} [isLinked]  live editor Internal Link check
 * @returns {{ level: 'high'|'medium'|'normal', source: 'targets'|'keywords'|null, minInbound: number|null, candidates: number, reason: 'no_data'|'no_candidate'|null }}
 */
export function tagLinkPriority(tag, coverage, searched = null, isLinked = () => false) {
    const mediumMax = Math.max(1, Number(coverage?.medium_max ?? 2) || 2);
    let source = null;
    let available = null;
    let counts = [];
    let candidates = 0;
    if (searched && !searched.loading && !searched.error && Array.isArray(searched.results)) {
        const open = searched.results.filter((row) => !isLinked(String(row?.url ?? '')));
        source = 'targets';
        candidates = open.length;
        available = searched.coverageAvailable ?? null;
        counts = open.map((row) => row?.inbound_sources).filter((n) => Number.isFinite(n));
    } else {
        const ids = new Set();
        for (const member of tag?.members ?? []) {
            for (const id of coverage?.keyword_targets?.[String(member?.keywordId ?? '')] ?? []) {
                if (!isLinked(String(coverage?.urls?.[String(id)] ?? ''))) {
                    ids.add(String(id));
                }
            }
        }
        source = 'keywords';
        candidates = ids.size;
        available = coverage?.available ?? null;
        counts = [...ids].map((id) => coverage?.inbound?.[id]).filter((n) => Number.isFinite(n));
    }
    if (candidates === 0) {
        return { level: 'normal', source, minInbound: null, candidates: 0, reason: 'no_candidate' };
    }
    if (available !== true || counts.length === 0) {
        return { level: 'normal', source, minInbound: null, candidates, reason: 'no_data' };
    }
    const minInbound = Math.min(...counts);
    const level = minInbound === 0 ? 'high' : (minInbound <= mediumMax ? 'medium' : 'normal');

    return { level, source, minInbound, candidates, reason: null };
}

/**
 * Stable sort: high → medium → normal; the existing order (custom first, then server rank) is kept inside a level.
 *
 * @template T
 * @param {T[]} tags
 * @param {(tag: T) => { level: string }} priorityOf
 * @returns {T[]}
 */
export function sortTagsByLinkPriority(tags, priorityOf) {
    return tags
        .map((tag, index) => ({ tag, index, rank: PRIORITY_RANK[priorityOf(tag)?.level] ?? PRIORITY_RANK.normal }))
        .sort((a, b) => a.rank - b.rank || a.index - b.index)
        .map((row) => row.tag);
}
