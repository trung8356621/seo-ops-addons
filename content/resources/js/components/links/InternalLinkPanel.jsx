import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChevronDown, ChevronUp, Crosshair, Eye, Link2, Loader2, Plus, Repeat, RotateCcw, Search, Unlink, X } from 'lucide-react';
import { t } from '../../utils/i18n';
import { getEditorCommandHost } from '../../utils/editorCommands';
import { openLinkEditBubble, openLinkPickerAtSelection } from '../../utils/linkEditBubble';
import { getConfirmedDocumentVersion } from '../../utils/editorDocumentRevision';
import { requestEditorDocumentHtml } from '../../utils/editorDocumentHtml';
import {
    collectLiveEditorBlocks,
    editorSelectionBlockId,
    focusedPhraseAnchor,
    focusedPhraseOccurrence,
    highlightPhraseOccurrence,
    occurrenceRunsFromHtml,
    phraseAnchorsInBlocks,
    phraseOccurrenceKey,
    phraseOccurrencesInBlocks,
    selectPhraseOccurrence,
} from '../../utils/editorPhraseOccurrence';
import { anchorKey, anchorRowState, groupCandidates, hrefKey } from '../../utils/internalLinkRowState';
import { confirmSemanticTag, discoverSemanticTags, findSemanticTagTargets, refreshSemanticTagCoverage, sendSemanticFeedback } from '../../utils/semanticTagApi';
import { createSemanticTagFeedback, FEEDBACK_STATE } from '../../utils/semanticTagFeedback';
import { createSemanticFeedbackBuffer } from '../../utils/semanticFeedbackBuffer';
import {
    CHIP_PREVIEW_COUNT,
    addDraftMember,
    applyArticleMemory,
    clientContentHash,
    createCustomDraftTag,
    findTagByLabel,
    phraseFeedbackState,
    tagLabelKey,
    draftTagPayload,
    draftTagsFromDiscovery,
    removeDraftMember,
    renameDraftMember,
    sortTagsByLinkPriority,
    tagLinkPriority,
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

/** Parsed runs per block HTML (re-renders on every editor/selection change must not re-parse everything). */
const runsCache = new Map();
/**
 * Panel view state per article for this page session (selected group, target results, expanded chips).
 * Switching widgets unmounts the Link Assistant body; coming back must not lose groups or search results.
 * Results keep their members signature, so a changed group still shows as stale.
 */
const panelMemory = new Map();
function cachedRuns(html) {
    let runs = runsCache.get(html);
    if (!runs) {
        if (runsCache.size > 400) {
            runsCache.clear();
        }
        runs = occurrenceRunsFromHtml(html);
        runsCache.set(html, runs);
    }
    return runs;
}

/** Real Link State: anchors whose whole text is `phrase`, read from the live editor. */
function phraseAnchorsNow(phrase, blocks = currentEditorBlocks()) {
    return phraseAnchorsInBlocks(blocks, phrase, cachedRuns);
}

/** Feedback guard: is this exact link (anchor text + URL) still in the editor? */
function isLinkInEditor(link) {
    const href = hrefKey(link?.href);
    return phraseAnchorsNow(String(link?.anchor_text ?? '')).some((anchor) => hrefKey(anchor.href) === href);
}

/**
 * Behavioral feedback buffer per article for this page session. Module level: switching widgets unmounts the
 * panel, the buffer (and its unsent state) stays; the panel unmount only triggers a flush.
 */
const feedbackBuffers = new Map();
function feedbackBufferFor(articleId) {
    const id = Number(articleId) || 0;
    let buffer = feedbackBuffers.get(id);
    if (!buffer) {
        buffer = createSemanticFeedbackBuffer({
            articleId: id,
            send: (payload, options) => sendSemanticFeedback(id, payload, options),
            isLinkCurrent: isLinkInEditor,
        });
        feedbackBuffers.set(id, buffer);
    }
    return buffer;
}

/** Light colour only for high / medium; normal keeps the current chip style. */
function priorityClass(priority) {
    return priority?.level === 'high' || priority?.level === 'medium' ? ` is-priority-${priority.level}` : '';
}

function priorityText(priority) {
    if (!priority || priority.reason === 'no_candidate') {
        return t('il_priority_no_candidate');
    }
    const main = priority.reason === 'no_data'
        ? t('il_priority_no_data')
        : t(`il_priority_${priority.level}`, { count: priority.minInbound ?? 0 });
    return `${main} (${t(priority.source === 'targets' ? 'il_priority_source_targets' : 'il_priority_source_keywords')})`;
}

function targetInboundText(target) {
    const count = target?.inbound_sources;
    if (!Number.isFinite(count)) {
        return t('il_target_inbound_unknown');
    }
    return count === 0 ? t('il_target_inbound_none') : t('il_target_inbound', { count });
}

/** Same thresholds as the tag priority; a target this article links now is not a candidate. */
function targetInboundClass(target, coverage, linkedNow) {
    const count = target?.inbound_sources;
    if (linkedNow || !Number.isFinite(count)) {
        return '';
    }
    const mediumMax = Math.max(1, Number(coverage?.medium_max ?? 2) || 2);
    return count === 0 ? ' is-priority-high' : (count <= mediumMax ? ' is-priority-medium' : '');
}

function tagKeyOf(tag) {
    return tag?.key ?? tagLabelKey(tag?.label);
}

/**
 * Open the editor's existing Link Modal (LinkEditBubble) on one anchor: activate the block if needed, then
 * ask its ActiveBlockEditor (retry while TipTap mounts).
 */
function openLinkBubble(blockId, href, text, phraseIndex = 0, groupContext = null) {
    // The editor matches anchors by href + text: convert the phrase-anchor index to that ordinal.
    const sameHref = phraseAnchorsNow(text).filter((a) => a.blockId === String(blockId) && hrefKey(a.href) === hrefKey(href));
    const index = Math.max(0, sameHref.findIndex((a) => a.index === phraseIndex));
    openLinkEditBubble({ blockId, href, text, index, groupContext });
}

/** Resolve when `check()` holds (editor re-rendered) or after the timeout. */
function waitFor(check, timeoutMs = 1500) {
    return new Promise((resolve) => {
        const started = Date.now();
        const tick = () => {
            if (check() || Date.now() - started >= timeoutMs) {
                resolve();
                return;
            }
            window.setTimeout(tick, 50);
        };
        tick();
    });
}

/** Highlight one occurrence (and select it when the block is mounted); collapsed sections are revealed first. */
function revealAndHighlight(blockId, phrase, index) {
    const selector = `[data-seo-block-id="${CSS.escape(String(blockId))}"]`;
    if (document.querySelector(`${selector} .ProseMirror`)) {
        highlightPhraseOccurrence(blockId, phrase, index);
        selectPhraseOccurrence(blockId, phrase, index);
        return;
    }
    getEditorCommandHost()?.actions?.revealBlock?.({ blockId });
    let tries = 0;
    const attempt = () => {
        const slot = document.querySelector(selector);
        // Revealing activates the block: wait for TipTap so the range is taken from the mounted editor.
        if (slot && (slot.querySelector('.ProseMirror') || tries >= 8)) {
            highlightPhraseOccurrence(blockId, phrase, index);
            selectPhraseOccurrence(blockId, phrase, index);
            return;
        }
        tries += 1;
        if (tries < 40) {
            window.setTimeout(attempt, 50);
        }
    };
    window.setTimeout(attempt, 50);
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
    const remembered = panelMemory.get(Number(articleId)) ?? null;
    const [selectedRef, setSelectedRef] = useState(() => remembered?.selectedRef ?? '');
    const [query, setQuery] = useState('');
    const [expanded, setExpanded] = useState(() => Boolean(remembered?.expanded));
    // Tags hidden as "not relevant to this article" (keys). Kept across refresh; only an explicit undo/restore brings one back.
    const [dismissed, setDismissed] = useState(() => remembered?.dismissed ?? readSession(articleId)?.dismissed ?? []);
    const [lastRemoved, setLastRemoved] = useState(null); // { tag, custom } for the light undo
    const [showDismissed, setShowDismissed] = useState(false);
    const [customInput, setCustomInput] = useState(null); // null = closed
    const [editing, setEditing] = useState(null); // { key, value, error }
    const [memberError, setMemberError] = useState('');
    const [activeMember, setActiveMember] = useState('');
    const [confirmRefresh, setConfirmRefresh] = useState(false);
    const [targets, setTargets] = useState(() => remembered?.targets ?? {}); // tagRef -> { loading, status, reason, results, signature, error, coverageAvailable }
    // Discovery Internal Link coverage (focus articles of member keywords + distinct inbound) for tag priority.
    const [coverage, setCoverage] = useState(() => readSession(articleId)?.coverage ?? null);
    const [feedbackItems, setFeedbackItems] = useState([]);
    const [blocksTick, setBlocksTick] = useState(0);
    const [busyRow, setBusyRow] = useState(''); // row key of the link action in flight ('' = idle)
    const opRef = useRef(false); // synchronous lock: rapid clicks never start two link actions
    const cycleRef = useRef({});
    // A double-click (edit) also fires two clicks: locating would mount the editor and steal the input focus.
    const locateTimer = useRef(null);
    const requestSeq = useRef(0);
    const targetSeq = useRef({});
    const startedRef = useRef(false);
    const feedbackRef = useRef(null);
    const tagsRef = useRef(tags);
    tagsRef.current = tags;
    const targetsRef = useRef(targets);
    /** rowKey (`tag|anchorKey`) → URL last applied / switched on that row (Switch index follows it). */
    const lastHrefRef = useRef({});
    targetsRef.current = targets;
    const dismissedRef = useRef(dismissed);
    dismissedRef.current = dismissed;
    const buffer = articleId ? feedbackBufferFor(articleId) : null;

    useEffect(() => {
        if (!articleId) {
            return;
        }
        const settled = Object.fromEntries(Object.entries(targets).filter(([, entry]) => entry && !entry.loading && !entry.error));
        panelMemory.set(Number(articleId), { selectedRef, expanded, contentStale, targets: settled, dismissed });
    }, [articleId, selectedRef, expanded, contentStale, targets, dismissed]);

    // Widget switch / panel close unmounts the body: send what is pending (the buffer itself survives).
    useEffect(() => () => {
        window.clearTimeout(locateTimer.current);
        if (articleId) {
            void feedbackBufferFor(articleId).flush();
        }
    }, [articleId]);

    useEffect(() => {
        if (!lastRemoved) {
            return undefined;
        }
        const timer = window.setTimeout(() => setLastRemoved(null), 10000);
        return () => window.clearTimeout(timer);
    }, [lastRemoved]);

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
            isLinkCurrent: isLinkInEditor,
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

    // Link State sync: any change of editor content (insert/remove from any place, Link Modal URL edit or
    // remove, undo/redo, typing) or of the selection re-derives the row actions from the live editor.
    useEffect(() => {
        if (!open || typeof MutationObserver === 'undefined') {
            return undefined;
        }
        let frame = 0;
        const bump = () => {
            if (frame === 0) {
                frame = window.requestAnimationFrame(() => {
                    frame = 0;
                    setBlocksTick((tick) => tick + 1);
                });
            }
        };
        const inEditor = (node) => {
            const el = node?.nodeType === 1 ? node : node?.parentElement;
            return Boolean(el?.closest?.('[data-seo-block-id]') || el?.querySelector?.('[data-seo-block-id]'));
        };
        const observer = new MutationObserver((mutations) => {
            if (mutations.some((m) => inEditor(m.target))) {
                bump();
            }
        });
        observer.observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['href'] });
        document.addEventListener('selectionchange', bump);

        return () => {
            observer.disconnect();
            document.removeEventListener('selectionchange', bump);
            window.cancelAnimationFrame(frame);
        };
    }, [open]);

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
            // This article's saved decisions come back (custom tags, phrase edits); hidden tags stay hidden
            // unless the editor restored them (pending "none" in the buffer).
            const memory = result.data?.memory ?? null;
            buffer?.seed(memory);
            const applied = applyArticleMemory(draftTagsFromDiscovery(result.data), memory);
            const customs = tagsRef.current.filter((tag) => tag.custom && !findTagByLabel(applied.tags, tag.label));
            // Groups the editor created come first: they are what the editor is working with.
            const nextTags = [...applied.tags.filter((tag) => tag.custom), ...customs, ...applied.tags.filter((tag) => !tag.custom)];
            const nextDismissed = [...new Set([...dismissedRef.current, ...applied.dismissedKeys])]
                .filter((tagKey) => !buffer || buffer.tagState(tagKey) === 'dismissed');
            setTags(nextTags);
            setCoverage(result.data?.coverage ?? null);
            setDismissed(nextDismissed);
            setContentStale(false);
            setTargets({});
            const visibleTags = nextTags.filter((tag) => !nextDismissed.includes(tagKeyOf(tag)));
            setSelectedRef((current) => (visibleTags.some((tag) => tag.ref === current) ? current : (visibleTags[0]?.ref ?? '')));
            writeSession(articleId, { key, tags: nextTags, dismissed: nextDismissed, coverage: result.data?.coverage ?? null, status: result.status, savedAt: Date.now() });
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
    }, [articleId, cacheKeyFor, buffer]);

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
                // Remounted after a widget switch in this page session: keep groups + results as they were.
                if (session.key === key || edited || remembered) {
                    setTags(session.tags);
                    setCoverage(session.coverage ?? null);
                    // Reopened article: groups come from the session, coverage is read fresh (links saved elsewhere).
                    const keywordIds = [...new Set(session.tags.flatMap((tag) => tag.members.map((m) => Number(m.keywordId ?? 0))).filter((id) => id > 0))];
                    if (keywordIds.length > 0) {
                        void refreshSemanticTagCoverage(articleId, keywordIds).then((fresh) => {
                            if (fresh) {
                                setCoverage(fresh);
                                writeSession(articleId, { ...(readSession(articleId) ?? {}), coverage: fresh });
                            }
                        });
                    }
                    if (Array.isArray(session.dismissed)) {
                        setDismissed(session.dismissed);
                    }
                    // Keep the group the user had selected before switching widgets.
                    setSelectedRef((current) => (session.tags.some((tag) => tag.ref === current) ? current : (session.tags[0]?.ref ?? '')));
                    setContentStale(remembered ? Boolean(remembered.contentStale) : session.key !== key);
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

    const dismissedSet = useMemo(() => new Set(dismissed), [dismissed]);
    const activeTags = useMemo(() => tags.filter((tag) => !dismissedSet.has(tagKeyOf(tag))), [tags, dismissedSet]);
    const hiddenTags = useMemo(() => tags.filter((tag) => dismissedSet.has(tagKeyOf(tag))), [tags, dismissedSet]);
    // Coverage priority per tag: Semantic results for the current members once searched, else keyword focus articles.
    // Targets this article links right now (live editor list, saved or not) are never priority candidates.
    const linkedHrefs = useMemo(
        () => new Set((existingInternal ?? []).map((row) => hrefKey(row?.href ?? '')).filter((key) => key !== '')),
        [existingInternal],
    );
    const isLinkedNow = useCallback((url) => url !== '' && linkedHrefs.has(hrefKey(url)), [linkedHrefs]);
    const priorities = useMemo(() => {
        const out = {};
        for (const tag of activeTags) {
            const entry = targets[tag.ref];
            const searched = entry && entry.signature === membersSignature(tag) ? entry : null;
            out[tag.ref] = tagLinkPriority(tag, coverage, searched, isLinkedNow);
        }
        return out;
    }, [activeTags, coverage, targets, isLinkedNow]);
    const sortedTags = useMemo(() => sortTagsByLinkPriority(activeTags, (tag) => priorities[tag.ref]), [activeTags, priorities]);
    const view = useMemo(() => visibleDraftTags(sortedTags, { query, expanded }), [sortedTags, query, expanded]);
    const selected = useMemo(() => activeTags.find((tag) => tag.ref === selectedRef) ?? null, [activeTags, selectedRef]);

    const saveDismissed = (next) => {
        setDismissed(next);
        persistDraft(tagsRef.current, { dismissed: next });
    };

    // X on a chip: hide the group for THIS article (+ "not relevant" signal). A custom group is simply removed
    // (the editor changed its mind: neutral). Nothing is deleted from Tags, Keywords or memberships.
    const dismissTag = (tag) => {
        const tagKey = tagKeyOf(tag);
        if (tag.custom) {
            applyTags(tags.filter((row) => row.ref !== tag.ref));
            buffer?.setTag(tag.label, 'none');
        } else {
            saveDismissed([...new Set([...dismissed, tagKey])]);
            buffer?.setTag(tag.label, 'dismissed');
        }
        setLastRemoved({ tag, custom: Boolean(tag.custom) });
        if (selectedRef === tag.ref) {
            const next = activeTags.find((row) => row.ref !== tag.ref);
            setSelectedRef(next?.ref ?? '');
        }
        setEditing(null);
        setMemberError('');
    };

    const restoreTag = (tag, custom = false) => {
        if (custom) {
            if (!findTagByLabel(tagsRef.current, tag.label)) {
                applyTags([...tagsRef.current, tag]);
            }
            buffer?.setTag(tag.label, 'custom');
        } else {
            saveDismissed(dismissed.filter((tagKey) => tagKey !== tagKeyOf(tag)));
            buffer?.setTag(tag.label, 'none');
        }
        setSelectedRef(tag.ref);
        setLastRemoved(null);
    };

    // Custom group from the editor's knowledge: reuse an equivalent group, never a duplicate.
    const createCustomTag = () => {
        const label = String(customInput ?? '').normalize('NFC').replace(/\s+/g, ' ').trim();
        if (label === '') {
            setCustomInput(null);
            return;
        }
        const existing = findTagByLabel(tags, label);
        if (existing) {
            if (dismissedSet.has(tagKeyOf(existing))) {
                restoreTag(existing);
            }
            setSelectedRef(existing.ref);
            setCustomInput(null);
            notify(t('il_new_tag'), t('il_new_tag_exists'), 'info');
            return;
        }
        const tag = createCustomDraftTag(label);
        applyTags([tag, ...tags]);
        buffer?.setTag(tag.label, 'custom');
        setSelectedRef(tag.ref);
        setQuery('');
        setCustomInput(null);
    };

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
        const before = selected.members.find((m) => m.key === editing.key);
        const nextKey = phraseOccurrenceKey(editing.value);
        if (before && nextKey !== before.key) {
            // Replace A by B = A leaves the group, B joins it (relative to the discovered group).
            buffer?.setPhrase(selected.label, before.phrase, phraseFeedbackState(selected, before.key, false));
            buffer?.setPhrase(selected.label, editing.value, phraseFeedbackState(selected, nextKey, true));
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
        buffer?.setPhrase(selected.label, text, phraseFeedbackState(selected, phraseOccurrenceKey(text), true));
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
            const entry = {
                loading: false,
                status: result.status,
                reason: result.reason,
                results: Array.isArray(result.data?.results) ? result.data.results : [],
                coverageAvailable: result.data?.coverage?.available ?? null,
                signature,
                error: null,
            };
            setTargets((prev) => ({ ...prev, [tag.ref]: entry }));

            return entry;
        } catch {
            if (seq === targetSeq.current[tag.ref]) {
                setTargets((prev) => ({ ...prev, [tag.ref]: { ...(prev[tag.ref] ?? {}), loading: false, error: 'request_failed' } }));
            }
        }

        return null;
    };

    /** Run one link action under the synchronous lock; release once the editor reflects it. */
    const runLinkAction = async (rowKey, action) => {
        if (opRef.current) {
            return;
        }
        opRef.current = true;
        setBusyRow(rowKey);
        try {
            await action();
        } finally {
            opRef.current = false;
            setBusyRow('');
        }
    };

    const enqueueFeedback = (tag, target, href, anchorText, rowKey, baseVersion, replacedTargetId = null) => {
        const targetId = Number(target.target_article_id);
        const replaced = Number(replacedTargetId ?? 0);
        feedbackRef.current?.enqueue({
            baseVersion,
            label: anchorText,
            rowKey,
            link: {
                href,
                anchor_text: anchorText,
                target_article_id: targetId,
                ...(replaced > 0 && replaced !== targetId ? { replaced_target_article_id: replaced } : {}),
            },
            tag: draftTagPayload(tag),
        });
    };

    /** Target article id of a URL among the group's search results (the link being replaced). */
    const targetIdForUrl = (tag, url) => {
        const hit = (targets[tag.ref]?.results ?? []).find((row) => hrefKey(row.url) === hrefKey(url));
        return hit ? Number(hit.target_article_id) : null;
    };

    // Switch Link: only the href of the existing anchor; the replaced URL is never confirmed if it was not saved.
    const changeLink = (tag, rowKey, anchor, nextUrl) => runLinkAction(rowKey, async () => {
        const nextTarget = (targets[tag.ref]?.results ?? []).find((row) => hrefKey(row.url) === hrefKey(nextUrl));
        if (!nextTarget) {
            return;
        }
        const baseVersion = getConfirmedDocumentVersion();
        const result = getEditorCommandHost()?.actions?.setInternalLinkHref?.({
            blockId: anchor.blockId,
            anchor_index: anchor.index,
            phrase: anchor.matchedText,
            from_href: anchor.href,
            href: nextUrl,
        });
        if (!result?.ok) {
            return;
        }
        lastHrefRef.current[rowKey] = nextUrl;
        const superseded = feedbackRef.current?.supersede({ href: anchor.href, anchor_text: anchor.matchedText });
        // Preference: the saved target this link had (A → B → C before a save still replaces A).
        const replacedTargetId = superseded?.replacedTargetId ?? targetIdForUrl(tag, anchor.href);
        enqueueFeedback(tag, nextTarget, nextUrl, anchor.matchedText, rowKey, baseVersion, replacedTargetId);
        await waitFor(() => phraseAnchorsNow(anchor.matchedText).some((a) => hrefKey(a.href) === hrefKey(nextUrl)));
        openLinkBubble(anchor.blockId, nextUrl, anchor.matchedText, anchor.index, groupContextFor(tag));
    });

    // E. Remove: hyperlink only (text + formatting kept); Vocabulary/Semantic membership is not touched.
    const removeLink = (rowKey, anchor) => runLinkAction(rowKey, async () => {
        const actions = getEditorCommandHost()?.actions;
        const detail = { text: anchor.matchedText, href: anchor.href };
        if (typeof actions?.removeInternalLink === 'function') {
            actions.removeInternalLink(detail);
        } else {
            window.dispatchEvent(new CustomEvent('seo-editor-remove-internal-link', { detail }));
        }
        feedbackRef.current?.supersede({ href: anchor.href, anchor_text: anchor.matchedText });
        // Weak signal, sent only after the removal is saved (and dropped if the link comes back first).
        buffer?.linkRemoved({ anchor_text: anchor.matchedText, href: anchor.href, baseVersion: getConfirmedDocumentVersion() });
        await waitFor(() => !phraseAnchorsNow(anchor.matchedText).some((a) => hrefKey(a.href) === hrefKey(anchor.href)));
        // Put the selection back on the now-unlinked text so the primary action is "Chèn link" right away.
        revealAndHighlight(anchor.blockId, anchor.matchedText, anchor.unlinkedIndex ?? 0);
    });

    /**
     * Link Picker context for one group: the group's URL candidates (target search results, ranking order,
     * deduplicated) — the same list Switch Link cycles. Built from this panel's `targets` state (no copy kept
     * elsewhere); the Link Picker reports an applied / removed link back for the save-gated tag feedback.
     */
    const groupContextFor = (tag, entryOverride = null) => {
        const entry = entryOverride ?? targets[tag.ref];
        const candidates = groupCandidates(entry?.results ?? []).map((candidate) => ({
            ...candidate,
            hint: targetInboundText(candidate),
            hintClass: targetInboundClass(candidate, coverage, isLinkedNow(candidate.url)),
        }));

        return {
            key: `${articleId}|${tag.ref}`,
            label: tag.label,
            candidates,
            searched: Boolean(entry && Array.isArray(entry.results) && !entry.loading && !entry.error),
            stale: Boolean(entry?.results && entry.signature !== membersSignature(tag)),
            onApplied: (info) => onPickerApplied(tag, info),
            onRemoved: (info) => onPickerRemoved(info),
        };
    };

    /** A link applied in the Link Picker (new or changed URL, on the user's real selection). */
    const onPickerApplied = (tag, { href, previousHref, anchorText }) => {
        const text = String(anchorText ?? '').trim();
        if (href === '' || text === '' || hrefKey(href) === hrefKey(previousHref)) {
            return;
        }
        const baseVersion = getConfirmedDocumentVersion();
        const superseded = previousHref ? feedbackRef.current?.supersede({ href: previousHref, anchor_text: text }) : null;
        buffer?.cancelLinkRemoved({ anchor_text: text, href });
        const key = anchorKey(text);
        // A widened / custom anchor is not a group member: the link stays a plain link (the confirm gate would
        // refuse it with anchor_not_in_group), the user may add it with "Thêm vùng chọn" to make it one.
        if (!(tag.members ?? []).some((member) => member.key === key)) {
            return;
        }
        const rowKey = `${tag.ref}|${key}`;
        lastHrefRef.current[rowKey] = href;
        const target = (targetsRef.current[tag.ref]?.results ?? []).find((row) => hrefKey(row.url) === hrefKey(href));
        if (!target) {
            return; // manual URL outside the group candidates: a plain link, no tag feedback
        }
        const replacedTargetId = superseded?.replacedTargetId ?? (previousHref ? targetIdForUrl(tag, previousHref) : null);
        enqueueFeedback(tag, target, href, text, rowKey, baseVersion, replacedTargetId);
    };

    const onPickerRemoved = ({ href, anchorText }) => {
        const text = String(anchorText ?? '').trim();
        if (!href || text === '') {
            return;
        }
        feedbackRef.current?.supersede({ href, anchor_text: text });
        buffer?.linkRemoved({ anchor_text: text, href, baseVersion: getConfirmedDocumentVersion() });
    };

    // Insert: the Link Picker opens on the editor's CURRENT selection (the located occurrence, possibly widened
    // by the user) with the group's candidates. Nothing is written before Áp dụng in the Link Picker.
    // Group not searched yet: run "Tìm link theo nhóm" once first, so the Picker always gets the candidates.
    const insertViaPicker = (tag, phrase) => {
        const fail = () => notify(t('il_insert_title'), t('il_insert_no_occurrence', { phrase }));
        if (editorSelectionBlockId() === '') {
            fail();
            return;
        }
        const entry = targets[tag.ref];
        const openPicker = (override) => {
            const blockId = editorSelectionBlockId();
            if (blockId === '' || !openLinkPickerAtSelection({ blockId, groupContext: groupContextFor(tag, override) })) {
                fail();
            }
        };
        if (Array.isArray(entry?.results) && !entry.loading) {
            openPicker(null);
            return;
        }
        void runLinkAction(`${tag.ref}|${anchorKey(phrase)}`, async () => {
            openPicker(await searchTargets(tag));
        });
    };

    // Applied Link save state per anchor (latest item wins).
    const feedbackByAnchor = useMemo(() => {
        const map = {};
        for (const item of feedbackItems) {
            map[anchorKey(item.link?.anchor_text)] = item;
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
    // Re-read on every render: blocksTick (editor mutation / selection) re-renders, rows follow the live editor.
    const editorBlocks = selected ? currentEditorBlocks() : [];
    // Switch Link and the Link Picker share ONE candidate list per group (kept while the group is edited:
    // a stale note asks for a new search, the candidates stay usable).
    const candidateUrls = groupCandidates(selectedTargets?.results ?? []).map((row) => row.url);
    const memberKeys = new Set((selected?.members ?? []).map((m) => m.key));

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
                <button
                    type="button"
                    className="seo-il__icon-btn"
                    data-il-action="new-tag"
                    onClick={() => setCustomInput((value) => (value === null ? '' : null))}
                    disabled={phase === 'loading'}
                    title={t('il_new_tag_title')}
                >
                    <Plus size={13} aria-hidden /> {t('il_new_tag')}
                </button>
            </div>

            {customInput !== null ? (
                <div className="seo-il__new-tag">
                    <input
                        type="text"
                        value={customInput}
                        autoFocus
                        maxLength={120}
                        placeholder={t('il_new_tag_placeholder')}
                        aria-label={t('il_new_tag_placeholder')}
                        onChange={(event) => setCustomInput(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                createCustomTag();
                            } else if (event.key === 'Escape') {
                                event.preventDefault();
                                setCustomInput(null);
                            }
                        }}
                    />
                    <button type="button" className="seo-il__icon-btn is-primary" onClick={createCustomTag}>{t('il_new_tag_add')}</button>
                    <button type="button" className="seo-il__icon-btn" onClick={() => setCustomInput(null)} aria-label={t('il_cancel')}><X size={12} aria-hidden /></button>
                </div>
            ) : null}
            {lastRemoved ? (
                <p className="seo-il__note" role="status" data-il-undo>
                    {t('il_tag_removed', { label: lastRemoved.tag.label })}{' '}
                    <button type="button" className="seo-il__more" onClick={() => restoreTag(lastRemoved.tag, lastRemoved.custom)}>{t('il_undo')}</button>
                </p>
            ) : null}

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

            {activeTags.length > 0 && phase !== 'loading' ? (
                <>
                    <div className="seo-il__chips" role="listbox" aria-label={t('il_tags_label')}>
                        {view.visible.map((tag) => (
                            <span
                                key={tag.ref}
                                role="option"
                                aria-selected={tag.ref === selectedRef}
                                data-il-tag={tag.label}
                                data-il-priority={priorities[tag.ref]?.level ?? 'normal'}
                                className={`seo-il__chip${tag.ref === selectedRef ? ' is-active' : ''}${tag.edited ? ' is-edited' : ''}${tag.custom ? ' is-custom' : ''}${priorityClass(priorities[tag.ref])}`}
                            >
                                <button
                                    type="button"
                                    className="seo-il__chip-main"
                                    title={`${tag.custom ? `${t('il_custom_tag')}: ` : ''}${tag.members.map((m) => m.phrase).join(', ')}\n${priorityText(priorities[tag.ref])}`}
                                    onClick={() => { setSelectedRef(tag.ref); setEditing(null); setMemberError(''); }}
                                >
                                    <span>{tag.label}</span>
                                    <span className="seo-il__chip-count">{tag.members.length}</span>
                                </button>
                                <button
                                    type="button"
                                    className="seo-il__chip-x"
                                    data-il-action="dismiss-tag"
                                    aria-label={t('il_dismiss_tag', { label: tag.label })}
                                    title={t('il_dismiss_tag', { label: tag.label })}
                                    onClick={(event) => { event.stopPropagation(); dismissTag(tag); }}
                                >
                                    <X size={11} aria-hidden />
                                </button>
                            </span>
                        ))}
                        {view.total === 0 ? <p className="seo-il__note">{t('il_search_none')}</p> : null}
                    </div>
                    {query === '' && (view.hidden > 0 || (expanded && activeTags.length > CHIP_PREVIEW_COUNT)) ? (
                        <button type="button" className="seo-il__more" onClick={() => setExpanded((value) => !value)}>
                            {expanded
                                ? <><ChevronUp size={12} aria-hidden /> {t('il_show_less')}</>
                                : <><ChevronDown size={12} aria-hidden /> {t('il_show_more', { count: view.hidden })}</>}
                        </button>
                    ) : null}
                </>
            ) : null}

            {hiddenTags.length > 0 && phase !== 'loading' ? (
                <div className="seo-il__hidden" data-il-hidden-tags>
                    <button type="button" className="seo-il__more" onClick={() => setShowDismissed((value) => !value)}>
                        {showDismissed ? <ChevronUp size={12} aria-hidden /> : <ChevronDown size={12} aria-hidden />} {t('il_dismissed_count', { count: hiddenTags.length })}
                    </button>
                    {showDismissed ? (
                        <div className="seo-il__chips">
                            {hiddenTags.map((tag) => (
                                <span key={tag.ref} className="seo-il__chip is-hidden">
                                    <span className="seo-il__chip-main"><span>{tag.label}</span></span>
                                    <button
                                        type="button"
                                        className="seo-il__chip-x"
                                        data-il-action="restore-tag"
                                        aria-label={t('il_restore_tag', { label: tag.label })}
                                        title={t('il_restore_tag', { label: tag.label })}
                                        onClick={() => restoreTag(tag)}
                                    >
                                        <RotateCcw size={11} aria-hidden />
                                    </button>
                                </span>
                            ))}
                        </div>
                    ) : null}
                </div>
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
                            const rowKey = `${selected.ref}|${member.key}`;
                            // Link State only (live editor + selection) — Feedback State never disables the row.
                            const row = anchorRowState({
                                candidateUrls,
                                anchors: phraseAnchorsNow(member.phrase, editorBlocks),
                                focusedOccurrence: focusedPhraseOccurrence(member.phrase, { overlap: true }),
                                focusedAnchor: focusedPhraseAnchor(member.phrase),
                                unlinkedCount: count.unlinked,
                                preferredHref: lastHrefRef.current[rowKey] ?? '',
                            });
                            const busy = busyRow !== '';
                            const viewLink = () => openLinkBubble(row.anchor.blockId, row.anchor.href, row.anchor.matchedText, row.anchor.index, groupContextFor(selected));
                            const primary = {
                                locate: { icon: Crosshair, label: t('il_locate_anchor'), title: t('il_locate_title_hint'), run: () => locateMember(member) },
                                insert: { icon: Link2, label: t('il_insert_link'), title: t('il_insert_picker_hint'), run: () => insertViaPicker(selected, member.phrase) },
                                change: {
                                    icon: Repeat,
                                    label: `${t('il_change_link')} ${row.position}/${row.total}`,
                                    title: t('il_change_title_hint'),
                                    run: () => void changeLink(selected, rowKey, row.anchor, row.nextUrl),
                                },
                                view: { icon: Eye, label: t('il_view_link'), title: row.manual ? t('il_view_manual_hint') : t('il_view_link'), run: viewLink },
                            }[row.kind];
                            const PrimaryIcon = primary.icon;
                            return (
                                <li key={member.key} className="seo-il__member" data-il-member={member.phrase} data-il-row-state={row.kind}>
                                    <div className="seo-il__member-row">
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
                                                onMouseDown={(event) => event.preventDefault()}
                                                onClick={(event) => {
                                                    window.clearTimeout(locateTimer.current);
                                                    if (event.detail > 1) {
                                                        return;
                                                    }
                                                    locateTimer.current = window.setTimeout(() => locateMember(member), 240);
                                                }}
                                                onDoubleClick={() => {
                                                    window.clearTimeout(locateTimer.current);
                                                    setEditing({ key: member.key, value: member.phrase, error: null });
                                                }}
                                            >
                                                {member.phrase}
                                            </button>
                                        )}
                                        {!isEditing ? (
                                            <span className="seo-il__member-count" title={t('il_member_count_title', { unlinked: count.unlinked, linked: count.linked })}>
                                                {count.unlinked}{count.linked > 0 ? ` · ${count.linked}🔗` : ''}
                                            </span>
                                        ) : null}
                                        {!isEditing ? (
                                            <span className="seo-il__anchor-actions">
                                                <button
                                                    type="button"
                                                    className="seo-il__icon-btn is-primary"
                                                    data-il-action={row.kind}
                                                    title={primary.title}
                                                    disabled={busy}
                                                    onMouseDown={(event) => event.preventDefault()}
                                                    onClick={primary.run}
                                                >
                                                    {busyRow === rowKey ? <Loader2 size={12} className="animate-spin" aria-hidden /> : <PrimaryIcon size={12} aria-hidden />}
                                                    {primary.label}
                                                </button>
                                                {row.kind === 'insert' && count.unlinked > 1 ? (
                                                    <button
                                                        type="button"
                                                        className="seo-il__icon-btn"
                                                        data-il-action="next-occurrence"
                                                        title={t('il_next_occurrence')}
                                                        aria-label={t('il_next_occurrence')}
                                                        disabled={busy}
                                                        onMouseDown={(event) => event.preventDefault()}
                                                        onClick={() => locateMember(member)}
                                                    >
                                                        <Crosshair size={12} aria-hidden />
                                                    </button>
                                                ) : null}
                                                {row.kind === 'change' ? (
                                                    <button
                                                        type="button"
                                                        className="seo-il__icon-btn"
                                                        data-il-action="pick"
                                                        title={t('il_pick_link_hint')}
                                                        aria-label={t('il_pick_link_hint')}
                                                        disabled={busy}
                                                        onMouseDown={(event) => event.preventDefault()}
                                                        onClick={viewLink}
                                                    >
                                                        <Eye size={12} aria-hidden />
                                                    </button>
                                                ) : null}
                                                {row.canRemove ? (
                                                    <button
                                                        type="button"
                                                        className="seo-il__icon-btn"
                                                        data-il-action="remove"
                                                        title={t('il_remove_link')}
                                                        aria-label={t('il_remove_link')}
                                                        disabled={busy}
                                                        onMouseDown={(event) => event.preventDefault()}
                                                        onClick={() => void removeLink(rowKey, row.anchor)}
                                                    >
                                                        <Unlink size={12} aria-hidden />
                                                    </button>
                                                ) : null}
                                            </span>
                                        ) : null}
                                        <button
                                            type="button"
                                            className="seo-il__x"
                                            aria-label={t('il_remove_member', { phrase: member.phrase })}
                                            title={t('il_remove_member', { phrase: member.phrase })}
                                            onMouseDown={(event) => event.preventDefault()}
                                            onClick={() => {
                                                buffer?.setPhrase(selected.label, member.phrase, phraseFeedbackState(selected, member.key, false));
                                                applyTags(removeDraftMember(tags, selected.ref, member.key));
                                            }}
                                        >
                                            <X size={12} aria-hidden />
                                        </button>
                                    </div>
                                    <FeedbackLine item={feedbackByAnchor[member.key]} onRetry={retryFeedback} />
                                </li>
                            );
                        })}
                    </ul>
                    {editing?.error ? <p className="seo-il__note is-error" role="alert">{editing.error}</p> : null}

                    <button
                        type="button"
                        className="seo-il__icon-btn is-primary seo-il__find"
                        data-il-action="find-targets"
                        disabled={selectedTargets?.loading || (selected.members.length === 0 && !selected.custom)}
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
                    {selectedTargets && !selectedTargets.loading && !selectedTargets.error ? (
                        selectedTargets.status === 'unavailable' ? (
                            <p className="seo-il__note is-error" role="alert">
                                {t('il_semantic_unavailable')}{' '}
                                <button type="button" className="seo-il__more" onClick={() => void searchTargets(selected)}>{t('il_retry')}</button>
                            </p>
                        ) : candidateUrls.length === 0 ? (
                            <p className="seo-il__note" data-il-candidates="0">{reasonText('il_targets_empty_', selectedTargets.reason, 'il_targets_empty')} {t('il_candidates_manual')}</p>
                        ) : (
                            <p className="seo-il__note" data-il-candidates={candidateUrls.length}>{t('il_candidates_ready', { count: candidateUrls.length })}</p>
                        )
                    ) : null}
                </div>
            ) : null}

            {openFeedback.filter((item) => !memberKeys.has(anchorKey(item.link?.anchor_text)) || feedbackByAnchor[anchorKey(item.link?.anchor_text)] !== item).map((item) => (
                <p key={item.id} className="seo-il__note">
                    «{item.label}» <FeedbackLine item={item} onRetry={retryFeedback} />
                </p>
            ))}
        </div>
    );
}
