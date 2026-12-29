// The album image dialog opens filled in, and never over what the user typed (2026-12-29).
// Run: node --test content/resources/js/__tests__/productImageDialog.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const code = readFileSync(new URL('../utils/productImageDialog.js', import.meta.url), 'utf8');
const { productContextFromMeta, productDialogPrefill } = await import(`data:text/javascript,${encodeURIComponent(code)}`);

const context = productContextFromMeta({ product_context: { product_type: ' Balo ', description: 'Balo canvas màu be' } });

test('product type and description come from the product context', () => {
    assert.deepEqual(productDialogPrefill({ context, keyword: 'balo canvas' }), { custom: 'Balo', prompt: 'Balo canvas màu be' });
});

test('without a product context only the keyword is offered as the type', () => {
    for (const none of [null, productContextFromMeta({}), productContextFromMeta(null)]) {
        assert.deepEqual(productDialogPrefill({ context: none, keyword: 'balo canvas' }), { custom: 'balo canvas', prompt: '' });
    }
});

test('what the user typed wins over the product context, also when the field was emptied', () => {
    assert.deepEqual(productDialogPrefill({ context, draft: { prompt: 'màu đen' }, keyword: 'k' }), { custom: 'Balo', prompt: 'màu đen' });
    assert.deepEqual(productDialogPrefill({ context, draft: { custom: '', prompt: '' }, keyword: 'k' }), { custom: '', prompt: '' });
});

test('a description that only repeats the keyword is not offered', () => {
    assert.equal(productDialogPrefill({ context: { productType: 'Balo', description: 'balo canvas' }, keyword: 'balo canvas' }).prompt, '');
});

test('values given by whoever opens the dialog come first', () => {
    assert.deepEqual(
        productDialogPrefill({ detail: { loaiSanPhamCustom: 'Túi', prompt: 'P' }, draft: { custom: 'x', prompt: 'y' }, context, keyword: 'k' }),
        { custom: 'Túi', prompt: 'P' },
    );
});
