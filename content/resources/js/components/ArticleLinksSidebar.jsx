import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Link2, Loader2, RotateCcw } from 'lucide-react';
import { t } from '../utils/i18n';
import ArticleAssistantWidget from '@ai-prompt-addon/components/ArticleAssistantWidget.jsx';
import { ensureKeywordForReview, toggleKeywordManualError } from '@seo-addon/utils/keywordReviewApi.js';
import {
    buildVisibleInternalSuggestions,
    isSpecialOrContactHref,
    isSuggestionExcluded,
    mergeSuggestionCatalog,
    normalizeLinkLabel,
    normalizeHrefForCompare,
    partitionSuggestionCatalogBySite,
} from '../utils/articleLinkSuggestionFilter';
import {
    clearExcludedLinkSuggestions,
    loadExcludedLinkSuggestions,
} from '../utils/articleExcludedLinkSuggestionsStorage';
import {
    loadInternalLinkSuggestionSession,
    resolveSuggestionSessionCache,
    saveInternalLinkSuggestionSession,
} from '../utils/articleInternalLinkSuggestionSessionStorage';
import { csrfToken, seoArticleApiFetch } from '@seo-addon/utils/seoArticleApi.js';
import {
    normalizeLinksPayload,
    readCoreArticleIdentity,
} from '../utils/articleEditorPayloadAdapters';
import { getEditorCommandHost } from '../utils/editorCommands';
import { insertSuggestedInternalLinkAction } from '../utils/suggestedInternalLinkInsertAction';
import { requestEditorDocumentHtml } from '../utils/editorDocumentHtml';
import {
    KeywordList,
    LinkAssistantSection,
    occurrenceCount,
    patchSuggestionAnchorInList,
} from './links/LinkKeywordList';
import InternalLinkPanel from './links/InternalLinkPanel';

/**
 * Link Assistant (Task 2B): exactly two areas — Internal Link (existing links + Semantic Tag workflow) and
 * External Link (unchanged UI/business). The former main-domain suggestion section, the domain link list
 * section and the keyword-based Internal suggestion UI were removed, with the requests/computation only they used.
 */

/**
 * Links panel base payload (extracted links + suggestion engines) — no keyword suggestion scan.
 * @param {number} articleId
 * @param {AbortSignal} [signal]
 */
