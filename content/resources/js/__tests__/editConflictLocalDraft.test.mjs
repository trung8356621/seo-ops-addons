// Edit Article conflict: local draft vs base revision vs current server (Article #14318, 2026-12-02).
// Run from omnichannel-client: node --test ../addons/content/resources/js/__tests__/editConflictLocalDraft.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const here = dirname(fileURLToPath(import.meta.url));
const addonsRoot = resolve(here, '../../../..');
const clientRoot = resolve(addonsRoot, '../client');
const esbuild = createRequire(join(clientRoot, 'package.json'))('esbuild');

function installBrowserGlobals() {
    const store = new Map();
    globalThis.window = globalThis;
    globalThis.localStorage = {
        get length() { return store.size; },
        key: (i) => [...store.keys()][i] ?? null,
        getItem: (k) => (store.has(k) ? store.get(k) : null),
        setItem: (k, v) => { store.set(k, String(v)); },
        removeItem: (k) => { store.delete(k); },
        clear: () => store.clear(),
    };
    // Pass-through DOMParser (no DOM in node): draft HTML is stored as given.
    globalThis.DOMParser = class {
        parseFromString(html) {
            return {
                body: {
                    childNodes: [{ nodeType: 3, textContent: html }],
                    children: [],
                    innerHTML: html,
                    querySelectorAll: () => [],
                },
            };
        }
    };
    window.__SEO_EDITOR_CURRENT_USER_ID__ = 5;
    window.__SEO_EDITOR_EXITING__ = false;
    return store;
}

async function bundle(entry) {
    const out = mkdtempSync(join(tmpdir(), 'edit-conflict-'));
    const outfile = join(out, 'mod.mjs');
    await esbuild.build({
        entryPoints: [join(here, entry)],
        bundle: true,
        format: 'esm',
        platform: 'neutral',
        outfile,
        logLevel: 'silent',
        alias: {
            '@media-addon': join(addonsRoot, 'media/resources/js'),
            '@seo-addon': join(addonsRoot, 'seo/resources/js'),
            '@content-addon': join(addonsRoot, 'content/resources/js'),
            '@wordpress-addon': join(addonsRoot, 'wordpress/resources/js'),
            '@client-core': join(clientRoot, 'resources/js/client-core'),
        },
    });
    const mod = await import(pathToFileURL(outfile).href);
    return { mod, cleanup: () => rmSync(out, { recursive: true, force: true }) };
}

const BASE_HTML = '<h2>Balo laptop chống sốc</h2><p>Đoạn mở đầu đủ dài để kiểm thử đồng bộ giữa hai thiết bị khác nhau.</p>';
const SERVER_A_HTML = '<h2>Balo laptop chống sốc</h2><p>Đoạn mở đầu đủ dài để kiểm thử đồng bộ giữa hai thiết bị khác nhau.</p><p>Dot vừa thêm đoạn mới trên máy riêng và đã lưu lên server.</p>';

function server(mod, html, version) {
    const h = mod.hashContent(html);
    return { content: html, content_hash: h, expected_content_hash: h, document_version: version, site_id: 3 };
}

function draft(mod, content, base, extra = {}) {
    return {
        content,
        content_hash: mod.hashContent(content),
        // Server (PHP) hash of a differently serialized body: hash proof alone cannot match.
        base_content_hash: 'php-hash-of-server-body-v10',
        base_document_version: 10,
        base_content: base,
        dirty_fields: ['content'],
        synced: false,
        site_id: 3,
        ...extra,
    };
}

test('only server changed (local draft == its base) → take server, no conflict', async () => {
    installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        // beforeunload flush of a clean editor marks the draft dirty — content still equals base.
        const d = draft(mod, BASE_HTML, BASE_HTML);
        assert.equal(mod.draftHasLocalChanges(d), false);
        assert.equal(mod.classifyBootstrapDraftRecovery(d, server(mod, SERVER_A_HTML, 11)), 'use_server');

        // Editor re-serialization noise (attribute order / whitespace) is not a real change.
        const noisy = '<h2 >Balo laptop chống sốc</h2>\n  <p>Đoạn mở đầu đủ dài để kiểm thử đồng bộ giữa hai thiết bị khác nhau.</p>';
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, noisy, BASE_HTML), server(mod, SERVER_A_HTML, 11)), 'use_server');
    } finally {
        cleanup();
    }
});

