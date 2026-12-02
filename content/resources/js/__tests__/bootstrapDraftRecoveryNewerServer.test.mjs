// Local draft recovery vs newer AI/system body (Article 4239, 2026-12-01).
// Run from omnichannel-client: node --test ../omnichannel-addons/content/resources/js/__tests__/bootstrapDraftRecoveryNewerServer.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const here = dirname(fileURLToPath(import.meta.url));
const addonsRoot = resolve(here, '../../../..');
const clientRoot = resolve(addonsRoot, '../omnichannel-client');
const esbuild = createRequire(join(clientRoot, 'package.json'))('esbuild');

// Bundle the real module (resolving Vite aliases) so the test exercises production code.
async function loadStorage() {
    const out = mkdtempSync(join(tmpdir(), 'draft-recovery-'));
    const outfile = join(out, 'storage.mjs');
    await esbuild.build({
        entryPoints: [join(here, '../utils/articleEditorStorage.js')],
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
        },
    });
    const mod = await import(pathToFileURL(outfile).href);
    return { mod, cleanup: () => rmSync(out, { recursive: true, force: true }) };
}

const OLD_HTML = '<h2>1. Phân loại các kiểu tay áo</h2><p>Nội dung cũ từ run 921, người dùng chưa sửa gì thêm ở đây cả.</p>';
const NEW_HTML = '<h2>Tay áo cách điệu là gì</h2><p>Nội dung mới do External Agent ghi, dài và khác hoàn toàn bản cũ để kiểm thử.</p>';

function draft(mod, content, baseHtml, baseVersion, extra = {}) {
    return {
        content,
        content_hash: mod.hashContent(content),
        base_content_hash: baseHtml === null ? '' : mod.hashContent(baseHtml),
        base_document_version: baseVersion,
        dirty_fields: ['content'],
        synced: false,
        site_id: 7,
        ...extra,
    };
}

function server(mod, html, version, systemNewer = false) {
    const h = mod.hashContent(html);
    return { content: html, content_hash: h, expected_content_hash: h, document_version: version, site_id: 7, system_content_newer: systemNewer };
}

test('draft written against an older version never auto-restores over a newer AI/system body', async () => {
    const { mod, cleanup } = await loadStorage();
    try {
        const s = server(mod, NEW_HTML, 28, true);
        // Unchanged pre-write draft (the 4239 case) → ask the user, keep the draft.
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, OLD_HTML + '<p>x</p>', OLD_HTML, 27), s), 'block');
        // Draft the user edited on top of the old version → still ask, never silent restore / discard.
        const edited = OLD_HTML + '<p>Người dùng thêm một đoạn chưa lưu với nội dung đủ dài để tính.</p>';
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, OLD_HTML, 27), s), 'block');
        // Base version unknown but server reports newer system content → ask.
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, null, null), s), 'block');
    } finally {
        cleanup();
    }
});

test('legitimate recovery paths are unchanged', async () => {
    const { mod, cleanup } = await loadStorage();
    try {
        const edited = NEW_HTML + '<p>Đoạn người dùng vừa gõ nhưng autosave chưa kịp gửi lên server.</p>';
        // Same version as server: silent restore of unsaved WIP (F5 during editing).
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, NEW_HTML, 28), server(mod, NEW_HTML, 28, true)), 'restore_local');
        // Draft base equals current server content (version bumped by metadata only): silent restore.
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, NEW_HTML, 27), server(mod, NEW_HTML, 28)), 'restore_local');
        // Draft identical to server / already synced: use server.
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, NEW_HTML, OLD_HTML, 27), server(mod, NEW_HTML, 28, true)), 'use_server');
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, OLD_HTML, 27, { synced: true }), server(mod, NEW_HTML, 28, true)), 'use_server');
        // Unknown base, no system write signal: legacy silent restore kept.
        assert.equal(mod.classifyBootstrapDraftRecovery(draft(mod, edited, null, null), server(mod, NEW_HTML, 28, false)), 'restore_local');
    } finally {
        cleanup();
    }
});
