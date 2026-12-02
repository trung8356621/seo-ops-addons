import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChevronDown, ChevronUp, Crosshair, Link2, Loader2, Plus, RotateCcw, Search, X } from 'lucide-react';
import { t } from '../../utils/i18n';
import { getEditorCommandHost } from '../../utils/editorCommands';
import { getConfirmedDocumentVersion } from '../../utils/editorDocumentRevision';
import { requestEditorDocumentHtml } from '../../utils/editorDocumentHtml';
import {
    collectLiveEditorBlocks,
    highlightPhraseOccurrence,
    phraseOccurrenceKey,
    phraseOccurrencesInBlocks,
} from '../../utils/editorPhraseOccurrence';
import { confirmSemanticTag, discoverSemanticTags, findSemanticTagTargets } from '../../utils/semanticTagApi';
import { createSemanticTagFeedback, FEEDBACK_STATE } from '../../utils/semanticTagFeedback';
import {
    CHIP_PREVIEW_COUNT,
    addDraftMember,
    clientContentHash,
    draftTagPayload,
    draftTagsFromDiscovery,
    removeDraftMember,
    renameDraftMember,
    visibleDraftTags,
} from '../../utils/semanticTagDraft';
import { ensureInternalLinkPanelStyles } from './internalLinkPanelStyles';

/** Discovery results reused across panel remounts in this tab (key: article|site|language|content hash). */
const discoveryMemory = new Map();
const SESSION_PREFIX = 'seo-semantic-tags:';

function notify(title, body, status = 'warning') {
    window.dispatchEvent(new CustomEvent('seo-article-editor-notify', { detail: { title, body, status } }));
}

function readSession(articleId) {
    try {
        const raw = sessionStorage.getItem(`${SESSION_PREFIX}${articleId}`);
        const parsed = raw ? JSON.parse(raw) : null;
        return parsed && typeof parsed === 'object' ? parsed : null;
    } catch {
        return null;
    }
}

function writeSession(articleId, value) {
    try {
        sessionStorage.setItem(`${SESSION_PREFIX}${articleId}`, JSON.stringify(value));
    } catch {
        // storage full / disabled: memory cache only
    }
}

function membersSignature(tag) {
    return tag ? tag.members.map((m) => m.key).join('|') : '';
}

function errorText(code) {
    return reasonText('il_error_', code, 'il_error_generic');
}

/** `t()` returns the key itself when missing — fall back to a generic message instead of leaking codes. */
function reasonText(prefix, code, fallbackKey) {
    if (!code) {
        return t(fallbackKey);
    }
    const key = `${prefix}${code}`;
    const text = t(key);
    return text === key ? t(fallbackKey) : text;
}

/**
 * Every editor block from the editor state — collapsed sections are not mounted, so the DOM alone misses
 * them — with the live HTML of mounted blocks (the active TipTap block can be ahead of state).
 * Falls back to mounted slots when no editor host is bound.
 *
 * @returns {Array<{ id: string, content: string }>}
 */
function currentEditorBlocks() {
    const live = collectLiveEditorBlocks();
    const state = getEditorCommandHost()?.actions?.getBlocks?.();
    if (!Array.isArray(state) || state.length === 0) {
        return live;
    }
    const liveById = new Map(live.map((block) => [block.id, block.content]));

    return state
        .filter((block) => block && block.type !== 'image' && String(block.id ?? '') !== '')
        .map((block) => {
            const id = String(block.id);
            return { id, content: liveById.has(id) ? liveById.get(id) : String(block.content ?? '') };
        });
}

/** Highlight one occurrence; a block inside a collapsed section is revealed through the editor first. */
function revealAndHighlight(blockId, phrase, index) {
    const selector = `[data-seo-block-id="${CSS.escape(String(blockId))}"]`;
    if (document.querySelector(selector)) {
        highlightPhraseOccurrence(blockId, phrase, index);
        return;
    }
    getEditorCommandHost()?.actions?.revealBlock?.({ blockId });
    let tries = 0;
    const attempt = () => {
        const slot = document.querySelector(selector);
        // Revealing activates the block: wait for TipTap so the range is taken from the mounted editor.
        if (slot && (slot.querySelector('.ProseMirror') || tries >= 8)) {
            highlightPhraseOccurrence(blockId, phrase, index);
            return;
        }
        tries += 1;
        if (tries < 40) {
            window.setTimeout(attempt, 50);
        }
    };
    window.setTimeout(attempt, 50);
}

