import test from 'node:test';
import assert from 'node:assert/strict';
import {
    computePopoverCoords,
    overlapArea,
    rectFromBox,
    unionRects,
} from '../utils/seoIssuePopoverPosition.js';

const VIEWPORT = { width: 1348, height: 926 };

function popoverRect(coords, height = 320) {
    return rectFromBox({
        left: coords.left,
        top: coords.top,
        width: coords.width,
        height,
    });
}

test('slug focus keeps popover outside Google SEO modal panel and Save footer', () => {
    const modal = rectFromBox({ left: 418, top: 90, width: 512, height: 740 });
    const slug = rectFromBox({ left: 450, top: 690, width: 448, height: 36 });
    const footer = rectFromBox({ left: 418, top: 760, width: 512, height: 70 });
    const coords = computePopoverCoords({
        anchorRect: slug,
        panelWidth: 360,
        panelHeight: 320,
        viewport: VIEWPORT,
        keepOutRects: [slug, modal, footer],
    });
    const popover = popoverRect(coords);

    assert.equal(overlapArea(popover, modal), 0);
    assert.equal(overlapArea(popover, footer), 0);
    assert.equal(overlapArea(popover, slug), 0);
    assert.ok(coords.width >= 320);
});

test('images dock keeps popover outside Image Assistant interaction area', () => {
    const dock = rectFromBox({ left: 1036, top: 72, width: 300, height: 820 });
    const coords = computePopoverCoords({
        anchorRect: dock,
        panelWidth: 360,
        panelHeight: 340,
        viewport: VIEWPORT,
        keepOutRects: [dock],
    });
    const popover = popoverRect(coords, 340);

    assert.equal(overlapArea(popover, dock), 0);
    assert.ok(coords.left + coords.width <= dock.left);
});

test('falls back to a flipped side instead of covering the keep-out region', () => {
    const anchor = rectFromBox({ left: 980, top: 200, width: 320, height: 400 });
    const coords = computePopoverCoords({
        anchorRect: anchor,
        panelWidth: 360,
        panelHeight: 280,
        viewport: VIEWPORT,
        keepOutRects: [anchor],
    });
    const popover = popoverRect(coords, 280);

    assert.equal(overlapArea(popover, anchor), 0);
    assert.ok(coords.left + coords.width <= anchor.left);
});

test('union of modal field and footer is treated as one interaction region', () => {
    const slug = rectFromBox({ left: 450, top: 690, width: 448, height: 36 });
    const footer = rectFromBox({ left: 418, top: 760, width: 512, height: 70 });
    const united = unionRects([slug, footer]);

    assert.equal(united.top, 690);
    assert.equal(united.bottom, 830);
    assert.equal(united.left, 418);
});