async function fetchEditorLinksBase(articleId, signal) {
    const id = Number(articleId ?? 0);
    if (!Number.isFinite(id) || id <= 0) {
        throw new Error('Invalid article id');
    }

    const url =
        window.__SEO_EDITOR_LAZY_ENDPOINTS__?.links
        || `/api/seo/articles/${id}/editor/links`;

    const { response, data } = await seoArticleApiFetch(url, {
        method: 'GET',
        signal,
        headers: {
            Accept: 'application/json',
            ...(csrfToken() ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
        },
    });

    if (!response.ok || data?.success === false) {
        throw new Error(String(data?.message ?? 'links_base_failed'));
    }

    return normalizeLinksPayload(data);
}

/**
 * External keyword suggestions — only after an explicit click (scope=external; Internal uses Semantic Tags).
 * @param {number} articleId
 * @param {{ content?: string, signal?: AbortSignal }} [options]
 */
async function fetchExternalLinkSuggestions(articleId, options = {}) {
    const id = Number(articleId ?? 0);
    if (!Number.isFinite(id) || id <= 0) {
        throw new Error('Invalid article id');
    }

    const url =
        window.__SEO_EDITOR_LAZY_ENDPOINTS__?.linksSuggestions
        || `/api/seo/articles/${id}/editor/links/suggestions`;

    const { response, data } = await seoArticleApiFetch(url, {
        method: 'POST',
        signal: options.signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(csrfToken() ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
        },
        body: JSON.stringify({
            mode: 'full',
            scope: 'external',
            content: typeof options.content === 'string' ? options.content : '',
            existing_internal: [],
            discovery_cursor: null,
        }),
    });

    if (!response.ok || data?.success === false) {
        throw new Error(String(data?.message ?? 'links_suggestions_failed'));
    }

    return normalizeLinksPayload(data);
}

function readEditorSeoBootstrap() {
    try {
        const el = document.getElementById('seo-article-initial-seo');
        const raw = el?.textContent?.trim();
        if (!raw) {
            return null;
        }

        const data = JSON.parse(raw);

        return data && typeof data === 'object' ? data : null;
    } catch {
        return null;
    }
}

function readArticleMetaIds(propArticleId = null, propSiteId = null) {
    const fromPropId = Number(propArticleId ?? 0);
    const fromPropSite = Number(propSiteId ?? 0);
    if (Number.isFinite(fromPropId) && fromPropId > 0) {
        const core = readCoreArticleIdentity();
        return {
            articleId: fromPropId,
            siteId: Number.isFinite(fromPropSite) && fromPropSite > 0 ? fromPropSite : core.siteId,
        };
    }

    const core = readCoreArticleIdentity();
    if (core.articleId > 0) {
        return core;
    }

    // Legacy fallback (older cached HTML).
    try {
        const el = document.getElementById('seo-article-meta');
        const raw = el?.textContent?.trim();
        if (!raw) {
            return { articleId: 0, siteId: 0 };
        }

        const meta = JSON.parse(raw);

        return {
            articleId: Number(meta?.id ?? 0),
            siteId: Number(meta?.site_id ?? meta?.siteId ?? 0),
        };
    } catch {
        return { articleId: 0, siteId: 0 };
    }
}

function buildSuggestionsInputKey(articleId, content) {
    const focus =
        String(document.querySelector('#seo-article-focus-keyword, [data-seo-focus-keyword]')?.value
            ?? document.querySelector('input[name="focus_keyword"]')?.value
            ?? '')
            .trim()
            .toLowerCase();
    const text = String(content || '');
    let hash = 2166136261;
    for (let i = 0; i < text.length; i += 1) {
        hash ^= text.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }
    return `${articleId}|${focus}|${text.length}|${hash >>> 0}`;
}

/** Section open state per article for this page session (Link Assistant body unmounts on widget switch). */
const linkSectionMemory = new Map();

export default function ArticleLinksSidebar({
    articleId: articleIdProp = null,
    siteId: siteIdProp = null,
}) {
    const articleMetaRef = useRef(readArticleMetaIds(articleIdProp, siteIdProp));
    const editorSeoBootstrap = useRef(readEditorSeoBootstrap());
    const siteDomainRef = useRef(String(editorSeoBootstrap.current?.site_domain ?? '').trim());
    const articleLanguage = String(editorSeoBootstrap.current?.language ?? editorSeoBootstrap.current?.article_language ?? '').trim();
    const [reviewLoadingKey, setReviewLoadingKey] = useState('');
    const [errorKeywordIds, setErrorKeywordIds] = useState(() => new Set());
    const externalCatalogRef = useRef(
        mergeSuggestionCatalog(
            editorSeoBootstrap.current?.suggested_external_links_catalog ?? [],
            editorSeoBootstrap.current?.suggested_external_links ?? [],
            partitionSuggestionCatalogBySite(
                mergeSuggestionCatalog(
                    editorSeoBootstrap.current?.suggested_internal_links_catalog ?? [],
                    editorSeoBootstrap.current?.suggested_internal_links ?? [],
                ),
                siteDomainRef.current,
            ).external,
        ),
    );
    const [catalogVersion, setCatalogVersion] = useState(0);
    const [anchorEditTick, setAnchorEditTick] = useState(0);
    const stableExternalSuggestionsRef = useRef([]);
    const stableExternalSuggestionsKeyRef = useRef('');
    const [links, setLinks] = useState(() => ({
        internal: editorSeoBootstrap.current?.extracted_links?.internal ?? [],
        external: (editorSeoBootstrap.current?.extracted_links?.external ?? []).filter(
            (item) => !isSpecialOrContactHref(item?.href),
        ),
    }));
    const [articlePlainText, setArticlePlainText] = useState('');
    const [excludedSuggestionLabels, setExcludedSuggestionLabels] = useState(() => {
        const { articleId, siteId } = articleMetaRef.current;

        return new Set(loadExcludedLinkSuggestions(articleId, siteId));
    });
    const [activeKey, setActiveKey] = useState('');
    const [cycleByKey, setCycleByKey] = useState({});
    // Section open state survives widget switches (the sidebar body unmounts when another widget is active).
    const sectionMemoryKey = Number(articleMetaRef.current?.articleId ?? 0);
    const [internalCollapsed, setInternalCollapsed] = useState(() => linkSectionMemory.get(sectionMemoryKey)?.internal ?? true);
    const [externalCollapsed, setExternalCollapsed] = useState(() => linkSectionMemory.get(sectionMemoryKey)?.external ?? true);
    useEffect(() => {
        if (sectionMemoryKey > 0) {
            linkSectionMemory.set(sectionMemoryKey, { internal: internalCollapsed, external: externalCollapsed });
        }
    }, [sectionMemoryKey, internalCollapsed, externalCollapsed]);
    const [linkSectionFilter, setLinkSectionFilter] = useState('all');
    const [baseLoading, setBaseLoading] = useState(true);
    const [baseError, setBaseError] = useState(null);
    const [externalLoading, setExternalLoading] = useState(false);
    const [externalError, setExternalError] = useState(null);
    const externalAbortRef = useRef(null);
    const externalSeqRef = useRef(0);
    const suggestionEnginesRef = useRef({ internal: 'semantic_v2', external: 'legacy' });
    const [suggestionEngines, setSuggestionEngines] = useState({ internal: 'semantic_v2', external: 'legacy' });
    const [hiddenRowKeys, setHiddenRowKeys] = useState(() => new Set());
    const selectedSuggestionOccurrenceRef = useRef(null);

    const restoreCachedExternal = async () => {
        const { articleId, siteId } = articleMetaRef.current;
        const content = await requestEditorDocumentHtml();
        const resolved = resolveSuggestionSessionCache(loadInternalLinkSuggestionSession(articleId, siteId), {
            articleId,
            siteId,
            contentFingerprint: buildSuggestionsInputKey(articleId, content),
            suggestionEngines: suggestionEnginesRef.current,
        });
        if (resolved.external !== null) {
            externalCatalogRef.current = mergeSuggestionCatalog(externalCatalogRef.current, resolved.external);
            setCatalogVersion((value) => value + 1);
        }
    };

    useEffect(() => {
        // Lazy mount often misses prior client-document scans — ask editor to republish.
        window.dispatchEvent(new CustomEvent('seo-editor-links-rescan-request'));
    }, []);

    useEffect(() => {
        const onLinkSection = (event) => {
            const section = String(event?.detail?.section ?? 'all');
            setLinkSectionFilter(section);

            if (section === 'links') {
                setInternalCollapsed(false);
                setExternalCollapsed(false);
            }
        };

        window.addEventListener('seo-assistant-link-section', onLinkSection);

        return () => window.removeEventListener('seo-assistant-link-section', onLinkSection);
    }, []);

    // Links open → base payload only (extracted links + engines). No Semantic call here.
    useEffect(() => {
        const { articleId } = articleMetaRef.current;
        const controller = new AbortController();
        setBaseLoading(true);
        setBaseError(null);

        void (async () => {
            try {
                const payload = await fetchEditorLinksBase(articleId, controller.signal);
                if (controller.signal.aborted) {
                    return;
                }
                if (payload.suggestionEngines) {
                    suggestionEnginesRef.current = payload.suggestionEngines;
                    setSuggestionEngines(payload.suggestionEngines);
                    void restoreCachedExternal();
                }
                setBaseError(null);
            } catch (error) {
                if (error?.name === 'AbortError' || controller.signal.aborted) {
                    return;
                }
                setBaseError(t('editor_links_load_error'));
            } finally {
                if (!controller.signal.aborted) {
                    setBaseLoading(false);
                }
            }
        })();

        return () => {
            controller.abort();
            externalAbortRef.current?.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- one-shot base load
    }, []);

    const loadExternalSuggestions = async ({ force = false } = {}) => {
        const { articleId, siteId } = articleMetaRef.current;
        if (externalLoading) {
            return;
        }
        externalAbortRef.current?.abort();
        const controller = new AbortController();
        externalAbortRef.current = controller;
        const seq = externalSeqRef.current + 1;
        externalSeqRef.current = seq;
        setExternalLoading(true);
        setExternalError(null);
        try {
            const content = await requestEditorDocumentHtml();
            const fingerprint = buildSuggestionsInputKey(articleId, content);
            const session = loadInternalLinkSuggestionSession(articleId, siteId);
            const cached = force ? null : resolveSuggestionSessionCache(session, {
                articleId,
                siteId,
                contentFingerprint: fingerprint,
                suggestionEngines: suggestionEnginesRef.current,
            }).external;
            let catalog = cached;
            if (catalog === null) {
                const payload = await fetchExternalLinkSuggestions(articleId, { content, signal: controller.signal });
                if (controller.signal.aborted || seq !== externalSeqRef.current) {
                    return;
                }
                if (payload?.suggestionEngines) {
                    suggestionEnginesRef.current = payload.suggestionEngines;
                    setSuggestionEngines(payload.suggestionEngines);
                }
                catalog = mergeSuggestionCatalog(
                    payload.suggestedExternalLinksCatalog ?? [],
                    payload.suggestedExternalLinks ?? [],
                    partitionSuggestionCatalogBySite(
                        mergeSuggestionCatalog(payload.suggestedInternalLinksCatalog ?? [], payload.suggestedInternalLinks ?? []),
                        siteDomainRef.current,
                    ).external,
                );
                saveInternalLinkSuggestionSession(articleId, siteId, {
                    contentFingerprint: fingerprint,
                    catalog: [],
                    externalCatalog: catalog,
                    phase: 'source1_done',
                    hasResults: catalog.length > 0,
                    exhausted: false,
                    failedKeys: [],
                    visibleCount: 0,
                    discoveryCursor: null,
                    suggestionEngines: suggestionEnginesRef.current,
                    generated: { internal: false, external: true },
                });
            }
            externalCatalogRef.current = catalog;
            setCatalogVersion((value) => value + 1);
            setHiddenRowKeys(new Set());
        } catch (error) {
            if (error?.name === 'AbortError' || controller.signal.aborted || seq !== externalSeqRef.current) {
                return;
            }
            setExternalError(t('links_suggestions_retry'));
        } finally {
            if (seq === externalSeqRef.current) {
                setExternalLoading(false);
            }
        }
    };

    const hideSuggestionRow = (itemKey) => {
        if (!itemKey) {
            return;
        }
        setHiddenRowKeys((prev) => {
            if (prev.has(itemKey)) {
                return prev;
            }
            const next = new Set(prev);
            next.add(itemKey);
            return next;
        });
    };

    const togglePhraseError = async (item, itemKey) => {
        const text = String(item?.text ?? '').trim();
        if (text === '') {
            return;
        }

        let keywordId = Number(item?.keyword_id ?? 0);
        if (keywordId <= 0) {
            const { siteId } = articleMetaRef.current;
            if (siteId <= 0) {
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: t('keyword_review_missing_keyword_title'),
                            body: t('keyword_review_missing_keyword_body'),
                            status: 'danger',
                        },
                    }),
                );
                return;
            }

            setReviewLoadingKey(itemKey);
            try {
                const ensured = await ensureKeywordForReview({
                    phrase: text,
                    site_id: siteId,
                    target_url: item?.href ?? item?.target_url ?? null,
                    target_article_id: item?.target_article_id ?? null,
                });
                keywordId = Number(ensured.id ?? 0);
                if (keywordId > 0) {
                    const labelKey = normalizeLinkLabel(text);
                    const patchList = (list) => (Array.isArray(list) ? list.map((row) => (
                        normalizeLinkLabel(row?.text) === labelKey
                            ? { ...row, keyword_id: keywordId }
                            : row
                    )) : list);
                    externalCatalogRef.current = patchList(externalCatalogRef.current);
                    stableExternalSuggestionsRef.current = patchList(stableExternalSuggestionsRef.current);
                    setCatalogVersion((value) => value + 1);
                }
            } catch (error) {
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: t('keyword_review_missing_keyword_title'),
                            body: String(error?.message ?? t('keyword_review_missing_keyword_body')),
                            status: 'danger',
                        },
                    }),
                );
                setReviewLoadingKey('');
                return;
            }
        }

        if (keywordId <= 0) {
            setReviewLoadingKey('');
            window.dispatchEvent(
                new CustomEvent('seo-article-editor-notify', {
                    detail: {
                        title: t('keyword_review_missing_keyword_title'),
                        body: t('keyword_review_missing_keyword_body'),
                        status: 'danger',
                    },
                }),
            );
            return;
        }

        setReviewLoadingKey(itemKey);
        try {
            const result = await toggleKeywordManualError(keywordId, {
                article_id: articleMetaRef.current.articleId,
                source: 'article_suggestion',
            });
            setErrorKeywordIds((prev) => {
                const next = new Set(prev);
                if (result.manual_error) {
                    next.add(keywordId);
                } else {
                    next.delete(keywordId);
                }
                return next;
            });
        } catch (error) {
            window.dispatchEvent(
                new CustomEvent('seo-article-editor-notify', {
                    detail: {
                        title: t('keyword_review_error_failed_title'),
                        body: String(error?.message ?? t('keyword_review_error_failed_body')),
                        status: 'danger',
                    },
                }),
            );
        } finally {
            setReviewLoadingKey('');
        }
    };

    const clearExcludedSuggestions = () => {
        const { articleId, siteId } = articleMetaRef.current;
        clearExcludedLinkSuggestions(articleId, siteId);
        setExcludedSuggestionLabels(new Set());

        window.dispatchEvent(
            new CustomEvent('seo-article-editor-notify', {
                detail: {
                    title: t('links_clear_excluded_done_title'),
                    body: t('links_clear_excluded_done_body'),
                    status: 'success',
                },
            }),
        );
    };

    useEffect(() => {
        const onLinksUpdate = (event) => {
            const detail = event.detail ?? {};
            if (detail.source === 'links-base') {
                return;
            }
            const incomingSiteDomain = String(detail.site_domain ?? '').trim();
            if (incomingSiteDomain !== '') {
                siteDomainRef.current = incomingSiteDomain;
            }

            const payload = detail.links ?? detail.extracted_links;
            if (payload && typeof payload === 'object') {
                setLinks((prev) => ({
                    ...prev,
                    internal: Array.isArray(payload.internal) ? payload.internal : [],
                    external: (Array.isArray(payload.external) ? payload.external : []).filter(
                        (item) => !isSpecialOrContactHref(item?.href),
                    ),
                }));
                setCycleByKey({});
                setHiddenRowKeys(new Set());
            }
            if (typeof detail.article_plain_text === 'string') {
                setArticlePlainText(detail.article_plain_text);
            }

            // External catalogs published by the editor (keyword catalog rows on another domain included).
            const incomingExternal = mergeSuggestionCatalog(
                Array.isArray(detail.suggested_external_links_catalog) ? detail.suggested_external_links_catalog : [],
                Array.isArray(detail.suggested_external) ? detail.suggested_external : [],
                Array.isArray(detail.suggested_external_links) ? detail.suggested_external_links : [],
                partitionSuggestionCatalogBySite(
                    mergeSuggestionCatalog(
                        Array.isArray(detail.suggested_internal_links_catalog) ? detail.suggested_internal_links_catalog : [],
                        Array.isArray(detail.suggested_internal) ? detail.suggested_internal : [],
                    ),
                    siteDomainRef.current,
                ).external,
            );
            if (incomingExternal.length > 0) {
                externalCatalogRef.current = mergeSuggestionCatalog(externalCatalogRef.current, incomingExternal);
                setCatalogVersion((version) => version + 1);
            }
        };

        const onInserted = () => {
            setHiddenRowKeys(new Set());
        };

        window.addEventListener('seo-editor-links-updated', onLinksUpdate);
        window.addEventListener('seo-editor-suggested-link-inserted', onInserted);

        return () => {
            window.removeEventListener('seo-editor-links-updated', onLinksUpdate);
            window.removeEventListener('seo-editor-suggested-link-inserted', onInserted);
        };
    }, []);

    const internal = links.internal ?? [];
    const external = links.external ?? [];

    const suggestedExternal = useMemo(() => {
        const plain = articlePlainText.trim();
        const pool = externalCatalogRef.current;
        const internalSignature = (internal ?? [])
            .map((item) => `${normalizeLinkLabel(item?.text)}|${normalizeHrefForCompare(item?.href)}`)
            .join(';');
        const externalSignature = (external ?? [])
            .map((item) => `${normalizeLinkLabel(item?.text)}|${normalizeHrefForCompare(item?.href)}`)
            .join(';');
        const poolKey = `${catalogVersion}:${internalSignature}:${externalSignature}:${plain}:external`;

        if (stableExternalSuggestionsKeyRef.current !== poolKey) {
            stableExternalSuggestionsKeyRef.current = poolKey;
            stableExternalSuggestionsRef.current = buildVisibleInternalSuggestions({
                catalog: pool,
                internal,
                external,
                excludedLabels: [],
                skipContentFilter: true,
                maxSlots: Number.MAX_SAFE_INTEGER,
            });
        }

        return stableExternalSuggestionsRef.current.filter((item) => {
            const href = String(item?.href ?? item?.target_url ?? '').trim();
            if (href === '' || isSpecialOrContactHref(href) || href === '#' || href.startsWith('#')) {
                return false;
            }
            if (suggestionEngines.external === 'wiki_v2') {
                try {
                    const url = new URL(href);
                    const host = url.hostname.toLowerCase();
                    if (url.protocol !== 'https:' || (host !== 'en.wikipedia.org' && host !== 'vi.wikipedia.org') || !url.pathname.startsWith('/wiki/')) {
                        return false;
                    }
                } catch {
                    return false;
                }
            }

            return !isSuggestionExcluded(String(item?.text ?? ''), excludedSuggestionLabels);
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps -- refs are versioned by catalogVersion/anchorEditTick
    }, [internal, external, excludedSuggestionLabels, articlePlainText, catalogVersion, anchorEditTick, suggestionEngines.external]);

    const copyKeyword = async (value) => {
        const text = String(value ?? '').trim();
        if (!text) {
            return;
        }

        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(text);
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.top = '-1000px';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }

            window.dispatchEvent(
                new CustomEvent('seo-article-editor-notify', {
                    detail: {
                        title: t('links_copied_title'),
                        body: `«${text}»`,
                        status: 'success',
                    },
                }),
            );
        } catch {
            window.dispatchEvent(
                new CustomEvent('seo-article-editor-notify', {
                    detail: {
                        title: t('links_copy_failed_title'),
                        body: t('links_copy_failed_body'),
                        status: 'warning',
                    },
                }),
            );
        }
    };

    const scrollToKeyword = (item, type, listIndex, itemKey, options = {}) => {
        setActiveKey(itemKey);
        const text = String(item?.text ?? '').trim();
        const href = String(item?.href ?? '').trim();
        const count = occurrenceCount(item);
        const currentCycle = Number(cycleByKey[itemKey] ?? 0);
        const nextIndex = count > 1 ? currentCycle % count : 0;

        setCycleByKey((prev) => ({
            ...prev,
            [itemKey]: currentCycle + 1,
        }));

        const detail = {
            href,
            text,
            offset: item.offset,
            type,
            index: type === 'faq'
                ? (typeof item.index === 'number' ? item.index : nextIndex)
                : nextIndex,
            faqIndex: type === 'faq'
                ? (typeof item.index === 'number' ? item.index : nextIndex)
                : undefined,
            searchPlainText: options.searchPlainText === true,
            preferHrefMatch: !text && !!href,
            // Existing-link lists only: open the LinkEditBubble on the located occurrence.
            openLinkEditor: options.openLinkEditor === true,
        };
        const actions = getEditorCommandHost()?.actions;
        if (typeof actions?.scrollToLink === 'function') {
            actions.scrollToLink(detail);
            return;
        }
        window.dispatchEvent(new CustomEvent('seo-editor-scroll-to-link', { detail }));
    };

    const removeInternalLink = (item) => {
        const text = String(item?.text ?? '').trim();
        const href = String(item?.href ?? '').trim();
        if (!text && !href) {
            return;
        }

        const detail = { text, href };
        const actions = getEditorCommandHost()?.actions;
        if (typeof actions?.removeInternalLink === 'function') {
            actions.removeInternalLink(detail);
            return;
        }
        window.dispatchEvent(new CustomEvent('seo-editor-remove-internal-link', { detail }));
    };

    const updateSuggestionAnchor = (item, _itemKey, nextText) => {
        const trimmed = String(nextText ?? '').trim();
        if (trimmed === '') {
            return;
        }

        externalCatalogRef.current = patchSuggestionAnchorInList(externalCatalogRef.current, item, trimmed);
        stableExternalSuggestionsRef.current = patchSuggestionAnchorInList(
            stableExternalSuggestionsRef.current,
            item,
            trimmed,
        );
        setAnchorEditTick((tick) => tick + 1);
    };

    const insertSuggestedLink = (item, _index, itemKey) => {
        const stored = selectedSuggestionOccurrenceRef.current;
        const occurrence =
            stored?.itemKey === itemKey && stored?.occurrence
                ? stored.occurrence
                : null;

        const mode = insertSuggestedInternalLinkAction({ item, occurrence });
        if (mode === 'custom' || mode === 'match') {
            hideSuggestionRow(itemKey);
        }
    };

    const linkCountBadge = internal.length + external.length;
    const showLinksCluster = linkSectionFilter === 'all' || linkSectionFilter === 'links';
    const { articleId, siteId } = articleMetaRef.current;

    return (
        <ArticleAssistantWidget
            widgetId="links"
            title="Link Assistant"
            icon={Link2}
            badge={linkCountBadge > 0 ? linkCountBadge : null}
            defaultCollapsed={false}
            className="seo-assistant-widget--links"
            helpContextKey="article_editor.panel.links"
        >
            <div className="seo-link-assistant">
                {baseLoading ? (
                    <div className="seo-module-loading p-3 text-sm text-gray-500 dark:text-gray-400">
                        {t('editor_module_loading')}
                    </div>
                ) : null}
                {baseError ? (
                    <div className="seo-module-error p-3 text-sm text-rose-600 dark:text-rose-400">
                        <p>{baseError}</p>
                    </div>
                ) : null}
                {showLinksCluster ? (
                    <>
                        <LinkAssistantSection
                            title={t('links_internal_title', { count: internal.length })}
                            count={internal.length}
                            collapsed={internalCollapsed}
                            onToggle={() => setInternalCollapsed((value) => !value)}
                            sectionKey="links"
                        >
                            <div className="wp-article-links-group">
                                <h3 className="wp-article-links-group__title">{t('links_internal_title', { count: internal.length })}</h3>
                                {internal.length > 0 ? (
                                    <KeywordList
                                        items={internal}
                                        title=""
                                        activeKey={activeKey}
                                        target="editor"
                                        hideTitle
                                        onKeywordClick={(item, index, itemKey) =>
                                            scrollToKeyword(item, 'internal', index, itemKey, { openLinkEditor: true })
                                        }
                                        onCopyKeyword={copyKeyword}
                                        onRemoveInternalLink={removeInternalLink}
                                    />
                                ) : (
                                    <p className="wp-article-links-empty">{t('links_internal_empty')}</p>
                                )}
                            </div>
                            {/* Outside .wp-article-links-group (max-height 300px): the panel bounds its own chip/member lists. */}
                            <InternalLinkPanel
                                articleId={articleId}
                                siteId={siteId}
                                language={articleLanguage}
                                open={!internalCollapsed}
                                existingInternal={internal}
                            />
                        </LinkAssistantSection>

                        <LinkAssistantSection
                            title={`External Links (${external.length})`}
                            count={external.length}
                            collapsed={externalCollapsed}
                            onToggle={() => setExternalCollapsed((value) => !value)}
                            sectionKey="links"
                        >
                            <div className="wp-article-links-group">
                                <h3 className="wp-article-links-group__title">
                                    {t('links_external_title', { count: external.length })}
                                </h3>
                                {external.length > 0 ? (
                                    <KeywordList
                                        items={external}
                                        title=""
                                        activeKey={activeKey}
                                        target="editor"
                                        hideTitle
                                        onKeywordClick={(item, index, itemKey) =>
                                            scrollToKeyword(item, 'external', index, itemKey, { openLinkEditor: true })
                                        }
                                        onCopyKeyword={copyKeyword}
                                    />
                                ) : (
                                    <p className="wp-article-links-empty">{t('links_external_empty')}</p>
                                )}
                                <div className="wp-article-links-generate-row">
                                    <button
                                        type="button"
                                        className="wp-article-links-clear-excluded-btn"
                                        disabled={externalLoading}
                                        aria-busy={externalLoading ? 'true' : 'false'}
                                        onClick={() => void loadExternalSuggestions()}
                                    >
                                        {externalLoading ? <Loader2 size={13} className="animate-spin" aria-hidden /> : <RotateCcw size={13} aria-hidden />}
                                        {externalLoading ? t('links_suggestions_loading') : t('links_generate_suggestions')}
                                    </button>
                                </div>
                                {externalError ? (
                                    <p className="wp-article-links-empty text-rose-600 dark:text-rose-400" role="alert">
                                        <button
                                            type="button"
                                            className="wp-article-links-clear-excluded-btn"
                                            disabled={externalLoading}
                                            onClick={() => void loadExternalSuggestions({ force: true })}
                                        >
                                            {externalError}
                                        </button>
                                    </p>
                                ) : null}
                                {suggestedExternal.length > 0 ? (
                                    <KeywordList
                                        items={suggestedExternal}
                                        title={t(
                                            suggestionEngines.external === 'wiki_v2'
                                                ? 'links_wiki_suggestion_title'
                                                : 'links_legacy_external_suggestion_title',
                                            { count: suggestedExternal.length },
                                        )}
                                        activeKey={activeKey}
                                        target="editor"
                                        variant="suggestion"
                                        suggestionKind="external"
                                        hideTitle
                                        hiddenRowKeys={hiddenRowKeys}
                                        reviewLoadingKey={reviewLoadingKey}
                                        errorKeywordIds={errorKeywordIds}
                                        onKeywordClick={(item, index, itemKey) =>
                                            scrollToKeyword(item, 'external', index, itemKey, {
                                                searchPlainText: true,
                                            })
                                        }
                                        onInsertSuggestion={insertSuggestedLink}
                                        onUpdateSuggestionAnchor={updateSuggestionAnchor}
                                        onCopyKeyword={copyKeyword}
                                        onToggleError={(item, _index, itemKey) => togglePhraseError(item, itemKey)}
                                    />
                                ) : null}
                                {excludedSuggestionLabels.size > 0 ? (
                                    <button
                                        type="button"
                                        className="wp-article-links-clear-excluded-btn"
                                        title={t('links_clear_excluded_title')}
                                        onClick={clearExcludedSuggestions}
                                    >
                                        <RotateCcw size={13} aria-hidden />
                                        {t('links_clear_excluded', { count: excludedSuggestionLabels.size })}
                                    </button>
                                ) : null}
                            </div>
                        </LinkAssistantSection>
                    </>
                ) : null}
            </div>
        </ArticleAssistantWidget>
    );
}
