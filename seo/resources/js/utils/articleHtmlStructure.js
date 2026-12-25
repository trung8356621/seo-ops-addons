/**
 * The scoring part of Omnichannel\Addons\Seo\Support\ArticleHtmlStructure (PHP owns the official score).
 * Change both together: tests/Fixtures/seo_score_parity_cases.json keeps them equal.
 */

export const MAX_RECOMMENDED_IMAGES = 3;
export const MIN_FAQ_PAIRS = 2;

const FAQ_WORDS = ['faq', 'faqs', 'câu hỏi thường gặp', 'hỏi đáp', 'giải đáp thắc mắc', 'frequently asked questions'];
const CLOSING_WORDS = ['kết luận', 'tổng kết', 'lời kết', 'kết bài', 'tạm kết', 'conclusion'];
const DEFAULT_FAQ_KEYWORDS = ['FAQ', 'Câu hỏi thường gặp', 'Frequently Asked Questions'];
const ENTITIES = { nbsp: ' ', amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };

function decodeEntities(text) {
    if (typeof document !== 'undefined' && text.includes('&')) {
        const box = document.createElement('textarea');
        box.innerHTML = text;
        return box.value;
    }

    return text
        .replace(/&#x([0-9a-f]+);/giu, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
        .replace(/&#(\d+);/gu, (_, dec) => String.fromCodePoint(Number(dec)))
        .replace(/&([a-z]+);/giu, (all, name) => ENTITIES[name.toLowerCase()] ?? all);
}

export function htmlToPlainText(html) {
    const text = String(html ?? '')
        .replace(/<!--[\s\S]*?-->/gu, ' ')
        .replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/giu, ' ')
        .replace(/<figure\b[^>]*>(?:(?!<\/figure)[\s\S])*?<img\b[\s\S]*?<\/figure\s*>/giu, ' ')
        .replace(/<[^>]+>/gu, ' ');

    return decodeEntities(text).replace(/[\s\u00A0]+/gu, ' ').trim();
}

const tokens = (text) => String(text ?? '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
const has = (heading, phrases) => phrases.some((phrase) => ` ${tokens(heading)} `.includes(` ${phrase} `));

/** Images the sections of the article can carry, at most MAX_RECOMMENDED_IMAGES. */
export function articleImageCap(html) {
    const source = String(html ?? '');
    const starts = [...source.matchAll(/<h2\b[^>]*>/giu)].map((match) => match.index);
    if (starts.length === 0) {
        return MAX_RECOMMENDED_IMAGES;
    }
    const carrying = starts.filter((start, index) => {
        const part = source.slice(start, starts[index + 1] ?? source.length);
        const heading = htmlToPlainText(part.match(/^<h2\b[^>]*>([\s\S]*?)<\/h2\s*>/iu)?.[1] ?? '');
        return !has(heading, FAQ_WORDS) && !has(heading, CLOSING_WORDS) && !/<table\b/iu.test(part);
    });

    return Math.min(MAX_RECOMMENDED_IMAGES, carrying.length);
}

export function recommendedImageCount(words, wordsPerImage, cap = MAX_RECOMMENDED_IMAGES) {
    if (!(words > 0)) {
        return 0;
    }

    return Math.min(Math.max(1, Math.ceil(words / Math.max(1, wordsPerImage))), cap);
}

/** Port of FaqHeadingMatcher::normalize(). */
function normalizeHeading(text) {
    return String(text ?? '')
        .replace(/\*\*|__|\*|_/gu, '')
        .trim()
        .replace(/^#{1,6}\s+/u, '')
        .replace(/^(?:Section\s+\d+:\s*)?H[1-6]:\s*/iu, '')
        .replace(/^\d+\s*[.)\-–—:]\s+/u, '')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .trim();
}

const ascii = (text) => text.normalize('NFD').replace(/\p{M}+/gu, '').replace(/đ/gu, 'd').replace(/[^a-z0-9]+/gu, ' ').trim();

function matchesFaqHeading(heading, keywords) {
    const text = normalizeHeading(heading);
    return keywords.some((keyword) => {
        const wanted = normalizeHeading(keyword);
        return wanted !== '' && (` ${text} `.includes(` ${wanted} `)
            || (ascii(wanted) !== '' && ` ${ascii(text)} `.includes(` ${ascii(wanted)} `)));
    });
}

const isQuestion = (text) => /[?？]\s*$/u.test(text);

/** Questions with an answer below an FAQ heading; a heading that only sounds like an FAQ has none. */
export function countFaqPairs(html, faqKeywords = []) {
    const source = String(html ?? '');
    if ((source.match(/class\s*=\s*["'][^"']*\bomi-faq-item__answer\b/giu) ?? []).length >= MIN_FAQ_PAIRS) {
        return MIN_FAQ_PAIRS;
    }
    const keywords = Array.isArray(faqKeywords) && faqKeywords.length > 0 ? faqKeywords : DEFAULT_FAQ_KEYWORDS;
    const headings = [...source.matchAll(/<h([2-6])\b[^>]*>([\s\S]*?)<\/h\1\s*>/giu)];
    let best = 0;
    headings.forEach((heading, index) => {
        if (!matchesFaqHeading(htmlToPlainText(heading[2]), keywords)) {
            return;
        }
        const level = Number(heading[1]);
        const from = heading.index + heading[0].length;
        let end = source.length;
        let questions = [];
        for (const next of headings.slice(index + 1)) {
            if (Number(next[1]) <= level) {
                end = next.index;
                break;
            }
            questions.push({ text: htmlToPlainText(next[2]), start: next.index, after: next.index + next[0].length });
        }
        if (questions.length === 0) {
            questions = [...source.slice(from, end).matchAll(/<(strong|b)\b[^>]*>([\s\S]*?)<\/\1\s*>/giu)]
                .map((bold) => ({ text: htmlToPlainText(bold[2]), start: from + bold.index, after: from + bold.index + bold[0].length }))
                .filter((question) => isQuestion(question.text));
        }
        const pairs = questions.filter((question, q) => isQuestion(question.text)
            && htmlToPlainText(source.slice(question.after, questions[q + 1]?.start ?? end)) !== '').length;
        best = Math.max(best, pairs);
    });

    return best;
}
