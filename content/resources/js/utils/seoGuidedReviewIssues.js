/**
 * Guided review issue builder & anchor resolver for Smart SEO Error Locator.
 * Pure functions — skips FAQ and Featured Snippet in guided review without
 * altering scoring rules or SeoScorePanel deductions.
 */

const FAQ_KEY_PATTERNS = [
    'faq_missing',
    'faq_schema_missing',
    'schema_faq_missing',
    'seo.faq_schema',
];

const FEATURED_SNIPPET_KEY_PATTERNS = [
    'featured_snippet_missing',
    'featured_snippet_below_good',
    'featured_snippet_below_excellent',
    'snippet_missing',
];

export function isSkippedInGuidedReview(violationKey) {
    const key = String(violationKey ?? '').trim().toLowerCase();
    if (!key) {
        return false;
    }

    if (FAQ_KEY_PATTERNS.includes(key) || key.includes('faq')) {
        return true;
    }

    if (FEATURED_SNIPPET_KEY_PATTERNS.includes(key) || key.includes('featured_snippet')) {
        return true;
    }

    return false;
}

function stripHtmlText(html) {
    return String(html ?? '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

function isConclusionHeading(title) {
    const normalized = String(title ?? '').trim().toLowerCase();
    if (!normalized) {
        return false;
    }

    return /^(kết luận|tổng kết|lời kết|conclusion|summary|wrap[- ]?up)\b/i.test(normalized)
        || normalized.includes('kết luận');
}

function isFaqHeading(title) {
    const normalized = String(title ?? '').trim().toLowerCase();
    if (!normalized) {
        return false;
    }

    return /\bfaq\b|câu hỏi thường gặp/i.test(normalized);
}

function blockHasImageOrPendingUpload(block) {
    if (!block) {
        return false;
    }
    if (block.type === 'image' || block.type === 'video') {
        return true;
    }
    const content = String(block.content ?? '');
    if (/<img\b/i.test(content) || /data-seo-ai-pending/i.test(content)) {
        return true;
    }
    return false;
}

function blockHasTable(block) {
    if (!block) {
        return false;
    }
    return /<table\b/i.test(String(block.content ?? ''));
}

/**
 * Find the first eligible content section without an image (in article order).
 * Skips intro, conclusion, FAQ, and sections containing tables.
 *
 * @param {Array} editorSections
 * @param {Map<string, object>} blockById
 * @returns {{ id: string, title: string }|null}
 */
export function findFirstSectionMissingImage(editorSections = [], blockById = new Map()) {
    if (!Array.isArray(editorSections) || editorSections.length === 0) {
        return null;
    }

    for (const section of editorSections) {
        if (!section || section.isIntro) {
            continue;
        }
        const title = String(section.title ?? '').trim();
        if (isConclusionHeading(title) || isFaqHeading(title)) {
            continue;
        }

        const blockIds = Array.isArray(section.blockIds) ? section.blockIds : [];
        let hasImage = false;
        let hasTable = false;

        for (const bid of blockIds) {
            const block = blockById instanceof Map ? blockById.get(bid) : blockById?.[bid];
            if (!block) {
                continue;
            }
            if (blockHasTable(block)) {
                hasTable = true;
                break;
            }
            if (blockHasImageOrPendingUpload(block)) {
                hasImage = true;
            }
        }

        if (hasTable || hasImage) {
            continue;
        }

        return {
            id: String(section.id ?? ''),
            title: title || 'này',
        };
    }

    return null;
}

/**
 * Find the first image block (or inline <img> block) missing ALT text.
 *
 * @param {Array} blocks
 * @returns {{ blockId: string, sectionId: string|null, src: string }|null}
 */
export function findFirstImageBlockMissingAlt(blocks = []) {
    if (!Array.isArray(blocks)) {
        return null;
    }

    for (const block of blocks) {
        if (!block) {
            continue;
        }
        if (block.type === 'image') {
            const alt = String(block.image?.alt ?? '').trim();
            const src = String(block.image?.src ?? '').trim();
            if (src && !alt) {
                return {
                    blockId: String(block.id ?? ''),
                    src,
                };
            }
            const html = String(block.content ?? '');
            const imgMatch = html.match(/<img\b[^>]*>/i);
            if (imgMatch) {
                const altMatch = imgMatch[0].match(/\balt\s*=\s*["']([^"']*)["']/i);
                if (!altMatch || !altMatch[1].trim()) {
                    return {
                        blockId: String(block.id ?? ''),
                        src,
                    };
                }
            }
            continue;
        }

        const content = String(block.content ?? '');
        if (/<img\b/i.test(content)) {
            const imgs = content.match(/<img\b[^>]*>/gi) ?? [];
            for (const tag of imgs) {
                const altMatch = tag.match(/\balt\s*=\s*["']([^"']*)["']/i);
                if (!altMatch || !altMatch[1].trim()) {
                    return {
                        blockId: String(block.id ?? ''),
                        src: '',
                    };
                }
            }
        }
    }

    return null;
}

function mapViolationToIssue(item, { blocks = [], editorSections = [], blockById = new Map(), metaDescription = '', focusKeyword = '' } = {}) {
    const key = String(item?.key ?? '').trim();
    const lower = key.toLowerCase();
    const kwLabel = focusKeyword ? `'${focusKeyword}'` : 'chính';
    const severity = Number(item?.deduction ?? 0) >= 10 ? 'error' : 'warning';
    const severityLabel = severity === 'error' ? 'Lỗi' : 'Cảnh báo';

    // 1. Missing body images
    if (lower.includes('image_ratio') || lower === 'image_missing' || lower === 'images_low') {
        const emptySection = findFirstSectionMissingImage(editorSections, blockById);
        if (emptySection && emptySection.id) {
            return {
                id: `seo:${key}`,
                key,
                kind: 'seo',
                severity,
                severityLabel,
                targetType: 'section_missing_image',
                sectionId: emptySection.id,
                openPanel: 'images',
                title: 'Thiếu ảnh minh họa trong bài',
                message: `Mục "${emptySection.title}" chưa có ảnh. Thêm ảnh minh họa cho mục này.`,
            };
        }
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'content_top',
            openPanel: 'images',
            title: 'Thiếu ảnh minh họa trong bài',
            message: 'Bài có ít ảnh hơn mức đề xuất. Chọn mục phù hợp để bổ sung ảnh.',
        };
    }

    // 2. Image ALT missing
    if (lower.includes('image_alt') || lower.includes('alt_missing')) {
        const imgBlock = findFirstImageBlockMissingAlt(blocks);
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: imgBlock?.blockId ? 'image_block' : 'panel_images',
            blockId: imgBlock?.blockId ?? null,
            openPanel: 'images',
            title: 'Ảnh thiếu văn bản thay thế (ALT)',
            message: 'Ảnh này chưa có văn bản thay thế. Nhập mô tả ngắn.',
        };
    }

    // 3. Title keyword / missing
    if (lower.includes('title')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'title',
            title: 'Tiêu đề bài viết',
            message: `Tiêu đề chưa có từ khóa ${kwLabel}. Thêm từ khóa nếu phù hợp.`,
        };
    }

    // 4. Meta Description
    if (lower.includes('meta_description') || lower.includes('description')) {
        const hasMeta = String(metaDescription ?? '').trim() !== '';
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'meta_description',
            title: 'Thẻ mô tả SEO (Meta Description)',
            message: hasMeta
                ? `Mô tả SEO chưa có từ khóa ${kwLabel}. Thêm từ khóa một cách tự nhiên.`
                : 'Chưa có mô tả SEO. Nhập mô tả ngắn cho bài.',
        };
    }

    // 5. Slug / URL
    if (lower.includes('slug') || lower.includes('permalink') || lower.includes('url_keyword')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'slug',
            title: 'Đường dẫn (Slug)',
            message: `Slug chưa có từ khóa ${kwLabel}. Rút gọn và giữ đúng chủ đề.`,
        };
    }

    // 6. External / Wiki trust links
    if (lower.includes('wiki_trust') || lower.includes('external_link')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'panel_links',
            openPanel: 'links',
            title: 'Liên kết nguồn ngoài',
            message: 'Chưa có liên kết nguồn ngoài đáng tin cậy. Thêm nguồn trực tiếp cho thông tin kỹ thuật cần đối chiếu.',
        };
    }

    // 7. Links count / internal links
    if (lower.includes('link')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'panel_links',
            openPanel: 'links',
            title: 'Liên kết trong bài',
            message: item?.summary || 'Bài còn thiếu liên kết hợp lệ. Thêm link liên quan vào nội dung.',
        };
    }

    // 8. H2 / Heading
    if (lower.includes('h2') || lower.includes('heading')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'panel_outline',
            openPanel: 'outline',
            title: 'Cấu trúc tiêu đề H2',
            message: item?.summary || 'Bài cần ít nhất 2 tiêu đề H2. Thêm H2 cho các mục chính.',
        };
    }

    // 9. Keyword in intro
    if (lower.includes('intro')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'intro',
            title: 'Từ khóa trong phần mở đầu',
            message: item?.summary || `Đoạn mở đầu chưa có từ khóa ${kwLabel}.`,
        };
    }

    // 10. Content length
    if (lower.includes('content_length') || lower.includes('word_count')) {
        return {
            id: `seo:${key}`,
            key,
            kind: 'seo',
            severity,
            severityLabel,
            targetType: 'content_top',
            title: 'Độ dài nội dung',
            message: item?.summary || 'Nội dung bài viết còn ngắn. Bổ sung thêm thông tin hữu ích.',
        };
    }

    // Fallback
    return {
        id: `seo:${key}`,
        key,
        kind: 'seo',
        severity,
        severityLabel,
        targetType: 'panel_seo',
        openPanel: 'seo',
        title: item?.label || key,
        message: item?.summary || item?.detail || key,
    };
}

