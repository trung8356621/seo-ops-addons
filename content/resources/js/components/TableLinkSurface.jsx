import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useEditor, EditorContent } from '@tiptap/react';
import { EditorInspectorBubbleHost } from '../editor/host/EditorInspectorBubbleHost';
import { getDefaultArticleEditorRuntime } from '../editor/runtime/defaultArticleEditorRuntime';
import useEditorLinkBubble from '../hooks/useEditorLinkBubble';
import { tableLinkSurfaceExtensions } from '../utils/tableEditorExtensions';
import { mergeTableLinkEdits } from '../utils/articleTableManager';
import { prepareHtmlForTipTapApply } from '../utils/inlineLinkNormalizer';
import { TIPTAP_HTML_PARSE_OPTIONS } from '../utils/inlineWhitespaceGuard';
import { findPlainTextRangeInRoot } from '../utils/articlePlainTextRange';
import { resetTipTapEditorHistory } from '../utils/editorHtmlUtils';
import { executeEditorCommand } from '../utils/editorCommands';
import { t } from '../utils/i18n';
import {
    captureEditorInsertionContext,
    freezeEditorInsertionContext,
    getEditorInsertionContext,
    isAssistantFocusStealTarget,
} from '../utils/editorInsertionContext';

const PLAIN_TEXT_OPTIONS = { includeLinkedText: true };

/** Position of the table cell holding `$pos`, or -1. */
function cellStart($pos) {
    for (let depth = $pos.depth; depth > 0; depth -= 1) {
        const role = $pos.node(depth).type.spec.tableRole;
        if (role === 'cell' || role === 'header_cell') {
            return $pos.before(depth);
        }
    }

    return -1;
}

/** One anchor = one cell: a selection dragged across cells is never linked as a whole. */
function selectionWithinOneCell(state) {
    const { $from, $to } = state.selection;
    const start = cellStart($from);

    return start >= 0 && start === cellStart($to);
}

/**
 * Selection the user dragged on the static table preview, as (text, occurrence index) so it can be restored on
 * the TipTap surface that replaces the preview on activation. Single-cell selections only.
 *
 * @param {HTMLElement|null} root
 * @returns {{ text: string, index: number }|null}
 */
export function captureTablePreviewSelection(root) {
    const selection = typeof window !== 'undefined' ? window.getSelection?.() : null;
    if (!root || !selection || selection.rangeCount === 0 || selection.isCollapsed) {
        return null;
    }
    const range = selection.getRangeAt(0);
    if (!root.contains(range.startContainer) || !root.contains(range.endContainer)) {
        return null;
    }
    const startEl = range.startContainer.nodeType === 3 ? range.startContainer.parentElement : range.startContainer;
    const endEl = range.endContainer.nodeType === 3 ? range.endContainer.parentElement : range.endContainer;
    const cell = startEl?.closest?.('td, th');
    if (!cell || cell !== endEl?.closest?.('td, th')) {
        return null;
    }
    const text = String(selection.toString() ?? '').replace(/\s+/g, ' ').trim();
    if (text === '') {
        return null;
    }
    for (let index = 0; index < 200; index += 1) {
        const hit = findPlainTextRangeInRoot(root, text, index, PLAIN_TEXT_OPTIONS);
        if (!hit) {
            break;
        }
        const hitRange = document.createRange();
        hitRange.setStart(hit.node, hit.start);
        hitRange.setEnd(hit.endNode, hit.endOffset);
        if (hitRange.compareBoundaryPoints(Range.END_TO_START, range) <= 0
            && hitRange.compareBoundaryPoints(Range.START_TO_END, range) >= 0) {
            return { text, index };
        }
    }

    return null;
}

/**
 * Inline TipTap surface of an ACTIVE Table Block (Featured Snippet table), outside the Table Editor modal.
 *
 * Same contract as a paragraph block's ActiveBlockEditor for links only: the editor is registered in the block
 * editor registry (create_link / remove_link_keep_text / Internal Link selection + Link Picker), the insertion
 * context follows its selection, and the shared Link Edit Bubble opens from the toolbar, a link click or the
 * Internal Link panel event. Structure and text cannot change here (link-only guard); edits are merged back into
 * the block's original table HTML cell by cell.
 */
