import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { ExternalLink, Loader2, Search, Trash2 } from 'lucide-react';
import { useDebouncedCallback } from '../hooks/useDebouncedCallback';
import { callEditArticleLivewire } from '../utils/articleEditorLivewire';
import { computeLinkBubblePosition } from '../utils/linkEditorAnchor';
import { resolveLinkableSelectionRange } from '../utils/linkAnchorValidation';
import { applyLinkToSelection } from '../utils/inlineLinkNormalizer';
import { executeEditorCommand } from '../utils/editorCommands';
import { t } from '../utils/i18n';

const ARTICLE_SEARCH_DEBOUNCE_MS = 450;
const ARTICLE_SEARCH_MIN_CHARS = 2;
const GROUP_STYLE_ID = 'seo-link-bubble-group-style';

/** Styles of the Link Assistant group candidates (article-editor.css is under widget locks). */
function ensureGroupSourceStyles() {
    if (typeof document === 'undefined' || document.getElementById(GROUP_STYLE_ID)) {
        return;
    }
    const style = document.createElement('style');
    style.id = GROUP_STYLE_ID;
    style.textContent = `
.seo-link-bubble-results-divider { height: 0; margin: 0.3rem 0; border-top: 1px dashed #d1d5db; }
.dark .seo-link-bubble-results-divider { border-top-color: rgb(71 85 105); }
.seo-link-bubble-result__hint { font-size: 11px; color: #9ca3af; }
.seo-link-bubble-result__hint.is-priority-high { color: #15803d; }
.seo-link-bubble-result__hint.is-priority-medium { color: #b45309; }
.seo-link-bubble-group-note { margin: 0.3rem 0 0; font-size: 11px; color: #b45309; }
.seo-link-bubble-apply-error { margin: 0.4rem 0 0; font-size: 12px; color: #b91c1c; }
`;
    document.head.appendChild(style);
}

/** Text of a saved PM range (same normalisation at open and at apply: stale-selection guard). */
function textOfRange(editor, range) {
    if (!editor || !range) {
        return '';
    }
    const size = editor.state.doc.content.size;
    if (range.from < 0 || range.to > size || range.from >= range.to) {
        return '';
    }

    return editor.state.doc.textBetween(range.from, range.to, ' ').replace(/\s+/gu, ' ').trim();
}

function readEditorSelectionText(editor) {
    if (!editor) {
        return '';
    }

    const range = resolveLinkableSelectionRange(editor);
    if (range && !range.empty) {
        return range.text;
    }

    const { from, to, empty } = editor.state.selection;
    if (empty) {
        return '';
    }

    return editor.state.doc.textBetween(from, to, ' ').replace(/\s+/gu, ' ').trim();
}

function isFilamentModalTarget(target) {
    if (!(target instanceof Element)) {
        return false;
    }

    return Boolean(
        target.closest('.fi-modal-window, .fi-modal, .fi-modal-close-overlay, [role="dialog"]'),
    );
}

/**
 * Link Picker. `groupContext` (Link Assistant only; null from toolbar / link click = unchanged behaviour):
 * { label, candidates: [{ url, title, hint?, hintClass? }], searched, stale, onApplied?, onRemoved? }: the group's
 * candidates are fixed at the top of the result list, same-domain / semantic search results are listed below them
 * (one list, no tabs). Picking an item only fills the URL field; nothing is written before Áp dụng, Hủy changes nothing.
 */
