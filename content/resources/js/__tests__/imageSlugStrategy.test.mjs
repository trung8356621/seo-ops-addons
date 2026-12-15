import test from 'node:test';
import assert from 'node:assert/strict';
import {
    imageSlugFromKeyword,
    resolveNearestH2ByBlockId,
    resolveH2BasedImageSlug,
} from '../../../../media/resources/js/utils/imageSlugStrategy.js';

const sampleBlocks = [
    {
        id: 'img-intro',
        type: 'image',
        image: { seoMediaId: 101, alt: '', caption: '' },
    },
    {
        id: 'h2-1',
        type: 'text',
        content: '<h2>Chọn chất liệu da bò</h2><p>Đoạn mô tả.</p>',
    },
    {
        id: 'img-mat-1',
        type: 'image',
        image: { seoMediaId: 102, alt: 'Da bò nguyên tấm', caption: '' },
    },
    {
        id: 'img-mat-2',
        type: 'image',
        image: { seoMediaId: 103, alt: '', caption: 'Đường may thủ công' },
    },
    {
        id: 'img-mat-3',
        type: 'image',
        image: { seoMediaId: 104, alt: '', caption: '' },
    },
    {
        id: 'img-mat-4',
        type: 'image',
        image: { seoMediaId: 105, alt: '', caption: '' },
    },
];

test('keyword strategy preserves existing indexed slugs', () => {
    const slugs = [1, 2, 3].map((i) => imageSlugFromKeyword('Túi xách nam', i));
    assert.deepEqual(slugs, ['tui-xach-nam-1', 'tui-xach-nam-2', 'tui-xach-nam-3']);
});

test('h2 strategy uses nearest preceding H2, alt/caption, unique suffixes, and keyword fallback', () => {
    const h2Map = resolveNearestH2ByBlockId(sampleBlocks);
    assert.equal(h2Map['img-intro'], '');
    assert.equal(h2Map['img-mat-1'], 'Chọn chất liệu da bò');

    const used = new Set();
    const slugs = sampleBlocks
        .filter((b) => b.type === 'image')
        .map((b, idx) => {
            const slug = resolveH2BasedImageSlug(
                h2Map[b.id] ?? '',
                b.image.alt,
                b.image.caption,
                'Túi xách nam',
                idx + 1,
                used,
            );
            used.add(slug);
            return slug;
        });

    assert.deepEqual(slugs, [
        'tui-xach-nam-1',
        'chon-chat-lieu-da-bo-da-bo-nguyen-tam',
        'chon-chat-lieu-da-bo-duong-may-thu-cong',
        'chon-chat-lieu-da-bo',
        'chon-chat-lieu-da-bo-1',
    ]);
});

test('resolveH2BasedImageSlug avoids duplicating H2 prefix already in alt text', () => {
    const slug = resolveH2BasedImageSlug(
        'Chọn chất liệu da bò',
        'Chọn chất liệu da bò thật',
        '',
        'Túi xách nam',
        1,
        new Set(),
    );
    assert.equal(slug, 'chon-chat-lieu-da-bo-that');
});
