/**
 * Pure deterministic image slug helpers shared by articleImagesUtils.js and Node tests.
 */

export function keywordToImageSlugBase(keyword) {
    if (!keyword?.trim()) {
        return '';
    }

    let text = keyword.trim().toLowerCase();

    try {
        text = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    } catch {
        // ignore
    }

    return text
        .replace(/đ/g, 'd')
        .replace(/[^a-z0-9\s-]/g, ' ')
        .trim()
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-')
        .replace(/^-|-$/g, '');
}

/** Slug file ảnh: {kebab-tu-khoa}-{1..n} */
export function imageSlugFromKeyword(keyword, index) {
    const base = keywordToImageSlugBase(keyword);
    if (!base || index < 1) {
        return base;
    }

    return `${base}-${index}`;
}

function stripHtmlTagsForSlug(html) {
    return String(html ?? '')
        .replace(/<[^>]+>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#0*39;/gi, "'")
        .replace(/\s+/g, ' ')
        .trim();
}

/**
 * Walk blocks in DOM/document order and map each image block ID to the nearest preceding <h2> text.
 */
export function resolveNearestH2ByBlockId(blocks) {
    const map = {};
    if (!Array.isArray(blocks)) {
        return map;
    }

    let currentH2 = '';
    const h2Regex = /<h2\b[^>]*>([\s\S]*?)<\/h2>/gi;

    blocks.forEach((block) => {
        if (!block || typeof block !== 'object') {
            return;
        }
        if (block.type === 'image') {
            if (block.id) {
                map[block.id] = currentH2;
            }
            return;
        }

        const content = String(block.content ?? '');
        if (!content) {
            return;
        }

        let match;
        h2Regex.lastIndex = 0;
        while ((match = h2Regex.exec(content)) !== null) {
            const text = stripHtmlTagsForSlug(match[1]);
            if (text) {
                currentH2 = text;
            }
        }
    });

    return map;
}

/**
 * H2-based slug with Alt/Caption differentiation, collision suffixing, and Keyword fallback.
 */
export function resolveH2BasedImageSlug(h2Text, alt, caption, keyword, fallbackOrdinal, usedSlugs) {
    const h2Base = keywordToImageSlugBase(h2Text);
    let candidate = '';

    if (!h2Base) {
        candidate = imageSlugFromKeyword(keyword, Math.max(1, Number(fallbackOrdinal) || 1));
    } else {
        const detailText = String(alt ?? '').trim() || String(caption ?? '').trim();
        const detailBase = keywordToImageSlugBase(detailText);
        if (detailBase && detailBase !== h2Base) {
            candidate = detailBase.startsWith(`${h2Base}-`) ? detailBase : `${h2Base}-${detailBase}`;
        } else {
            candidate = h2Base;
        }

        if (candidate.length > 120) {
            candidate = candidate.slice(0, 120).replace(/-+$/, '');
        }
    }

    if (!candidate) {
        return '';
    }

    const used = usedSlugs instanceof Set ? usedSlugs : new Set();
    let n = 0;
    let slug = candidate;
    while (used.has(slug)) {
        n += 1;
        slug = `${candidate}-${n}`;
    }

    return slug;
}
