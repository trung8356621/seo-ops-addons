/**
 * Phrase occurrence SSOT for Internal Link highlight + insert (Task 2B).
 *
 * One rule set, used by both the highlighter and the wrap/insert path:
 * - token boundary: a phrase matches whole tokens only ("vali" never matches inside "valise");
 * - Unicode: NFC + lowercase per token, Vietnamese diacritics preserved, apostrophes inside a token dropped
 *   ("laptop's" -> "laptops"), hyphen/punctuation split tokens — same as SemanticTagText::key / normalizePhraseForMatch;
 * - text runs never cross block elements (p, li, td, h1–h6, br …), links, or skipped nodes (img, figcaption …),
 *   mirroring the server ArticleBlockParser so client occurrences and server confirm agree;
 * - occurrence identity = (block id, index among UNLINKED occurrences outside headings). Linked and heading
 *   occurrences are reported as counts only and are never insert targets.
 *
 * Offsets are run-local (never PHP plain-text offsets, never TipTap positions). The DOM adapter maps a run
 * back to its text nodes, so the same function finds the range in static block HTML and in a mounted
 * (TipTap/ProseMirror) block.
 */

const BLOCK_TAGS = new Set([
    'p', 'li', 'td', 'th', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'blockquote', 'dd', 'dt',
    'pre', 'section', 'article', 'ul', 'ol', 'table', 'caption', 'br', 'hr', 'header', 'footer', 'aside',
    'figure', 'thead', 'tbody', 'tfoot', 'dl',
]);
const HEADING_TAGS = new Set(['h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
const SKIP_TAGS = new Set([
    'script', 'style', 'noscript', 'figcaption', 'img', 'svg', 'iframe', 'video', 'audio', 'object',
    'embed', 'picture', 'source', 'button', 'form', 'input', 'select', 'textarea', 'template',
]);
const VOID_TAGS = new Set(['br', 'hr', 'img', 'input', 'source', 'embed', 'wbr', 'col', 'area', 'meta', 'link', 'param', 'track']);
const CAPTION_CLASSES = ['wp-caption-text', 'wp-element-caption', 'gallery-caption'];
const TOKEN_RE = /[\p{L}\p{N}\p{M}]+(?:['’ʼ][\p{L}\p{N}\p{M}]+)*/gu;

/**
 * @param {string} raw
 * @returns {string}
 */
function normToken(raw) {
    const value = String(raw ?? '');
    const nfc = typeof value.normalize === 'function' ? value.normalize('NFC') : value;

    return nfc.toLowerCase().replace(/['’ʼ]/g, '');
}

/**
 * @param {string} text
 * @returns {Array<{ norm: string, start: number, end: number }>}
 */
export function tokenizeOccurrenceText(text) {
    const source = String(text ?? '');
    const out = [];
    TOKEN_RE.lastIndex = 0;
    let match = TOKEN_RE.exec(source);
    while (match) {
        const norm = normToken(match[0]);
        if (norm !== '') {
            out.push({ norm, start: match.index, end: match.index + match[0].length });
        }
        match = TOKEN_RE.exec(source);
    }

    return out;
}

/**
 * Canonical phrase key (tokens joined by one space). Two phrases are the same member iff keys are equal.
 *
 * @param {string} text
 * @returns {string}
 */
export function phraseOccurrenceKey(text) {
    return tokenizeOccurrenceText(text).map((row) => row.norm).join(' ');
}

/**
 * @param {string} className
 * @returns {boolean}
 */
function isCaptionClass(className) {
    const padded = ` ${String(className ?? '').toLowerCase()} `;

    return CAPTION_CLASSES.some((name) => padded.includes(` ${name} `));
}

/**
 * Run builder shared by both adapters.
 */
function createRunCollector() {
    /** @type {Array<{ text: string, linked: boolean, href: string, heading: boolean, nodes: Array<{ node: any, start: number }> }>} */
    const runs = [];
    let current = null;

    return {
        runs,
        flush() {
            if (current && current.text !== '') {
                runs.push(current);
            }
            current = null;
        },
        push(text, state, node = null) {
            if (text === '') {
                return;
            }
            if (current && (current.linked !== state.linked || current.href !== state.href || current.heading !== state.heading)) {
                this.flush();
            }
            if (!current) {
                current = { text: '', linked: state.linked, href: state.href, heading: state.heading, nodes: [] };
            }
            if (node) {
                current.nodes.push({ node, start: current.text.length });
            }
            current.text += text;
        },
    };
}

/**
 * DOM adapter: runs with text-node mapping (static parsed HTML or a live editor root).
 *
 * @param {Node} root
 * @returns {Array<{ text: string, linked: boolean, href: string, heading: boolean, nodes: Array<{ node: Text, start: number }> }>}
 */
export function occurrenceRunsFromDom(root) {
    const collector = createRunCollector();
    if (!root) {
        return collector.runs;
    }

    const walk = (node, state) => {
        for (const child of Array.from(node.childNodes ?? [])) {
            if (child.nodeType === 3) {
                collector.push(child.textContent ?? '', state, child);
                continue;
            }
            if (child.nodeType !== 1) {
                continue;
            }
            const tag = String(child.tagName ?? '').toLowerCase();
            if (SKIP_TAGS.has(tag) || isCaptionClass(child.getAttribute?.('class'))) {
                collector.flush();
                continue;
            }
            const isBlock = BLOCK_TAGS.has(tag);
            const isHeading = HEADING_TAGS.has(tag);
            const isAnchor = tag === 'a' && child.hasAttribute?.('href');
            if (isBlock || isAnchor) {
                collector.flush();
            }
            walk(child, {
                linked: state.linked || isAnchor,
                href: isAnchor ? String(child.getAttribute('href') ?? '').trim() : state.href,
                heading: state.heading || isHeading,
            });
            if (isBlock || isAnchor) {
                collector.flush();
            }
        }
    };

    walk(root, { linked: false, href: '', heading: false });
    collector.flush();

    return collector.runs;
}

const NAMED_ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', '#39': "'" };

/**
 * @param {string} text
 * @returns {string}
 */
function decodeEntities(text) {
    return String(text ?? '').replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (whole, body) => {
        const key = body.toLowerCase();
        if (key.startsWith('#x')) {
            const code = Number.parseInt(key.slice(2), 16);
            return Number.isFinite(code) ? String.fromCodePoint(code) : whole;
        }
        if (key.startsWith('#')) {
            const code = Number.parseInt(key.slice(1), 10);
            return Number.isFinite(code) ? String.fromCodePoint(code) : whole;
        }

        return NAMED_ENTITIES[key] ?? whole;
    });
}

/**
 * No-DOM adapter (node --test / SSR). Same run boundaries as the DOM adapter for editor HTML.
 *
 * @param {string} html
 * @returns {Array<{ text: string, linked: boolean, href: string, heading: boolean, nodes: [] }>}
 */
function occurrenceRunsFromHtmlString(html) {
    const collector = createRunCollector();
    const source = String(html ?? '');
    /** @type {Array<{ tag: string, skip: boolean, heading: boolean, anchor: boolean, href: string }>} */
    const stack = [];
    const state = () => {
        let linked = false;
        let href = '';
        let heading = false;
        let skip = false;
        for (const entry of stack) {
            skip = skip || entry.skip;
            heading = heading || entry.heading;
            if (entry.anchor) {
                linked = true;
                href = entry.href;
            }
        }

        return { linked, href, heading, skip };
    };

    let i = 0;
    while (i < source.length) {
        if (source[i] !== '<') {
            const next = source.indexOf('<', i);
            const end = next === -1 ? source.length : next;
            const st = state();
            if (!st.skip) {
                collector.push(decodeEntities(source.slice(i, end)), st);
            }
            i = end;
            continue;
        }
        if (source.startsWith('<!--', i)) {
            const close = source.indexOf('-->', i + 4);
            i = close === -1 ? source.length : close + 3;
            continue;
        }
        const close = source.indexOf('>', i + 1);
        if (close === -1) {
            break;
        }
        const inner = source.slice(i + 1, close).trim();
        i = close + 1;
        const isClosing = inner.startsWith('/');
        const nameMatch = /^\/?\s*([a-zA-Z][a-zA-Z0-9-]*)/.exec(inner);
        if (!nameMatch) {
            continue;
        }
        const tag = nameMatch[1].toLowerCase();
        const isBlock = BLOCK_TAGS.has(tag);
        if (isClosing) {
            const at = stack.map((entry) => entry.tag).lastIndexOf(tag);
            if (at === -1) {
                continue;
            }
            const popped = stack.splice(at);
            if (isBlock || popped.some((entry) => entry.anchor || entry.skip)) {
                collector.flush();
            }
            continue;
        }
        const classMatch = /\bclass\s*=\s*("([^"]*)"|'([^']*)')/i.exec(inner);
        const skip = SKIP_TAGS.has(tag) || isCaptionClass(classMatch ? (classMatch[2] ?? classMatch[3]) : '');
        const hrefMatch = /\bhref\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(inner);
        const anchor = tag === 'a' && hrefMatch !== null;
        if (isBlock || anchor || skip) {
            collector.flush();
        }
        const selfClosing = VOID_TAGS.has(tag) || inner.endsWith('/');
        if (!selfClosing) {
            stack.push({
                tag,
                skip,
                heading: HEADING_TAGS.has(tag),
                anchor,
                href: anchor ? decodeEntities(hrefMatch[2] ?? hrefMatch[3] ?? hrefMatch[4] ?? '').trim() : '',
            });
        }
    }
    collector.flush();

    return collector.runs;
}

/**
 * @param {string} html
 * @returns {Array<{ text: string, linked: boolean, href: string, heading: boolean, nodes: Array<{ node: Text, start: number }> }>}
 */
export function occurrenceRunsFromHtml(html) {
    const source = String(html ?? '');
    if (source.trim() === '') {
        return [];
    }
    if (typeof DOMParser !== 'undefined') {
        try {
            const doc = new DOMParser().parseFromString(source, 'text/html');
            return occurrenceRunsFromDom(doc.body);
        } catch {
            // fall through to the string adapter
        }
    }

    return occurrenceRunsFromHtmlString(source);
}

/**
 * @param {string} text
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function contextAround(text, from, to) {
    const start = Math.max(0, from - 60);
    const end = Math.min(text.length, to + 60);
    const slice = text.slice(start, end).replace(/\s+/g, ' ').trim();

    return `${start > 0 ? '…' : ''}${slice}${end < text.length ? '…' : ''}`;
}

/**
 * Enumerate whole-token, non-overlapping occurrences of a phrase in runs.
 *
 * @param {ReturnType<typeof occurrenceRunsFromDom>} runs
 * @param {string} phrase
 * @returns {{
 *   eligible: Array<{ index: number, runIndex: number, from: number, to: number, matchedText: string, context: string }>,
 *   linked: number,
 *   heading: number,
 * }}
 */
export function enumeratePhraseOccurrences(runs, phrase) {
    const needle = tokenizeOccurrenceText(phrase).map((row) => row.norm);
    const result = { eligible: [], linked: 0, heading: 0 };
    if (needle.length === 0) {
        return result;
    }

    let base = 0; // block-level offset of the run (runs joined by one separator) — comparable within a block
    (Array.isArray(runs) ? runs : []).forEach((run, runIndex) => {
        const runBase = base;
        base += run.text.length + 1;
        const tokens = tokenizeOccurrenceText(run.text);
        for (let i = 0; i <= tokens.length - needle.length; i += 1) {
            let ok = true;
            for (let j = 0; j < needle.length; j += 1) {
                if (tokens[i + j].norm !== needle[j]) {
                    ok = false;
                    break;
                }
            }
            if (!ok) {
                continue;
            }
            const from = tokens[i].start;
            const to = tokens[i + needle.length - 1].end;
            if (run.linked) {
                result.linked += 1;
            } else if (run.heading) {
                result.heading += 1;
            } else {
                result.eligible.push({
                    index: result.eligible.length,
                    runIndex,
                    from,
                    to,
                    blockFrom: runBase + from,
                    blockTo: runBase + to,
                    matchedText: run.text.slice(from, to),
                    context: contextAround(run.text, from, to),
                });
            }
            i += needle.length - 1; // non-overlapping (same as SemanticTagText::countIn)
        }
    });

    return result;
}

/**
 * Link State SSOT: anchors whose WHOLE text is the phrase (the anchors Internal Link creates/changes).
 * A longer link that merely contains the phrase is not one of them. `index` is block-local in document order.
 *
 * @param {Array<{ text: string, linked: boolean, href: string, heading: boolean }>} runs
 * @param {string} phrase
 * @returns {Array<{ index: number, runIndex: number, href: string, matchedText: string }>}
 */
export function phraseAnchorsInRuns(runs, phrase) {
    const key = phraseOccurrenceKey(phrase);
    const out = [];
    if (key === '') {
        return out;
    }
    (Array.isArray(runs) ? runs : []).forEach((run, runIndex) => {
        if (run.linked && run.href !== '' && phraseOccurrenceKey(run.text) === key) {
            out.push({ index: out.length, runIndex, href: run.href, matchedText: run.text.trim() });
        }
    });

    return out;
}

/**
 * @param {Array<{ id?: string, type?: string, content?: string }>} blocks
 * @param {string} phrase
 * @param {(html: string) => Array<any>} [runsOf] optional cached run parser
 * @returns {Array<{ blockId: string, index: number, href: string, matchedText: string, unlinkedIndex: number }>}
 *   `unlinkedIndex`: the block-local unlinked-occurrence index this text gets once the link is removed.
 */
export function phraseAnchorsInBlocks(blocks, phrase, runsOf = occurrenceRunsFromHtml) {
    const out = [];
    (Array.isArray(blocks) ? blocks : []).forEach((block) => {
        const blockId = String(block?.id ?? '').trim();
        if (block?.type === 'image' || blockId === '') {
            return;
        }
        const runs = runsOf(String(block?.content ?? ''));
        const eligible = enumeratePhraseOccurrences(runs, phrase).eligible;
        for (const anchor of phraseAnchorsInRuns(runs, phrase)) {
            const unlinkedIndex = eligible.filter((hit) => hit.runIndex < anchor.runIndex).length;
            out.push({ blockId, index: anchor.index, href: anchor.href, matchedText: anchor.matchedText, unlinkedIndex });
        }
    });

    return out;
}

/**
 * Membership presence check (Keyword Group member add / rename): the phrase only has to be IN the article —
 * headings, links and inline formatting included, across inline boundaries ("túi <a>canvas</a>" counts).
 * Block elements still separate text. Not used for insert targets (those stay on enumeratePhraseOccurrences).
 *
 * @param {Array<{ type?: string, content?: string }>} blocks
 * @param {string} phrase
 * @returns {boolean}
 */
export function phraseInBlocksText(blocks, phrase) {
    const key = phraseOccurrenceKey(phrase);
    if (key === '') {
        return false;
    }
    const entities = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };

    return (Array.isArray(blocks) ? blocks : []).some((block) => {
        if (block?.type === 'image') {
            return false;
        }
        const text = String(block?.content ?? '')
            .replace(/<(script|style|figcaption)\b[\s\S]*?<\/\1>/gi, ' ')
            .replace(/<\/?(?:p|li|td|th|tr|h[1-6]|div|blockquote|dd|dt|pre|br|hr|ul|ol|table|figure)\b[^>]*>/gi, ' ')
            .replace(/<[^>]*>/g, '')
            .replace(/&(#x?[0-9a-f]+|[a-z]+);/gi, (m, name) => {
                if (name[0] === '#') {
                    const code = name[1] === 'x' || name[1] === 'X' ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);
                    return Number.isFinite(code) ? String.fromCodePoint(code) : ' ';
                }
                return entities[name.toLowerCase()] ?? m;
            });

        return ` ${phraseOccurrenceKey(text)} `.includes(` ${key} `);
    });
}

/**
 * Occurrences of one phrase in one block of HTML.
 *
 * @param {string} html
 * @param {string} phrase
 */
export function phraseOccurrencesInHtml(html, phrase) {
    return enumeratePhraseOccurrences(occurrenceRunsFromHtml(html), phrase);
}

/**
 * Occurrences of one phrase across editor blocks (document order). `index` is block-local.
 *
 * @param {Array<{ id?: string, type?: string, content?: string }>} blocks
 * @param {string} phrase
 * @returns {{
 *   occurrences: Array<{ blockId: string, blockIndex: number, index: number, matchedText: string, context: string, from: number, to: number }>,
 *   unlinked: number,
 *   linked: number,
 *   heading: number,
 * }}
 */
export function phraseOccurrencesInBlocks(blocks, phrase) {
    const out = { occurrences: [], unlinked: 0, linked: 0, heading: 0 };
    (Array.isArray(blocks) ? blocks : []).forEach((block, blockIndex) => {
        if (block?.type === 'image') {
            return;
        }
        const blockId = String(block?.id ?? '').trim();
        if (blockId === '') {
            return;
        }
        const found = phraseOccurrencesInHtml(String(block?.content ?? ''), phrase);
        out.linked += found.linked;
        out.heading += found.heading;
        for (const row of found.eligible) {
            out.occurrences.push({
                blockId,
                blockIndex,
                index: row.index,
                matchedText: row.matchedText,
                context: row.context,
                from: row.blockFrom,
                to: row.blockTo,
            });
        }
    });
    out.unlinked = out.occurrences.length;

    return out;
}

/**
 * Map a run-local [from, to) back to text nodes.
 *
 * @param {{ nodes: Array<{ node: Text, start: number }>, text: string }} run
 * @param {number} from
 * @param {number} to
 * @returns {{ startNode: Text, startOffset: number, endNode: Text, endOffset: number }|null}
 */
function mapRunRange(run, from, to) {
    let startNode = null;
    let startOffset = 0;
    let endNode = null;
    let endOffset = 0;
    for (let k = 0; k < run.nodes.length; k += 1) {
        const { node, start } = run.nodes[k];
        const length = String(node.textContent ?? '').length;
        const end = start + length;
        if (startNode === null && from >= start && from < end) {
            startNode = node;
            startOffset = from - start;
        }
        if (to > start && to <= end) {
            endNode = node;
            endOffset = to - start;
            break;
        }
    }

    return startNode && endNode ? { startNode, startOffset, endNode, endOffset } : null;
}

/**
 * Resolve the Nth eligible (unlinked, non-heading) occurrence inside a DOM root.
 *
 * @param {Node} root
 * @param {string} phrase
 * @param {number} index
 * @returns {{ startNode: Text, startOffset: number, endNode: Text, endOffset: number, matchedText: string }|null}
 */
export function resolveOccurrenceRangeInRoot(root, phrase, index = 0) {
    const runs = occurrenceRunsFromDom(root);
    const found = enumeratePhraseOccurrences(runs, phrase);
    const wanted = Math.max(0, Number(index) || 0);
    const hit = found.eligible[wanted];
    if (!hit) {
        return null;
    }
    const mapped = mapRunRange(runs[hit.runIndex], hit.from, hit.to);

    return mapped ? { ...mapped, matchedText: hit.matchedText } : null;
}

/**
 * Content root of one editor block slot: the mounted TipTap root, else the block's marked content host
 * ([data-seo-block-content], e.g. a static Table Block preview), else the slot. Badges / toolbars outside that
 * root never count as article text.
 */
export function blockContentRoot(slot) {
    if (!slot) {
        return null;
    }

    return slot.querySelector('.ProseMirror') ?? slot.querySelector('[data-seo-block-content]') ?? slot;
}

function editorRootOf(blockId) {
    if (typeof document === 'undefined') {
        return null;
    }
    const slot = document.querySelector(`[data-seo-block-id="${CSS.escape(String(blockId))}"]`);

    return blockContentRoot(slot);
}

/**
 * Put the editor selection on one unlinked occurrence (mounted TipTap block): ProseMirror adopts the DOM
 * selection of its focused root, so "Chèn link" can then act on exactly this occurrence.
 *
 * @returns {boolean}
 */
export function selectPhraseOccurrence(blockId, phrase, index = 0) {
    const root = editorRootOf(blockId);
    if (!root || !root.classList?.contains('ProseMirror')) {
        return false;
    }
    const hit = resolveOccurrenceRangeInRoot(root, phrase, index);
    const selection = window.getSelection?.();
    if (!hit || !selection) {
        return false;
    }
    const range = document.createRange();
    range.setStart(hit.startNode, hit.startOffset);
    range.setEnd(hit.endNode, hit.endOffset);
    root.focus?.({ preventScroll: true });
    selection.removeAllRanges();
    selection.addRange(range);

    return true;
}

/**
 * The unlinked occurrence of `phrase` that the current editor selection/caret is on, or null.
 *
 * @param {string} phrase
 * @returns {{ blockId: string, index: number }|null}
 */
/** Editor block slot + ProseMirror root holding the current DOM selection, or null. */
function selectionEditorContext() {
    const selection = typeof window !== 'undefined' ? window.getSelection?.() : null;
    if (!selection || selection.rangeCount === 0) {
        return null;
    }
    const node = selection.anchorNode;
    const el = node && node.nodeType === 3 ? node.parentElement : node;
    const slot = el?.closest?.('[data-seo-block-id]');
    if (!slot) {
        return null;
    }
    const root = blockContentRoot(slot);
    if (!root.contains(el)) {
        return null;
    }

    return { selection, el, slot, root, blockId: String(slot.getAttribute('data-seo-block-id') ?? '') };
}

/**
 * The unlinked occurrence of `phrase` the editor selection is on.
 * Default: caret or selection INSIDE the occurrence (boundaries included); a wider selection ("vải oxford phù
 * hợp") does not focus a shorter phrase it contains ("vải oxford").
 * `overlap: true` also accepts a selection the user widened / moved from the located occurrence (the anchor the
 * user really wants), as long as it still overlaps that occurrence — `exact` tells the two apart.
 *
 * @param {string} phrase
 * @param {{ overlap?: boolean }} [options]
 * @returns {{ blockId: string, index: number, exact: boolean }|null}
 */
export function focusedPhraseOccurrence(phrase, { overlap = false } = {}) {
    const ctx = selectionEditorContext();
    if (!ctx) {
        return null;
    }
    const current = ctx.selection.getRangeAt(0);
    const runs = occurrenceRunsFromDom(ctx.root);
    let overlapping = null;
    for (const hit of enumeratePhraseOccurrences(runs, phrase).eligible) {
        const mapped = mapRunRange(runs[hit.runIndex], hit.from, hit.to);
        if (!mapped) {
            continue;
        }
        const range = document.createRange();
        range.setStart(mapped.startNode, mapped.startOffset);
        range.setEnd(mapped.endNode, mapped.endOffset);
        if (range.comparePoint(current.startContainer, current.startOffset) === 0
            && range.comparePoint(current.endContainer, current.endOffset) === 0) {
            return { blockId: ctx.blockId, index: hit.index, exact: true };
        }
        if (overlap && overlapping === null && !current.collapsed
            && current.compareBoundaryPoints(Range.START_TO_END, range) > 0
            && current.compareBoundaryPoints(Range.END_TO_START, range) < 0) {
            overlapping = { blockId: ctx.blockId, index: hit.index, exact: false };
        }
    }

    return overlapping;
}

/**
 * The phrase anchor (link whose whole text is `phrase`) the editor selection / caret is in, so the Link
 * Assistant acts on THAT occurrence when the phrase is linked several times. `index` follows
 * phraseAnchorsInRuns (block-local, document order).
 *
 * @param {string} phrase
 * @returns {{ blockId: string, index: number, href: string }|null}
 */
export function focusedPhraseAnchor(phrase) {
    const ctx = selectionEditorContext();
    const key = phraseOccurrenceKey(phrase);
    const link = ctx?.el?.closest?.('a[href]');
    if (!ctx || key === '' || !link || !ctx.root.contains(link) || phraseOccurrenceKey(link.textContent ?? '') !== key) {
        return null;
    }
    const same = Array.from(ctx.root.querySelectorAll('a[href]')).filter((a) => phraseOccurrenceKey(a.textContent ?? '') === key);

    return { blockId: ctx.blockId, index: Math.max(0, same.indexOf(link)), href: String(link.getAttribute('href') ?? '') };
}

/** Block id of a non-empty editor selection (the range the Link Picker will link), or ''. */
export function editorSelectionBlockId() {
    const ctx = selectionEditorContext();
    if (!ctx || ctx.selection.isCollapsed || String(ctx.selection.toString()).trim() === '') {
        return '';
    }

    return ctx.blockId;
}

const HIGHLIGHT_NAME = 'seo-internal-link-occurrence';
const HIGHLIGHT_STYLE_ID = 'seo-internal-link-occurrence-style';
let highlightTimer = 0;

function ensureHighlightStyle() {
    if (typeof document === 'undefined' || document.getElementById(HIGHLIGHT_STYLE_ID)) {
        return;
    }
    const style = document.createElement('style');
    style.id = HIGHLIGHT_STYLE_ID;
    style.textContent = `::highlight(${HIGHLIGHT_NAME}) { background-color: rgba(250, 204, 21, 0.55); color: inherit; }`;
    document.head.appendChild(style);
}

/**
 * Locate + highlight one occurrence without mutating editor DOM (CSS Custom Highlight API), so it is safe
 * for both a static block and an active TipTap block. Falls back to scroll-only when the API is missing.
 *
 * @param {string} blockId
 * @param {string} phrase
 * @param {number} index block-local eligible index
 * @returns {boolean} true when the occurrence was found
 */
export function highlightPhraseOccurrence(blockId, phrase, index = 0) {
    if (typeof document === 'undefined') {
        return false;
    }
    const slot = document.querySelector(`[data-seo-block-id="${CSS.escape(String(blockId))}"]`);
    if (!slot) {
        return false;
    }
    const root = blockContentRoot(slot);
    const hit = resolveOccurrenceRangeInRoot(root, phrase, index);
    if (!hit) {
        return false;
    }
    const range = document.createRange();
    range.setStart(hit.startNode, hit.startOffset);
    range.setEnd(hit.endNode, hit.endOffset);

    const target = hit.startNode.parentElement ?? slot;
    target.scrollIntoView({ behavior: 'smooth', block: 'center' });

    if (typeof CSS !== 'undefined' && CSS.highlights && typeof Highlight === 'function') {
        ensureHighlightStyle();
        CSS.highlights.set(HIGHLIGHT_NAME, new Highlight(range));
        window.clearTimeout(highlightTimer);
        highlightTimer = window.setTimeout(() => CSS.highlights.delete(HIGHLIGHT_NAME), 2600);
    }

    return true;
}

/**
 * Live editor blocks from mounted slots (active block = current TipTap DOM).
 *
 * @returns {Array<{ id: string, content: string }>}
 */
export function collectLiveEditorBlocks() {
    if (typeof document === 'undefined') {
        return [];
    }
    const blocks = [];
    document.querySelectorAll('[data-seo-block-id]').forEach((slot) => {
        const id = String(slot.getAttribute('data-seo-block-id') ?? '').trim();
        if (id !== '') {
            const root = blockContentRoot(slot);
            blocks.push({ id, content: root.innerHTML ?? '' });
        }
    });

    return blocks;
}