test('real unsaved local change + newer server → conflict (block), draft kept', async () => {
    installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        const edited = `${BASE_HTML}<p>User sửa trên máy B nhưng chưa lưu được lên server.</p>`;
        const d = draft(mod, edited, BASE_HTML);
        assert.equal(mod.draftHasLocalChanges(d), true);
        assert.equal(mod.classifyBootstrapDraftRecovery(d, server(mod, SERVER_A_HTML, 11)), 'block');

        // Formatting-only and link-target edits are real changes.
        const bold = BASE_HTML.replace('Đoạn mở đầu', '<strong>Đoạn mở đầu</strong>');
        assert.equal(mod.draftHasLocalChanges(draft(mod, bold, BASE_HTML)), true);
        const linkA = '<p><a href="https://a.test/x">balo</a> đủ dài để kiểm thử đồng bộ giữa hai thiết bị.</p>';
        const linkB = linkA.replace('/x', '/y');
        assert.equal(mod.draftHasLocalChanges(draft(mod, linkB, linkA)), true);

        // No base snapshot (legacy draft) → unknown → existing Case E still asks.
        const legacy = draft(mod, edited, null, { base_content: undefined });
        assert.equal(mod.draftHasLocalChanges(legacy), null);
        assert.equal(mod.classifyBootstrapDraftRecovery(legacy, server(mod, SERVER_A_HTML, 11)), 'block');
    } finally {
        cleanup();
    }
});

test('same version silent restore of unsaved WIP is unchanged', async () => {
    installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        const edited = `${BASE_HTML}<p>Đoạn đang gõ dở, autosave chưa kịp gửi.</p>`;
        const s = server(mod, BASE_HTML, 10);
        const d = draft(mod, edited, BASE_HTML, { base_content_hash: s.content_hash });
        assert.equal(mod.classifyBootstrapDraftRecovery(d, s), 'restore_local');
    } finally {
        cleanup();
    }
});

test('saveDraft keeps base snapshot only while the base token is unchanged', async () => {
    installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        const opts = { siteId: 3 };
        mod.writeSyncedLocalSnapshot(14318, 'conn', { content: BASE_HTML, site_id: 3, base_content_hash: 'h10' });
        let d = mod.loadDraft(14318, 'conn', opts);
        assert.equal(d.base_content, BASE_HTML);
        assert.equal(d.synced, true);

        // Dirty flush with same base → base snapshot retained.
        mod.saveDraft(14318, 'conn', { content: `${BASE_HTML}<p>x</p>`, site_id: 3, base_content_hash: 'h10', dirty_fields: ['content'], synced: false });
        d = mod.loadDraft(14318, 'conn', opts);
        assert.equal(d.base_content, BASE_HTML);

        // Base token moved without a synced snapshot → snapshot dropped (never compare against wrong base).
        mod.saveDraft(14318, 'conn', { content: `${BASE_HTML}<p>y</p>`, site_id: 3, base_content_hash: 'h11', dirty_fields: ['content'], synced: false });
        d = mod.loadDraft(14318, 'conn', opts);
        assert.equal(d.base_content, null);
    } finally {
        cleanup();
    }
});

test('conflict hand-off copies the draft and never removes it', async () => {
    const store = installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        const edited = `${BASE_HTML}<p>Bản local cần giữ.</p>`;
        mod.saveDraft(14318, 'conn', {
            content: edited, site_id: 3, title: 'Tiêu đề local', base_content_hash: 'h10',
            base_document_version: 10, dirty_fields: ['content'], synced: false,
        });
        const before = mod.loadDraft(14318, 'conn', { siteId: 3 });
        const snap = mod.writeConflictSnapshot(14318, 'conn', { siteId: 3, serverDocumentVersion: 11, reason: 'bootstrap_divergent_draft' });
        assert.ok(snap);
        assert.equal(snap.content, before.content);
        assert.equal(snap.title, 'Tiêu đề local');
        assert.equal(snap.base_document_version, 10);
        assert.equal(snap.user_id, 5);
        assert.ok(snap.draft_keys.some((k) => store.has(k)), 'snapshot lists the real draft key');
        // Draft still present (reload / exit before choosing must not lose it).
        assert.equal(mod.loadDraft(14318, 'conn', { siteId: 3 }).content, edited);
        assert.equal(mod.loadConflictSnapshot(14318).content, edited);

        // No draft → no hand-off.
        assert.equal(mod.writeConflictSnapshot(999, 'conn', { siteId: 3 }), null);
    } finally {
        cleanup();
    }
});

