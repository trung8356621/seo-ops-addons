import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    countGluedInlineMarkBoundaries,
    repairGluedInlineMarkBoundaryWhitespace,
    repairGluedInlineMarkBoundaryWhitespaceWithReport,
} from '../utils/inlineWhitespaceGuard.js';

const A = ' target="_blank" rel="noopener noreferrer"';

describe('inline whitespace guard (load-time compatibility repair)', () => {
    it('repairs word glued to strong / em / a open and close tags (vi + en)', () => {
        assert.equal(
            repairGluedInlineMarkBoundaryWhitespace(`<p>Một chiếc<strong>túi tote</strong>chất lượng, xem<a href="/x"${A}>bảng giá</a>ngay.</p>`),
            `<p>Một chiếc <strong>túi tote</strong> chất lượng, xem <a href="/x"${A}>bảng giá</a> ngay.</p>`,
        );
        assert.equal(
            repairGluedInlineMarkBoundaryWhitespace('<p>Pick a<em>canvas</em>bag.</p>'),
            '<p>Pick a <em>canvas</em> bag.</p>',
        );
    });

    it('repairs word glued across adjacent marks (Vải</strong><strong><em>canvas)', () => {
        const html = '<li><p><strong>Vải</strong><strong><em>canvas</em></strong><strong>(vải bố):</strong>Đây là</p></li>'
            + '<p><em>liên hệ một</em><em><strong>xưởng may</strong></em>uy tín</p>';
        assert.equal(countGluedInlineMarkBoundaries(html), 4); // 2 adjacent-mark + 2 after close tag
        assert.equal(
            repairGluedInlineMarkBoundaryWhitespace(html),
            '<li><p><strong>Vải</strong> <strong><em>canvas</em></strong><strong>(vải bố):</strong> Đây là</p></li>'
            + '<p><em>liên hệ một</em> <em><strong>xưởng may</strong></em> uy tín</p>',
        );
    });

    it('leaves valid spacing, punctuation and structure untouched', () => {
        const clean = `<p>Vải <strong>bền</strong>, <em>nhẹ</em>. Xem <a href="/x"${A}>giá</a>!</p><p>Dòng 1<br>Dòng 2</p>`
            + '<table><tr><td><p><strong>Vải</strong> <em>canvas</em></p></td></tr></table>';
        const report = repairGluedInlineMarkBoundaryWhitespaceWithReport(clean);
        assert.equal(report.repaired, false);
        assert.equal(report.html, clean);
        assert.equal(countGluedInlineMarkBoundaries('<p>canvas</em></strong><strong>(vải bố)</strong></p>'), 0);
    });

    it('is idempotent: repaired html is not repaired again', () => {
        const once = repairGluedInlineMarkBoundaryWhitespace('<p>A<strong>B</strong><em>C</em>D</p>');
        assert.equal(once, '<p>A <strong>B</strong> <em>C</em> D</p>');
        assert.equal(countGluedInlineMarkBoundaries(once), 0);
        assert.equal(repairGluedInlineMarkBoundaryWhitespace(once), once);
    });
});
