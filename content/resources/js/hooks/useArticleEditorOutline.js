import { TIPTAP_HTML_PARSE_OPTIONS } from '../utils/inlineWhitespaceGuard';
import {
    buildClientOutlineTree,
    extractOutlineHeadingFromBlock,
    normalizeOutlineHeadingText,
    outlineHeadingFingerprint,
} from '../utils/articleEditorClientOutline';
import {
    changeHeadingLevelInHtml,
    convertHeadingInHtml,
    deleteHeadingKeepContentInHtml,
    deleteHeadingWithContentInHtml,
    insertAfterHeadingSectionInHtml,
    renameHeadingInHtml,
    setOutlineVisibleInHtml,
} from '../utils/articleEditorOutlineMutations';
import { executeEditorCommand } from '../utils/editorCommands';
import {
    buildEditorSections,
    createEmptySectionBlocks,
    createEmptyTextBlock,
    ensureH2SectionsHaveEditableBody,
    findBlockIdForOutlineHeading,
    flattenOutlineHeadingKeys,
    flattenOutlineNodes,
    isPersistedOutlineHeadingId,
    outlineApiRequest,
    outlineHeadingKey,
    resolveBlockIdFromOutlineHeadingId,
    truncateOutlineHeadingText,
} from '../utils/contentDocumentHelpers';
import { isCanonicalLockedHeadingHtml } from '../utils/editorHtmlUtils';
import { callEditArticleLivewire } from '../utils/articleEditorLivewire';
import {
    scrollEditorTargetIntoView,
    scrollEditorTargetIntoViewAsync,
    selectEditorScroller,
} from '../utils/ctaSectionNavigator';
import {
    buildCollapsedBaselineMap,
    sectionStructureKey,
    waitAndScrollToHeading,
    waitForNextPaint,
} from '../utils/outlineSectionBaseline';
import { parseFeaturedSnippetNewSectionBlocks } from '@media-addon/utils/blockImageUtils.js';
import { setArticleAutosaveLock } from '../utils/articleAutosaveLock';
import { t } from '../utils/i18n';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';

/** UI backstop above the server's ~100s interactive AI wall clock. */
const FEATURED_SNIPPET_CLIENT_TIMEOUT_MS = 150_000;

/**
 * useArticleEditorOutline - extracted from SeoArticleEditor.jsx (Task 7 mechanical
 * extraction). Mechanical move - no behavior change.
 */