test('ack-only conflict receives the server body instead of adopting the version under a stale body', async () => {
    installBrowserGlobals();
    window.setTimeout = (fn) => { fn(); return 0; };
    let reloaded = 0;
    window.location = { reload: () => { reloaded += 1; } };
    window.dispatchEvent = () => true;
    globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
    const storage = await bundle('../utils/articleEditorStorage.js');
    const { mod, cleanup } = await bundle('../utils/editorDocumentConflictRecovery.js');
    try {
        mod.resetDocumentConflictRecoveryForTests();
        delete window.__SEO_EDITOR_DOCUMENT_VERSION__;
        const localHtml = '<p>Bản trên máy B, không sửa gì.</p>';
        window.__SEO_EDITOR_CONFLICT__ = { expected_content_hash: storage.mod.hashContent(localHtml) };
        const outcome = await mod.recoverFromDocumentVersionConflict({
            error: { conflict: true, data: { actual_document_version: 12, actual_content_hash: 'server-new-hash' } },
            getExportHtml: () => localHtml,
            setSaveStatus: () => {},
        });
        assert.equal(outcome.recovered, true);
        assert.equal(outcome.reason, 'server_advanced_clean_local');
        assert.equal(reloaded, 1, 'clean tab reloads to receive the newer server body');
        assert.equal(window.__SEO_EDITOR_DOCUMENT_VERSION__, undefined, 'version 12 not adopted under the old body');
        assert.equal(window.__SEO_EDITOR_CONFLICT__.expected_content_hash, storage.mod.hashContent(localHtml));
    } finally {
        cleanup();
        storage.cleanup();
    }
});

test('a manual save marks the draft of the article\'s site as saved, also when the caller has no site', async () => {
    const store = installBrowserGlobals();
    globalThis.document = { querySelector: () => null, getElementById: () => null, addEventListener() {} };
    globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
    globalThis.dispatchEvent = () => true;
    window.__SEO_ARTICLE_SITE_ID__ = 3;
    const { mod, cleanup } = await bundle('../utils/articleEditorApi.js');
    const { mod: storage, cleanup: cleanup2 } = await bundle('../utils/articleEditorStorage.js');
    try {
        const edited = `${BASE_HTML}<p>Câu vừa gõ rồi bấm Lưu.</p>`;
        for (const siteId of [0, NaN, undefined, 3]) {
            store.clear();
            storage.saveDraft(77, 'conn', { content: edited, site_id: 3, base_content: BASE_HTML, base_content_hash: 'h10', base_document_version: 10, dirty_fields: ['content'], synced: false });
            window.__seoExportEditorHtml = () => edited;
            mod.finishArticleSaveFromApi({ document_version: 11, content_hash: 'h11' }, { articleId: 77, connectionHash: 'conn', siteId, savedHtml: edited, keepOverlay: true });
            const kept = storage.loadDraft(77, 'conn', { siteId: 3 });
            assert.equal(kept.synced, true, `site ${siteId}`);
            assert.deepEqual([...store.keys()].filter((k) => k.includes(':0:')), [], 'nothing is written under site 0');
            assert.equal(storage.classifyBootstrapDraftRecovery(kept, server(storage, `${edited}<p>Máy khác lưu thêm.</p>`, 12)), 'use_server');
        }
    } finally {
        delete window.__SEO_ARTICLE_SITE_ID__;
        delete window.__seoExportEditorHtml;
        cleanup();
        cleanup2();
    }
});

