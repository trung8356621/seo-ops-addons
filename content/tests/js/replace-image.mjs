// Replaces images in the real, built Article Editor in a headless browser (Edge or Chrome), against a small fake server.
// Run: node content/tests/js/replace-image.mjs [build dir]     Default build: client/public/build-editor (npm run build:editor).
// Needs desktop-agent/node_modules (playwright-core). Nothing leaves the machine: every request is answered here.
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
import path from 'node:path';
import fs from 'node:fs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../../..');
const { chromium } = createRequire(path.join(root, 'desktop-agent/package.json'))('playwright-core');
const buildDir = path.resolve(process.argv[2] || path.join(root, 'client/public/build-editor'));
const entry = JSON.parse(fs.readFileSync(path.join(buildDir, 'manifest.json'), 'utf8'))['addons/content/resources/js/article-editor.jsx'];
const ORIGIN = 'https://seo-ops.test';
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
const file = (name) => `/storage/uploads/seo_media/${name}`;

/** An article with a lost image in the introduction and one in the first section, as article 12189 had. */
function fakeServer() {
    const media = new Map([[1, { name: 'intro-old.jpg', lost: true }], [2, { name: 'body-old.jpg', lost: true }], [3, { name: 'good.jpg' }], [9, { name: 'library.jpg' }]]);
    const figure = (id) => `<figure class="wp-block-image aligncenter"><img src="${file(media.get(id).name)}" alt="Ảnh ${id}"></figure>`;
    const state = {
        media, saves: 0, version: 1, refuse: '',
        body: `<p>Đoạn mở đầu của bài.</p>\n${figure(1)}\n<h2>Phần một</h2>\n<p>Nội dung phần một.</p>\n${figure(2)}\n<h2>Phần hai</h2>\n<p>Nội dung phần hai.</p>\n${figure(3)}`,
    };
    state.images = () => [...state.body.matchAll(/<img\b[^>]*\bsrc="([^"]*)"/g)].map((m) => m[1].split('/').pop());
    state.snapshot = () => ({
        article_id: 5, snapshot_version: 1000 + state.version, generated_at: new Date().toISOString(), featured: null, gallery: [],
        content_images: { items: state.images().map((name, i) => {
            const [id, row] = [...media].find(([, m]) => m.name === name) ?? [0, { lost: true }];
            return { position: i, url: file(name), exists: !row.lost, state: row.lost ? 'missing' : 'ok', media_id: id, reason: row.lost ? 'file đã mất hoặc hỏng' : '' };
        }) },
    });
    state.add = (name) => {
        const id = Math.max(...media.keys()) + 1;
        media.set(id, { name });
        return { success: true, id, url: file(name), slug: name.replace(/\.\w+$/, ''), alt_text: name };
    };
    return state;
}

const page5 = (s) => `<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="csrf-token" content="t">
<link rel="stylesheet" href="/build-editor/${entry.css[0]}"></head><body>
<div id="article-editor-sidebar-navigation-root"></div><div id="seo-article-editor-root"></div>
<div id="seo-article-seo-assistant-root"></div><div id="seo-article-image-assistant-root"></div><div id="seo-article-featured-root"></div>
<div id="article-editor-media-picker-root"></div>
<script type="application/json" id="seo-article-core-bootstrap">${JSON.stringify({
    articleId: 5, siteId: 3, title: 'Bài thử', slug: 'bai-thu', postType: 'post', content: s.body, documentVersion: s.version, currentUserId: 1,
    contentLifecycle: { state: 'LOCAL_READY', source: 'local', editable: true, can_edit: true }, mediaSnapshot: s.snapshot(), endpoints: {}, settings: {}, focusKeyword: 'túi canvas',
}).replace(/</g, '\\u003c')}</script>
<script>window.__SEO_ARTICLE_ID__=5;window.__SEO_I18N_LOCALE__='vi';window.notes=[];addEventListener('seo-article-editor-notify',e=>notes.push(e.detail));</script>
<script type="module" src="/build-editor/${entry.file}"></script></body></html>`;

