/**
 * Guided review issue builder & anchor resolver for Smart SEO Error Locator.
 * Pure functions — skips FAQ and Featured Snippet in guided review without
 * altering scoring rules or SeoScorePanel deductions.
 */

export const META_DESCRIPTION_MAX_LENGTH = 160;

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

const FAQ_CONTENT_RE = /omi-faq-placeholder|\[omi_faq\]|data-omi-faq|omi:faq-slot|seo-faq-shortcode-block|omi-faq-accordion|rank-math-faq-block|schema-faq/i;
const FEATURED_SNIPPET_CONTENT_RE = /data-omi-featured-snippet/i;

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

export function metaDescriptionLength(metaDescription) {
    return String(metaDescription ?? '').trim().length;
}

function isConclusionHeading(title) {
    const normalized = String(title ?? '').trim().toLowerCase();
    if (!normalized) {
        return false;
    }

    return /^(kết luận|tổng kết|lời kết|kết bài|tóm lại|conclusion|summary|wrap[- ]?up|final thoughts)\b/i.test(normalized)
        || normalized.includes('kết luận');
}

function isFaqHeading(title) {
    const normalized = String(title ?? '').trim().toLowerCase();
    if (!normalized) {
        return false;
    }

    return /\bfaqs?\b/i.test(normalized)
        || /frequently asked questions|câu hỏi thường gặp|hỏi đáp/i.test(normalized);
}

function isIntroHeading(title) {
    const normalized = String(title ?? '').trim().toLowerCase();
    return /^(mở bài|mở đầu|giới thiệu|introduction|intro)\b/i.test(normalized);
}

function blockHtml(block) {
    return String(block?.content ?? '');
}

function blockHasImageOrPendingUpload(block) {
    if (!block) {
        return false;
    }
    if (block.type === 'image' || block.type === 'video') {
        return true;
    }
    const content = blockHtml(block);
    return /<img\b/i.test(content) || /data-seo-ai-pending/i.test(content);
}

function blockHasTable(block) {
    if (!block) {
        return false;
    }
    if (block.type === 'table') {
        return true;
    }
    return /<table\b/i.test(blockHtml(block));
}

function blockLooksLikeFaq(block) {
    if (!block) {
        return false;
    }
    if (block.type === 'faq') {
        return true;
    }
    return FAQ_CONTENT_RE.test(blockHtml(block));
}

function blockLooksLikeFeaturedSnippet(block) {
    if (!block) {
        return false;
    }
    if (block.type === 'featured_snippet' || block.type === 'snippet') {
        return true;
    }
    return FEATURED_SNIPPET_CONTENT_RE.test(blockHtml(block));
}

function resolveBlock(blockById, bid) {
    return blockById instanceof Map ? blockById.get(bid) : blockById?.[bid];
}

function sectionMetaLooksIneligible(section) {
    const kind = String(section?.kind ?? section?.type ?? section?.role ?? '').trim().toLowerCase();
    if (!kind) {
        return false;
    }
    return kind.includes('faq')
        || kind.includes('featured_snippet')
        || kind.includes('snippet')
        || kind.includes('table')
        || kind === 'intro'
        || kind === 'conclusion';
}

/**
 * Eligible body-illustration sections only. Checks heading, metadata, block type, and HTML.
 */
export function isEligibleBodyImageSection(section, blockById = new Map()) {
    if (!section || section.isIntro) {
        return false;
    }

    const title = String(section.title ?? '').trim();
    if (isIntroHeading(title) || isConclusionHeading(title) || isFaqHeading(title)) {
        return false;
    }
    if (sectionMetaLooksIneligible(section)) {
        return false;
    }

    const blockIds = Array.isArray(section.blockIds) ? section.blockIds : [];
    for (const bid of blockIds) {
        const block = resolveBlock(blockById, bid);
        if (!block) {
            continue;
        }
        if (blockLooksLikeFaq(block) || blockLooksLikeFeaturedSnippet(block) || blockHasTable(block)) {
            return false;
        }
    }

    return true;
}