test('a dirty draft left by the old save is recognised as saved; one with newer edits still asks', async () => {
    const store = installBrowserGlobals();
    const { mod, cleanup } = await bundle('../utils/articleEditorStorage.js');
    try {
        const saved = `${BASE_HTML}<p>Đã lưu lên server.</p>`;
        const newer = server(mod, `${saved}<p>Máy khác lưu thêm.</p>`, 12);
        const dirty = (content) => {
            store.clear();
            mod.writeSyncedLocalSnapshot(77, 'conn', { content: saved, site_id: 0, base_content_hash: 'h11' });
            mod.saveDraft(77, 'conn', { content, site_id: 3, base_content: BASE_HTML, base_content_hash: 'h11', base_document_version: 11, dirty_fields: ['content'], synced: false });
            return mod.classifyBootstrapDraftRecovery(mod.loadDraft(77, 'conn', { siteId: 3 }), newer);
        };
        assert.equal(dirty(saved), 'use_server');
        assert.equal(dirty(`${saved}<p>Gõ tiếp, chưa lưu.</p>`), 'block');
        assert.equal(dirty(saved.replace('Đã lưu', '<strong>Đã lưu</strong>')), 'block');
    } finally {
        cleanup();
    }
});

// Two tabs of one browser share one draft slot (article 12441 on production, 2026-12-26).
test('the unsaved text of a blocked tab reaches the compare page also when another tab saved meanwhile', async () => {
    const store = installBrowserGlobals();
    globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
    globalThis.dispatchEvent = () => true;
    let opened = '';
    globalThis.location = { assign: (url) => { opened = url; }, reload() {} };
    window.__SEO_ARTICLE_ID__ = 77;
    window.__SEO_ARTICLE_SITE_ID__ = 3;
    window.__SEO_EDITOR_CONNECTION_HASH__ = 'conn';
    window.__SEO_EDITOR_REVISIONS_COMPARE_URL__ = '/revisions';
    const { mod: tabX, cleanup } = await bundle('../utils/editorDocumentConflictRecovery.js');
    const { mod: tabY, cleanup: cleanup2 } = await bundle('../utils/articleEditorStorage.js');
    try {
        const unsaved = `${BASE_HTML}<p>Chữ chưa lưu của tab X.</p>`;
        tabY.saveDraft(77, 'conn', { content: unsaved, site_id: 3, base_content: BASE_HTML, base_content_hash: 'h10', base_document_version: 10, dirty_fields: ['content'], synced: false });
        tabX.enterDocumentConflictBlocked({ reason: 'server_advanced_local_dirty', server_document_version: 11 });
        tabY.writeSyncedLocalSnapshot(77, 'conn', { content: `${BASE_HTML}<p>Tab Y tự lưu.</p>`, site_id: 3, base_content_hash: 'h12' });
        assert.equal(await tabX.openConflictCompare(), true);
        const handed = JSON.parse(store.get('seo-article-conflict:77'));
        assert.match(handed.content, /tab X/);
        assert.doesNotMatch(handed.content, /Tab Y/);
        assert.equal(handed.base_document_version, 10);
        assert.match(opened, /conflict=1/);
    } finally {
        for (const k of ['__SEO_ARTICLE_ID__', '__SEO_ARTICLE_SITE_ID__', '__SEO_EDITOR_CONNECTION_HASH__', '__SEO_EDITOR_REVISIONS_COMPARE_URL__']) delete window[k];
        window.__SEO_EDITOR_EXITING__ = false;
        cleanup();
        cleanup2();
    }
});

test('an untouched tab is not taken for unsaved work after another tab replaced the stored base', async () => {
    const store = installBrowserGlobals();
    const { mod: tabX, cleanup } = await bundle('../utils/articleEditorStorage.js');
    const { mod: tabY, cleanup: cleanup2 } = await bundle('../utils/articleEditorStorage.js');
    try {
        const newer = `${BASE_HTML}<p>Tab Y tự lưu.</p>`;
        const flush = (content) => {
            store.clear();
            tabX.writeSyncedLocalSnapshot(77, 'conn', { content: BASE_HTML, site_id: 3, base_content_hash: 'h10' });
            tabY.writeSyncedLocalSnapshot(77, 'conn', { content: newer, site_id: 3, base_content_hash: 'h11' });
            tabX.saveDraft(77, 'conn', { content, site_id: 3, base_content_hash: 'h10', base_document_version: 10, dirty_fields: ['content'], synced: false });
            return tabY.classifyBootstrapDraftRecovery(tabY.loadDraft(77, 'conn', { siteId: 3 }), server(tabY, newer, 11));
        };
        assert.equal(flush(BASE_HTML), 'use_server');
        assert.equal(flush(`${BASE_HTML}<p>Gõ thật, chưa lưu.</p>`), 'block');
    } finally {
        cleanup();
        cleanup2();
    }
});
