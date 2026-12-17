/**
 * Collision-aware placement for the Smart SEO Error Locator popover.
 * Keeps the popup outside the active field, Google SEO modal actions,
 * and Image Assistant dock so Save / dock controls stay clickable.
 */

export const POPOVER_GAP = 12;
export const POPOVER_PADDING = 12;
export const POPOVER_WIDTH = 360;
export const POPOVER_MIN_WIDTH = 320;

export function rectFromBox(box) {
    if (!box) {
        return null;
    }
    const left = Number(box.left);
    const top = Number(box.top);
    const width = Number(box.width);
    const height = Number(box.height);
    const right = Number.isFinite(Number(box.right)) ? Number(box.right) : left + width;
    const bottom = Number.isFinite(Number(box.bottom)) ? Number(box.bottom) : top + height;
    if (![left, top, right, bottom].every(Number.isFinite)) {
        return null;
    }
    if (right - left <= 0 && bottom - top <= 0) {
        return null;
    }
    return {
        left,
        top,
        right,
        bottom,
        width: Math.max(0, right - left),
        height: Math.max(0, bottom - top),
    };
}

export function inflateRect(rect, gap = POPOVER_GAP) {
    const box = rectFromBox(rect);
    if (!box) {
        return null;
    }
    return {
        left: box.left - gap,
        top: box.top - gap,
        right: box.right + gap,
        bottom: box.bottom + gap,
        width: box.width + gap * 2,
        height: box.height + gap * 2,
    };
}

export function unionRects(rects = []) {
    const boxes = (Array.isArray(rects) ? rects : []).map(rectFromBox).filter(Boolean);
    if (boxes.length === 0) {
        return null;
    }
    const left = Math.min(...boxes.map((box) => box.left));
    const top = Math.min(...boxes.map((box) => box.top));
    const right = Math.max(...boxes.map((box) => box.right));
    const bottom = Math.max(...boxes.map((box) => box.bottom));
    return rectFromBox({ left, top, right, bottom });
}

export function overlapArea(a, b) {
    const left = Math.max(a.left, b.left);
    const top = Math.max(a.top, b.top);
    const right = Math.min(a.right, b.right);
    const bottom = Math.min(a.bottom, b.bottom);
    return Math.max(0, right - left) * Math.max(0, bottom - top);
}

function popoverBox(left, top, width, height) {
    return rectFromBox({ left, top, width, height });
}

function clamp(value, min, max) {
    return Math.max(min, Math.min(max, value));
}

function totalOverlap(box, keepOutRects) {
    return keepOutRects.reduce((sum, rect) => sum + overlapArea(box, inflateRect(rect) || rect), 0);
}

function distanceToAnchor(box, anchorRect) {
    if (!anchorRect) {
        return 0;
    }
    const cx = (box.left + box.right) / 2;
    const cy = (box.top + box.bottom) / 2;
    const ax = (anchorRect.left + anchorRect.right) / 2;
    const ay = (anchorRect.top + anchorRect.bottom) / 2;
    return Math.hypot(cx - ax, cy - ay);
}

function isElementVisible(el) {
    if (!el || !el.isConnected) {
        return false;
    }
    try {
        const style = window.getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden') {
            return false;
        }
    } catch {
        // ignore
    }
    const rect = el.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
}

function pushVisibleRect(list, el) {
    if (!isElementVisible(el)) {
        return;
    }
    const rect = rectFromBox(el.getBoundingClientRect());
    if (rect) {
        list.push(rect);
    }
}

/**
 * Collect interaction regions the popover must not cover.
 *
 * @param {Element|null} anchorEl
 * @param {Document} [doc]
 * @returns {Array<{left:number,top:number,right:number,bottom:number,width:number,height:number}>}
 */