function answer(s, route) {
    const request = route.request();
    const url = new URL(request.url());
    const json = (data, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(data) });
    if (url.origin !== ORIGIN) return route.fulfill({ status: 404, body: '' });
    if (url.pathname === '/edit') return route.fulfill({ contentType: 'text/html', body: page5(s) });
    if (url.pathname.startsWith('/build-editor/')) return route.fulfill({ path: path.join(buildDir, url.pathname.slice(14)) });
    if (url.pathname.startsWith('/storage/')) {
        const row = [...s.media.values()].find((m) => url.pathname.endsWith(`/${m.name}`));
        return row && !row.lost ? route.fulfill({ contentType: 'image/png', body: PNG }) : route.fulfill({ status: 404, body: '' });
    }
    if (url.pathname.endsWith('/edit-lease')) return json({ success: true, session: { id: 'lease-1', lease_ttl_seconds: 240, expires_at: new Date(Date.now() + 240000).toISOString() }, article: { document_version: s.version } });
    if (url.pathname.includes('/edit-lease/')) return json({ success: true, session: { id: 'lease-1', expires_at: new Date(Date.now() + 240000).toISOString() } });
    if (url.pathname.endsWith('/document') || url.pathname.endsWith('/close')) {
        const data = request.postDataJSON();
        s.lastSave = data;
        const html = data.html ?? data.content ?? data.body;
        if (typeof html === 'string') s.body = html;
        s.saves += 1; s.version += 1;
        return json({ success: true, document_version: s.version, saved_at: new Date().toISOString(), released: url.pathname.endsWith('/close') });
    }
    if (url.pathname.endsWith('/media-snapshot')) return json({ success: true, snapshot: s.snapshot(), data: s.snapshot(), ...s.snapshot() });
    if (s.refuse && /media\/(import-url|upload)$/.test(url.pathname)) return json({ success: false, message: s.refuse }, 422);
    if (url.pathname.endsWith('/media/import-url')) return json(s.add('from-url.jpg'));
    if (url.pathname.endsWith('/media/upload')) return json(s.add('uploaded.png'));
    if (url.pathname.endsWith('/media-picker')) {
        const images = [...s.media].filter(([, m]) => !m.lost).map(([id, m]) => ({ id, seo_media_id: id, source: 'local', url: file(m.name), slug: m.name }));
        return json({ images: url.searchParams.get('tab') === 'local' ? images : [], page: 1, totalPages: 1 });
    }
    return json({ success: true, data: {} });
}

const browser = await chromium.launch({ channel: process.env.PARITY_BROWSER || 'msedge', headless: true });
const results = [];

