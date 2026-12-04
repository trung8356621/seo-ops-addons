/**
 * Link Assistant — Internal Link coverage priority: relevance decides candidates, coverage only orders/colours.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { sortTagsByLinkPriority, tagLinkPriority } from '../utils/semanticTagDraft.js';

const tag = (ref, keywordIds) => ({ ref, members: keywordIds.map((id) => ({ keywordId: id })) });
const coverage = {
    available: true,
    medium_max: 2,
    keyword_targets: { 1: [10], 2: [20, 21], 3: [30] },
    inbound: { 10: 0, 20: 5, 21: 2, 30: 7 },
};

describe('tagLinkPriority', () => {
    it('uses the least-covered RELEVANT target of the current members', () => {
        assert.equal(tagLinkPriority(tag('a', [1]), coverage).level, 'high');
        assert.deepEqual(tagLinkPriority(tag('b', [2]), coverage), { level: 'medium', source: 'keywords', minInbound: 2, candidates: 2, reason: null });
        assert.equal(tagLinkPriority(tag('c', [3]), coverage).level, 'normal');
        // a member without a focus article adds no candidate (an unrelated orphan never raises the priority)
        assert.equal(tagLinkPriority(tag('d', [3, null, 99]), coverage).level, 'normal');
    });

    it('separates "no data" from 0 and from "no relevant target"', () => {
        const noData = { ...coverage, available: false, inbound: {} };
        assert.deepEqual(tagLinkPriority(tag('a', [1]), noData), { level: 'normal', source: 'keywords', minInbound: null, candidates: 1, reason: 'no_data' });
        assert.equal(tagLinkPriority(tag('x', [99]), coverage).reason, 'no_candidate');
        assert.equal(tagLinkPriority(tag('x', [1]), null).reason, 'no_candidate');
    });

    it('prefers the searched Semantic results and ignores targets the live editor links', () => {
        const searched = {
            coverageAvailable: true,
            results: [
                { target_article_id: 40, url: 'https://s.test/a40', link_state: 'unlinked', inbound_sources: 0 },
                { target_article_id: 41, url: 'https://s.test/a41', link_state: 'unlinked', inbound_sources: 1 },
                { target_article_id: 42, url: 'https://s.test/a42', link_state: 'unlinked', inbound_sources: 9 },
            ],
        };
        assert.equal(tagLinkPriority(tag('a', [1]), coverage, searched).level, 'high');
        // after inserting a link to a40 in the editor (saved or not): no longer a candidate
        const linked = (url) => url === 'https://s.test/a40';
        assert.deepEqual(tagLinkPriority(tag('a', [1]), coverage, searched, linked), { level: 'medium', source: 'targets', minInbound: 1, candidates: 2, reason: null });
        assert.equal(tagLinkPriority(tag('a', [1]), coverage, { ...searched, coverageAvailable: false }).reason, 'no_data');
        assert.equal(tagLinkPriority(tag('a', [1]), coverage, { results: [] }).reason, 'no_candidate');
        // still loading / failed: fall back to discovery coverage
        assert.equal(tagLinkPriority(tag('a', [1]), coverage, { ...searched, loading: true }).source, 'keywords');
    });

    it('drops keyword focus targets the live editor already links, and restores them when the link is removed', () => {
        const withUrls = { ...coverage, urls: { 10: 'https://s.test/a10' } };
        assert.equal(tagLinkPriority(tag('a', [1]), withUrls, null, (url) => url === 'https://s.test/a10').reason, 'no_candidate');
        assert.equal(tagLinkPriority(tag('a', [1]), withUrls, null, () => false).level, 'high');
    });
});

describe('sortTagsByLinkPriority', () => {
    it('puts high then medium first and keeps the existing order inside a level', () => {
        const tags = [tag('n1', [3]), tag('m1', [2]), tag('h1', [1]), tag('n2', [99]), tag('h2', [1])];
        const sorted = sortTagsByLinkPriority(tags, (row) => tagLinkPriority(row, coverage));
        assert.deepEqual(sorted.map((row) => row.ref), ['h1', 'h2', 'm1', 'n1', 'n2']);
        assert.equal(tags[0].ref, 'n1'); // input untouched
    });
});