export default function useArticleEditorOutline({ activeBlockId, activateBlock = null, articleId, articleTitle, blockEditorsRef, blockFlushRef, blocksRef, canGenerateFeaturedSnippet, collapseSectionsExcept, collapsedSectionIds = {}, commitActiveBlock, editorSections, featuredSnippetGenerating, featuredSnippetPreviewHtml, featuredSnippetTargetRef, focusImageBlock, focusKeyword, focusedOutlineHeadingRef, outlineAppendDoneRef, outlineAppendInflightRef, outlineFingerprintRef, outlineHasSavedHeadings, outlineHeadingIdsByBlockIdRef, outlineHeadingIdsByKeyRef, outlineRailRef, markSeoStale, sectionByBlockId, sectionExpandAllowedRef = null, sectionHeadingBlockIds, setActiveBlockId, setBlocks, setClientOutline, setCollapsedSectionIds, setFeaturedSnippetGenerating, setFeaturedSnippetPreviewHtml, setFeaturedSnippetPromptOpen, setGlobalEditor, setImagesTabJumpTarget, setInsertMenu, setOutlineHasSavedHeadings, setOutlineHeadingKeys, setOutlineJumpTarget = null, setOutlineTreeSync, setSectionTitleEditRequest, syncOutlineFocusFromBlock, tempMergeRef }) {
    const resolveBlockIdForOutlineHeadingId = useCallback(
        (headingId) =>
            resolveBlockIdFromOutlineHeadingId(headingId, outlineHeadingIdsByBlockIdRef.current),
        [],
    );

    const mutateOutlineHeading = useCallback((node, commandName, payload, htmlMutator) => {
        const blockId = String(node?.block_id ?? '').trim()
            || resolveBlockIdForOutlineHeadingId(node?.id);
        const headingIndex = Number(node?.heading_index ?? 0);
        if (!blockId) {
            return false;
        }

        commitActiveBlock?.();
        const editor = blockEditorsRef.current.get(blockId);
        if (editor && !editor.isDestroyed) {
            const result = executeEditorCommand(commandName, {
                editor,
                headingIndex,
                ...payload,
            }, { notifyOnFailure: false });
            if (result?.ok && result.transaction_applied) {
                outlineFingerprintRef.current = '';
                return true;
            }
        }

        if (typeof htmlMutator !== 'function') {
            return false;
        }

        setBlocks((prev) => prev.map((block) => {
            if (block.id !== blockId || block.type !== 'text') {
                return block;
            }
            const nextHtml = htmlMutator(block.content || '', headingIndex);
            if (nextHtml === block.content) {
                return block;
            }

            return { ...block, content: nextHtml };
        }));
        outlineFingerprintRef.current = '';

        return true;
    }, [commitActiveBlock, resolveBlockIdForOutlineHeadingId]);

    const applyOutlineHeadingText = useCallback(({ level, oldText, newText, headingId = null, headingIndex = null, blockId = null }) => {
        const targetLevel = Number(level) || 0;
        const target = truncateOutlineHeadingText(oldText);
        const replacement = truncateOutlineHeadingText(newText);
        if (target === '' || replacement === '' || target === replacement) {
            return;
        }

        const mappedBlockId = String(blockId ?? '').trim() || resolveBlockIdForOutlineHeadingId(headingId);
        const index = Number.isFinite(Number(headingIndex)) ? Number(headingIndex) : null;
        const editor = mappedBlockId ? blockEditorsRef.current.get(mappedBlockId) : null;
        if (editor && !editor.isDestroyed && index != null) {
            executeEditorCommand('rename_heading', {
                editor,
                headingIndex: index,
                text: replacement,
            }, { notifyOnFailure: false });
            outlineFingerprintRef.current = '';
            return;
        }

        const selector = targetLevel >= 2 && targetLevel <= 4 ? `h${targetLevel}` : 'h2, h3, h4';
        const headingTag = targetLevel >= 2 && targetLevel <= 4 ? `h${targetLevel}` : 'h2';
        let replaced = false;

        setBlocks((prev) =>
            prev.map((block) => {
                if (replaced || block.type !== 'text' || !block.content) {
                    return block;
                }

                if (mappedBlockId && block.id !== mappedBlockId) {
                    return block;
                }

                if (index != null) {
                    const nextHtml = renameHeadingInHtml(block.content, index, replacement);
                    if (nextHtml !== block.content) {
                        replaced = true;
                        return { ...block, content: nextHtml };
                    }
                }

                const doc = new DOMParser().parseFromString(block.content, 'text/html');
                let headingNode = Array.from(doc.body.querySelectorAll(selector)).find(
                    (node) => truncateOutlineHeadingText(node.textContent) === target,
                );

                if (!headingNode && mappedBlockId === block.id) {
                    headingNode = doc.body.querySelector(selector);
                }

                if (!headingNode && mappedBlockId === block.id) {
                    replaced = true;

                    return {
                        ...block,
                        content: `<${headingTag}>${replacement}</${headingTag}><p></p>`,
                    };
                }

                if (!headingNode) {
                    return block;
                }

                headingNode.textContent = replacement;
                replaced = true;

                return { ...block, content: doc.body.innerHTML };
            }),
        );

        setOutlineHeadingKeys((prev) => {
            const next = new Set(prev);
            const oldKey = outlineHeadingKey(targetLevel, target);
            const newKey = outlineHeadingKey(targetLevel, replacement);
            if (next.has(oldKey)) {
                next.delete(oldKey);
            }
            next.add(newKey);

            const mappedHeadingId = outlineHeadingIdsByKeyRef.current.get(oldKey);
            if (mappedHeadingId != null) {
                outlineHeadingIdsByKeyRef.current.delete(oldKey);
                outlineHeadingIdsByKeyRef.current.set(newKey, mappedHeadingId);
            }

            return next;
        });
    }, [resolveBlockIdForOutlineHeadingId]);

    const resolveHeadingInnerHtml = useCallback((node) => {
        const level = Number(node?.level ?? 0);
        const headingText = normalizeOutlineHeadingText(node?.heading_text);
        if (headingText === '') {
            return '';
        }

        const blockId =
            resolveBlockIdForOutlineHeadingId(node?.id) ??
            findBlockIdForOutlineHeading(blocksRef.current, level, headingText);
        if (!blockId) {
            return '';
        }

        const block = blocksRef.current.find((item) => item.id === blockId);
        if (!block?.content) {
            return '';
        }

        const selector = level >= 2 && level <= 4 ? `h${level}` : 'h2, h3, h4';
        const doc = new DOMParser().parseFromString(block.content, 'text/html');
        const target = truncateOutlineHeadingText(headingText);
        const headingNode =
            Array.from(doc.body.querySelectorAll(selector)).find(
                (item) => truncateOutlineHeadingText(item.textContent) === target,
            ) ?? doc.body.querySelector(selector);

        return String(headingNode?.innerHTML ?? '').trim();
    }, [resolveBlockIdForOutlineHeadingId]);

    const applyOutlineHeadingHtml = useCallback(({ level, oldText, headingHtml, newText, headingId = null }) => {
        const normalizeText = (value) => String(value ?? '').replace(/\s+/g, ' ').trim();
        const targetLevel = Number(level) || 0;
        const target = normalizeText(oldText);
        const replacementHtml = String(headingHtml ?? '').trim();
        const replacementText = normalizeText(newText);
        if (target === '' || replacementHtml === '') {
            return;
        }

        const selector = targetLevel >= 2 && targetLevel <= 4 ? `h${targetLevel}` : 'h2, h3, h4';
        const mappedBlockId = resolveBlockIdForOutlineHeadingId(headingId);
        const headingTag = targetLevel >= 2 && targetLevel <= 4 ? `h${targetLevel}` : 'h2';
        let replacedBlockId = null;
        let nextHtml = '';

        setBlocks((prev) =>
            prev.map((block) => {
                if (replacedBlockId || block.type !== 'text' || !block.content) {
                    return block;
                }

                if (mappedBlockId && block.id !== mappedBlockId) {
                    return block;
                }

                const doc = new DOMParser().parseFromString(block.content, 'text/html');
                let headingNode = Array.from(doc.body.querySelectorAll(selector)).find(
                    (node) => normalizeText(node.textContent) === target,
                );

                if (!headingNode && mappedBlockId === block.id) {
                    headingNode = doc.body.querySelector(selector);
                }

                if (!headingNode && mappedBlockId === block.id) {
                    replacedBlockId = block.id;
                    nextHtml = `<${headingTag}>${replacementHtml}</${headingTag}><p></p>`;

                    return { ...block, content: nextHtml };
                }

                if (!headingNode) {
                    return block;
                }

                headingNode.innerHTML = replacementHtml;
                replacedBlockId = block.id;
                nextHtml = doc.body.innerHTML;

                return { ...block, content: nextHtml };
            }),
        );

        if (replacedBlockId && nextHtml !== '') {
            const activeEditor = blockEditorsRef.current.get(replacedBlockId);
            if (activeEditor && !activeEditor.isDestroyed) {
                activeEditor.commands.setContent(nextHtml, {
                    emitUpdate: false,
                    parseOptions: TIPTAP_HTML_PARSE_OPTIONS,
                });
            }
        }

        if (replacementText !== '') {
            setOutlineHeadingKeys((prev) => {
                const next = new Set(prev);
                const oldKey = outlineHeadingKey(targetLevel, target);
                const newKey = outlineHeadingKey(targetLevel, replacementText);
                if (next.has(oldKey)) {
                    next.delete(oldKey);
                }
                next.add(newKey);
                return next;
            });
        }
    }, [resolveBlockIdForOutlineHeadingId]);

    const handleOutlineLoaded = useCallback((outline) => {
        const nodes = Array.isArray(outline) ? outline : [];
        const hasOutline = nodes.length > 0;
        setOutlineHasSavedHeadings(hasOutline);
        setOutlineHeadingKeys(flattenOutlineHeadingKeys(nodes));

        const byKey = new Map();
        for (const node of flattenOutlineNodes(nodes)) {
            const level = Number(node?.level ?? 0);
            const text = normalizeOutlineHeadingText(node?.heading_text);
            if (level >= 2 && text !== '' && node?.id != null) {
                byKey.set(outlineHeadingKey(level, text), node.id);
            }
        }
        outlineHeadingIdsByKeyRef.current = byKey;

        for (const block of blocksRef.current) {
            const meta = extractOutlineHeadingFromBlock(block);
            if (!meta) {
                continue;
            }
            const headingId = byKey.get(outlineHeadingKey(meta.level, meta.headingText));
            if (headingId != null) {
                outlineHeadingIdsByBlockIdRef.current.set(block.id, headingId);
            }
        }
    }, []);

    const handleOutlineHeadingAppended = useCallback(({ blockId, headingId, heading }) => {
        if (blockId && headingId != null) {
            outlineHeadingIdsByBlockIdRef.current.set(blockId, headingId);
            outlineAppendDoneRef.current.add(blockId);
        }

        const level = Number(heading?.level ?? 2);
        const text = normalizeOutlineHeadingText(heading?.heading_text);
        if (text !== '') {
            const key = outlineHeadingKey(level, text);
            setOutlineHeadingKeys((prev) => {
                const next = new Set(prev);
                next.add(key);
                return next;
            });
            if (headingId != null) {
                outlineHeadingIdsByKeyRef.current.set(key, headingId);
            }
        }

        setOutlineHasSavedHeadings(true);
    }, []);

    const appendOutlineHeadingForBlock = useCallback(
        async (blockId, meta, options = {}) => {
            const id = String(blockId ?? '').trim();
            if (!id || !meta?.headingText || outlineAppendDoneRef.current.has(id)) {
                return;
            }

            if (outlineAppendInflightRef.current.has(id)) {
                return;
            }

            outlineAppendInflightRef.current.add(id);

            // Phase 4: outline is client-derived — no POST /outline on section add.
            const clientHeadingId = `client:${id}`;
            const heading = {
                id: clientHeadingId,
                heading_text: meta.headingText,
                level: meta.level ?? 2,
                block_id: id,
                children: [],
            };

            try {
                handleOutlineHeadingAppended({
                    blockId: id,
                    headingId: clientHeadingId,
                    heading,
                });
                outlineFingerprintRef.current = '';
                const tree = buildClientOutlineTree(blocksRef.current);
                outlineFingerprintRef.current = outlineHeadingFingerprint(blocksRef.current);
                setClientOutline(tree);
                if (options.focusEdit === true) {
                    setOutlineTreeSync({
                        token: Date.now(),
                        action: 'focusNew',
                        headingId: null,
                        blockId: id,
                        matchText: meta.headingText,
                        focusEdit: true,
                    });
                }
            } finally {
                outlineAppendInflightRef.current.delete(id);
            }
        },
        [handleOutlineHeadingAppended],
    );

    const syncOutlineForNewSectionBlock = useCallback(
        (headingBlock, afterHeadingId = null, options = {}) => {
            if (!articleId || !headingBlock) {
                return;
            }

            const meta = extractOutlineHeadingFromBlock(headingBlock);
            if (!meta) {
                return;
            }

            void appendOutlineHeadingForBlock(headingBlock.id, meta, {
                afterHeadingId,
                focusEdit: options.focusEdit === true,
            });
        },
        [appendOutlineHeadingForBlock, articleId],
    );

    const resolveOutlineHeadingIdForSection = useCallback((section) => {
        if (!section?.blockIds?.length || section.isIntro) {
            return null;
        }

        const headingBlockId = section.blockIds[0];
        const cached = outlineHeadingIdsByBlockIdRef.current.get(headingBlockId);
        if (cached) {
            return cached;
        }

        const block = blocksRef.current.find((item) => item.id === headingBlockId);
        const meta = block ? extractOutlineHeadingFromBlock(block) : null;
        if (!meta) {
            return null;
        }

        const headingId = outlineHeadingIdsByKeyRef.current.get(
            outlineHeadingKey(meta.level, meta.headingText),
        );
        if (headingId != null) {
            outlineHeadingIdsByBlockIdRef.current.set(headingBlockId, headingId);
        }

        return headingId ?? null;
    }, []);

    const updateOutlineHeadingTitle = useCallback(
        async ({ level, oldText, newText, headingId = null, headingHtml = null, blockId = null, headingIndex = null }) => {
            const trimmed = truncateOutlineHeadingText(newText);
            const old = truncateOutlineHeadingText(oldText);
            if (trimmed === '' || trimmed === old) {
                return { ok: true, skipped: true };
            }

            const resolvedBlockId =
                String(blockId ?? '').trim()
                || resolveBlockIdForOutlineHeadingId(headingId);
            const effectiveHeadingId =
                headingId ?? (resolvedBlockId ? `client:${resolvedBlockId}` : null);

            if (headingHtml != null && String(headingHtml).trim() !== '') {
                applyOutlineHeadingHtml({
                    level,
                    oldText: old,
                    headingHtml,
                    newText: trimmed,
                    headingId: effectiveHeadingId,
                });
            } else {
                applyOutlineHeadingText({
                    level,
                    oldText: old,
                    newText: trimmed,
                    headingId: effectiveHeadingId,
                    headingIndex,
                    blockId: resolvedBlockId,
                });
            }

            if (effectiveHeadingId != null) {
                setOutlineTreeSync({
                    token: Date.now(),
                    action: 'patchText',
                    headingId: effectiveHeadingId,
                    newText: trimmed,
                });
            }

            if (!isPersistedOutlineHeadingId(headingId) || !articleId) {
                return { ok: true, localOnly: true };
            }

            try {
                const data = await outlineApiRequest(articleId, `/${headingId}`, {
                    method: 'PUT',
                    body: JSON.stringify({ heading_text: trimmed }),
                });

                return { ok: true, data };
            } catch (error) {
                return { ok: false, error };
            }
        },
        [applyOutlineHeadingHtml, applyOutlineHeadingText, articleId, resolveBlockIdForOutlineHeadingId],
    );

    const saveSectionTitleFromHeader = useCallback(
        async (section, newText) => {
            if (section?.isIntro) {
                return;
            }

            const trimmed = truncateOutlineHeadingText(newText);
            const oldText = truncateOutlineHeadingText(section.title);
            if (trimmed === '' || trimmed === oldText) {
                return;
            }

            const headingBlockId = section.blockIds[0];
            const block = blocksRef.current.find((item) => item.id === headingBlockId);
            const meta = block ? extractOutlineHeadingFromBlock(block) : null;
            const level = meta?.level ?? 2;
            const headingId = resolveOutlineHeadingIdForSection(section);

            if (headingId == null) {
                await updateOutlineHeadingTitle({
                    level,
                    oldText,
                    newText: trimmed,
                    headingId: null,
                    blockId: headingBlockId,
                });

                if (!articleId) {
                    return;
                }

                const sections = buildEditorSections(blocksRef.current);
                const sectionIndex = sections.findIndex((item) => item.id === section.id);
                let afterHeadingId = null;
                if (sectionIndex > 0) {
                    for (let i = sectionIndex - 1; i >= 0; i--) {
                        const candidate = resolveOutlineHeadingIdForSection(sections[i]);
                        if (candidate != null) {
                            afterHeadingId = candidate;
                            break;
                        }
                    }
                }

                try {
                    await appendOutlineHeadingForBlock(
                        headingBlockId,
                        { level, headingText: trimmed },
                        { afterHeadingId, focusEdit: false },
                    );
                } catch (error) {
                    window.dispatchEvent(
                        new CustomEvent('seo-article-editor-notify', {
                            detail: {
                                title: 'Outline',
                                body: error?.message || 'Không thêm được tiêu đề section vào outline.',
                                status: 'danger',
                            },
                        }),
                    );
                }

                return;
            }

            const result = await updateOutlineHeadingTitle({
                level,
                oldText,
                newText: trimmed,
                headingId,
                blockId: headingBlockId,
            });

            if (result?.ok === false) {
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: 'Outline',
                            body: result.error?.message || 'Không lưu được tiêu đề section.',
                            status: 'danger',
                        },
                    }),
                );
            }
        },
        [
            appendOutlineHeadingForBlock,
            articleId,
            resolveOutlineHeadingIdForSection,
            updateOutlineHeadingTitle,
        ],
    );

    const scrollPageToTop = useCallback(() => {
        window.scrollTo({ top: 0, left: 0, behavior: 'auto' });
        document.documentElement.scrollTop = 0;
        document.body.scrollTop = 0;

        document.querySelector('.seo-article-edit-page .fi-main-ctn')?.scrollTo?.({ top: 0, left: 0, behavior: 'auto' });
        document.querySelector('.seo-article-edit-page .fi-main')?.scrollTo?.({ top: 0, left: 0, behavior: 'auto' });
    }, []);

    const openImageAssistantPanel = useCallback(() => {
        window.dispatchEvent(
            new CustomEvent('seo-assistant-switch-panel', {
                detail: { panel: 'images' },
            }),
        );
    }, []);

    const openOutlineRail = useCallback(() => {
        const rail = outlineRailRef.current;
        if (!rail) {
            return;
        }

        rail.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'start' });
        rail.classList.add('is-pulse');
        window.setTimeout(() => rail.classList.remove('is-pulse'), 1200);
    }, []);

    const focusOutlineFromSectionHeader = useCallback(
        (section) => {
            if (section?.isIntro || !section?.blockIds?.length) {
                return;
            }

            const headingBlock = blocksRef.current.find((item) => item.id === section.blockIds[0]);
            if (!headingBlock) {
                return;
            }

            syncOutlineFocusFromBlock(headingBlock, 'focus');
            outlineRailRef.current?.scrollIntoView({
                behavior: 'smooth',
                block: 'nearest',
                inline: 'start',
            });
        },
        [syncOutlineFocusFromBlock],
    );

    const handleOutlineHeadingFromEditor = useCallback(
        (action, block) => {
            syncOutlineFocusFromBlock(block, action);
            openOutlineRail();
        },
        [openOutlineRail, syncOutlineFocusFromBlock],
    );

    const [outlineNavReady, setOutlineNavReady] = useState(false);
    const outlineNavLockedRef = useRef(true);
    const baselineReadyRef = useRef(false);
    const baselineMapRef = useRef(new Map());
    const baselineStructureKeyRef = useRef('');
    const baselineGenerationRef = useRef(0);
    const jumpGenerationRef = useRef(0);
    const mountedRef = useRef(true);
    const collapsedSectionIdsRef = useRef(collapsedSectionIds);
    const activeBlockIdRef = useRef(activeBlockId);
    const collapsedSectionsInitializedRef = useRef(false);
    /** Fresh load must stay fully collapsed until user interaction — never restore on init. */
    const initialCollapseDoneRef = useRef(false);
    /** activeBlockId present at settle time must not auto-expand after unlock. */
    const seedActiveBlockIdRef = useRef(undefined);

    useEffect(() => {
        collapsedSectionIdsRef.current = collapsedSectionIds;
    }, [collapsedSectionIds]);

    useEffect(() => {
        activeBlockIdRef.current = activeBlockId;
    }, [activeBlockId]);

    useEffect(() => {
        mountedRef.current = true;

        return () => {
            mountedRef.current = false;
            outlineNavLockedRef.current = false;
            baselineGenerationRef.current += 1;
        };
    }, []);

    const buildAllCollapsedMap = useCallback(() => {
        const next = {};
        editorSections.forEach((section) => {
            next[section.id] = true;
        });

        return next;
    }, [editorSections]);

    const readExplicitlyExpandedIds = useCallback(() => {
        // Missing key ≠ expanded. Only ids explicitly set to false were opened by the user.
        return editorSections
            .filter((section) => collapsedSectionIdsRef.current[section.id] === false)
            .map((section) => section.id);
    }, [editorSections]);

    const setOutlineNavLock = useCallback((locked) => {
        outlineNavLockedRef.current = locked;
        setOutlineNavReady(!locked && baselineReadyRef.current);
    }, []);

    const rebuildCollapsedBaseline = useCallback(async ({
        restoreExpandedIds = null,
        restoreScrollTop = null,
        markInitialDone = false,
    } = {}) => {
        const generation = baselineGenerationRef.current + 1;
        baselineGenerationRef.current = generation;
        baselineReadyRef.current = false;
        if (sectionExpandAllowedRef && !initialCollapseDoneRef.current) {
            sectionExpandAllowedRef.current = false;
        }
        setOutlineNavLock(true);

        try {
            if (editorSections.length === 0) {
                baselineMapRef.current = new Map();
                baselineStructureKeyRef.current = '';
                return;
            }

            // Sync collapse immediately (incl. Introduction) before measuring.
            flushSync(() => {
                setCollapsedSectionIds(buildAllCollapsedMap());
            });
            await waitForNextPaint();
            if (!mountedRef.current || generation !== baselineGenerationRef.current) {
                return;
            }

            baselineMapRef.current = buildCollapsedBaselineMap();
            baselineStructureKeyRef.current = sectionStructureKey(editorSections);
            baselineReadyRef.current = true;

            // Resize-only restore. Init / structure hydrate must never reopen sections.
            if (Array.isArray(restoreExpandedIds) && restoreExpandedIds.length > 0) {
                const allowed = new Set(editorSections.map((section) => section.id));
                flushSync(() => {
                    setCollapsedSectionIds(() => {
                        const next = buildAllCollapsedMap();
                        restoreExpandedIds.forEach((id) => {
                            if (allowed.has(id)) {
                                next[id] = false;
                            }
                        });

                        return next;
                    });
                });
                await waitForNextPaint();
            }

            if (!mountedRef.current || generation !== baselineGenerationRef.current) {
                return;
            }

            if (restoreScrollTop != null && Number.isFinite(restoreScrollTop)) {
                const firstSection = document.querySelector('section[data-seo-section-id]');
                const container = firstSection
                    ? selectEditorScroller(firstSection)
                    : document.scrollingElement;
                container?.scrollTo?.({ top: Math.max(0, restoreScrollTop), behavior: 'auto' });
            }

            if (markInitialDone) {
                initialCollapseDoneRef.current = true;
                seedActiveBlockIdRef.current = activeBlockIdRef.current ?? null;
                if (sectionExpandAllowedRef) {
                    sectionExpandAllowedRef.current = true;
                }
            }
        } finally {
            if (mountedRef.current && generation === baselineGenerationRef.current) {
                setOutlineNavLock(false);
            }
        }
    }, [buildAllCollapsedMap, editorSections, sectionExpandAllowedRef, setCollapsedSectionIds, setOutlineNavLock]);

    const jumpToOutlineHeading = useCallback(
        async (node) => {
            if (!baselineReadyRef.current) {
                return;
            }

            // Cancel any in-flight Outline jump (lock + generation), then start fresh.
            const jumpGeneration = jumpGenerationRef.current + 1;
            jumpGenerationRef.current = jumpGeneration;
            const isCurrent = () => (
                mountedRef.current
                && jumpGeneration === jumpGenerationRef.current
            );

            focusedOutlineHeadingRef.current = {
                level: Number(node?.level ?? 0),
                headingText: String(node?.heading_text ?? ''),
                headingId: node?.id ?? null,
            };

            const fromBlockId = String(node?.block_id ?? '').trim();
            const clientId = String(node?.id ?? '');
            const headingIndex = Number(node?.heading_index ?? 0);
            const blockId =
                fromBlockId
                || (clientId.startsWith('client:') ? clientId.slice('client:'.length).split(':')[0] : '')
                || findBlockIdForOutlineHeading(
                    blocksRef.current,
                    Number(node?.level ?? 0),
                    String(node?.heading_text ?? ''),
                );
            if (!blockId) {
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: 'Outline',
                            body: 'Không tìm thấy heading tương ứng trong editor.',
                            status: 'warning',
                        },
                    }),
                );

                return;
            }

            const level = Number(node?.level ?? 0);
            const sectionId = sectionByBlockId.get(blockId) || null;
            // H2 owns the Section — scroll the Section top via stable section id, not heading center.
            const jumpToSectionTop = level === 2 || (sectionHeadingBlockIds.has(blockId) && (!Number.isFinite(headingIndex) || headingIndex <= 0));

            setOutlineNavLock(true);
            seedActiveBlockIdRef.current = null;
            try {
                // Never let TipTap outlineJumpTarget perform a second scroll.
                setOutlineJumpTarget?.(null);

                flushSync(() => {
                    setCollapsedSectionIds(buildAllCollapsedMap());
                });
                await waitForNextPaint();
                if (!isCurrent()) {
                    return;
                }

                // Keep baseline map for resize/mapping only — not used as final scroll coords.
                if (sectionId && !baselineMapRef.current.has(sectionId)) {
                    baselineMapRef.current = buildCollapsedBaselineMap();
                }

                if (!sectionId) {
                    return;
                }

                if (sectionExpandAllowedRef) {
                    sectionExpandAllowedRef.current = true;
                }
                flushSync(() => {
                    collapseSectionsExcept(sectionId);
                });
                await waitForNextPaint();
                if (!isCurrent()) {
                    return;
                }

                const readSectionEl = () => document.querySelector(
                    `section[data-seo-section-id="${CSS.escape(sectionId)}"]`,
                );

                if (jumpToSectionTop) {
                    const sectionEl = readSectionEl();
                    if (!(sectionEl instanceof Element)) {
                        window.dispatchEvent(
                            new CustomEvent('seo-article-editor-notify', {
                                detail: {
                                    title: 'Outline',
                                    body: 'Không tìm thấy section đích trong editor.',
                                    status: 'warning',
                                },
                            }),
                        );
                        return;
                    }
                    await scrollEditorTargetIntoViewAsync(sectionEl, {
                        highlightClass: 'is-outline-jump-highlight',
                        behavior: 'auto',
                    });
                } else {
                    const headingResult = await waitAndScrollToHeading(() => {
                        const sectionEl = readSectionEl();
                        if (!(sectionEl instanceof Element)) {
                            return null;
                        }
                        const slots = [...sectionEl.querySelectorAll('[data-seo-block-id]')];
                        const blockSlot = slots.find((slot) => slot.getAttribute('data-seo-block-id') === blockId)
                            || sectionEl;
                        const headings = [...blockSlot.querySelectorAll('h2, h3, h4')];
                        if (Number.isFinite(headingIndex) && headingIndex >= 0 && headings[headingIndex]) {
                            return headings[headingIndex];
                        }
                        return null;
                    }, {
                        highlightClass: 'is-outline-jump-highlight',
                        behavior: 'auto',
                        isCurrent,
                    });

                    if (!isCurrent()) {
                        return;
                    }

                    if (!headingResult?.ok) {
                        const sectionEl = readSectionEl();
                        if (sectionEl instanceof Element) {
                            await scrollEditorTargetIntoViewAsync(sectionEl, {
                                highlightClass: 'is-outline-jump-highlight',
                                behavior: 'auto',
                            });
                        }
                        window.dispatchEvent(
                            new CustomEvent('seo-article-editor-notify', {
                                detail: {
                                    title: 'Outline',
                                    body: 'Không tìm thấy heading trong DOM — đã cuộn tới đầu section.',
                                    status: 'warning',
                                },
                            }),
                        );
                    }
                }

                if (!isCurrent()) {
                    return;
                }

                if (typeof activateBlock === 'function') {
                    activateBlock(blockId);
                } else {
                    focusImageBlock(blockId);
                }
            } finally {
                if (mountedRef.current && jumpGeneration === jumpGenerationRef.current) {
                    setOutlineNavLock(false);
                }
            }
        },
        [
            activateBlock,
            buildAllCollapsedMap,
            collapseSectionsExcept,
            focusImageBlock,
            sectionByBlockId,
            sectionHeadingBlockIds,
            setCollapsedSectionIds,
            sectionExpandAllowedRef,
            setOutlineJumpTarget,
            setOutlineNavLock,
        ],
    );

    useEffect(() => {
        const onOpenImagesTab = (event) => {
            const detail = event?.detail ?? {};
            const src = String(detail?.src ?? '').trim();
            const seoMediaId = Number(detail?.seoMediaId ?? detail?.seo_media_id ?? 0);

            openImageAssistantPanel();
            setImagesTabJumpTarget({
                token: Date.now(),
                seoMediaId: seoMediaId > 0 ? seoMediaId : null,
                src,
            });
        };

        window.addEventListener('seo-open-images-tab', onOpenImagesTab);

        return () => {
            window.removeEventListener('seo-open-images-tab', onOpenImagesTab);
        };
    }, [openImageAssistantPanel]);

    useEffect(() => {
        if (!activeBlockId || outlineNavLockedRef.current || !initialCollapseDoneRef.current) {
            return;
        }

        // Keep load-time active block collapsed; only expand after the user changes focus.
        if (seedActiveBlockIdRef.current !== null && seedActiveBlockIdRef.current !== undefined) {
            if (activeBlockId === seedActiveBlockIdRef.current) {
                return;
            }
            seedActiveBlockIdRef.current = null;
        }

        const sectionId = sectionByBlockId.get(activeBlockId);
        if (!sectionId) {
            return;
        }

        setCollapsedSectionIds((prev) =>
            prev[sectionId]
                ? {
                      ...prev,
                      [sectionId]: false,
                  }
                : prev,
        );
    }, [activeBlockId, sectionByBlockId]);

    const toggleSectionCollapse = useCallback((sectionId) => {
        seedActiveBlockIdRef.current = null;
        if (sectionExpandAllowedRef) {
            sectionExpandAllowedRef.current = true;
        }
        setCollapsedSectionIds((prev) => ({
            ...prev,
            // Missing key = collapsed; only explicit false is expanded.
            [sectionId]: prev[sectionId] === false ? true : false,
        }));
    }, [sectionExpandAllowedRef]);

    const collapseAllSections = useCallback(() => {
        if (editorSections.length === 0) {
            return;
        }

        seedActiveBlockIdRef.current = null;
        commitActiveBlock();
        setCollapsedSectionIds(buildAllCollapsedMap());
    }, [buildAllCollapsedMap, commitActiveBlock, editorSections.length]);

    // Collapse before paint so F5 never flashes Introduction/sections open.
    useLayoutEffect(() => {
        if (editorSections.length === 0 || initialCollapseDoneRef.current) {
            return;
        }
        setCollapsedSectionIds(buildAllCollapsedMap());
    }, [buildAllCollapsedMap, editorSections, setCollapsedSectionIds]);

    useEffect(() => {
        if (editorSections.length === 0) {
            return;
        }

        const key = sectionStructureKey(editorSections);
        if (!collapsedSectionsInitializedRef.current) {
            collapsedSectionsInitializedRef.current = true;
            // Fresh mount / F5: collapse all (incl. Introduction) and do NOT restore.
            void rebuildCollapsedBaseline({ markInitialDone: true });
            return;
        }

        if (key === baselineStructureKeyRef.current) {
            return;
        }

        // Hydrate / add-remove sections: remeasure while staying collapsed.
        // Do not treat missing map keys as expanded (that reopened Mở đầu after F5).
        void rebuildCollapsedBaseline({
            restoreExpandedIds: initialCollapseDoneRef.current ? readExplicitlyExpandedIds() : null,
            markInitialDone: !initialCollapseDoneRef.current,
        });
    }, [editorSections, readExplicitlyExpandedIds, rebuildCollapsedBaseline]);

    useEffect(() => {
        let debounceTimer = null;
        let cancelled = false;

        const onResize = () => {
            if (debounceTimer) {
                window.clearTimeout(debounceTimer);
            }
            debounceTimer = window.setTimeout(() => {
                if (cancelled || editorSections.length === 0 || !initialCollapseDoneRef.current) {
                    return;
                }

                const expandedIds = readExplicitlyExpandedIds();
                const firstSection = document.querySelector('section[data-seo-section-id]');
                const container = firstSection
                    ? selectEditorScroller(firstSection)
                    : document.scrollingElement;
                const restoreScrollTop = container?.scrollTop ?? null;
                void rebuildCollapsedBaseline({
                    restoreExpandedIds: expandedIds,
                    restoreScrollTop,
                });
            }, 160);
        };

        window.addEventListener('resize', onResize);

        return () => {
            cancelled = true;
            if (debounceTimer) {
                window.clearTimeout(debounceTimer);
            }
            window.removeEventListener('resize', onResize);
        };
    }, [editorSections, readExplicitlyExpandedIds, rebuildCollapsedBaseline]);

    const focusNewSectionHeader = useCallback((sectionUiId) => {
        setSectionTitleEditRequest({ sectionId: sectionUiId, token: Date.now() });
        window.requestAnimationFrame(() => {
            const sectionEl = document.querySelector(`[data-seo-section-id="${CSS.escape(String(sectionUiId))}"]`);
            scrollEditorTargetIntoView(sectionEl, { highlightClass: 'is-outline-jump-highlight' });
        });
    }, []);

    const addSection = useCallback(() => {
        if (tempMergeRef.current) {
            return;
        }

        commitActiveBlock();

        const [headingBlock, bodyBlock] = createEmptySectionBlocks();
        const sectionId = `section-${headingBlock.id}`;
        const sections = buildEditorSections(blocksRef.current);
        const lastSection = [...sections].reverse().find((item) => !item.isIntro) ?? null;
        const afterHeadingId = lastSection ? resolveOutlineHeadingIdForSection(lastSection) : null;

        setBlocks((prev) => ensureH2SectionsHaveEditableBody([...prev, headingBlock, bodyBlock]));
        setInsertMenu(null);
        setActiveBlockId(bodyBlock.id);
        setGlobalEditor(null);
        blockFlushRef.current = null;
        setCollapsedSectionIds((prev) => ({
            ...prev,
            [sectionId]: false,
        }));

        syncOutlineForNewSectionBlock(headingBlock, afterHeadingId, { focusEdit: true });
        focusNewSectionHeader(sectionId);
    }, [
        commitActiveBlock,
        focusNewSectionHeader,
        resolveOutlineHeadingIdForSection,
        syncOutlineForNewSectionBlock,
    ]);

    const addSectionAfter = useCallback(
        (section) => {
            if (tempMergeRef.current || !section?.blockIds?.length) {
                return;
            }

            commitActiveBlock();

            const lastBlockId = section.blockIds[section.blockIds.length - 1];
            const [headingBlock, bodyBlock] = createEmptySectionBlocks();
            const sectionId = `section-${headingBlock.id}`;

            setBlocks((prev) => {
                const index = prev.findIndex((b) => b.id === lastBlockId);
                if (index < 0) {
                    return prev;
                }

                const next = [...prev];
                next.splice(index + 1, 0, headingBlock, bodyBlock);

                return ensureH2SectionsHaveEditableBody(next);
            });
            setInsertMenu(null);
            setActiveBlockId(bodyBlock.id);
            setGlobalEditor(null);
            blockFlushRef.current = null;
            setCollapsedSectionIds((prev) => ({
                ...prev,
                [sectionId]: false,
            }));

            const afterHeadingId = resolveOutlineHeadingIdForSection(section);
            syncOutlineForNewSectionBlock(headingBlock, afterHeadingId, { focusEdit: true });
            focusNewSectionHeader(sectionId);
        },
        [
            commitActiveBlock,
            focusNewSectionHeader,
            resolveOutlineHeadingIdForSection,
            syncOutlineForNewSectionBlock,
        ],
    );

    const insertFeaturedSnippetAsNewSectionAfter = useCallback(
        async (pending, html) => {
            if (tempMergeRef.current || !pending?.anchorLastBlockId) {
                return;
            }

            commitActiveBlock();

            const keyword = (focusKeyword || articleTitle || '').trim();
            const { headingBlock, contentBlocks } = parseFeaturedSnippetNewSectionBlocks(
                html,
                createEmptyTextBlock,
                keyword,
            );

            if (!headingBlock) {
                return;
            }

            const anchorSection = buildEditorSections(blocksRef.current).find(
                (item) => item.id === pending.anchorSectionId,
            );
            const insertBlocks = [headingBlock, ...contentBlocks];
            const sectionUiId = `section-${headingBlock.id}`;

            let focusedBlockId = null;
            setBlocks((prev) => {
                const index = prev.findIndex((b) => b.id === pending.anchorLastBlockId);
                if (index < 0) {
                    return prev;
                }

                const next = [...prev];
                next.splice(index + 1, 0, ...insertBlocks);
                const ensured = ensureH2SectionsHaveEditableBody(next);
                const section = buildEditorSections(ensured).find((item) => item.id === sectionUiId);
                focusedBlockId =
                    section?.blockIds?.find((blockId) => blockId !== headingBlock.id)
                    ?? contentBlocks[contentBlocks.length - 1]?.id
                    ?? headingBlock.id;

                return ensured;
            });

            setInsertMenu(null);
            setActiveBlockId(focusedBlockId);
            setGlobalEditor(null);
            setCollapsedSectionIds((prev) => ({
                ...prev,
                [sectionUiId]: false,
            }));

            const afterHeadingId = anchorSection
                ? resolveOutlineHeadingIdForSection(anchorSection)
                : null;
            syncOutlineForNewSectionBlock(headingBlock, afterHeadingId);
        },
        [
            articleTitle,
            commitActiveBlock,
            focusKeyword,
            resolveOutlineHeadingIdForSection,
            syncOutlineForNewSectionBlock,
        ],
    );

    const featuredSnippetInsertingRef = useRef(false);

    const runFeaturedSnippetPromptGenerate = useCallback(async () => {
        if (!canGenerateFeaturedSnippet || featuredSnippetGenerating) {
            return;
        }
        const keyword = (focusKeyword || articleTitle || '').trim();
        if (!keyword) {
            window.dispatchEvent(
                new CustomEvent('seo-article-editor-notify', {
                    detail: {
                        title: t('editor_generate_featured_snippet'),
                        body: t('editor_featured_snippet_no_keyword'),
                        status: 'warning',
                    },
                }),
            );
            return;
        }

        const sections = buildEditorSections(blocksRef.current);
        const anchorSection = [...sections].reverse().find((item) => !item.isIntro) ?? sections[0] ?? null;
        const anchorLastBlockId = anchorSection?.blockIds?.[anchorSection.blockIds.length - 1]
            ?? blocksRef.current[blocksRef.current.length - 1]?.id
            ?? null;
        if (!anchorLastBlockId) {
            return;
        }

        // Generate only fills the modal preview (never mutates blocks). A previous preview stays
        // visible until the new result replaces it. requestId lets late / timed-out results be ignored.
        const requestId = `fs-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
        featuredSnippetTargetRef.current = {
            mode: 'prompt-preview',
            requestId,
            anchorSectionId: anchorSection?.id ?? null,
            anchorLastBlockId,
        };
        setFeaturedSnippetGenerating(true);
        setArticleAutosaveLock('generate-featured-snippet', true);

        const failIfStillPending = (message) => {
            if (featuredSnippetTargetRef.current?.requestId !== requestId) {
                return;
            }
            window.dispatchEvent(new CustomEvent('article-featured-snippet-failed', { detail: { message } }));
        };
        // Server bounds the AI call (~100s wall clock); this is the UI backstop so loading always ends.
        const clientTimeout = window.setTimeout(
            () => failIfStillPending(t('featured_snippet_prompt_timeout')),
            FEATURED_SNIPPET_CLIENT_TIMEOUT_MS,
        );

        try {
            await callEditArticleLivewire(
                'generateFeaturedSnippetFromEditor',
                anchorLastBlockId,
                'after',
            );
            // Livewire resolved without dispatching an outcome (e.g. stale server code) → end loading.
            window.setTimeout(() => failIfStillPending(t('editor_featured_snippet_failed')), 1500);
        } catch (error) {
            failIfStillPending(error?.message ?? t('editor_featured_snippet_failed'));
        } finally {
            window.clearTimeout(clientTimeout);
            setArticleAutosaveLock('generate-featured-snippet', false);
        }
    }, [articleTitle, canGenerateFeaturedSnippet, featuredSnippetGenerating, focusKeyword]);

    const confirmFeaturedSnippetPromptInsert = useCallback(() => {
        if (featuredSnippetInsertingRef.current || featuredSnippetGenerating) {
            return;
        }
        const pending = featuredSnippetTargetRef.current;
        const html = String(featuredSnippetPreviewHtml || pending?.previewHtml || '').trim();
        if (!html) {
            return;
        }

        let anchorSectionId = pending?.anchorSectionId ?? null;
        let anchorLastBlockId = pending?.anchorLastBlockId ?? null;
        if (!anchorLastBlockId) {
            const sections = buildEditorSections(blocksRef.current);
            const anchorSection = [...sections].reverse().find((item) => !item.isIntro) ?? sections[0] ?? null;
            anchorSectionId = anchorSection?.id ?? null;
            anchorLastBlockId = anchorSection?.blockIds?.[anchorSection.blockIds.length - 1]
                ?? blocksRef.current[blocksRef.current.length - 1]?.id
                ?? null;
        }
        if (!anchorLastBlockId) {
            return;
        }

        featuredSnippetInsertingRef.current = true;
        featuredSnippetTargetRef.current = null;
        setFeaturedSnippetPromptOpen(false);
        setFeaturedSnippetGenerating(true);
        void insertFeaturedSnippetAsNewSectionAfter(
            {
                mode: 'new-section-after',
                anchorSectionId,
                anchorLastBlockId,
            },
            html,
        ).finally(() => {
            featuredSnippetInsertingRef.current = false;
            setFeaturedSnippetGenerating(false);
            setFeaturedSnippetPreviewHtml('');
            markSeoStale();
        });
    }, [featuredSnippetGenerating, featuredSnippetPreviewHtml, insertFeaturedSnippetAsNewSectionAfter, markSeoStale]);

    const requestGenerateFeaturedSnippetAfterSection = useCallback(
        async (section) => {
            if (
                !canGenerateFeaturedSnippet ||
                featuredSnippetGenerating ||
                section?.isIntro ||
                !section?.blockIds?.length
            ) {
                return;
            }

            const keyword = (focusKeyword || articleTitle || '').trim();
            if (!keyword) {
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: t('editor_generate_featured_snippet'),
                            body: t('editor_featured_snippet_no_keyword'),
                            status: 'warning',
                        },
                    }),
                );

                return;
            }

            featuredSnippetTargetRef.current = {
                mode: 'new-section-after',
                anchorSectionId: section.id,
                anchorLastBlockId: section.blockIds[section.blockIds.length - 1],
            };
            setFeaturedSnippetGenerating(true);
            setArticleAutosaveLock('generate-featured-snippet', true);

            try {
                await callEditArticleLivewire(
                    'generateFeaturedSnippetFromEditor',
                    featuredSnippetTargetRef.current.anchorLastBlockId,
                    'after',
                );
            } catch (error) {
                featuredSnippetTargetRef.current = null;
                setFeaturedSnippetGenerating(false);
                window.dispatchEvent(
                    new CustomEvent('seo-article-editor-notify', {
                        detail: {
                            title: t('editor_generate_featured_snippet'),
                            body: error?.message ?? t('editor_featured_snippet_failed'),
                            status: 'danger',
                        },
                    }),
                );
            } finally {
                setArticleAutosaveLock('generate-featured-snippet', false);
            }
        },
        [articleTitle, canGenerateFeaturedSnippet, featuredSnippetGenerating, focusKeyword],
    );

    const convertOutlineHeading = useCallback((node, kind) => {
        mutateOutlineHeading(
            node,
            'convert_heading',
            { kind },
            (html, headingIndex) => convertHeadingInHtml(html, headingIndex, kind),
        );
    }, [mutateOutlineHeading]);

    const changeOutlineHeadingLevel = useCallback((node, level) => {
        convertOutlineHeading(node, `h${Number(level) || 2}`);
    }, [convertOutlineHeading]);

    const deleteOutlineHeadingKeepContent = useCallback((node) => {
        mutateOutlineHeading(
            node,
            'delete_heading_keep_content',
            {},
            deleteHeadingKeepContentInHtml,
        );
    }, [mutateOutlineHeading]);

    const deleteOutlineHeadingWithContent = useCallback((node) => {
        mutateOutlineHeading(
            node,
            'delete_heading_with_content',
            {},
            deleteHeadingWithContentInHtml,
        );
    }, [mutateOutlineHeading]);

    const toggleOutlineHeadingVisible = useCallback((node, visible) => {
        mutateOutlineHeading(
            node,
            'set_heading_outline_visible',
            { visible },
            (html, headingIndex) => setOutlineVisibleInHtml(html, headingIndex, visible),
        );
    }, [mutateOutlineHeading]);

    const addOutlineNode = useCallback((node, kind) => {
        if (kind === 'h2-below') {
            const section = editorSections.find((item) => item.blockIds?.includes(String(node?.block_id ?? '')));
            if (section) {
                addSectionAfter(section);
                return;
            }
            addSection();
            return;
        }

        if (kind === 'paragraph') {
            const blockId = String(node?.block_id ?? '').trim()
                || resolveBlockIdFromOutlineHeadingId(node?.id, outlineHeadingIdsByBlockIdRef.current);
            const level = Number(node?.level ?? 0);
            if (!blockId) {
                return;
            }

            commitActiveBlock?.();
            const block = blocksRef.current.find((item) => item.id === blockId) ?? null;
            const section = editorSections.find((item) => item.blockIds?.includes(blockId)) ?? null;
            const isSectionH2 = level === 2 && section && !section.isIntro && section.blockIds?.[0] === blockId;
            const standaloneHeading = block ? isCanonicalLockedHeadingHtml(block.content) : false;

            // Locked / section H2 heading blocks are not TipTap-editable — intro P must be a sibling block.
            if (isSectionH2 || standaloneHeading) {
                const newBlock = createEmptyTextBlock();
                setBlocks((prev) => {
                    const index = prev.findIndex((item) => item.id === blockId);
                    if (index < 0) {
                        return prev;
                    }
                    const next = [...prev];
                    next.splice(index + 1, 0, newBlock);

                    return next;
                });
                setInsertMenu?.(null);
                setActiveBlockId(newBlock.id);
                setGlobalEditor(null);
                outlineFingerprintRef.current = '';

                return;
            }

            mutateOutlineHeading(
                node,
                'insert_heading_after',
                {
                    level: 3,
                    text: 'Heading',
                    insertParagraph: false,
                    paragraphOnly: true,
                },
                (html, headingIndex) => insertAfterHeadingSectionInHtml(html, {
                    headingIndex,
                    paragraph: true,
                }),
            );

            return;
        }

        const text = `${t('editor_new_section_heading')} ${String(Date.now()).slice(-4)}`;
        const level = kind === 'h4-child' ? 4 : 3;
        const ok = mutateOutlineHeading(
            node,
            'insert_heading_after',
            {
                level,
                text: text || 'Heading',
                insertParagraph: true,
                paragraphOnly: false,
            },
            (html, headingIndex) => insertAfterHeadingSectionInHtml(html, {
                headingIndex,
                level,
                text,
                paragraph: false,
            }),
        );

        if (ok) {
            setOutlineTreeSync({
                token: Date.now(),
                action: 'focusNew',
                headingId: null,
                blockId: node?.block_id ?? null,
                matchText: text,
                parentHeadingId: node?.id ?? null,
                focusEdit: true,
            });
        }
    }, [addSection, addSectionAfter, commitActiveBlock, editorSections, mutateOutlineHeading, setActiveBlockId, setBlocks, setGlobalEditor, setInsertMenu, setOutlineTreeSync]);

    return { addOutlineNode, addSection, addSectionAfter, applyOutlineHeadingHtml, applyOutlineHeadingText, changeOutlineHeadingLevel, collapseAllSections, confirmFeaturedSnippetPromptInsert, convertOutlineHeading, deleteOutlineHeadingKeepContent, deleteOutlineHeadingWithContent, focusOutlineFromSectionHeader, handleOutlineHeadingFromEditor, handleOutlineLoaded, insertFeaturedSnippetAsNewSectionAfter, jumpToOutlineHeading, outlineNavReady, requestGenerateFeaturedSnippetAfterSection, resolveHeadingInnerHtml, runFeaturedSnippetPromptGenerate, saveSectionTitleFromHeader, toggleOutlineHeadingVisible, toggleSectionCollapse, updateOutlineHeadingTitle };
}
