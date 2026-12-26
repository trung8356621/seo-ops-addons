// A title typed in the editor goes out with the save; an untouched one does not (2026-12-26).
// Run from client: node --test ../addons/content/resources/js/__tests__/articleTitleSave.test.mjs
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
const coordinator = ['@client-core/saveCoordinator.js'];

test('only a typed title is added to the coordinated save', async () => {
    let onInput = null;
    const title = { value: 'Tiêu đề cũ', matches: (s) => s.includes('articleTitle') };
    globalThis.window = globalThis;
    globalThis.document = {
        addEventListener: (type, fn) => { if (type === 'input') onInput = fn; },
        querySelector: (s) => (s.includes('articleTitle') ? title : null),
        querySelectorAll: () => [],
    };
    const dir = mkdtempSync(join(tmpdir(), 'title-save-'));
    try {
        await esbuild.build({
            entryPoints: [resolve(here, '../utils/articleEditorApi.js')],
            outfile: join(dir, 'api.mjs'),
            bundle: true,
            format: 'esm',
            platform: 'neutral',
            logLevel: 'silent',
            plugins: [{
                name: 'stubs',
                setup(b) {
                    b.onResolve({ filter: /./ }, (a) => (a.kind === 'entry-point' ? null : { path: a.path, namespace: 'stub' }));
                    b.onLoad({ filter: /./, namespace: 'stub' }, (a) => ({
                        loader: 'js',
                        contents: coordinator.includes(a.path)
                            ? "module.exports = { listSaveOwnerIds: () => ['content'], flushAllSaveOwners: async () => ({ payload: { html: '<p>x</p>' } }) };"
                            : 'module.exports = new Proxy({}, { get: () => () => ({}) });',
                    }));
                },
            }],
        });
        const api = await import(pathToFileURL(join(dir, 'api.mjs')).href);
        const save = () => api.buildCoordinatedArticleSavePayload({ articleId: 1, html: '<p>x</p>' }, null);

        assert.equal('article_meta' in await save(), false);

        title.value = ' Tiêu đề mới ';
        onInput({ target: title });
        const sent = await save();
        assert.deepEqual(sent.article_meta, { title: 'Tiêu đề mới' });
        assert.equal(sent.html, '<p>x</p>');

        title.value = '  ';
        assert.equal('article_meta' in await save(), false);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});