export default function TableLinkSurface({
    block,
    sectionId = null,
    tableHtml,
    onUpdate,
    onRegisterEditor = null,
    onRegisterFlush = null,
    articleId = null,
    siteId = null,
    editable = true,
    initialSelection = null,
    renderToolbar = null,
}) {
    const containerRef = useRef(null);
    const blockContentRef = useRef(String(block.content ?? ''));
    const lastPushedRef = useRef(null);
    const acceptUpdatesRef = useRef(false);
    const [, setSelectionTick] = useState(0);
    blockContentRef.current = String(block.content ?? '');

    const initialContent = useMemo(
        () => prepareHtmlForTipTapApply(tableHtml),
        // eslint-disable-next-line react-hooks/exhaustive-deps -- mount once per block; later changes sync below
        [block.id],
    );
    const editorProps = useMemo(() => ({
        attributes: {
            class: 'seo-table-link-surface tiptap-editor-content focus:outline-none',
        },
    }), []);

    const pushHtml = useCallback((html) => {
        const next = mergeTableLinkEdits(blockContentRef.current, html);
        if (next === blockContentRef.current) {
            return;
        }
        lastPushedRef.current = next;
        onUpdate?.(next);
    }, [onUpdate]);

    const capture = useCallback((ed) => {
        captureEditorInsertionContext({ sectionId, blockId: block.id, editor: ed });
    }, [block.id, sectionId]);

    const editor = useEditor({
        extensions: tableLinkSurfaceExtensions,
        content: initialContent,
        editable: Boolean(editable),
        parseOptions: TIPTAP_HTML_PARSE_OPTIONS,
        editorProps,
        onCreate: () => {
            acceptUpdatesRef.current = false;
            requestAnimationFrame(() => {
                acceptUpdatesRef.current = true;
            });
        },
        onUpdate: ({ editor: ed, transaction }) => {
            if (!acceptUpdatesRef.current || transaction?.getMeta?.('preventUpdate')) {
                return;
            }
            setSelectionTick((n) => n + 1);
            pushHtml(ed.getHTML());
            capture(ed);
        },
        onSelectionUpdate: ({ editor: ed }) => {
            setSelectionTick((n) => n + 1);
            capture(ed);
        },
        onFocus: ({ editor: ed }) => capture(ed),
        onBlur: ({ editor: ed, event }) => {
            const related = event?.relatedTarget ?? document.activeElement;
            capture(ed);
            if (isAssistantFocusStealTarget(related)) {
                // Sidebar "Chèn link vào vùng chọn" keeps the table selection as the target.
                freezeEditorInsertionContext(getEditorInsertionContext());
            }
        },
    }, [block.id]);

    useEffect(() => {
        if (editor) {
            resetTipTapEditorHistory(editor);
        }
    }, [editor]);

    useEffect(() => {
        if (editor && editor.isEditable !== Boolean(editable)) {
            editor.setEditable(Boolean(editable));
        }
    }, [editor, editable]);

    // Block HTML changed outside the surface (Internal Link suggestion wrap, remove link, modal save, optimize):
    // re-sync. Our own pushes are skipped so the selection / open bubble survive.
    useEffect(() => {
        if (!editor || editor.isDestroyed) {
            return;
        }
        const content = String(block.content ?? '');
        if (lastPushedRef.current !== null && content === lastPushedRef.current) {
            return;
        }
        if (mergeTableLinkEdits(content, editor.getHTML()) === content) {
            return;
        }
        acceptUpdatesRef.current = false;
        editor.commands.setContent(prepareHtmlForTipTapApply(tableHtml), {
            emitUpdate: false,
            parseOptions: TIPTAP_HTML_PARSE_OPTIONS,
        });
        resetTipTapEditorHistory(editor);
        requestAnimationFrame(() => {
            acceptUpdatesRef.current = true;
        });
    }, [editor, block.content, tableHtml]);

    useEffect(() => {
        if (!editor) {
            return undefined;
        }
        onRegisterEditor?.(editor);

        return () => onRegisterEditor?.(null);
    }, [editor, onRegisterEditor]);

    useEffect(() => {
        if (!onRegisterFlush) {
            return undefined;
        }
        onRegisterFlush(() => {
            if (editor && !editor.isDestroyed) {
                pushHtml(editor.getHTML());
            }
        });

        return () => onRegisterFlush(null);
    }, [editor, onRegisterFlush, pushHtml]);

    // Restore the text the user dragged on the preview (activation replaced the preview DOM).
    useEffect(() => {
        if (!editor || editor.isDestroyed || !initialSelection?.text) {
            return;
        }
        const hit = findPlainTextRangeInRoot(editor.view.dom, initialSelection.text, initialSelection.index, PLAIN_TEXT_OPTIONS);
        if (!hit) {
            return;
        }
        try {
            const from = editor.view.posAtDOM(hit.node, hit.start);
            const to = editor.view.posAtDOM(hit.endNode, hit.endOffset);
            if (to > from) {
                editor.chain().focus().setTextSelection({ from, to }).run();
            }
        } catch {
            // DOM moved under us — keep the default caret.
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- once, when the surface editor is ready
    }, [editor]);

    const { linkAnchor, linkGroupContext, openLinkEditorAtSelection, closeLinkBubble } = useEditorLinkBubble(editor, block.id);

    const linkLocked = !editor || !editor.isEditable;
    const linkControls = {
        editor,
        disabled: linkLocked,
        isLinkActive: Boolean(editor?.isActive('link')),
        openLinkEditor: () => {
            if (linkLocked) {
                return;
            }
            if (!selectionWithinOneCell(editor.state)) {
                window.dispatchEvent(new CustomEvent('seo-article-editor-notify', {
                    detail: { title: t('toolbar_insert_edit_link'), body: t('table_link_single_cell'), status: 'warning' },
                }));
                return;
            }
            const { from, to } = editor.state.selection;
            openLinkEditorAtSelection({ from, to });
        },
        unlink: () => {
            if (linkLocked) {
                return;
            }
            executeEditorCommand('remove_link_keep_text', { editor, editorId: block.id }, { notifyOnFailure: true });
        },
    };

    return (
        <div className="seo-table-link-surface-wrap" ref={containerRef}>
            {typeof renderToolbar === 'function' ? renderToolbar(linkControls) : null}
            <div className="seo-block-table-figure-host">
                {editor ? <EditorContent editor={editor} /> : <div dangerouslySetInnerHTML={{ __html: tableHtml }} />}
            </div>
            {linkAnchor && editor ? (
                <EditorInspectorBubbleHost
                    runtime={getDefaultArticleEditorRuntime()}
                    slot="bubble.link"
                    editor={editor}
                    anchorRect={linkAnchor}
                    containerRef={containerRef}
                    onClose={closeLinkBubble}
                    articleId={articleId}
                    siteId={siteId}
                    groupContext={linkGroupContext}
                />
            ) : null}
        </div>
    );
}
