import { useCallback, useEffect, useState } from 'react';
import { resolveLinkEditorAnchorRect } from '../utils/linkEditorAnchor';
import { phraseOccurrenceKey } from '../utils/editorPhraseOccurrence';
import { linkHrefKey, OPEN_LINK_BUBBLE_EVENT } from '../utils/linkEditBubble';

/**
 * Link Edit Bubble wiring for one mounted TipTap block editor, shared by ActiveBlockEditor (paragraph blocks) and
 * the Table Block link surface (Featured Snippet tables). Moved verbatim from ActiveBlockEditor so both surfaces
 * use the same selection handling, link click, and Internal Link panel `seo-editor-open-link-bubble` contract.
 *
 * @param {import('@tiptap/core').Editor|null} editor
 * @param {string|number|null} blockId
 */
export default function useEditorLinkBubble(editor, blockId) {
    const [linkAnchor, setLinkAnchor] = useState(null);
    // Link Assistant group candidates for THIS opening of the Link Picker (null = toolbar / click behaviour).
    const [linkGroupContext, setLinkGroupContext] = useState(null);

    const openLinkEditorAtSelection = useCallback((savedSelection = null, groupContext = null) => {
        if (!editor) {
            return;
        }
        setLinkGroupContext(groupContext);

        if (
            savedSelection &&
            typeof savedSelection.from === 'number' &&
            typeof savedSelection.to === 'number'
        ) {
            const docSize = editor.state.doc.content.size;
            const from = Math.min(Math.max(0, savedSelection.from), docSize);
            const to = Math.min(Math.max(from, savedSelection.to), docSize);
            editor.chain().focus().setTextSelection({ from, to }).run();
        }

        // Chỉ extend khi caret nằm trong link (selection rỗng). Selection có vùng chọn
        // phải giữ nguyên — tránh cắt cụm text+strong thành một phần link cũ.
        if (editor.isActive('link') && editor.state.selection.empty) {
            editor.chain().focus().extendMarkRange('link').run();
        }

        const rect = resolveLinkEditorAnchorRect(editor);
        if (rect) {
            setLinkAnchor(rect);
        }
    }, [editor]);

    const closeLinkBubble = useCallback(() => {
        setLinkAnchor(null);
        setLinkGroupContext(null);
    }, []);

    useEffect(() => {
        if (!editor) return undefined;

        const onLinkClick = (event) => {
            const link = event.target?.closest?.('a');
            if (!link || !editor.view.dom.contains(link)) return;

            event.preventDefault();
            event.stopPropagation();

            const start = editor.view.posAtDOM(link, 0);
            const end = editor.view.posAtDOM(link, link.childNodes.length);
            editor.chain().focus().setTextSelection({ from: start, to: end }).run();
            const rect = resolveLinkEditorAnchorRect(editor);
            if (rect) {
                setLinkGroupContext(null);
                setLinkAnchor(rect);
            }
        };

        editor.view.dom.addEventListener('click', onLinkClick, true);
        return () => editor.view.dom.removeEventListener('click', onLinkClick, true);
    }, [editor]);

    // Internal Link panel: open THIS link editor bubble on one anchor (same path as clicking the link).
    useEffect(() => {
        if (!editor) return undefined;

        const onOpenLinkBubble = (event) => {
            const detail = event?.detail ?? {};
            if (detail.handled || String(detail.blockId ?? '') !== String(blockId ?? '') || editor.isDestroyed) return;
            if (detail.mode === 'selection') {
                // Link Assistant "Chèn link": the Link Picker links the user's real selection (located + widened).
                if (editor.state.selection.empty) return;
                detail.handled = true;
                openLinkEditorAtSelection(null, detail.groupContext ?? null);
                return;
            }
            const href = linkHrefKey(detail.href);
            const textKey = phraseOccurrenceKey(String(detail.text ?? ''));
            const anchors = Array.from(editor.view.dom.querySelectorAll('a[href]')).filter((a) => (
                linkHrefKey(a.getAttribute('href')) === href && (textKey === '' || phraseOccurrenceKey(a.textContent ?? '') === textKey)
            ));
            const link = anchors[Math.max(0, Number(detail.index) || 0)] ?? anchors[0];
            if (!link) return;

            detail.handled = true;
            const start = editor.view.posAtDOM(link, 0);
            const end = editor.view.posAtDOM(link, link.childNodes.length);
            editor.chain().focus().setTextSelection({ from: start, to: end }).run();
            const rect = resolveLinkEditorAnchorRect(editor);
            if (rect) {
                setLinkGroupContext(detail.groupContext ?? null);
                setLinkAnchor(rect);
            }
        };

        window.addEventListener(OPEN_LINK_BUBBLE_EVENT, onOpenLinkBubble);
        return () => window.removeEventListener(OPEN_LINK_BUBBLE_EVENT, onOpenLinkBubble);
    }, [editor, blockId, openLinkEditorAtSelection]);

    return { linkAnchor, linkGroupContext, openLinkEditorAtSelection, closeLinkBubble };
}