export default function LinkEditBubble({ editor, anchorRect, containerRef, onClose, articleId = null, siteId = null, groupContext = null }) {
    const [url, setUrl] = useState('');
    const [anchorPhrase, setAnchorPhrase] = useState('');
    const [articleQuery, setArticleQuery] = useState('');
    const [articleResults, setArticleResults] = useState([]);
    const [articleLoading, setArticleLoading] = useState(false);
    const [articleSearchError, setArticleSearchError] = useState('');
    const [ordinarySearchEmpty, setOrdinarySearchEmpty] = useState(false);
    const [semanticLoading, setSemanticLoading] = useState(false);
    const [semanticTried, setSemanticTried] = useState(false);
    const [assignNotice, setAssignNotice] = useState('');
    const [assigning, setAssigning] = useState(false);
    const [searchUrlFallback, setSearchUrlFallback] = useState('');
    const [position, setPosition] = useState({ top: 0, left: 0 });
    const groupCandidates = Array.isArray(groupContext?.candidates) ? groupContext.candidates : [];
    const [applyError, setApplyError] = useState('');
    const openedTextRef = useRef('');
    const initialUrlRef = useRef('');
    const groupMode = Boolean(groupContext);
    const candidateKey = (href) => String(href ?? '').trim().replace(/\/+$/u, '').toLowerCase();
    const candidateKeys = new Set(groupCandidates.map((item) => candidateKey(item.url)));
    if (groupMode) {
        ensureGroupSourceStyles();
    }
    const inputRef = useRef(null);
    const articleInputRef = useRef(null);
    const panelRef = useRef(null);
    const searchSeqRef = useRef(0);
    const savedSelectionRef = useRef(null);
    const positionLockedRef = useRef(false);
    // Group candidates: bring the current link's candidate (e.g. the Switch Link target) into view once per opening.
    useEffect(() => {
        if (groupMode && url !== '' && url === initialUrlRef.current) {
            panelRef.current?.querySelector('[data-link-picker-candidate].is-selected')?.scrollIntoView?.({ block: 'nearest' });
        }
    }, [groupMode, anchorRect, url]);
    const canSearchArticles = articleId != null && Number(articleId) > 0;

    const captureEditorSelection = useCallback(() => {
        if (!editor) {
            savedSelectionRef.current = null;
            return;
        }

        const range = resolveLinkableSelectionRange(editor);
        if (range && !range.empty) {
            savedSelectionRef.current = { from: range.from, to: range.to };
            return;
        }

        const { from, to, empty } = editor.state.selection;
        savedSelectionRef.current = empty ? null : { from, to };
    }, [editor]);

    const restoreEditorSelection = useCallback((options = {}) => {
        const { focusEditor = true } = options;
        const saved = savedSelectionRef.current;
        if (!editor || !saved) {
            return false;
        }

        const docSize = editor.state.doc.content.size;
        const from = Math.min(Math.max(0, saved.from), docSize);
        const to = Math.min(Math.max(from, saved.to), docSize);
        if (from === to) {
            return false;
        }

        // focusEditor=false keeps Search/URL inputs editable (PM selection only).
        const chain = focusEditor ? editor.chain().focus() : editor.chain();
        chain.setTextSelection({ from, to }).run();
        return true;
    }, [editor]);

    const applyPlaceholderLink = useCallback(
        (href) => {
            const trimmed = String(href ?? '').trim();
            if (trimmed === '') {
                return false;
            }

            restoreEditorSelection();

            if (applyLinkToSelection(editor, trimmed)) {
                setUrl(trimmed);
                return true;
            }

            setUrl(trimmed);
            setArticleSearchError(t('link_bubble_assign_select_text'));
            return false;
        },
        [editor, restoreEditorSelection],
    );

    useEffect(() => {
        if (!editor) {
            return;
        }

        setArticleResults([]);
        setArticleSearchError('');
        setOrdinarySearchEmpty(false);
        setSemanticLoading(false);
        setSemanticTried(false);
        setAssignNotice('');
        setSearchUrlFallback('');
        setArticleLoading(false);
        setApplyError('');
        searchSeqRef.current += 1;
        positionLockedRef.current = false;
        captureEditorSelection();

        const selectedPhrase = readEditorSelectionText(editor);
        const { empty } = editor.state.selection;

        if (editor.isActive('link') && empty) {
            editor.chain().focus().extendMarkRange('link').run();
            setUrl(editor.getAttributes('link').href ?? '');
            initialUrlRef.current = String(editor.getAttributes('link').href ?? '');
            setAnchorPhrase(readEditorSelectionText(editor) || selectedPhrase);
            setArticleQuery(readEditorSelectionText(editor) || selectedPhrase);
            setTimeout(() => inputRef.current?.focus(), 0);
        } else {
            setUrl(editor.isActive('link') ? (editor.getAttributes('link').href ?? '') : '');
            initialUrlRef.current = editor.isActive('link') ? String(editor.getAttributes('link').href ?? '') : '';
            setAnchorPhrase(selectedPhrase);
            setArticleQuery(selectedPhrase);
            setTimeout(() => {
                if (canSearchArticles) {
                    articleInputRef.current?.focus();
                } else {
                    inputRef.current?.focus();
                }
            }, 0);
        }
        openedTextRef.current = textOfRange(editor, savedSelectionRef.current) || readEditorSelectionText(editor);
    }, [editor, anchorRect, canSearchArticles, captureEditorSelection, groupContext]);

    useEffect(() => {
        const onDocMouseDown = (e) => {
            if (panelRef.current?.contains(e.target)) {
                return;
            }

            if (isFilamentModalTarget(e.target)) {
                return;
            }

            onClose();
        };

        document.addEventListener('mousedown', onDocMouseDown);

        return () => document.removeEventListener('mousedown', onDocMouseDown);
    }, [onClose]);

    useLayoutEffect(() => {
        const container = containerRef?.current;
        const panel = panelRef.current;
        if (!anchorRect || !container || !panel) {
            return;
        }

        // Lock position after first layout so result/loading height changes do not jump the popup.
        if (positionLockedRef.current) {
            return;
        }

        const next = computeLinkBubblePosition(anchorRect, container, {
            width: panel.offsetWidth,
            height: panel.offsetHeight,
        });
        setPosition(next);
        positionLockedRef.current = true;
    }, [anchorRect, containerRef]);

    const fetchArticleResults = useCallback(async (query) => {
        if (!canSearchArticles) {
            setArticleResults([]);
            setOrdinarySearchEmpty(false);
            return;
        }

        const trimmed = String(query ?? '').replace(/\s+/gu, ' ').trim();
        if (trimmed === '' || trimmed.length < ARTICLE_SEARCH_MIN_CHARS) {
            setArticleResults([]);
            setArticleSearchError('');
            setOrdinarySearchEmpty(false);
            setSemanticTried(false);
            setArticleLoading(false);
            return;
        }

        const seq = ++searchSeqRef.current;
        setArticleLoading(true);
        setArticleSearchError('');
        setOrdinarySearchEmpty(false);
        setSemanticTried(false);
        setSemanticLoading(false);

        try {
            // Ordinary same-domain keyword search only — never auto-run semantic.
            const results = await callEditArticleLivewire('searchInternalLinkArticles', trimmed);
            if (seq !== searchSeqRef.current) {
                return;
            }
            const rows = Array.isArray(results) ? results : [];
            setArticleResults(rows);
            setOrdinarySearchEmpty(rows.length === 0);
            if (rows.length === 0) {
                try {
                    const searchUrl = await callEditArticleLivewire('resolveInternalLinkSearchUrl', trimmed);
                    if (seq === searchSeqRef.current) {
                        setSearchUrlFallback(String(searchUrl ?? '').trim());
                    }
                } catch {
                    if (seq === searchSeqRef.current) {
                        setSearchUrlFallback('');
                    }
                }
            } else if (seq === searchSeqRef.current) {
                setSearchUrlFallback('');
            }
        } catch {
            if (seq !== searchSeqRef.current) {
                return;
            }
            setArticleResults([]);
            setOrdinarySearchEmpty(false);
            setArticleSearchError(t('link_bubble_article_search_failed'));
        } finally {
            if (seq === searchSeqRef.current) {
                setArticleLoading(false);
            }
        }
    }, [canSearchArticles]);

    const runSemanticSearch = useCallback(async () => {
        if (!canSearchArticles || semanticLoading) {
            return;
        }
        const trimmed = String(articleQuery ?? '').replace(/\s+/gu, ' ').trim();
        if (trimmed.length < ARTICLE_SEARCH_MIN_CHARS) {
            return;
        }

        const seq = ++searchSeqRef.current;
        setSemanticLoading(true);
        setArticleSearchError('');
        setSemanticTried(true);

        try {
            const results = await callEditArticleLivewire('searchInternalLinkArticlesSemantic', trimmed);
            if (seq !== searchSeqRef.current) {
                return;
            }
            const rows = Array.isArray(results) ? results : [];
            setArticleResults(rows);
            if (rows.length === 0) {
                setArticleSearchError(t('link_bubble_article_search_semantic_empty'));
            }
        } catch {
            if (seq !== searchSeqRef.current) {
                return;
            }
            setArticleResults([]);
            setArticleSearchError(t('link_bubble_article_search_semantic_failed'));
        } finally {
            if (seq === searchSeqRef.current) {
                setSemanticLoading(false);
            }
        }
    }, [articleQuery, canSearchArticles, semanticLoading]);

    const { debounced: debouncedFetchArticles, cancel: cancelArticleSearch } = useDebouncedCallback((query) => {
        void fetchArticleResults(query);
    }, ARTICLE_SEARCH_DEBOUNCE_MS);

    useEffect(() => {
        if (!canSearchArticles || !anchorRect) {
            return undefined;
        }

        debouncedFetchArticles(articleQuery);

        return () => {
            cancelArticleSearch();
        };
    }, [articleQuery, canSearchArticles, anchorRect, debouncedFetchArticles, cancelArticleSearch]);

    const applyLink = () => {
        const trimmed = url.trim();
        // Link Assistant: the range captured at open must still hold the same text (content edited / undone
        // meanwhile) — never link a shifted range.
        if (groupMode && savedSelectionRef.current && openedTextRef.current !== '' && textOfRange(editor, savedSelectionRef.current) !== openedTextRef.current) {
            setApplyError(t('link_bubble_selection_stale'));
            return;
        }
        restoreEditorSelection();
        if (trimmed === '') {
            if (editor.isActive('link')) {
                executeEditorCommand('remove_link_keep_text', { editor }, { notifyOnFailure: false });
            }
        } else {
            const range = resolveLinkableSelectionRange(editor);
            if (!range && !editor.isActive('link')) {
                setArticleSearchError(t('link_bubble_assign_select_text'));
                return;
            }

            const commandName = editor.isActive('link') && (!range || range.empty) ? 'update_link' : 'create_link';
            const result = executeEditorCommand(commandName, {
                editor,
                href: trimmed,
                url: trimmed,
            }, { notifyOnFailure: false });
            // Fallback only if command registry missing handler (should not happen in Phase 4+).
            if (!(result?.ok && result.transaction_applied)) {
                if (range && !range.empty) {
                    editor.chain().focus().setTextSelection({ from: range.from, to: range.to }).run();
                }
                applyLinkToSelection(editor, trimmed);
            }
        }

        if (groupMode) {
            const info = { href: trimmed, previousHref: initialUrlRef.current, anchorText: openedTextRef.current || readEditorSelectionText(editor) };
            if (trimmed === '') {
                groupContext.onRemoved?.(info);
            } else {
                groupContext.onApplied?.(info);
            }
        }
        onClose();
    };

    const removeLink = () => {
        restoreEditorSelection();
        executeEditorCommand('remove_link_keep_text', { editor }, { notifyOnFailure: false });
        if (groupMode && initialUrlRef.current !== '') {
            groupContext.onRemoved?.({ href: initialUrlRef.current, previousHref: initialUrlRef.current, anchorText: openedTextRef.current });
        }
        onClose();
    };

    const openHref = () => {
        const trimmed = url.trim();
        if (trimmed) {
            window.open(trimmed, '_blank', 'noopener,noreferrer');
        }
    };

    const selectArticleResult = (item) => {
        const nextUrl = String(item?.url ?? '').trim();
        if (nextUrl === '') {
            return;
        }

        // Fill URL only — never rewrite Search input (avoids re-search + layout jump).
        setUrl(nextUrl);
        setArticleSearchError('');
        setApplyError('');
        inputRef.current?.focus();
    };

    const handleUseSearchUrl = useCallback(() => {
        const trimmed = searchUrlFallback.trim();
        if (trimmed === '') {
            return;
        }

        setUrl(trimmed);
        setArticleSearchError('');
        if (applyPlaceholderLink(trimmed)) {
            setSearchUrlFallback('');
        }
        inputRef.current?.focus();
    }, [applyPlaceholderLink, searchUrlFallback]);

    const handleAddPhraseToIdeaManager = async () => {
        const phrase = (readEditorSelectionText(editor) || anchorPhrase).trim();
        if (!canSearchArticles || phrase === '') {
            setArticleSearchError(t('link_bubble_assign_select_text'));
            return;
        }

        captureEditorSelection();
        setAssigning(true);
        setArticleSearchError('');
        setAssignNotice('');

        try {
            const result = await callEditArticleLivewire('addPhraseToIdeaManager', phrase);
            const status = String(result?.status ?? '');
            const outcome = String(result?.outcome ?? '');
            const message = String(result?.message ?? '').trim();
            const committed = outcome === 'added'
                || outcome === 'already_exists'
                || status === 'added'
                || status === 'partial'
                || status === 'already_in_idea_manager';
            if (!committed || outcome === 'error' || status === 'failed') {
                setArticleSearchError(message || t('link_bubble_assign_failed'));
                return;
            }
            if (outcome === 'already_exists' || status === 'already_in_idea_manager') {
                setAssignNotice(message || t('link_bubble_idea_already'));
            } else {
                setAssignNotice(message || t('link_bubble_idea_added'));
            }
            try {
                localStorage.setItem('seoOps:idea-manager:intake-ping', JSON.stringify({
                    ts: Date.now(),
                    site_id: Number(result?.site_id || 0),
                    domain: String(result?.domain || ''),
                    revision: Number(result?.revision || 0),
                    idea_refs: Array.isArray(result?.idea_refs) ? result.idea_refs : [],
                    phrase,
                }));
            } catch (_) { /* ignore quota */ }
        } catch (error) {
            const message = error instanceof Error ? error.message : t('link_bubble_assign_failed');
            setArticleSearchError(message);
        } finally {
            setAssigning(false);
        }
    };

    if (!anchorRect || !containerRef?.current) {
        return null;
    }

    return (
        <div
            ref={panelRef}
            className="seo-link-bubble"
            style={{ top: `${position.top}px`, left: `${position.left}px` }}
            onMouseDown={(e) => {
                // Never preventDefault on inputs — that blocks focus and looks "readonly".
                e.stopPropagation();
            }}
        >
            {canSearchArticles ? (
                <div className="seo-link-bubble-section">
                    <label className="seo-link-bubble-label" htmlFor="seo-link-article-search-input">
                        {t('link_bubble_article_search_label')}
                    </label>
                    <div className="seo-link-bubble-search-row">
                        <div className="seo-link-bubble-search-wrap">
                            <Search size={14} className="seo-link-bubble-search-icon" aria-hidden />
                            <input
                                id="seo-link-article-search-input"
                                ref={articleInputRef}
                                type="search"
                                className="seo-link-bubble-input seo-link-bubble-input--search"
                                value={articleQuery}
                                onChange={(e) => setArticleQuery(e.target.value)}
                                onFocus={() => restoreEditorSelection({ focusEditor: false })}
                                placeholder={t('link_bubble_article_search_placeholder')}
                                autoComplete="off"
                                readOnly={false}
                            />
                        </div>
                        <button
                            type="button"
                            className="seo-link-bubble-assign-btn"
                            disabled={assigning || anchorPhrase.trim() === ''}
                            title={t('link_bubble_assign_content_project')}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => void handleAddPhraseToIdeaManager()}
                        >
                            {assigning ? <Loader2 size={14} className="animate-spin" aria-hidden /> : null}
                            <span>{t('link_bubble_assign_content_project')}</span>
                        </button>
                    </div>
                    {assignNotice ? <p className="seo-link-bubble-assign-notice">{assignNotice}</p> : null}
                    {searchUrlFallback ? (
                        <div className="seo-link-bubble-search-fallback">
                            <p className="seo-link-bubble-search-fallback__url" title={searchUrlFallback}>
                                {searchUrlFallback}
                            </p>
                            <button
                                type="button"
                                className="seo-link-bubble-search-fallback-btn"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={handleUseSearchUrl}
                            >
                                {t('link_bubble_use_search_url')}
                            </button>
                        </div>
                    ) : null}
                    {groupContext?.stale ? <p className="seo-link-bubble-group-note">{t('link_bubble_group_stale')}</p> : null}
                    <div className="seo-link-bubble-results" role="listbox" aria-label={t('link_bubble_article_search_label')}>
                        {groupCandidates.map((item) => {
                            const isSelected = url.trim() !== '' && candidateKey(url) === candidateKey(item.url);

                            return (
                                <button
                                    key={`group-${item.url}`}
                                    type="button"
                                    role="option"
                                    aria-selected={isSelected}
                                    className={`seo-link-bubble-result${isSelected ? ' is-selected' : ''}`}
                                    data-link-picker-candidate={item.url}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => selectArticleResult(item)}
                                >
                                    <span className="seo-link-bubble-result__title">{item.title || item.url}</span>
                                    <span className="seo-link-bubble-result__url">{item.url}</span>
                                    {item.hint ? <span className={`seo-link-bubble-result__hint${item.hintClass ?? ''}`}>{item.hint}</span> : null}
                                </button>
                            );
                        })}
                        {groupCandidates.length > 0 ? <div className="seo-link-bubble-results-divider" aria-hidden /> : null}
                        {articleLoading || semanticLoading ? (
                            <p className="seo-link-bubble-results-empty is-loading">
                                <Loader2 size={14} className="seo-link-bubble-results-spinner animate-spin" aria-hidden />
                                <span>
                                    {semanticLoading
                                        ? t('link_bubble_article_search_semantic_loading')
                                        : t('link_bubble_article_search_loading')}
                                </span>
                            </p>
                        ) : articleResults.some((item) => !candidateKeys.has(candidateKey(item.url))) ? (
                            articleResults.filter((item) => !candidateKeys.has(candidateKey(item.url))).map((item) => {
                                const key = `${item.id ?? item.url}-${item.title}`;
                                const isSelected = url.trim() !== '' && url.trim() === String(item.url ?? '').trim();

                                return (
                                    <button
                                        key={key}
                                        type="button"
                                        role="option"
                                        className={`seo-link-bubble-result${isSelected ? ' is-selected' : ''}`}
                                        data-link-picker-search-result={item.url}
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={() => selectArticleResult(item)}
                                    >
                                        <span className="seo-link-bubble-result__title">{item.title}</span>
                                        <span className="seo-link-bubble-result__url">{item.url}</span>
                                    </button>
                                );
                            })
                        ) : (
                            <div className="seo-link-bubble-results-empty">
                                <p>
                                    {articleSearchError
                                        || (articleQuery.trim().length === 0
                                            ? t('link_bubble_article_search_type_to_search', {
                                                  count: ARTICLE_SEARCH_MIN_CHARS,
                                              })
                                            : articleQuery.trim().length < ARTICLE_SEARCH_MIN_CHARS
                                              ? t('link_bubble_article_search_min_chars', {
                                                    count: ARTICLE_SEARCH_MIN_CHARS,
                                                })
                                              : t('link_bubble_article_search_empty'))}
                                </p>
                                {ordinarySearchEmpty
                                && !semanticTried
                                && articleQuery.trim().length >= ARTICLE_SEARCH_MIN_CHARS ? (
                                    <button
                                        type="button"
                                        className="seo-link-bubble-semantic-btn"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={() => void runSemanticSearch()}
                                    >
                                        {t('link_bubble_article_search_semantic')}
                                    </button>
                                ) : null}
                            </div>
                        )}
                    </div>
                    {siteId ? (
                        <p className="seo-link-bubble-hint">{t('link_bubble_article_search_hint')}</p>
                    ) : null}
                </div>
            ) : null}

            <label className="seo-link-bubble-label" htmlFor="seo-link-url-input">
                URL
            </label>
            <div className="seo-link-bubble-row">
                <input
                    id="seo-link-url-input"
                    ref={inputRef}
                    type="text"
                    inputMode="url"
                    className="seo-link-bubble-input"
                    value={url}
                    onChange={(e) => setUrl(e.target.value)}
                    onFocus={() => restoreEditorSelection({ focusEditor: false })}
                    readOnly={false}
                    autoComplete="off"
                    autoCorrect="off"
                    autoCapitalize="off"
                    spellCheck={false}
                    name="seo-editor-link-url"
                    data-lpignore="true"
                    data-form-type="other"
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            applyLink();
                        }

                        if (e.key === 'Escape') {
                            e.preventDefault();
                            onClose();
                        }
                    }}
                    placeholder="https://"
                />
                <button type="button" className="seo-link-bubble-icon-btn" title="Open link" onClick={openHref}>
                    <ExternalLink size={15} />
                </button>
                <button type="button" className="seo-link-bubble-icon-btn is-danger" title="Remove link" onClick={removeLink}>
                    <Trash2 size={15} />
                </button>
            </div>
            {applyError ? <p className="seo-link-bubble-apply-error" role="alert">{applyError}</p> : null}
            <div className="seo-link-bubble-actions">
                <button type="button" className="seo-link-bubble-btn" onClick={onClose}>
                    {t('cancel')}
                </button>
                <button type="button" className="seo-link-bubble-btn is-primary" onClick={applyLink}>
                    {t('apply')}
                </button>
            </div>
        </div>
    );
}
