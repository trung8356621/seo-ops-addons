import test from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

// The counter and the widget health import other addons by alias, so the real code is bundled the way the editor is.
const addons = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../../..');
const client = path.join(path.dirname(addons), 'client');
const { build } = createRequire(path.join(client, 'package.json'))('esbuild');
globalThis.window ??= Object.assign(new EventTarget(), { location: { origin: 'https://seo-ops.test' }, localStorage: { removeItem() {} } });
const js = (addon) => path.join(addons, addon, 'resources/js');
const bundle = await build({
    stdin: {
        contents: `
            export { applyMediaSnapshot } from '@content-addon/utils/articleEditorMediaSnapshot.js';
            export { bodyImageLabel, describeBodyImage } from '@content-addon/utils/articleBodyImages.js';
            export { createCurrentDraftAnalysisSnapshot } from '@content-addon/utils/currentDraftAnalysisSnapshot.js';
            export { collectContentImagesFromArticle } from '@media-addon/utils/contentImageCounter.js';
            export { buildImagesWidgetHealth } from '@ai-prompt-addon/utils/assistantWidgetHealth.js';`,
        resolveDir: addons,
    },
    alias: { '@content-addon': js('content'), '@media-addon': js('media'), '@seo-addon': js('seo'), '@ai-prompt-addon': js('ai-prompt'), '@wordpress-addon': js('wordpress') },
    nodePaths: [path.join(client, 'node_modules')],
    bundle: true, write: false, format: 'esm', define: { 'import.meta.env': '{}' }, loader: { '.js': 'jsx' }, logLevel: 'error',
});
const editor = await import(`data:text/javascript;base64,${Buffer.from(bundle.outputFiles[0].text).toString('base64')}`);

const src = (n) => `/storage/uploads/seo_media/anh-${n}.png`;
const LOST = [2, 4, 5, 6, 8, 10];
const snapshot = (lost) => ({
    snapshot_version: 1,
    content_images: { items: Array.from({ length: 10 }, (_, i) => i + 1).map((n) => ({ url: src(n), exists: !lost.includes(n), state: lost.includes(n) ? 'missing' : 'ok', media_id: 1550 + n, reason: lost.includes(n) ? 'file đã mất hoặc hỏng' : '' })) },
});
const block = (n, address = src(n)) => ({ id: `b${n}`, type: 'image', image: { src: address, alt: 'Ảnh' } });
const blocks = Array.from({ length: 10 }, (_, i) => block(i + 1));
const doc = (list) => ({ type: 'doc', content: list.map((b) => ({ type: 'articleImage', attrs: { src: b.image.src, alt: b.image.alt } })) });

test('the Image Assistant and the SEO score count the same four images of article 12189', () => {
    editor.applyMediaSnapshot(12189, snapshot(LOST), { force: true });
    const images = editor.collectContentImagesFromArticle(blocks, 12189);

    assert.equal(images.valid_content_image_count, 4);
    assert.deepEqual(images.problems.map((p) => p.number), LOST);
    assert.equal(images.rows.length, 10, 'lost images stay in the list, so they can be replaced');
    assert.equal(editor.createCurrentDraftAnalysisSnapshot({ document: doc(blocks), articleId: 12189 }).imageCount, 4);

    const health = editor.buildImagesWidgetHealth({ rows: images.rows, bodyImages: images, keyword: 'túi', imageRatioMetrics: { recommended_image_count: 3, valid_image_count: 4, current_image_count: 4, missing_image_count: 0 } });
    assert.equal(health.status, 'error');
    assert.equal(health.valid_body_image_count, 4);
    assert.equal(health.body_image_count, 10);
    const reason = health.reasons.find((r) => r.code === 'image_file_missing');
    assert.match(reason.message, /^6 ảnh thân lỗi, cần thay: Ảnh 2 \(#1552\), Ảnh 4 \(#1554\)/);
});

test('a replaced image counts at once, and an undone replacement does not', () => {
    editor.applyMediaSnapshot(12189, snapshot(LOST), { force: true });
    const replaced = blocks.map((b, i) => (i === 1 ? block(2, '/storage/uploads/seo_media/moi.png') : b));

    assert.equal(editor.collectContentImagesFromArticle(replaced, 12189).valid_content_image_count, 5);
    assert.equal(editor.collectContentImagesFromArticle(blocks, 12189).valid_content_image_count, 4);
    // The file is back on the server: the next snapshot says so.
    editor.applyMediaSnapshot(12189, snapshot([4]), { force: true });
    assert.equal(editor.collectContentImagesFromArticle(blocks, 12189).valid_content_image_count, 9);
});

test('an image that WordPress has stays valid and is only noted', () => {
    editor.applyMediaSnapshot(7, { snapshot_version: 1, content_images: { items: [{ url: src(1), exists: true, state: 'on_wordpress', media_id: 9, wp_attachment_id: 77, reason: 'đã có trên WordPress' }] } }, { force: true });
    const images = editor.collectContentImagesFromArticle([block(1, `https://seo-ops.test${src(1)}?seo_reload=3`)], 7);

    assert.equal(images.valid_content_image_count, 1);
    assert.equal(images.problems.length, 0);
    assert.equal(images.notes[0].wpAttachmentId, 77);
});

test('placeholders never count, an image that is still being made is no error', () => {
    const busy = { id: 'x', type: 'image', image: { src: '/images/placeholder-loading.svg', isProcessing: true } };
    const text = { id: 't', type: 'content', content: '<p><img src="data:image/svg+xml,x" alt=""><img src="https://web.test/a.jpg" alt="a"></p>' };
    const images = editor.collectContentImagesFromArticle([busy, text], 7);

    assert.equal(images.valid_content_image_count, 1);
    assert.deepEqual(images.problems.map((p) => [p.number, p.state]), [[2, 'placeholder']]);
    assert.equal(editor.bodyImageLabel(images.problems[0]), 'Ảnh 2');
});
