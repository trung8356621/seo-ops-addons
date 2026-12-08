/** Transaction meta: host-side content sync (block HTML changed outside the surface). */
export const TABLE_LINK_SURFACE_SYNC_META = 'seoTableLinkSurfaceSync';

/**
 * Only link-mark changes are allowed on the inline Table Block surface: the table structure and cell text are
 * edited in the Table Editor modal only. Host syncs (setContent with emitUpdate:false → `preventUpdate`, or the
 * explicit sync meta) pass; typing, paste, drop, delete, other marks and appended fixes (trailing node, table
 * normalisation) are rejected, so a cell can never be emptied or restructured from the surface.
 *
 * @param {import('@tiptap/pm/state').Transaction} tr
 * @returns {boolean}
 */
export function isTableLinkSurfaceTransactionAllowed(tr) {
    if (!tr?.docChanged) {
        return true;
    }
    if (tr.getMeta?.(TABLE_LINK_SURFACE_SYNC_META) === true || tr.getMeta?.('preventUpdate') === true) {
        return true;
    }

    return tr.steps.every((step) => {
        const json = typeof step?.toJSON === 'function' ? step.toJSON() : null;
        const type = String(json?.stepType ?? '');

        return (type === 'addMark' || type === 'removeMark') && String(json?.mark?.type ?? '') === 'link';
    });
}
