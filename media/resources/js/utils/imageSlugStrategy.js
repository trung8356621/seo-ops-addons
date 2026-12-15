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

const MAX_H2_SLUG_LENGTH = 80;
const MAX_SHORT_DETAIL_LENGTH = 40;
const MAX_SHORT_DETAIL_WORDS = 6;

/**
 * Truncate a kebab-case slug to at most maxLength characters without cutting mid-word.
 */
export function truncateSlugAtWordBoundary(slug, maxLength = MAX_H2_SLUG_LENGTH) {
    const clean = String(slug ?? '').replace(/^-+|-+$/g, '');
    if (!clean || clean.length <= maxLength) {
        return clean;
    }
    if (maxLength < 1) {
        return '';
    }
    if (clean[maxLength] === '-') {
        return clean.slice(0, maxLength).replace(/-+$/g, '');
    }
    const lastDash = clean.lastIndexOf('-', maxLength);
    if (lastDash > 0) {
        return clean.slice(0, lastDash).replace(/-+$/g, '');
    }

    return clean.slice(0, maxLength).replace(/-+$/g, '');
}

/**
 * H2-based slug: nearest preceding H2 only (never Article Title or Keyword).
 * When multiple images share the same H2, uses a short non-title/non-keyword Alt/Caption
 * if it fits within 80 chars, and falls back to -2, -3 suffixes on collision.
 */
export function resolveH2BasedImageSlug(
    h2Text,
    alt,
    caption,
    keyword,
    fallbackOrdinal,
    usedSlugs,
    { articleTitle = '', sameH2Count = null } = {},
) {
    const h2Base = keywordToImageSlugBase(h2Text);
    let candidate = '';

    if (!h2Base) {
        candidate = imageSlugFromKeyword(keyword, Math.max(1, Number(fallbackOrdinal) || 1));
    } else {
        const trimmedH2 = truncateSlugAtWordBoundary(h2Base, MAX_H2_SLUG_LENGTH);
        candidate = trimmedH2;

        const allowDisambiguation = sameH2Count === null || Number(sameH2Count) > 1;
        if (allowDisambiguation) {
            const detailText = String(alt ?? '').trim() || String(caption ?? '').trim();
            let detailBase = keywordToImageSlugBase(detailText);
            if (detailBase.startsWith(`${h2Base}-`)) {
                detailBase = detailBase.slice(h2Base.length + 1);
            } else if (detailBase.startsWith(`${trimmedH2}-`)) {
                detailBase = detailBase.slice(trimmedH2.length + 1);
            }

            const titleBase = keywordToImageSlugBase(articleTitle);
            const keywordBase = keywordToImageSlugBase(keyword);
            const isTitleLike =
                titleBase !== ''
                && (detailBase === titleBase
                    || (titleBase.length >= 15 && detailBase.includes(titleBase))
                    || (detailBase.length >= 15 && titleBase.includes(detailBase)));
            const isKeywordLike =
                keywordBase !== ''
                && (detailBase === keywordBase
                    || (keywordBase.length >= 15 && detailBase.includes(keywordBase)));

            const wordCount = detailBase ? detailBase.split('-').filter(Boolean).length : 0;
            const isShortSuitable =
                detailBase !== ''
                && detailBase !== h2Base
                && detailBase !== trimmedH2
                && !isTitleLike
                && !isKeywordLike
                && detailBase.length <= MAX_SHORT_DETAIL_LENGTH
                && wordCount <= MAX_SHORT_DETAIL_WORDS
                && trimmedH2.length + 1 + detailBase.length <= MAX_H2_SLUG_LENGTH;

            if (isShortSuitable) {
                candidate = `${trimmedH2}-${detailBase}`;
            }
        }
    }

    if (!candidate) {
        return '';
    }

    const used = usedSlugs instanceof Set ? usedSlugs : new Set();
    if (!used.has(candidate)) {
        return candidate;
    }

    let n = 2;
    while (true) {
        const suffix = `-${n}`;
        const base = h2Base
            ? truncateSlugAtWordBoundary(candidate, MAX_H2_SLUG_LENGTH - suffix.length)
            : candidate;
        const slug = `${base}${suffix}`;
        if (!used.has(slug)) {
            return slug;
        }
        n += 1;
    }
}
