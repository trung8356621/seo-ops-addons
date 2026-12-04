/**
 * Task 2B — draft group edits never touch the article/DB, keep every group, and are verified by occurrence.
 */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    addDraftMember,
    draftTagPayload,
    draftTagsFromDiscovery,
    removeDraftMember,
    renameDraftMember,
    visibleDraftTags,
} from '../utils/semanticTagDraft.js';

const blocks = [
    { id: 'b1', content: '<p>Vali kéo du lịch và vali nhựa cứng. Valise cổ điển.</p>' },
    { id: 'b2', content: '<h2>Vali size 20</h2><p>Chọn <a href="/x">vali size 24</a> cho chuyến dài, vali khung nhôm bền.</p>' },
];

const discovery = {
    candidates: [
        { ref: 'c1', phrase: 'vali kéo', sources: ['ngram'], keyword_id: 5 },
        { ref: 'c2', phrase: 'vali nhựa', sources: ['dictionary'], keyword_id: null },
        { ref: 'c3', phrase: 'vali khung nhôm', sources: ['ngram'], keyword_id: null },
        { ref: 'c4', phrase: 'du lịch', sources: ['ngram'], keyword_id: null },
    ],
    tags: Array.from({ length: 9 }, (_, i) => ({
        ref: `t${i}`,
        label: i === 0 ? 'vali kéo' : `nhóm ${i}`,
        rank_score: 1 - i / 10,
        member_refs: i === 0 ? ['c1', 'c2', 'c3'] : ['c4', 'c1'],
        persisted_tag_id: i === 0 ? 11 : null,
    })),
};

describe('semanticTagDraft', () => {
    it('keeps every group in rank order and previews the top ones', () => {
        const tags = draftTagsFromDiscovery(discovery);
        assert.equal(tags.length, 9);
        assert.equal(tags[0].ref, 't0');
        const preview = visibleDraftTags(tags);
        assert.equal(preview.visible.length, 6);
        assert.equal(preview.hidden, 3);
        assert.equal(visibleDraftTags(tags, { expanded: true }).visible.length, 9);
        assert.deepEqual(visibleDraftTags(tags, { query: 'khung' }).visible.map((t) => t.ref), ['t0']);
        assert.equal(visibleDraftTags(tags, { query: 'nhóm 8' }).visible.length, 1); // not in preview, still searchable
    });

    it('rename verifies the new phrase occurs in the article (whole token, diacritics)', () => {
        const tags = draftTagsFromDiscovery(discovery);
        assert.equal(renameDraftMember(tags, 't0', 'vali nhựa', 'vali nhua', blocks).error, 'not_in_article');
        assert.equal(renameDraftMember(tags, 't0', 'vali nhựa', 'vali kéo', blocks).error, 'duplicate');
        assert.equal(renameDraftMember(tags, 't0', 'vali nhựa', 'vali size 24', blocks).error, null); // linked occurrence counts
        const ok = renameDraftMember(tags, 't0', 'vali nhựa', 'vali nhựa cứng', blocks);
        assert.equal(ok.error, null);
        assert.ok(ok.tags[0].edited);
        assert.deepEqual(ok.tags[0].members.map((m) => m.phrase), ['vali kéo', 'vali nhựa cứng', 'vali khung nhôm']);
        assert.equal(tags[0].members[1].phrase, 'vali nhựa', 'input state is not mutated');
    });

    it('add/remove only change the draft; present anywhere is enough (heading, across a link); sub-word rejected', () => {
        let tags = draftTagsFromDiscovery(discovery);
        tags = removeDraftMember(tags, 't0', 'vali khung nhôm');
        assert.deepEqual(tags[0].members.map((m) => m.key), ['vali kéo', 'vali nhựa']);
        assert.equal(addDraftMember(tags, 't0', 'vali size 20', blocks).error, null); // heading only: still in the article
        assert.equal(addDraftMember(tags, 't0', 'chọn vali size', blocks).error, null); // spans plain text + link
        assert.equal(addDraftMember(tags, 't0', 'cổ điển vali', blocks).error, 'not_in_article'); // blocks never join
        assert.equal(addDraftMember(tags, 't0', 'valis', blocks).error, 'not_in_article');
        const added = addDraftMember(tags, 't0', '  Vali   kéo du lịch ', blocks);
        assert.equal(added.error, null);
        assert.deepEqual(draftTagPayload(added.tags[0]), {
            label: 'vali kéo',
            persisted_tag_id: 11,
            phrases: [
                { phrase: 'vali kéo', source: 'discovered' },
                { phrase: 'vali nhựa', source: 'discovered' },
                { phrase: 'Vali kéo du lịch', source: 'user' },
            ],
        });
    });
});