export function collectKeepOutRects(anchorEl, doc = typeof document !== 'undefined' ? document : null) {
    const rects = [];
    if (!doc) {
        return rects;
    }

    pushVisibleRect(rects, anchorEl);

    const modalPanel = doc.querySelector('.seo-google-preview-modal__panel');
    if (isElementVisible(modalPanel)) {
        [
            modalPanel,
            doc.querySelector('.seo-google-preview-modal__footer'),
            doc.querySelector('.seo-google-preview-modal__body'),
            doc.querySelector('#seo-google-preview-slug'),
            doc.querySelector('#seo-google-preview-description'),
            doc.querySelector('#seo-google-preview-focus-keyword'),
        ].forEach((el) => pushVisibleRect(rects, el));
        return rects;
    }

    [
        '.seo-assistant-widget--images',
        '.seo-article-images-tab',
        '#seo-article-image-assistant-root',
        '.seo-assistant-widget--links',
        '.wp-article-links-box',
    ].forEach((selector) => {
        pushVisibleRect(rects, doc.querySelector(selector));
    });

    const host = anchorEl?.closest?.('.seo-assistant-widget, .seo-assistant-host, .wp-article-links-box');
    pushVisibleRect(rects, host);

    return rects;
}

/**
 * @param {object} params
 * @param {{left:number,top:number,right:number,bottom:number,width:number,height:number}|null} params.anchorRect
 * @param {number} params.panelWidth
 * @param {number} params.panelHeight
 * @param {{width:number,height:number}} params.viewport
 * @param {Array} [params.keepOutRects]
 * @returns {{top:number,left:number,width:number}}
 */
export function computePopoverCoords({
    anchorRect = null,
    panelWidth = POPOVER_WIDTH,
    panelHeight = 280,
    viewport = { width: 1348, height: 926 },
    keepOutRects = [],
} = {}) {
    const padding = POPOVER_PADDING;
    const vw = Math.max(0, Number(viewport?.width) || 0);
    const vh = Math.max(0, Number(viewport?.height) || 0);
    const width = Math.min(
        Math.max(POPOVER_MIN_WIDTH, Number(panelWidth) || POPOVER_WIDTH),
        Math.max(POPOVER_MIN_WIDTH, vw - padding * 2),
    );
    const height = Math.max(160, Number(panelHeight) || 280);
    const obstacles = (Array.isArray(keepOutRects) ? keepOutRects : []).map(rectFromBox).filter(Boolean);
    const anchor = rectFromBox(anchorRect);

    if (vw < 640 || !anchor) {
        return {
            top: Math.max(padding, Math.min(vh - height - padding, vh - height - 16)),
            left: Math.max(padding, Math.round((vw - Math.min(width, vw - padding * 2)) / 2)),
            width: Math.min(width, vw - padding * 2),
        };
    }

    if (obstacles.length === 0) {
        obstacles.push(anchor);
    }

    const obstacle = unionRects(obstacles) || anchor;
    const maxLeft = Math.max(padding, vw - width - padding);
    const maxTop = Math.max(padding, vh - height - padding);
    const preferredTop = clamp(anchor.top, padding, maxTop);

    const rawCandidates = [
        { left: obstacle.right + POPOVER_GAP, top: preferredTop },
        { left: obstacle.left - POPOVER_GAP - width, top: preferredTop },
        { left: clamp(anchor.left, padding, maxLeft), top: obstacle.bottom + POPOVER_GAP },
        { left: clamp(anchor.left, padding, maxLeft), top: obstacle.top - POPOVER_GAP - height },
        { left: padding, top: preferredTop },
        { left: maxLeft, top: preferredTop },
        { left: padding, top: padding },
        { left: maxLeft, top: padding },
        { left: padding, top: maxTop },
        { left: maxLeft, top: maxTop },
    ];

    let best = null;
    for (const candidate of rawCandidates) {
        const left = clamp(candidate.left, padding, maxLeft);
        const top = clamp(candidate.top, padding, maxTop);
        const box = popoverBox(left, top, width, height);
        const overlap = totalOverlap(box, obstacles);
        const distance = distanceToAnchor(box, anchor);
        const score = overlap * 1000 + distance;
        if (!best || score < best.score) {
            best = { left, top, width, overlap, score };
        }
        if (overlap === 0) {
            return { top, left, width };
        }
    }

    return {
        top: best?.top ?? padding,
        left: best?.left ?? padding,
        width,
    };
}