async function scenario(name, run) {
    const s = fakeServer();
    const context = await browser.newContext({ viewport: { width: 1300, height: 950 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => { s.pageError = e; });
    await page.route('**/*', (route) => answer(s, route));
    const open = async () => {
        await page.goto(`${ORIGIN}/edit`);
        await page.waitForSelector('[data-seo-section-id="section-intro"]');
        await page.waitForTimeout(500);
        for (const section of await page.$$('[data-seo-section-id]')) {
            if (!(await section.$('[data-seo-block-id]'))) await (await section.$('button')).click();
        }
        await page.waitForSelector('[data-seo-section-id]:last-of-type .seo-block-image-preview-wrap');
    };
    const ui = {
        s, page, open,
        /** Images in the text as the editor shows them, empty image blocks as "(empty)". */
        shown: () => page.$$eval('[data-seo-block-id]', (slots) => slots
            .filter((x) => x.querySelector('.seo-block-image-preview-wrap, .seo-block-image-empty-preview, .block-image-active'))
            .map((x) => { const i = x.querySelector('img'); return !i ? '(empty)' : i.dataset.seoBroken ? `lost ${i.alt}` : i.getAttribute('src').split('/').pop(); })),
        count: () => page.$eval('#article-editor-sidebar-navigation-root', (nav) => {
            const chip = [...nav.querySelectorAll('button')].find((b) => /Images/.test(b.textContent));
            return (chip.getAttribute('title') || chip.getAttribute('aria-label') || '').match(/(\d+\/\d+|\d+) ảnh nội dung/)?.[1] ?? chip.outerHTML;
        }),
        replace: async (index) => {
            await (await page.$$('[data-seo-block-id] .seo-block-image-preview-wrap'))[index].click();
            await page.click('[title="Thay ảnh"]');
        },
        library: async () => { await page.click('.seo-image-block-picker__choice:has-text("Chọn media")'); await page.waitForSelector('.seo-shared-media-picker__footer'); },
        confirm: async () => { await page.click('.seo-shared-media-picker__actions .is-primary'); await page.waitForSelector('.seo-shared-media-picker__footer', { state: 'detached' }); await page.waitForTimeout(300); },
        save: async (action = 'save') => {
            const before = s.saves;
            await page.evaluate((a) => window.__seoExecuteHeavyArticleAction(a), action);
            assert.ok(s.saves > before, 'the article was saved');
            await page.waitForTimeout(400);
        },
        notes: () => page.evaluate(() => window.notes.map((n) => `${n.title}: ${n.body}`)),
    };
    try {
        await open();
        await run(ui);
        assert.equal(s.pageError, undefined);
        results.push(`ok   ${name}`);
    } catch (error) {
        results.push(`FAIL ${name}\n     ${String(error.message).split('\n').slice(0, 12).join('\n     ')}\n     notes: ${JSON.stringify(await ui.notes().catch(() => []))}`);
        if (process.env.SHOTS) await page.screenshot({ path: path.join(process.env.SHOTS, `fail-${results.length}.png`) });
    }
    await context.close();
}

const viaUrl = async (ui) => {
    await ui.library();
    await ui.page.click('.seo-shared-media-picker button:has-text("Từ URL")');
    await ui.page.fill('.seo-shared-media-picker input[type="url"]', 'https://nguon.test/khung.jpg');
    await ui.page.keyboard.press('Enter');
    await ui.page.waitForSelector('.seo-shared-media-picker__item.is-selected');
    await ui.confirm();
};
const viaLibrary = async (ui) => {
    await ui.library();
    await ui.page.click('.seo-shared-media-picker button:has-text("Nội bộ")');
    await ui.page.click('.seo-shared-media-picker__item:has(img[src$="library.jpg"])');
    await ui.confirm();
};
const viaUpload = async (ui) => {
    await ui.library();
    await ui.page.setInputFiles('.seo-shared-media-picker input[type="file"]', { name: 'anh.png', mimeType: 'image/png', buffer: PNG });
    await ui.page.waitForSelector('.seo-shared-media-picker__item.is-selected');
    await ui.confirm();
};

const FILES = ['intro-old.jpg', 'body-old.jpg', 'good.jpg'];
const OLD = ['lost Ảnh 1', 'lost Ảnh 2', 'good.jpg'];

for (const [way, pick, name] of [['a URL', viaUrl, 'from-url.jpg'], ['the library', viaLibrary, 'library.jpg'], ['an upload', viaUpload, 'uploaded.png']]) {
    for (const [place, index] of [['the introduction', 0], ['a section', 1]]) {
        await scenario(`an image in ${place} is replaced from ${way}, counted at once, and is there after save and reopen`, async (ui) => {
            assert.equal(await ui.count(), '1/3');
            await ui.replace(index);
            await pick(ui);
            const [expected, seen] = [[...FILES], [...OLD]];
            expected[index] = seen[index] = name;
            assert.deepEqual(await ui.shown(), seen);
            assert.equal(await ui.count(), '2/3');
            await ui.save();
            assert.deepEqual(ui.s.images(), expected);
            assert.equal(await ui.count(), '2/3');
            await ui.open();
            assert.deepEqual(await ui.shown(), seen);
            assert.equal(await ui.count(), '2/3');
        });
    }
}

await scenario('the old image stays when the replacement is not finished', async (ui) => {
    await ui.replace(0);
    assert.deepEqual(await ui.shown(), OLD);
    await ui.save();
    assert.deepEqual(ui.s.images(), FILES, 'a save in the middle keeps the image');
    if (!(await ui.page.$('.seo-image-block-picker'))) await ui.replace(0);
    if (process.env.SHOTS) await ui.page.screenshot({ path: path.join(process.env.SHOTS, 'replacing.png') });
    await ui.page.click('button:has-text("Giữ ảnh cũ")');
    assert.equal(await ui.page.$('.seo-image-block-picker'), null);
    await ui.page.click('[title="Thay ảnh"]');
    await ui.library();
    await ui.page.click('.seo-shared-media-picker__actions button:not(.is-primary)');
    assert.deepEqual(await ui.shown(), OLD);
    await ui.save();
    await ui.open();
    assert.deepEqual(await ui.shown(), OLD);
    assert.equal(await ui.count(), '1/3');
});

await scenario('the old image stays when the import fails', async (ui) => {
    ui.s.refuse = 'Không tải được ảnh';
    await ui.replace(0);
    await ui.library();
    await ui.page.click('.seo-shared-media-picker button:has-text("Từ URL")');
    await ui.page.fill('.seo-shared-media-picker input[type="url"]', 'https://nguon.test/hong.jpg');
    await ui.page.keyboard.press('Enter');
    await ui.page.waitForFunction(() => window.notes.length > 0);
    await ui.page.click('.seo-shared-media-picker__actions button:not(.is-primary)');
    assert.deepEqual(await ui.shown(), OLD);
    await ui.save();
    await ui.open();
    assert.deepEqual(await ui.shown(), OLD);
});

await scenario('an address typed in the block itself replaces the image, also with Save and close', async (ui) => {
    await ui.replace(0);
    await ui.page.click('.seo-image-block-picker__choice >> nth=2');
    await ui.page.fill('.seo-image-block-picker__input', 'https://nguon.test/khung.jpg');
    await ui.page.keyboard.press('Enter');
    await ui.page.waitForSelector('[data-seo-block-id] img[src$="from-url.jpg"]');
    assert.equal(await ui.count(), '2/3');
    await ui.save('save-close');
    assert.deepEqual(ui.s.images(), ['from-url.jpg', 'body-old.jpg', 'good.jpg']);
    await ui.open();
    assert.deepEqual(await ui.shown(), ['from-url.jpg', 'lost Ảnh 2', 'good.jpg']);
    assert.equal(await ui.count(), '2/3');
});

await scenario('the introduction still takes no new image, and a block that is gone is reported', async (ui) => {
    const text = await ui.page.$eval('[data-seo-section-id="section-intro"] [data-seo-block-id]', (x) => x.dataset.seoBlockId);
    for (const blockId of [text, 'gone']) {
        await ui.page.evaluate((detail) => window.dispatchEvent(new CustomEvent('editor-block-image-selected', { detail })), { blockId, url: file('library.jpg'), seoMediaId: 9 });
    }
    assert.deepEqual(await ui.shown(), OLD);
    const notes = await ui.notes();
    assert.match(notes[0], /không được thêm ảnh/);
    assert.match(notes[1], /không còn trong bài/);
});

await browser.close();
console.log(results.join('\n'));
const failed = results.filter((r) => r.startsWith('FAIL')).length;
console.log(`${results.length - failed}/${results.length} pass (${entry.file})`);
process.exitCode = failed ? 1 : 0;
