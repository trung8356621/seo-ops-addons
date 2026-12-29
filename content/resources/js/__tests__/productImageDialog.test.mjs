// The album image dialog opens filled in, and never over what the user typed (2026-12-29).
// Run: node --test content/resources/js/__tests__/productImageDialog.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const code = readFileSync(new URL('../utils/productImageDialog.js', import.meta.url), 'utf8');
const { productContextFromMeta, productDialogCategories, productDialogPrefill } = await import(`data:text/javascript,${encodeURIComponent(code)}`);

const context = productContextFromMeta({ product_context: { category_ids: ['12'], description: ' Balo canvas màu be ' } });
const options = [{ id: 11, label: 'Balo', wp_id: 501 }, { id: 12, label: 'Túi', wp_id: 502 }, { id: 13, label: 'Cặp', wp_id: 0 }];

test('Custom is the focus keyword, the description is the stored one', () => {
    assert.deepEqual(context, { description: 'Balo canvas màu be', categoryIds: [12] });
    assert.deepEqual(productDialogPrefill({ context, keyword: ' balo canvas ' }), { custom: 'balo canvas', prompt: 'Balo canvas màu be' });
});

test('a description that is missing stays empty for the user to write', () => {
    for (const none of [null, productContextFromMeta({}), productContextFromMeta(null)]) {
        assert.deepEqual(productDialogPrefill({ context: none, keyword: 'balo canvas' }), { custom: 'balo canvas', prompt: '' });
    }
});

test('what the user typed wins, also when the field was emptied', () => {
    assert.deepEqual(productDialogPrefill({ context, draft: { prompt: 'màu đen' }, keyword: 'k' }), { custom: 'k', prompt: 'màu đen' });
    assert.deepEqual(productDialogPrefill({ context, draft: { custom: '', prompt: '' }, keyword: 'k' }), { custom: '', prompt: '' });
});

test('a description that only repeats the keyword is not offered', () => {
    assert.equal(productDialogPrefill({ context: { description: 'balo canvas' }, keyword: 'balo canvas' }).prompt, '');
});

test('values given by whoever opens the dialog come first', () => {
    assert.deepEqual(
        productDialogPrefill({ detail: { loaiSanPhamCustom: 'Túi', prompt: 'P' }, draft: { custom: 'x', prompt: 'y' }, context, keyword: 'k' }),
        { custom: 'Túi', prompt: 'P' },
    );
});

test('the categories are those of the page, the first one chosen', () => {
    assert.deepEqual(productDialogCategories({ options, categoryIds: [12] }), { options: [options[1]], fromPage: true, selected: '12' });
});

test('a choice in the Publish tab that is not saved yet is newer than the server', () => {
    assert.equal(productDialogCategories({ options, categoryIds: [12], publishTermIds: ['501'] }).selected, '11');
    assert.equal(productDialogCategories({ options, categoryIds: [12], publishTermIds: [999, 0] }).selected, '12', 'an unknown term changes nothing');
});

test('without a category on the page all are offered and none is chosen for the user', () => {
    assert.deepEqual(productDialogCategories({ options }), { options, fromPage: false, selected: '' });
    assert.equal(productDialogCategories({ options, draft: { category: '13' } }).selected, '13', 'kept when the dialog opens again');
    assert.equal(productDialogCategories({ options, categoryIds: [12], draft: { category: '13' } }).selected, '12', 'the page got its category meanwhile');
    assert.deepEqual(productDialogCategories({}), { options: [], fromPage: false, selected: '' });
});