/**
 * Wait for the editor to report the inserted link (wrap path), or give up.
 *
 * @param {string} href
 * @param {number} timeoutMs
 * @returns {Promise<{ blockId: string, anchorText: string }|null>}
 */
function awaitInserted(href, timeoutMs = 2500) {
    return new Promise((resolve) => {
        const done = (value) => {
            window.removeEventListener('seo-editor-suggested-link-inserted', onInserted);
            window.clearTimeout(timer);
            resolve(value);
        };
        const onInserted = (event) => {
            if (String(event?.detail?.href ?? '').trim() === href) {
                done({
                    blockId: String(event.detail.blockId ?? ''),
                    anchorText: String(event.detail.anchor_text ?? event.detail.text ?? ''),
                });
            }
        };
        const timer = window.setTimeout(() => done(null), timeoutMs);
        window.addEventListener('seo-editor-suggested-link-inserted', onInserted);
    });
}

function FeedbackLine({ item, onRetry }) {
    if (!item) {
        return null;
    }
    const failed = [FEEDBACK_STATE.CONFIRM_FAILED, FEEDBACK_STATE.SAVE_CONFLICT, FEEDBACK_STATE.SAVE_FAILED].includes(item.state);
    const waitingLong = item.state === FEEDBACK_STATE.WAITING_SAVE && Date.now() - Number(item.createdAt ?? 0) > 30000;
    const cls = item.state === FEEDBACK_STATE.CONFIRMED ? ' is-ok' : (failed ? ' is-error' : '');

    return (
        <span className={`seo-il__feedback${cls}`} data-feedback-state={item.state}>
            {item.state === FEEDBACK_STATE.CONFIRMING || item.state === FEEDBACK_STATE.WAITING_SAVE
                ? <Loader2 size={11} className="animate-spin" aria-hidden />
                : null}
            {t(`il_feedback_${item.state}`)}
            {failed || waitingLong ? (
                <button type="button" className="seo-il__more" onClick={() => onRetry(item.id)}>
                    {t('il_feedback_retry')}
                </button>
            ) : null}
        </span>
    );
}

/**
 * Task 2B — Internal Link: Semantic Tags (draft groups) -> targets -> insert -> feedback after saved link.
 *
 * @param {{ articleId: number, siteId: number, language?: string, open: boolean, existingInternal: Array<{ text?: string, href?: string }> }} props
 */
