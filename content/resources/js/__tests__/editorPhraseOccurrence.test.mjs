/**
 * Task 2B — one occurrence rule for Internal Link highlight + insert.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    phraseOccurrenceKey,
    phraseOccurrencesInBlocks,
    phraseOccurrencesInHtml,
} from '../utils/editorPhraseOccurrence.js';
import { findSuggestionPhraseOccurrences } from '../utils/suggestedInternalLinkInsertMatch.js';

describe('editorPhraseOccurrence', () => {
    it('B: token boundary — "vali" never matches inside "valise"', () => {
        const html = '<p>Chiếc valise này khác vali kéo. Vali nhựa bền.</p>';
        const found = phraseOccurrencesInHtml(html, 'vali');
        assert.equal(found.eligible.length, 2);
        assert.deepEqual(found.eligible.map((o) => o.matchedText), ['vali', 'Vali']);
        assert.equal(found.eligible[0].index, 0);
        // The insert matcher uses the same index (no substring hit inside "valise").
        const hits = findSuggestionPhraseOccurrences([{ id: 'b1', content: html }], 'vali');
        assert.deepEqual(hits.map((h) => [h.matchIndex, h.matchedText]), [[0, 'vali'], [1, 'Vali']]);
    });

    it('A: linked occurrences are counted but never indexed (highlight index == insert index)', () => {
        const html = '<p><a href="https://s.test/a">balo chống gù</a> và balo chống gù cho bé, balo chống gù đẹp</p>';
        const found = phraseOccurrencesInHtml(html, 'balo chống gù');
        assert.equal(found.linked, 1);
        assert.equal(found.eligible.length, 2);
        assert.deepEqual(found.eligible.map((o) => o.index), [0, 1]);
    });

    it('Vietnamese diacritics are significant; case and NFD are not', () => {
        const nfd = 'Túi Vải bố canvas'.normalize('NFD');
        const html = `<p>${nfd} và túi vai bố.</p>`;
        assert.equal(phraseOccurrencesInHtml(html, 'túi vải bố').eligible.length, 1);
        assert.equal(phraseOccurrencesInHtml(html, 'túi vai bố').eligible.length, 1);
        assert.equal(phraseOccurrenceKey('  TÚI   Vải Bố '), 'túi vải bố');
        assert.notEqual(phraseOccurrenceKey('vải'), phraseOccurrenceKey('vai'));
    });

    it('headings are never insert targets; block boundaries are never crossed', () => {
        const html = '<h2>Balo laptop</h2><p>Sản xuất balo</p><p>laptop bền. Balo laptop đẹp.</p>'
            + '<ul><li>balo</li><li>laptop</li></ul>';
        const found = phraseOccurrencesInHtml(html, 'balo laptop');
        assert.equal(found.heading, 1);
        assert.equal(found.eligible.length, 1);
        assert.equal(found.eligible[0].matchedText, 'Balo laptop');
    });

    it('links split runs: a phrase never spans a link boundary', () => {
        const html = '<p>Chọn <a href="/x">balo</a> laptop tốt</p>';
        assert.equal(phraseOccurrencesInHtml(html, 'balo laptop').eligible.length, 0);
        assert.equal(phraseOccurrencesInHtml(html, 'balo laptop').linked, 0);
    });

    it('apostrophes, hyphens and punctuation follow the editor matcher', () => {
        const html = "<p>Balo laptop, balo-laptop; BALO LAPTOP! Balo laptop's</p><p>balo laptopx</p>";
        assert.equal(phraseOccurrencesInHtml(html, 'balo laptop').eligible.length, 3);
    });

    it('non-overlapping like SemanticTagText::countIn', () => {
        assert.equal(phraseOccurrencesInHtml('<p>a a a a</p>', 'a a').eligible.length, 2);
    });

    it('captions, images and scripts are skipped; entities decoded', () => {
        const html = '<figure><img src="x.jpg"><figcaption>balo laptop mẫu</figcaption></figure>'
            + '<p class="wp-caption-text">balo laptop caption</p>'
            + '<p>Balo&nbsp;laptop &amp; phụ kiện</p>';
        const found = phraseOccurrencesInHtml(html, 'balo laptop');
        assert.equal(found.eligible.length, 1);
        assert.match(found.eligible[0].context, /phụ kiện/);
    });

    it('per-block index and totals across blocks', () => {
        const blocks = [
            { id: 'a', content: '<p>túi vải không dệt giá rẻ</p>' },
            { id: 'img', type: 'image', content: '<p>túi vải không dệt</p>' },
            { id: 'b', content: '<p>Túi vải không dệt in logo, <a href="/t">túi vải không dệt</a>, túi vải không dệt</p>' },
        ];
        const out = phraseOccurrencesInBlocks(blocks, 'túi vải không dệt');
        assert.equal(out.unlinked, 3);
        assert.equal(out.linked, 1);
        assert.deepEqual(out.occurrences.map((o) => [o.blockId, o.index]), [['a', 0], ['b', 0], ['b', 1]]);
    });
});
