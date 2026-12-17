import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildGuidedReviewIssues,
    findFirstImageBlockMissingAlt,
    findFirstSectionMissingImage,
    isSkippedInGuidedReview,
} from '../utils/seoGuidedReviewIssues.js';

test('skips FAQ and Featured Snippet violations in guided review', () => {
    assert.equal(isSkippedInGuidedReview('faq_missing'), true);
    assert.equal(isSkippedInGuidedReview('faq_schema_missing'), true);
    assert.equal(isSkippedInGuidedReview('featured_snippet_missing'), true);
    assert.equal(isSkippedInGuidedReview('featured_snippet_below_good'), true);
    assert.equal(isSkippedInGuidedReview('title_keyword_missing'), false);

    const issues = buildGuidedReviewIssues({
        failedItems: [
            { key: 'faq_missing', label: 'FAQ', deduction: 10 },
            { key: 'featured_snippet_missing', label: 'Snippet', deduction: 10 },
            { key: 'title_keyword_missing', label: 'Title', deduction: 10 },
        ],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải trong khoảng cho phép.',
        focusKeyword: 'túi vải',
    });

    assert.equal(issues.length, 1);
    assert.equal(issues[0].key, 'title_keyword_missing');
    assert.equal(issues[0].targetType, 'title');
});

test('adds editorial featured image warning without affecting SEO violations', () => {
    const issues = buildGuidedReviewIssues({
        failedItems: [],
        featuredImage: null,
        featuredLoaded: true,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải trong khoảng cho phép.',
    });

    assert.equal(issues.length, 1);
    assert.equal(issues[0].kind, 'editorial');
    assert.equal(issues[0].targetType, 'featured');
});

test('finds first eligible section missing image, skipping intro, conclusion, FAQ, and tables', () => {
    const blocks = [
        { id: 'b1', type: 'text', content: '<p>Intro</p>' },
        { id: 'b2', type: 'text', content: '<table><tr><td>A</td></tr></table>' },
        { id: 'b3', type: 'text', content: '<p>FAQ</p>' },
        { id: 'b4', type: 'text', content: '<p>Body without image</p>' },
        { id: 'b5', type: 'text', content: '<p>Conclusion</p>' },
    ];
    const blockById = new Map(blocks.map((b) => [b.id, b]));
    const sections = [
        { id: '__intro__', isIntro: true, title: 'Mở đầu', blockIds: ['b1'] },
        { id: 'sec-table', isIntro: false, title: 'Bảng so sánh', blockIds: ['b2'] },
        { id: 'sec-faq', isIntro: false, title: 'FAQ', blockIds: ['b3'] },
        { id: 'sec-2', isIntro: false, title: 'Công nghệ in lụa', blockIds: ['b4'] },
        { id: 'sec-end', isIntro: false, title: 'Kết luận', blockIds: ['b5'] },
    ];

    const found = findFirstSectionMissingImage(sections, blockById);
    assert.deepEqual(found, { id: 'sec-2', title: 'Công nghệ in lụa' });
});

test('never selects FAQs shortcode, featured snippet, or table-type sections for missing body image', () => {
    const blocks = [
        { id: 'intro', type: 'text', content: '<p>Intro body</p>' },
        { id: 'faq-h', type: 'text', content: '<h2>FAQs</h2>' },
        { id: 'faq-sc', type: 'text', content: '<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>' },
        { id: 'snip-h', type: 'text', content: '<h2>Tiêu chí chọn</h2>' },
        { id: 'snip', type: 'text', content: '<section data-omi-featured-snippet="phase2"><p>Snippet</p></section>' },
        { id: 'tbl-h', type: 'text', content: '<h2>Thông số</h2>' },
        { id: 'tbl', type: 'table', content: '<table><tr><td>A</td></tr></table>' },
        { id: 'body-h', type: 'text', content: '<h2>Công nghệ in lụa</h2>' },
        { id: 'body', type: 'text', content: '<p>Body without image</p>' },
        { id: 'end-h', type: 'text', content: '<h2>Kết luận</h2>' },
        { id: 'end', type: 'text', content: '<p>Conclusion</p>' },
    ];
    const blockById = new Map(blocks.map((b) => [b.id, b]));
    const sections = [
        { id: 'section-intro', isIntro: true, title: 'Mở bài', blockIds: ['intro'] },
        { id: 'sec-faqs', isIntro: false, title: 'FAQs', blockIds: ['faq-h', 'faq-sc'] },
        { id: 'sec-snippet', isIntro: false, title: 'Tiêu chí chọn', blockIds: ['snip-h', 'snip'] },
        { id: 'sec-table', isIntro: false, title: 'Thông số', blockIds: ['tbl-h', 'tbl'] },
        { id: 'sec-body', isIntro: false, title: 'Công nghệ in lụa', blockIds: ['body-h', 'body'] },
        { id: 'sec-end', isIntro: false, title: 'Kết luận', blockIds: ['end-h', 'end'] },
    ];

    const found = findFirstSectionMissingImage(sections, blockById);
    assert.deepEqual(found, { id: 'sec-body', title: 'Công nghệ in lụa' });
});

