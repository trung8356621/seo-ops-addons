// Scores tests/Fixtures/seo_score_parity_cases.json with the real editor code in a headless browser (Edge or Chrome).
// Run: node seo/tests/js/score-parity.mjs     Needs client/node_modules (esbuild) and desktop-agent/node_modules (playwright-core).
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import fs from 'node:fs';

const addons = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const root = path.dirname(addons);
const { build } = createRequire(path.join(root, 'client/package.json'))('esbuild');
const { chromium } = createRequire(path.join(root, 'desktop-agent/package.json'))('playwright-core');
const fixture = JSON.parse(fs.readFileSync(path.join(addons, 'seo/tests/Fixtures/seo_score_parity_cases.json'), 'utf8'));

const bundle = await build({
    stdin: { contents: "import { computeSeoAnalysis } from '@seo-addon/utils/seoAnalyzer.js'; window.score = computeSeoAnalysis;", resolveDir: addons },
    alias: { '@seo-addon': path.join(addons, 'seo/resources/js'), '@content-addon': path.join(addons, 'content/resources/js') },
    nodePaths: [path.join(root, 'client/node_modules')],
    bundle: true, write: false, format: 'iife', define: { 'import.meta.env': '{}' }, loader: { '.js': 'jsx' }, logLevel: 'error',
});
const browser = await chromium.launch({ channel: process.env.PARITY_BROWSER || 'msedge', headless: true });
let failed = 0;
try {
    const page = await browser.newPage();
    await page.addScriptTag({ content: bundle.outputFiles[0].text });
    for (const row of fixture.cases) {
        const c = { ...fixture.base, ...row };
        const got = await page.evaluate(({ c, rules }) => {
            window.__SEO_SCORING_RULES__ = rules;
            const r = window.score({
                html: c.html, focusKeyword: c.keyword, seoTitle: c.title, metaDescription: c.meta, slug: c.slug, faqs: c.faqs, siteDomain: c.domain,
                seoScoringRules: rules, articleLengthSettings: { article_length_default: c.length },
            });
            return { score: r.score, violations: r.violations.map((v) => (v === 'faq_schema_missing' ? 'faq_missing' : v)).sort(), words: r.metrics.content_length.current_word_count };
        }, { c, rules: fixture.rules });
        const want = { score: c.expected_score, violations: c.expected_violations, words: c.expected_words };
        const ok = JSON.stringify(got) === JSON.stringify(want);
        if (!ok) failed += 1;
        console.log(ok ? 'ok    ' : 'FAILED', c.name, ok ? '' : `\n   editor ${JSON.stringify(got)}\n   PHP    ${JSON.stringify(want)}`);
    }
} finally { await browser.close(); }
console.log(`${fixture.cases.length - failed}/${fixture.cases.length} equal`);
process.exit(failed ? 1 : 0);
