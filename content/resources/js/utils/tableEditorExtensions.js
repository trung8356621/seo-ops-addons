import StarterKit from '@tiptap/starter-kit';
import TextAlign from '@tiptap/extension-text-align';
import { Table } from '@tiptap/extension-table';
import { TableRow } from '@tiptap/extension-table-row';
import { TableCell } from '@tiptap/extension-table-cell';
import { TableHeader } from '@tiptap/extension-table-header';
import Paragraph from '@tiptap/extension-paragraph';
import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { SeoEditorLink } from './editorExtensions';
import { isTableLinkSurfaceTransactionAllowed } from './tableLinkSurfaceGuard';

/** Table node + Featured Snippet primary flag (`data-seo-primary-table`). */
const SeoPrimaryTable = Table.extend({
    addAttributes() {
        return {
            ...this.parent?.(),
            seoPrimary: {
                default: null,
                parseHTML: (element) => (
                    element.getAttribute('data-seo-primary-table') === '1' ? '1' : null
                ),
                renderHTML: (attributes) => {
                    if (attributes.seoPrimary !== '1') {
                        return {};
                    }

                    return { 'data-seo-primary-table': '1' };
                },
            },
        };
    },
});

/**
 * Minimal TipTap stack for the dedicated Table Editor modal.
 * Intentionally excludes full Article Editor toolbar extensions.
 * resizable:false — avoids TableView DOM/CSS coupling that can break modal init.
 */
export const tableEditorExtensions = [
    StarterKit.configure({
        heading: false,
        paragraph: false,
        horizontalRule: false,
        blockquote: false,
        codeBlock: false,
        listItem: false,
        bulletList: false,
        orderedList: false,
        link: false,
        code: false,
    }),
    Paragraph,
    // Article Editor link mark: links round-trip through the modal unchanged. No autolink — links are created on
    // the Table Block surface, never implicitly while editing cells.
    SeoEditorLink.configure({ autolink: false }),
    TextAlign.configure({ types: ['paragraph'] }),
    SeoPrimaryTable.configure({
        resizable: false,
        HTMLAttributes: {
            class: 'seo-editor-table',
        },
    }),
    TableRow,
    TableHeader,
    TableCell,
];

const TableLinkOnlyGuard = Extension.create({
    name: 'seoTableLinkOnlyGuard',
    addProseMirrorPlugins() {
        return [
            new Plugin({
                key: new PluginKey('seoTableLinkOnlyGuard'),
                filterTransaction: (tr) => isTableLinkSurfaceTransactionAllowed(tr),
            }),
        ];
    },
});

/**
 * Inline (outside-modal) Table Block surface: same table schema as the Table Editor modal, the Article Editor's
 * own link mark (same attrs / serialisation as paragraph links, autolink off) and the link-only guard. Lists are
 * kept in the schema so a linked cell holding a list is not flattened.
 */
export const tableLinkSurfaceExtensions = [
    StarterKit.configure({
        heading: false,
        paragraph: false,
        horizontalRule: false,
        blockquote: false,
        codeBlock: false,
        link: false,
        code: false,
        trailingNode: false,
    }),
    Paragraph,
    SeoEditorLink.configure({ autolink: false }),
    TextAlign.configure({ types: ['paragraph'] }),
    SeoPrimaryTable.configure({
        resizable: false,
        HTMLAttributes: {
            class: 'seo-editor-table',
        },
    }),
    TableRow,
    TableHeader,
    TableCell,
    TableLinkOnlyGuard,
];