test('falls back to generic content when only FAQ/snippet/table sections lack images', () => {
    const blocks = [
        { id: 'faq-sc', type: 'text', content: '<p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p>' },
        { id: 'snip', type: 'text', content: '<section data-omi-featured-snippet="phase2"><p>Snippet</p></section>' },
    ];
    const blockById = new Map(blocks.map((b) => [b.id, b]));
    const sections = [
        { id: 'sec-faqs', isIntro: false, title: 'FAQs', blockIds: ['faq-sc'] },
        { id: 'sec-snippet', isIntro: false, title: 'Tiêu chí chọn', blockIds: ['snip'] },
    ];

    assert.equal(findFirstSectionMissingImage(sections, blockById), null);

    const issues = buildGuidedReviewIssues({
        failedItems: [{ key: 'image_ratio_missing', label: 'Images', deduction: 12 }],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        editorSections: sections,
        blockById,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải trong khoảng cho phép.',
        focusKeyword: 'túi vải',
    });
    assert.equal(issues[0].targetType, 'content_top');
    assert.equal(issues[0].sectionId, undefined);
});

test('missing image issue shows current, recommended, and missing counts', () => {
    const issues = buildGuidedReviewIssues({
        failedItems: [{
            key: 'image_ratio_low',
            label: 'Images',
            deduction: 4,
            metrics: {
                current_image_count: 2,
                recommended_image_count: 5,
                missing_image_count: 3,
            },
        }],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải trong khoảng cho phép.',
        focusKeyword: 'túi vải',
        imageMetrics: {
            current_image_count: 2,
            recommended_image_count: 5,
            missing_image_count: 3,
        },
    });
    assert.equal(issues[0].message, 'Hiện có 2 ảnh, đề xuất 5 ảnh, còn thiếu 3 ảnh.');
});

test('maps keyword_missing_in_meta to Meta Description and adds length guidance over 160', () => {
    const longMeta = `${'a'.repeat(160)} extra-length`;
    const issues = buildGuidedReviewIssues({
        failedItems: [{ key: 'keyword_missing_in_meta', label: 'Meta', deduction: 4 }],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: longMeta,
        focusKeyword: 'túi vải',
    });

    const metaIssue = issues.find((item) => item.key === 'keyword_missing_in_meta');
    const lengthIssue = issues.find((item) => item.key === 'meta_description_too_long');
    assert.equal(metaIssue.targetType, 'meta_description');
    assert.equal(lengthIssue.targetType, 'meta_description');
    assert.match(lengthIssue.message, /173\/160|Rút gọn/);
    assert.equal(issues.filter((item) => item.key === 'meta_description_too_long').length, 1);
});

test('drops meta description length warning when description is within 160', () => {
    const issues = buildGuidedReviewIssues({
        failedItems: [],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: 'a'.repeat(160),
        focusKeyword: 'túi vải',
    });
    assert.equal(issues.some((item) => item.key === 'meta_description_too_long'), false);
});

test('adds empty meta description guidance when no scoring meta issue exists', () => {
    const issues = buildGuidedReviewIssues({
        failedItems: [],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: '   ',
        focusKeyword: '',
    });
    const emptyIssue = issues.find((item) => item.key === 'meta_description_empty');
    assert.equal(emptyIssue.targetType, 'meta_description');
});

test('reuses wiki_trust_missing from analysis and focuses Links Assistant', () => {
    assert.equal(isSkippedInGuidedReview('wiki_trust_missing'), false);

    const fromFailed = buildGuidedReviewIssues({
        failedItems: [{ key: 'wiki_trust_missing', label: 'Wiki', deduction: 15 }],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        extractedLinks: { external: [{ href: 'https://example.com' }] },
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải.',
        focusKeyword: 'túi vải',
    });
    assert.equal(fromFailed[0].key, 'wiki_trust_missing');
    assert.equal(fromFailed[0].targetType, 'panel_links');
    assert.equal(fromFailed[0].openPanel, 'links');
    assert.equal(
        fromFailed[0].message,
        'Bài chưa có nguồn ngoài đáng tin cậy. Thêm nguồn trực tiếp để hỗ trợ thông tin trong bài.',
    );
    assert.equal(fromFailed[0].missingAllExternalLinks, false);

    const fromViolations = buildGuidedReviewIssues({
        failedItems: [],
        violations: ['wiki_trust_missing'],
        extractedLinks: { external: [] },
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải.',
        focusKeyword: 'túi vải',
    });
    const wikiIssue = fromViolations.find((item) => item.key === 'wiki_trust_missing');
    assert.equal(wikiIssue.targetType, 'panel_links');
    assert.equal(wikiIssue.missingAllExternalLinks, true);
    assert.equal(fromViolations.filter((item) => item.key === 'wiki_trust_missing').length, 1);

    const linkIssue = buildGuidedReviewIssues({
        failedItems: [{ key: 'links_below_minimum', label: 'Links', deduction: 5, summary: 'Thiếu liên kết.' }],
        featuredImage: { url: 'https://example.com/thumb.jpg' },
        featuredLoaded: true,
        metaDescription: 'Mô tả hợp lệ có từ khóa túi vải.',
        focusKeyword: 'túi vải',
    }).find((item) => item.key === 'links_below_minimum');
    assert.notEqual(linkIssue.message, wikiIssue.message);
});

test('finds first image block missing ALT', () => {
    const found = findFirstImageBlockMissingAlt([
        { id: 'img-1', type: 'image', image: { src: 'https://a.test/1.jpg', alt: 'ok' } },
        { id: 'img-2', type: 'image', image: { src: 'https://a.test/2.jpg', alt: '' } },
    ]);
    assert.deepEqual(found, { blockId: 'img-2', src: 'https://a.test/2.jpg' });
});
