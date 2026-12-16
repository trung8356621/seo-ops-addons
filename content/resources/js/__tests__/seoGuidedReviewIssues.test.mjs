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

test('finds first image block missing ALT', () => {
    const found = findFirstImageBlockMissingAlt([
        { id: 'img-1', type: 'image', image: { src: 'https://a.test/1.jpg', alt: 'ok' } },
        { id: 'img-2', type: 'image', image: { src: 'https://a.test/2.jpg', alt: '' } },
    ]);
    assert.deepEqual(found, { blockId: 'img-2', src: 'https://a.test/2.jpg' });
});