/**
 * Build guided review issues from SEO failed items + editorial checks.
 *
 * @param {object} params
 * @returns {Array<object>}
 */
export function buildGuidedReviewIssues({
    failedItems = [],
    featuredImage = null,
    featuredLoaded = true,
    blocks = [],
    editorSections = [],
    blockById = new Map(),
    metaDescription = '',
    focusKeyword = '',
} = {}) {
    const issues = [];

    for (const item of Array.isArray(failedItems) ? failedItems : []) {
        if (!item?.key || isSkippedInGuidedReview(item.key)) {
            continue;
        }
        issues.push(
            mapViolationToIssue(item, {
                blocks,
                editorSections,
                blockById,
                metaDescription,
                focusKeyword,
            }),
        );
    }

    // Editorial validation: Featured Image (does not deduct SEO score).
    const hasFeatured = Boolean(String(featuredImage?.url ?? '').trim());
    if (featuredLoaded && !hasFeatured) {
        issues.push({
            id: 'editorial:featured_image_missing',
            key: 'featured_image_missing',
            kind: 'editorial',
            severity: 'warning',
            severityLabel: 'Cảnh báo',
            targetType: 'featured',
            openPanel: 'featured',
            title: 'Thiếu ảnh đại diện',
            message: 'Bài chưa có ảnh đại diện. Chọn hoặc tải lên một ảnh đại diện.',
        });
    }

    return issues;
}