/**
 * Find the first eligible content section without an image (in article order).
 * Skips intro, conclusion, FAQ, Featured Snippet, and sections containing tables.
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
        if (!isEligibleBodyImageSection(section, blockById)) {
            continue;
        }

        const title = String(section.title ?? '').trim();
        const blockIds = Array.isArray(section.blockIds) ? section.blockIds : [];
        let hasImage = false;

        for (const bid of blockIds) {
            const block = resolveBlock(blockById, bid);
            if (blockHasImageOrPendingUpload(block)) {
                hasImage = true;
                break;
            }
        }

        if (hasImage) {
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

function wikiTrustIssueFromKey(key, extractedLinks = null) {
    const externalCount = Array.isArray(extractedLinks?.external) ? extractedLinks.external.length : null;
    return {
        id: `seo:${key}`,
        key,
        kind: 'seo',
        severity: 'error',
        severityLabel: 'Lỗi',
        targetType: 'panel_links',
        openPanel: 'links',
        title: 'Nguồn ngoài đáng tin cậy',
        message: 'Bài chưa có nguồn ngoài đáng tin cậy. Thêm nguồn trực tiếp để hỗ trợ thông tin trong bài.',
        missingAllExternalLinks: externalCount === 0,
    };
}

function readCount(value) {
    const number = Number(value);
    return Number.isFinite(number) ? Math.max(0, Math.round(number)) : null;
}

function resolveImageCountMetrics(item, imageMetrics = null) {
    const fromItem = item?.metrics && typeof item.metrics === 'object' ? item.metrics : {};
    const fromAnalysis = imageMetrics && typeof imageMetrics === 'object' ? imageMetrics : {};
    const current = readCount(
        fromItem.current_image_count
        ?? fromItem.valid_image_count
        ?? fromItem.current
        ?? fromAnalysis.current_image_count
        ?? fromAnalysis.valid_image_count,
    );
    const recommended = readCount(
        fromItem.recommended_image_count
        ?? fromItem.recommended
        ?? fromAnalysis.recommended_image_count,
    );
    let missing = readCount(
        fromItem.missing_image_count
        ?? fromItem.missing
        ?? fromAnalysis.missing_image_count,
    );
    if (missing == null && current != null && recommended != null) {
        missing = Math.max(0, recommended - current);
    }
    return { current, recommended, missing };
}

function formatMissingImageCountMessage(item, imageMetrics = null) {
    const { current, recommended, missing } = resolveImageCountMetrics(item, imageMetrics);
    if (current == null || recommended == null || missing == null) {
        return 'Bài còn thiếu ảnh minh họa. Bổ sung ảnh cho nội dung.';
    }
    return `Hiện có ${current} ảnh, đề xuất ${recommended} ảnh, còn thiếu ${missing} ảnh.`;
}

function mapViolationToIssue(item, {
    blocks = [],
    editorSections = [],
    blockById = new Map(),
    metaDescription = '',
    focusKeyword = '',
    extractedLinks = null,
    imageMetrics = null,
} = {}) {
    const key = String(item?.key ?? '').trim();
    const lower = key.toLowerCase();
    const kwLabel = focusKeyword ? `'${focusKeyword}'` : 'chính';
    const severity = Number(item?.deduction ?? 0) >= 10 ? 'error' : 'warning';
    const severityLabel = severity === 'error' ? 'Lỗi' : 'Cảnh báo';

    if (lower.includes('image_ratio') || lower === 'image_missing' || lower === 'images_low') {
        const emptySection = findFirstSectionMissingImage(editorSections, blockById);
        const message = formatMissingImageCountMessage(item, imageMetrics);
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
                message,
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
            message,
        };
    }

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

    if (lower === 'keyword_missing_in_meta' || lower.includes('meta_description') || lower.endsWith('_in_meta')) {
        const hasMeta = metaDescriptionLength(metaDescription) > 0;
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

    if (lower === 'wiki_trust_missing' || lower === 'seo.wiki_trust' || lower.includes('wiki_trust')) {
        const issue = wikiTrustIssueFromKey(key, extractedLinks);
        return {
            ...issue,
            severity,
            severityLabel,
        };
    }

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

function normalizeViolationKeys(violations = []) {
    return (Array.isArray(violations) ? violations : [])
        .map((key) => String(key ?? '').trim().toLowerCase())
        .filter(Boolean);
}

function hasIssueKey(issues, matcher) {
    return issues.some((issue) => matcher(String(issue?.key ?? '').toLowerCase()));
}

function appendMetaGuidanceIssues(issues, metaDescription) {
    const length = metaDescriptionLength(metaDescription);
    const hasMetaIssue = hasIssueKey(
        issues,
        (key) => key === 'keyword_missing_in_meta' || key.includes('meta_description') || key.endsWith('_in_meta'),
    );

    if (length === 0 && !hasMetaIssue) {
        issues.push({
            id: 'editorial:meta_description_empty',
            key: 'meta_description_empty',
            kind: 'editorial',
            severity: 'warning',
            severityLabel: 'Cảnh báo',
            targetType: 'meta_description',
            title: 'Thẻ mô tả SEO (Meta Description)',
            message: 'Chưa có mô tả SEO. Nhập mô tả ngắn cho bài.',
        });
    }

    if (length > META_DESCRIPTION_MAX_LENGTH) {
        issues.push({
            id: 'editorial:meta_description_too_long',
            key: 'meta_description_too_long',
            kind: 'editorial',
            severity: 'warning',
            severityLabel: 'Cảnh báo',
            targetType: 'meta_description',
            title: 'Thẻ mô tả SEO (Meta Description)',
            message: `Mô tả SEO đang ${length}/${META_DESCRIPTION_MAX_LENGTH} ký tự. Rút gọn về tối đa ${META_DESCRIPTION_MAX_LENGTH} ký tự.`,
        });
    }
}

function appendWikiTrustGuidance(issues, { failedItems = [], violations = [], extractedLinks = null } = {}) {
    if (hasIssueKey(issues, (key) => key.includes('wiki_trust'))) {
        return;
    }

    const fromFailed = (Array.isArray(failedItems) ? failedItems : [])
        .some((item) => String(item?.key ?? '').toLowerCase().includes('wiki_trust'));
    const fromViolations = normalizeViolationKeys(violations)
        .some((key) => key === 'wiki_trust_missing' || key === 'seo.wiki_trust' || key.includes('wiki_trust'));

    if (!fromFailed && !fromViolations) {
        return;
    }

    issues.push(wikiTrustIssueFromKey('wiki_trust_missing', extractedLinks));
}

function dedupeIssues(issues) {
    const seen = new Set();
    return issues.filter((issue) => {
        const id = String(issue?.id ?? issue?.key ?? '');
        if (!id || seen.has(id)) {
            return false;
        }
        seen.add(id);
        return true;
    });
}

/**
 * Build guided review issues from SEO failed items + editorial checks.
 *
 * @param {object} params
 * @returns {Array<object>}
 */
export function buildGuidedReviewIssues({
    failedItems = [],
    violations = [],
    extractedLinks = null,
    featuredImage = null,
    featuredLoaded = true,
    blocks = [],
    editorSections = [],
    blockById = new Map(),
    metaDescription = '',
    focusKeyword = '',
    imageMetrics = null,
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
                extractedLinks,
                imageMetrics,
            }),
        );
    }

    appendWikiTrustGuidance(issues, { failedItems, violations, extractedLinks });
    appendMetaGuidanceIssues(issues, metaDescription);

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

    return dedupeIssues(issues);
}
