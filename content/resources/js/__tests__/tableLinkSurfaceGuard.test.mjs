import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    isTableLinkSurfaceTransactionAllowed,
    TABLE_LINK_SURFACE_SYNC_META,
} from '../utils/tableLinkSurfaceGuard.js';

function step(stepType, markType = null) {
    return { toJSON: () => (markType ? { stepType, mark: { type: markType } } : { stepType }) };
}

function tr(steps, meta = {}) {
    return { docChanged: steps.length > 0, steps, getMeta: (key) => meta[key] };
}

describe('Table Block link surface guard (link-only edits outside the Table Editor modal)', () => {
    it('allows selection-only transactions', () => {
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([])), true);
    });

    it('allows adding, editing (remove + add) and removing a link mark', () => {
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('addMark', 'link')])), true);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('removeMark', 'link'), step('addMark', 'link')])), true);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('removeMark', 'link')])), true);
    });

    it('rejects typing / delete / paste (replace steps) so cell text and structure never change here', () => {
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('replace')])), false);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('replaceAround')])), false);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('addMark', 'link'), step('replace')])), false);
    });

    it('rejects other marks (bold, italic) — formatting belongs to the modal', () => {
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('addMark', 'bold')])), false);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('removeMark', 'italic')])), false);
    });

    it('allows host content sync (setContent emitUpdate:false or explicit sync meta)', () => {
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('replace')], { preventUpdate: true })), true);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('replace')], { [TABLE_LINK_SURFACE_SYNC_META]: true })), true);
        assert.equal(isTableLinkSurfaceTransactionAllowed(tr([step('replace')], { preventUpdate: false })), false);
    });
});