export default function InternalLinkPanel({ articleId, siteId, language = '', open, existingInternal = [] }) {
    ensureInternalLinkPanelStyles();
    const [phase, setPhase] = useState('idle'); // idle | loading | ready | unavailable | error
    const [reason, setReason] = useState('');
    const [tags, setTags] = useState([]);
    const [contentStale, setContentStale] = useState(false);
    const [selectedRef, setSelectedRef] = useState('');
    const [query, setQuery] = useState('');
    const [expanded, setExpanded] = useState(false);
    const [editing, setEditing] = useState(null); // { key, value, error }
    const [memberError, setMemberError] = useState('');
    const [activeMember, setActiveMember] = useState('');
    const [confirmRefresh, setConfirmRefresh] = useState(false);
    const [targets, setTargets] = useState({}); // tagRef -> { loading, status, reason, results, signature, error }
    const [feedbackItems, setFeedbackItems] = useState([]);
    const [blocksTick, setBlocksTick] = useState(0);
    const [inserting, setInserting] = useState('');
    const cycleRef = useRef({});
    const located = useRef({}); // anchorKey -> { blockId, index }
    const requestSeq = useRef(0);
    const targetSeq = useRef({});
    const startedRef = useRef(false);
    const feedbackRef = useRef(null);
    const tagsRef = useRef(tags);
    tagsRef.current = tags;

    const cacheKeyFor = useCallback(
        (html) => `${articleId}|${siteId}|${language}|${clientContentHash(html)}`,
        [articleId, siteId, language],
    );

    // Feedback coordinator (confirm only after an acknowledged save).
    useEffect(() => {
        if (!articleId) {
            return undefined;
        }
        const feedback = createSemanticTagFeedback({
            articleId,
            confirm: (payload) => confirmSemanticTag(articleId, payload),
            getConfirmedVersion: getConfirmedDocumentVersion,
        });
        feedbackRef.current = feedback;
        const unsubscribe = feedback.subscribe(setFeedbackItems);

        return () => {
            unsubscribe();
            feedback.destroy();
            feedbackRef.current = null;
        };
    }, [articleId]);

    // Recount members whenever the editor republishes its blocks (no Semantic call, no clustering).
    useEffect(() => {
        const onLinksUpdated = (event) => {
            if (Array.isArray(event?.detail?.editor_blocks)) {
                setBlocksTick((tick) => tick + 1);
            }
        };
        window.addEventListener('seo-editor-links-updated', onLinksUpdated);

        return () => window.removeEventListener('seo-editor-links-updated', onLinksUpdated);
    }, []);

    const persistDraft = useCallback((nextTags, extra = {}) => {
        const session = readSession(articleId) ?? {};
        writeSession(articleId, { ...session, ...extra, tags: nextTags, savedAt: Date.now() });
    }, [articleId]);

    const applyTags = useCallback((nextTags) => {
        setTags(nextTags);
        persistDraft(nextTags);
    }, [persistDraft]);

    const runDiscover = useCallback(async ({ refresh = false } = {}) => {
        const seq = requestSeq.current + 1;
        requestSeq.current = seq;
        const requestArticle = articleId;
        setPhase('loading');
        setReason('');
        setConfirmRefresh(false);
        try {
            const html = await requestEditorDocumentHtml();
            const key = cacheKeyFor(html);
            let result = refresh ? null : discoveryMemory.get(key) ?? null;
            if (!result) {
                result = await discoverSemanticTags(articleId, { content: html, refresh });
            }
            // A late answer for an older request / another article never overwrites the current state.
            if (seq !== requestSeq.current || requestArticle !== articleId) {
                return;
            }
            if (result.status === 'ok' || result.status === 'empty') {
                discoveryMemory.set(key, result);
            }
            const nextTags = draftTagsFromDiscovery(result.data);
            setTags(nextTags);
            setContentStale(false);
            setTargets({});
            located.current = {};
            setSelectedRef((current) => (nextTags.some((tag) => tag.ref === current) ? current : (nextTags[0]?.ref ?? '')));
            writeSession(articleId, { key, tags: nextTags, status: result.status, savedAt: Date.now() });
            if (result.status === 'unavailable') {
                setPhase('unavailable');
                setReason(String(result.reason ?? ''));
                return;
            }
            setPhase('ready');
            setReason(String(result.reason ?? ''));
        } catch {
            if (seq === requestSeq.current) {
                setPhase('error');
            }
        }
    }, [articleId, cacheKeyFor]);

    // Discover only when the user opens Internal Link for the first time (never on Editor open).
    useEffect(() => {
        if (!open || startedRef.current || !articleId) {
            return;
        }
        startedRef.current = true;
        void (async () => {
            const session = readSession(articleId);
            const html = await requestEditorDocumentHtml();
            const key = cacheKeyFor(html);
            if (session && Array.isArray(session.tags) && session.tags.length > 0 && session.status !== 'unavailable') {
                // Same content: reuse. Changed content with user edits: keep the edits, verify on action.
                const edited = session.tags.some((tag) => tag.edited);
                if (session.key === key || edited) {
                    setTags(session.tags);
                    setSelectedRef(session.tags[0]?.ref ?? '');
                    setContentStale(session.key !== key);
                    setPhase('ready');
                    return;
                }
            }
            await runDiscover();
        })();
    }, [open, articleId, cacheKeyFor, runDiscover]);

    const onRefresh = () => {
        if (tags.some((tag) => tag.edited) && !confirmRefresh) {
            setConfirmRefresh(true);
            return;
        }
        void runDiscover({ refresh: true });
    };

    const view = useMemo(() => visibleDraftTags(tags, { query, expanded }), [tags, query, expanded]);
    const selected = useMemo(() => tags.find((tag) => tag.ref === selectedRef) ?? null, [tags, selectedRef]);

    const memberCounts = useMemo(() => {
        const out = {};
        if (!selected) {
            return out;
        }
        const blocks = currentEditorBlocks();
        for (const member of selected.members) {
            const found = phraseOccurrencesInBlocks(blocks, member.phrase);
            out[member.key] = { unlinked: found.unlinked, linked: found.linked };
        }
        return out;
        // eslint-disable-next-line react-hooks/exhaustive-deps -- blocksTick refreshes counts after editor scans
    }, [selected, blocksTick]);

    const locateMember = (member) => {
        setActiveMember(member.key);
        const occurrences = phraseOccurrencesInBlocks(currentEditorBlocks(), member.phrase).occurrences;
        if (occurrences.length === 0) {
            notify(t('il_locate_title'), t('il_locate_none', { phrase: member.phrase }));
            return;
        }
        const cycle = Number(cycleRef.current[member.key] ?? 0);
        cycleRef.current[member.key] = cycle + 1;
        const hit = occurrences[cycle % occurrences.length];
        located.current[member.key] = { blockId: hit.blockId, index: hit.index };
        revealAndHighlight(hit.blockId, member.phrase, hit.index);
    };

    const commitEdit = () => {
        if (!editing || !selected) {
            return;
        }
        const { tags: next, error } = renameDraftMember(tags, selected.ref, editing.key, editing.value, currentEditorBlocks());
        if (error) {
            setEditing({ ...editing, error: errorText(error) });
            return;
        }
        setEditing(null);
        applyTags(next);
    };

    const addSelection = () => {
        if (!selected) {
            return;
        }
        const selection = window.getSelection?.();
        const text = String(selection?.toString?.() ?? '').replace(/\s+/g, ' ').trim();
        const anchorNode = selection?.anchorNode ?? null;
        const anchorEl = anchorNode && anchorNode.nodeType === 3 ? anchorNode.parentElement : anchorNode;
        if (text === '' || !anchorEl?.closest?.('[data-seo-block-id]')) {
            setMemberError(t('il_add_selection_empty'));
            return;
        }
        const { tags: next, error } = addDraftMember(tags, selected.ref, text, currentEditorBlocks());
        if (error) {
            setMemberError(errorText(error));
            return;
        }
        setMemberError('');
        applyTags(next);
    };

    const searchTargets = async (tag) => {
        const seq = (targetSeq.current[tag.ref] ?? 0) + 1;
        targetSeq.current[tag.ref] = seq;
        const signature = membersSignature(tag);
        setTargets((prev) => ({ ...prev, [tag.ref]: { ...(prev[tag.ref] ?? {}), loading: true, error: null } }));
        try {
            const html = await requestEditorDocumentHtml();
            const result = await findSemanticTagTargets(articleId, {
                content: html,
                tag: draftTagPayload(tag), // current (edited) members, never the discovery snapshot
                existingInternal: (existingInternal ?? []).map((row) => ({ href: row?.href ?? '', text: row?.text ?? '' })),
            });
            if (seq !== targetSeq.current[tag.ref]) {
                return;
            }
            setTargets((prev) => ({
                ...prev,
                [tag.ref]: {
                    loading: false,
                    status: result.status,
                    reason: result.reason,
                    results: Array.isArray(result.data?.results) ? result.data.results : [],
                    signature,
                    error: null,
                },
            }));
        } catch {
            if (seq === targetSeq.current[tag.ref]) {
                setTargets((prev) => ({ ...prev, [tag.ref]: { ...(prev[tag.ref] ?? {}), loading: false, error: 'request_failed' } }));
            }
        }
    };

    const locateAnchor = (phrase) => {
        const key = phraseOccurrenceKey(phrase);
        const occurrences = phraseOccurrencesInBlocks(currentEditorBlocks(), phrase).occurrences;
        if (occurrences.length === 0) {
            notify(t('il_locate_title'), t('il_locate_none', { phrase }));
            return;
        }
        const cycle = Number(cycleRef.current[`a:${key}`] ?? 0);
        cycleRef.current[`a:${key}`] = cycle + 1;
        const hit = occurrences[cycle % occurrences.length];
        located.current[key] = { blockId: hit.blockId, index: hit.index };
        revealAndHighlight(hit.blockId, phrase, hit.index);
    };

    const insertLink = async (tag, target, anchor) => {
        const href = String(target?.url ?? '').trim();
        const phrase = String(anchor?.phrase ?? '').trim();
        const key = phraseOccurrenceKey(phrase);
        const rowKey = `${tag.ref}|${target.target_article_id}|${key}`;
        if (href === '' || key === '' || inserting !== '') {
            return;
        }
        // 1. Re-verify against the CURRENT article (content may have changed since targets were fetched).
        const occurrences = phraseOccurrencesInBlocks(currentEditorBlocks(), phrase).occurrences;
        const remembered = located.current[key];
        const occurrence = (remembered && occurrences.find((o) => o.blockId === remembered.blockId && o.index === remembered.index))
            ?? occurrences[0] ?? null;
        if (!occurrence) {
            notify(t('il_insert_title'), t('il_insert_no_occurrence', { phrase }));
            return;
        }
        setInserting(rowKey);
        const baseVersion = getConfirmedDocumentVersion();
        const detail = {
            text: occurrence.matchedText,
            href,
            blockId: occurrence.blockId,
            block_id: occurrence.blockId,
            occurrence_index: occurrence.index,
            insert_mode: 'wrap',
            link_occurrence_mode: 'unlinked',
            matched_phrase: occurrence.matchedText,
        };
        // 2. Insert through the existing editor command (same wrap path + autosave as other link inserts).
        const waitInserted = awaitInserted(href);
        const actions = getEditorCommandHost()?.actions;
        if (typeof actions?.insertSuggestedLink === 'function') {
            actions.insertSuggestedLink(detail);
        } else {
            window.dispatchEvent(new CustomEvent('seo-editor-insert-suggested-link', { detail }));
        }
        const inserted = await waitInserted;
        setInserting('');
        delete located.current[key];
        if (!inserted) {
            return; // editor already notified (read-only / not found); no feedback without a link
        }
        // 3–7. Feedback waits for the acknowledged save, then confirm (server re-checks saved content).
        feedbackRef.current?.enqueue({
            baseVersion,
            label: inserted.anchorText || occurrence.matchedText,
            rowKey,
            link: {
                href,
                anchor_text: inserted.anchorText || occurrence.matchedText,
                target_article_id: Number(target.target_article_id),
            },
            tag: draftTagPayload(tag),
        });
    };

    const feedbackByRow = useMemo(() => {
        const map = {};
        for (const item of feedbackItems) {
            const anchorKey = phraseOccurrenceKey(String(item.link?.anchor_text ?? ''));
            map[`${item.link?.target_article_id}|${anchorKey}`] = item;
        }
        return map;
    }, [feedbackItems]);

    const retryFeedback = (id) => feedbackRef.current?.retry(id);

    if (!open) {
        return null;
    }

    const selectedTargets = selected ? targets[selected.ref] : null;
    const targetsStale = Boolean(selected && selectedTargets?.results && selectedTargets.signature !== membersSignature(selected));
    const openFeedback = feedbackItems.filter((item) => item.state !== FEEDBACK_STATE.CONFIRMED);

    return (
        <div className="seo-il" data-internal-link-panel>
            <div className="seo-il__toolbar">
                <input
                    type="search"
                    className="seo-il__search"
                    placeholder={t('il_search_placeholder')}
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    aria-label={t('il_search_placeholder')}
                    disabled={phase === 'loading'}
                />
                <button
                    type="button"
                    className="seo-il__icon-btn"
                    onClick={onRefresh}
                    disabled={phase === 'loading'}
                    title={t('il_refresh_title')}
                >
                    {phase === 'loading' ? <Loader2 size={13} className="animate-spin" aria-hidden /> : <RotateCcw size={13} aria-hidden />}
                    {t('il_refresh')}
                </button>
            </div>

            {confirmRefresh ? (
                <p className="seo-il__note is-error" role="alert">
                    {t('il_refresh_confirm')}{' '}
                    <button type="button" className="seo-il__more" onClick={() => void runDiscover({ refresh: true })}>{t('il_refresh_confirm_yes')}</button>{' '}
                    <button type="button" className="seo-il__more" onClick={() => setConfirmRefresh(false)}>{t('il_cancel')}</button>
                </p>
            ) : null}
            {phase === 'loading' ? <p className="seo-il__note" role="status" data-il-phase="loading">{t('il_discover_loading')}</p> : null}
            {phase === 'unavailable' || phase === 'error' ? (
                <p className="seo-il__note is-error" role="alert" data-il-phase={phase}>
                    {t('il_semantic_unavailable')}{' '}
                    <button type="button" className="seo-il__more" onClick={() => void runDiscover({ refresh: true })}>{t('il_retry')}</button>
                </p>
            ) : null}
            {contentStale && phase === 'ready' ? <p className="seo-il__note">{t('il_content_changed')}</p> : null}

            {phase === 'ready' && tags.length === 0 ? <p className="seo-il__note">{reasonText('il_empty_', reason, 'il_empty')}</p> : null}

            {tags.length > 0 && phase !== 'loading' ? (
                <>
                    <div className="seo-il__chips" role="listbox" aria-label={t('il_tags_label')}>
                        {view.visible.map((tag) => (
                            <button
                                key={tag.ref}
                                type="button"
                                role="option"
                                aria-selected={tag.ref === selectedRef}
                                className={`seo-il__chip${tag.ref === selectedRef ? ' is-active' : ''}${tag.edited ? ' is-edited' : ''}`}
                                title={tag.members.map((m) => m.phrase).join(', ')}
                                onClick={() => { setSelectedRef(tag.ref); setEditing(null); setMemberError(''); }}
                            >
                                <span>{tag.label}</span>
                                <span className="seo-il__chip-count">{tag.members.length}</span>
                            </button>
                        ))}
                        {view.total === 0 ? <p className="seo-il__note">{t('il_search_none')}</p> : null}
                    </div>
                    {query === '' && (view.hidden > 0 || (expanded && tags.length > CHIP_PREVIEW_COUNT)) ? (
                        <button type="button" className="seo-il__more" onClick={() => setExpanded((value) => !value)}>
                            {expanded
                                ? <><ChevronUp size={12} aria-hidden /> {t('il_show_less')}</>
                                : <><ChevronDown size={12} aria-hidden /> {t('il_show_more', { count: view.hidden })}</>}
                        </button>
                    ) : null}
                </>
            ) : null}

            {selected && phase !== 'loading' ? (
                <div className="seo-il__tag" data-selected-tag={selected.ref}>
                    <div className="seo-il__tag-head">
                        <span>{selected.label}</span>
                        <button
                            type="button"
                            className="seo-il__icon-btn"
                            title={t('il_add_selection_title')}
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={addSelection}
                        >
                            <Plus size={12} aria-hidden /> {t('il_add_selection')}
                        </button>
                    </div>
                    {memberError ? <p className="seo-il__note is-error" role="alert">{memberError}</p> : null}
                    <ul className="seo-il__members">
                        {selected.members.map((member) => {
                            const count = memberCounts[member.key] ?? { unlinked: 0, linked: 0 };
                            const isEditing = editing?.key === member.key;
                            return (
                                <li key={member.key} className="seo-il__member">
                                    {isEditing ? (
                                        <input
                                            className="seo-il__member-input"
                                            value={editing.value}
                                            autoFocus
                                            aria-label={t('il_edit_member')}
                                            onChange={(event) => setEditing({ ...editing, value: event.target.value, error: null })}
                                            onKeyDown={(event) => {
                                                if (event.key === 'Enter') {
                                                    event.preventDefault();
                                                    commitEdit();
                                                } else if (event.key === 'Escape') {
                                                    event.preventDefault();
                                                    setEditing(null);
                                                }
                                            }}
                                            onBlur={() => setEditing(null)}
                                        />
                                    ) : (
                                        <button
                                            type="button"
                                            className={`seo-il__member-text${activeMember === member.key ? ' is-active' : ''}${count.unlinked === 0 ? ' is-zero' : ''}`}
                                            title={t('il_member_hint')}
                                            onClick={() => locateMember(member)}
                                            onDoubleClick={() => setEditing({ key: member.key, value: member.phrase, error: null })}
                                        >
                                            {member.phrase}
                                        </button>
                                    )}
                                    {!isEditing ? (
                                        <span className="seo-il__member-count" title={t('il_member_count_title', { unlinked: count.unlinked, linked: count.linked })}>
                                            {count.unlinked}{count.linked > 0 ? ` · ${count.linked}🔗` : ''}
                                        </span>
                                    ) : null}
                                    <button
                                        type="button"
                                        className="seo-il__x"
                                        aria-label={t('il_remove_member', { phrase: member.phrase })}
                                        title={t('il_remove_member', { phrase: member.phrase })}
                                        onMouseDown={(event) => event.preventDefault()}
                                        onClick={() => applyTags(removeDraftMember(tags, selected.ref, member.key))}
                                    >
                                        <X size={12} aria-hidden />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    {editing?.error ? <p className="seo-il__note is-error" role="alert">{editing.error}</p> : null}

                    <button
                        type="button"
                        className="seo-il__icon-btn is-primary"
                        disabled={selectedTargets?.loading || selected.members.length === 0}
                        onClick={() => void searchTargets(selected)}
                    >
                        {selectedTargets?.loading ? <Loader2 size={13} className="animate-spin" aria-hidden /> : <Search size={13} aria-hidden />}
                        {selectedTargets?.loading ? t('il_targets_loading') : t('il_find_targets')}
                    </button>

                    {selectedTargets?.error ? (
                        <p className="seo-il__note is-error" role="alert">
                            {t('il_semantic_unavailable')}{' '}
                            <button type="button" className="seo-il__more" onClick={() => void searchTargets(selected)}>{t('il_retry')}</button>
                        </p>
                    ) : null}
                    {targetsStale ? <p className="seo-il__note is-error">{t('il_targets_stale')}</p> : null}
                    {selectedTargets && !selectedTargets.loading && !selectedTargets.error && !targetsStale ? (
                        selectedTargets.status === 'unavailable' ? (
                            <p className="seo-il__note is-error" role="alert">
                                {t('il_semantic_unavailable')}{' '}
                                <button type="button" className="seo-il__more" onClick={() => void searchTargets(selected)}>{t('il_retry')}</button>
                            </p>
                        ) : (selectedTargets.results ?? []).length === 0 ? (
                            <p className="seo-il__note">{reasonText('il_targets_empty_', selectedTargets.reason, 'il_targets_empty')}</p>
                        ) : (
                            <ul className="seo-il__targets" data-il-targets>
                                {selectedTargets.results.map((target) => (
                                    <li key={target.target_article_id} className="seo-il__target">
                                        <span className="seo-il__target-title">{target.title}</span>
                                        <a className="seo-il__target-url" href={target.url} target="_blank" rel="noreferrer" title={target.url}>{target.url}</a>
                                        {(target.anchors ?? []).map((anchor) => {
                                            const anchorKey = phraseOccurrenceKey(anchor.phrase);
                                            const rowKey = `${selected.ref}|${target.target_article_id}|${anchorKey}`;
                                            const fb = feedbackByRow[`${target.target_article_id}|${anchorKey}`];
                                            return (
                                                <div key={anchorKey} className="seo-il__anchor">
                                                    <div className="seo-il__anchor-row">
                                                        <span className="seo-il__anchor-phrase" title={anchor.phrase}>{anchor.phrase}</span>
                                                        <span className="seo-il__anchor-actions">
                                                            <button type="button" className="seo-il__icon-btn" title={t('il_locate_anchor')} onClick={() => locateAnchor(anchor.phrase)}>
                                                                <Crosshair size={12} aria-hidden />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="seo-il__icon-btn is-primary"
                                                                disabled={inserting !== '' || Boolean(fb)}
                                                                onClick={() => void insertLink(selected, target, anchor)}
                                                            >
                                                                {inserting === rowKey ? <Loader2 size={12} className="animate-spin" aria-hidden /> : <Link2 size={12} aria-hidden />}
                                                                {t('il_insert')}
                                                            </button>
                                                        </span>
                                                    </div>
                                                    {anchor.context ? <span className="seo-il__anchor-context">{anchor.context}</span> : null}
                                                    <FeedbackLine item={fb} onRetry={retryFeedback} />
                                                </div>
                                            );
                                        })}
                                    </li>
                                ))}
                            </ul>
                        )
                    ) : null}
                </div>
            ) : null}

            {openFeedback.filter((item) => !(selectedTargets?.results ?? []).some((target) => feedbackByRow[`${target.target_article_id}|${phraseOccurrenceKey(String(item.link?.anchor_text ?? ''))}`] === item)).map((item) => (
                <p key={item.id} className="seo-il__note">
                    «{item.label}» <FeedbackLine item={item} onRetry={retryFeedback} />
                </p>
            ))}
        </div>
    );
}
