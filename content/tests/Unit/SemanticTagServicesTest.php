<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagConfirmGate;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagDiscoveryService;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagFeedbackGate;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagSiteEvidence;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagTargetService;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Contracts\SemanticTagReadModel;
use Omnichannel\Addons\SearchIntelligence\Jobs\SyncVocabularySemanticIndexJob;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTag;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTagKeyword;
use Tests\TestCase;

/**
 * Task 2A — discover / targets / confirm against an in-memory schema; Semantic service faked.
 * Covers: no business writes on discovery, site + language isolation, V2 eligibility + guard, anchors from
 * members only, confirm after save (version / link / target checks), idempotency, races, no role promotion.
 */
final class SemanticTagServicesTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const TABLES = [
        'seo_semantic_feedback_batches', 'seo_semantic_feedback_evidence', 'seo_semantic_feedback_stats',
        'seo_semantic_tag_keywords', 'seo_semantic_tags', 'seo_link_maps', 'seo_keyword_group_keywords',
        'seo_site_keywords', 'keyword_meta', 'keywords', 'seo_article_headings', 'publishing_article_states',
        'article_meta', 'articles',
    ];

    /** @var list<array{path: string, body: array<string, mixed>}> */
    private array $semanticCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        config([
            'semantic.enabled' => true,
            'semantic.url' => 'http://semantic.test',
            'semantic.vocabulary_retrieval.enabled' => true,
            'semantic_tags.enabled' => true,
            'cache.default' => 'array',
        ]);
        Cache::flush();
        $this->seedSites();
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------ discovery
    public function test_discover_returns_contract_and_writes_no_business_data(): void
    {
        $this->fakeSemantic();
        $before = $this->businessCounts();
        $article = SeoArticle::query()->findOrFail(1);

        $result = app(SemanticTagDiscoveryService::class)->discover($article, $this->sourceHtml());

        $this->assertSame('ok', $result['status']);
        $data = $result['data'];
        $this->assertSame(64, strlen($data['content_hash']));
        $byPhrase = array_column($data['candidates'], null, 'phrase');
        $this->assertSame(101, $byPhrase['khóa kéo']['keyword_id']);
        $this->assertTrue($byPhrase['khóa kéo']['system_tag']);
        $this->assertSame([9], $byPhrase['khóa kéo']['keyword_group_ids']);
        $this->assertGreaterThan(0, $byPhrase['khóa kéo']['occurrence_count']);
        foreach (['ref', 'phrase', 'sources', 'keyword_id', 'system_tag', 'keyword_group_ids', 'linkable',
            'occurrence_count', 'linked_occurrences', 'context', 'signals'] as $field) {
            $this->assertArrayHasKey($field, $data['candidates'][0]);
        }
        $this->assertNotEmpty($data['tags']);
        foreach (['ref', 'label', 'member_refs', 'rank_score', 'cohesion', 'persisted_tag_id'] as $field) {
            $this->assertArrayHasKey($field, $data['tags'][0]);
        }
        $this->assertSame($before, $this->businessCounts());
        $this->assertSame(['/v1/semantic-tags/discover'], array_column($this->semanticCalls, 'path'));

        // keyword of ANOTHER site with the same phrase is never attached (site isolation)
        $sent = $this->semanticCalls[0]['body'];
        $this->assertSame('1', $sent['scope_ref']);
        $this->assertNotContains(201, array_column($sent['phrases'], 'keyword_id'));
    }

    public function test_discover_keeps_all_groups_and_maps_persisted_tag(): void
    {
        $tagId = (int) DB::connection(self::C)->table('seo_semantic_tags')->insertGetId([
            'site_id' => 1, 'language' => 'vi', 'label' => 'Khóa kéo', 'label_key' => 'khóa kéo', 'source' => 'confirmed',
        ]);
        DB::connection(self::C)->table('seo_semantic_tag_keywords')->insert(['site_id' => 1, 'tag_id' => $tagId, 'keyword_id' => 101]);
        $otherSiteTag = (int) DB::connection(self::C)->table('seo_semantic_tags')->insertGetId([
            'site_id' => 2, 'language' => 'vi', 'label' => 'Khóa kéo', 'label_key' => 'khóa kéo', 'source' => 'confirmed',
        ]);
        DB::connection(self::C)->table('seo_semantic_tag_keywords')->insert(['site_id' => 2, 'tag_id' => $otherSiteTag, 'keyword_id' => 101]);
        $this->fakeSemantic(groups: 12);

        $data = app(SemanticTagDiscoveryService::class)->discover(SeoArticle::query()->findOrFail(1), $this->sourceHtml())['data'];

        $this->assertGreaterThanOrEqual(2, count($data['tags']));
        $persisted = array_values(array_filter(array_column($data['tags'], 'persisted_tag_id')));
        $this->assertSame([$tagId], array_values(array_unique($persisted)));
        $scores = array_column($data['tags'], 'rank_score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores); // ordered, never filtered
    }

    public function test_discover_degrades_when_semantic_is_down(): void
    {
        Http::fake(['semantic.test/*' => Http::response('down', 503)]);
        $result = app(SemanticTagDiscoveryService::class)->discover(SeoArticle::query()->findOrFail(1), $this->sourceHtml());

        $this->assertSame('unavailable', $result['status']);
        $this->assertNotEmpty($result['data']['candidates']);
        $this->assertSame([], $result['data']['tags']);
    }

    public function test_evidence_cache_invalidates_on_title_update_and_delete(): void
    {
        $evidence = new SemanticTagSiteEvidence();
        $first = $evidence->forSite(1, 'vi');
        $this->assertContains('cách thay khóa kéo balo', $first['titles']);

        DB::connection(self::C)->table('articles')->where('id', 3)->update(['title' => 'Bảo quản balo da', 'updated_at' => now()->addMinute()]);
        $second = (new SemanticTagSiteEvidence())->forSite(1, 'vi');
        $this->assertNotSame($first['signature'], $second['signature']);
        $this->assertNotContains('cách thay khóa kéo balo', $second['titles']);

        DB::connection(self::C)->table('articles')->where('id', 3)->delete();
        $third = (new SemanticTagSiteEvidence())->forSite(1, 'vi');
        $this->assertNotContains('bảo quản balo da', $third['titles']);
        $this->assertNotContains('balo english title', $third['titles']); // other language never mixed in
    }

    // ------------------------------------------------------------------------------------------ targets
    public function test_targets_pool_respects_site_language_eligibility_and_guard(): void
    {
        $this->fakeSemantic();
        DB::connection(self::C)->table('seo_link_maps')->insert([
            'source_article_id' => 1, 'target_article_id' => 4, 'link_type' => 'internal', 'anchor_text' => 'x',
        ]);
        $article = SeoArticle::query()->findOrFail(1);

        $result = app(SemanticTagTargetService::class)->targets($article, $this->sourceHtml(), [
            'label' => 'Khóa kéo', 'phrases' => ['khóa kéo', 'đầu khóa kéo', 'răng cưa nhôm'],
        ]);

        $this->assertSame('ok', $result['status']);
        $sent = $this->semanticCalls[0]['body'];
        $refs = array_column($sent['candidates'], 'ref');
        $this->assertContains('article:3', $refs);
        $this->assertNotContains('article:1', $refs);  // self
        $this->assertNotContains('article:5', $refs);  // other site
        $this->assertNotContains('article:6', $refs);  // other language
        $this->assertNotContains('article:7', $refs);  // unpublished
        $this->assertNotContains('article:8', $refs);  // no permalink
        $already = array_column($sent['candidates'], 'already_linked_from_source', 'ref');
        $this->assertTrue($already['article:4']);
        $this->assertContains(['target_article_id' => 4, 'reason' => 'duplicate_source_target'], $result['data']['rejected']);

        $ids = array_column($result['data']['results'], 'target_article_id');
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertNotContains(4, $ids);
        foreach ($result['data']['results'] as $row) {
            foreach ($row['anchors'] as $anchor) {
                // anchors are group members with an unlinked occurrence; 'răng cưa nhôm' is not in the article
                $this->assertContains($anchor['phrase'], ['khóa kéo', 'đầu khóa kéo']);
                $this->assertGreaterThan(0, $anchor['occurrence_count']);
            }
        }
        $this->assertSame(['khóa kéo', 'đầu khóa kéo', 'răng cưa nhôm'], $sent['query_phrases']);
    }

    public function test_targets_without_unlinked_member_occurrence_makes_no_semantic_call(): void
    {
        $this->fakeSemantic();
        $html = '<p>Dùng <a href="https://s1.test/x">khóa kéo</a> tốt.</p>';
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $html, ['phrases' => ['khóa kéo']]);

        $this->assertSame('empty', $result['status']);
        $this->assertSame('no_unlinked_anchor', $result['reason']);
        $this->assertSame([], $this->semanticCalls);
    }

    // ------------------------------------------------------------------- Behavioral Learning V1 integration
    public function test_confirm_records_saved_link_feedback_with_replaced_target(): void
    {
        Bus::fake([SyncVocabularySemanticIndexJob::class]);
        config(['semantic_tags.feedback_enabled' => true]);
        DB::connection(self::C)->table('article_meta')->insert(['article_id' => 1, 'meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo khóa kéo']);
        $payload = $this->confirmPayload(['khóa kéo', 'đầu khóa kéo']);
        $payload['link']['replaced_target_article_id'] = 4;

        // not saved yet: confirm rejected, no feedback
        [$rejected] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame(422, $rejected);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_evidence')->count());

        $this->saveLinkedBody();
        [$status] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame(200, $status);
        $rows = DB::connection(self::C)->table('seo_semantic_feedback_stats as s')->join('seo_semantic_feedback_evidence as e', 'e.stat_id', '=', 's.id')
            ->get(['s.kind', 's.context_key', 's.subject_key', 's.object_key', 'e.state'])
            ->map(static fn ($r): string => implode('|', [$r->kind, $r->context_key, $r->subject_key, $r->object_key, $r->state]))->sort()->values()->all();
        $this->assertSame([
            'anchor_target|*|khóa kéo|3|linked',
            'anchor_target|*|khóa kéo|4|replaced',
            'anchor_target|f:balo khóa kéo|khóa kéo|3|linked',
            'anchor_target|f:balo khóa kéo|khóa kéo|4|replaced',
            'tag_context|a:1|khóa kéo||linked',
            'tag_context|f:balo khóa kéo|khóa kéo||linked',
            'tag_phrase|a:1|khóa kéo|khóa kéo|linked',
            'tag_phrase|tag|khóa kéo|khóa kéo|linked',
        ], $rows);
        // idempotent: confirming again changes no statistic
        $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame([1], DB::connection(self::C)->table('seo_semantic_feedback_stats')->pluck('events')->map(static fn ($v): int => (int) $v)->unique()->values()->all());
    }

    public function test_confirm_without_feedback_flag_records_nothing(): void
    {
        Bus::fake([SyncVocabularySemanticIndexJob::class]);
        $this->saveLinkedBody();
        [$status] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $this->confirmPayload(['khóa kéo']), 7);
        $this->assertSame(200, $status);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_stats')->count());
    }

    public function test_custom_tag_searches_targets_by_topic_without_insert_anchors(): void
    {
        $this->fakeSemantic();
        $html = '<p>Balo đi học giá rẻ cho học sinh.</p>';
        $service = app(SemanticTagTargetService::class);
        $plain = $service->targets(SeoArticle::query()->findOrFail(1), $html, ['label' => 'Khóa kéo', 'phrases' => []]);
        $this->assertSame('tag_without_phrases', $plain['reason']);

        $result = $service->targets(SeoArticle::query()->findOrFail(1), $html, ['label' => 'Khóa kéo', 'custom' => true, 'phrases' => []]);
        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->assertSame(['khóa kéo'], $this->semanticCalls[0]['body']['query_phrases']);
        $this->assertNotSame([], $result['data']['results']);
        foreach ($result['data']['results'] as $row) {
            $this->assertSame([], $row['anchors']); // topic only: nothing to insert without an occurrence
        }
    }

    public function test_discover_returns_article_memory_and_shadow_behavior_keeps_order(): void
    {
        config(['semantic_tags.feedback_enabled' => true, 'semantic_tags.behavior_ranking' => 'shadow']);
        DB::connection(self::C)->table('article_meta')->insert(['article_id' => 1, 'meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo khóa kéo']);
        $this->fakeSemantic();
        $article = SeoArticle::query()->findOrFail(1);
        $before = app(SemanticTagDiscoveryService::class)->discover($article, $this->sourceHtml());
        $order = array_column($before['data']['tags'], 'ref');
        $label = $before['data']['tags'][count($order) - 1]['label'];
        $recorder = app(\Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackRecorder::class);
        foreach ([1, 3, 4, 8] as $other) { // other articles in the same focus context liked the last tag
            $recorder->apply(1, 'vi', $other, 7, [['kind' => 'tag_context', 'state' => 'linked',
                'subject_key' => \Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagLabelKey::of($label),
                'contexts' => ['f:balo khóa kéo']]]);
        }
        app(SemanticTagFeedbackGate::class)->record($article, ['batch_id' => 'm1', 'events' => [
            ['type' => 'tag', 'tag_label' => $before['data']['tags'][0]['label'], 'state' => 'dismissed'],
        ]], 7);

        $after = app(SemanticTagDiscoveryService::class)->discover($article, $this->sourceHtml(), true);
        $this->assertTrue($after['data']['feedback_enabled']);
        $this->assertSame($before['data']['tags'][0]['label'], $after['data']['memory']['dismissed_tags'][0]['label']);
        $this->assertSame($order, array_column($after['data']['tags'], 'ref')); // shadow: never re-ranks
        $behavior = $after['data']['diagnostics']['behavior'];
        $this->assertSame(['shadow', 1], [$behavior['mode'], $behavior['eligible']]);
        $liked = array_values(array_filter($behavior['rows'], static fn (array $r): bool => $r['eligible']))[0];
        $this->assertSame($label, $liked['label']);
        $this->assertGreaterThan($liked['base'], $liked['final']);

        config(['semantic_tags.behavior_ranking' => 'apply']);
        $applied = app(SemanticTagDiscoveryService::class)->discover($article, $this->sourceHtml(), true);
        $nudged = array_values(array_filter($applied['data']['tags'], static fn (array $t): bool => $t['label'] === $label))[0];
        $this->assertEqualsWithDelta($liked['final'], $nudged['rank_score'], 0.0001); // bounded nudge, no group dropped
        $this->assertGreaterThan($nudged['base_rank_score'], $nudged['rank_score']);
        $this->assertCount(count($order), $applied['data']['tags']);
    }

    public function test_targets_after_reload_return_link_state_for_linked_member_occurrences(): void
    {
        $this->fakeSemantic();
        // 'khóa kéo' is linked (whole anchor, formatting inside) to article 3; 'răng cưa nhôm' still unlinked.
        $html = '<p>Balo dùng <a href="https://s1.test/cach-thay-khoa-keo/"><strong>khóa</strong> kéo</a> tốt. Răng cưa nhôm bền.</p>'
            .'<p>Xem <a href="https://en.wikipedia.org/wiki/Zipper">khóa kéo</a> ngoài.</p>';
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $html, [
            'phrases' => ['khóa kéo', 'răng cưa nhôm'],
        ], [['href' => 'https://s1.test/cach-thay-khoa-keo/', 'text' => 'khóa kéo']]);

        $this->assertSame('ok', $result['status']);
        $data = $result['data'];
        // contract: unlinked (insertable) anchors and linked occurrences are separate lists
        $this->assertSame(['răng cưa nhôm'], array_column($data['anchors'], 'phrase'));
        $this->assertSame([['phrase' => 'khóa kéo', 'href' => 'https://s1.test/cach-thay-khoa-keo/', 'target_article_id' => 3, 'linked_count' => 1]],
            $data['linked_anchors'], 'external link on the same phrase is not an Internal Link of the group');

        $first = $data['results'][0];
        $this->assertSame([3, 'linked', []], [$first['target_article_id'], $first['link_state'], $first['anchors']]);
        $this->assertSame(['khóa kéo'], array_column($first['linked_anchors'], 'phrase'));
        $others = array_slice($data['results'], 1);
        $this->assertNotEmpty($others);
        foreach ($others as $row) {
            $this->assertSame('unlinked', $row['link_state']);
            $this->assertNotSame(3, $row['target_article_id']);
            $this->assertNotContains('khóa kéo', array_column($row['anchors'], 'phrase'), 'a linked occurrence is never an insert anchor');
            $this->assertSame(['khóa kéo'], array_column($row['linked_anchors'], 'phrase'));
        }
    }

    public function test_targets_linked_target_still_goes_through_the_guard(): void
    {
        $this->fakeSemantic();
        // article 7 is a draft (not in the pool), article 1 is the source itself: neither becomes a linked target.
        $html = '<p><a href="https://s1.test/a7">khóa kéo</a> và <a href="https://s1.test/a1">đầu khóa kéo</a>.</p>';
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $html, [
            'phrases' => ['khóa kéo', 'đầu khóa kéo'],
        ]);

        $this->assertSame('empty', $result['status']);
        $this->assertSame('no_unlinked_anchor', $result['reason']);
        $this->assertSame([], $this->semanticCalls);
    }

    public function test_targets_only_linked_members_still_offer_alternatives(): void
    {
        $this->fakeSemantic();
        $html = '<p>Dùng <a href="https://s1.test/a4">đầu khóa kéo</a> tốt.</p>';
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $html, [
            'phrases' => ['đầu khóa kéo'],
        ], [['href' => 'https://s1.test/a4', 'text' => 'đầu khóa kéo']]);

        $this->assertSame('ok', $result['status']);
        $this->assertSame([], $result['data']['anchors']);
        $this->assertSame([4, 'linked'], [$result['data']['results'][0]['target_article_id'], $result['data']['results'][0]['link_state']]);
        $ids = array_column($result['data']['results'], 'target_article_id');
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertContains(3, $ids);
    }

    public function test_targets_degrade_when_semantic_is_down(): void
    {
        Http::fake(['semantic.test/*' => Http::response('down', 503)]);
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $this->sourceHtml(), ['phrases' => ['khóa kéo']]);

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['data']['results']);
    }

    // ------------------------------------------------------------------------------------------ confirm
    public function test_confirm_creates_tag_keywords_and_memberships_then_is_idempotent(): void
    {
        Bus::fake([SyncVocabularySemanticIndexJob::class]);
        $this->saveLinkedBody();
        $payload = $this->confirmPayload(['khóa kéo', 'đầu khóa kéo', 'răng cưa nhôm']);

        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertTrue($body['created_tag']);
        $this->assertSame(1, $body['created_keywords']);         // 'đầu khóa kéo' is new, 'khóa kéo' reused
        $this->assertSame(2, $body['memberships_added']);
        $this->assertSame([['phrase' => 'răng cưa nhôm', 'reason' => 'phrase_not_in_article']], $body['skipped_phrases']);
        $new = Keyword::query()->where('phrase', 'đầu khóa kéo')->firstOrFail();
        $this->assertSame(Keyword::TYPE_SUGGEST, $new->type);
        $this->assertSame('1', $this->meta((int) $new->id, 'site.1.system_tag.vocabulary'));
        $this->assertNull($this->meta((int) $new->id, 'site.1.target_url'));
        $tag = SeoSemanticTag::query()->findOrFail($body['tag_id']);
        $this->assertSame([1, 'vi', 'khóa kéo', 101], [$tag->site_id, $tag->language, $tag->label_key, $tag->label_keyword_id]);
        Bus::assertDispatched(SyncVocabularySemanticIndexJob::class, static fn (SyncVocabularySemanticIndexJob $j): bool => $j->siteId === 1);

        // existing Focus keyword untouched (no role promotion, no target URL)
        $focus = Keyword::query()->findOrFail(101);
        $this->assertSame('normal', $focus->type);
        $this->assertSame('https://s1.test/old', $this->meta(101, 'site.1.target_url'));

        [$status2, $again] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame(200, $status2);
        $this->assertSame([false, 0, 0, $body['tag_id']], [$again['created_tag'], $again['created_keywords'], $again['memberships_added'], $again['tag_id']]);
        $this->assertSame(1, SeoSemanticTag::query()->count());
        $this->assertSame(2, SeoSemanticTagKeyword::query()->count());
    }

    public function test_confirm_stores_editor_added_phrases_as_user_added(): void
    {
        Bus::fake([SyncVocabularySemanticIndexJob::class]);
        $this->saveLinkedBody();
        $payload = $this->confirmPayload([]);
        $payload['tag']['phrases'] = [
            ['phrase' => 'khóa kéo', 'source' => 'discovered'],
            ['phrase' => 'đầu khóa kéo', 'source' => 'user'],
        ];

        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);

        $this->assertSame(200, $status, json_encode($body));
        $sources = SeoSemanticTagKeyword::query()->join('keywords', 'keywords.id', '=', 'seo_semantic_tag_keywords.keyword_id')
            ->pluck('seo_semantic_tag_keywords.source', 'keywords.phrase')->all();
        $this->assertSame(['khóa kéo' => 'discovered', 'đầu khóa kéo' => 'user_added'], $sources);
    }

    public function test_confirm_rejects_unsaved_version_and_missing_link(): void
    {
        $this->saveLinkedBody();
        $payload = $this->confirmPayload(['khóa kéo']);

        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), array_merge($payload, ['document_version' => 99]), 7);
        $this->assertSame([409, 'document_version_behind'], [$status, $body['error']]);

        $payload['link']['href'] = 'https://s1.test/khac';
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame([422, 'target_mismatch'], [$status, $body['error']]);

        DB::connection(self::C)->table('articles')->where('id', 1)->update(['body' => $this->sourceHtml(), 'document_version' => 6]);
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $this->confirmPayload(['khóa kéo']), 7);
        $this->assertSame([422, 'link_not_persisted'], [$status, $body['error']]);
        $this->assertSame(0, SeoSemanticTag::query()->count());
        $this->assertSame(0, DB::connection(self::C)->table('keywords')->where('phrase', 'đầu khóa kéo')->count());
    }

    public function test_confirm_accepts_newer_saved_version_when_link_still_present(): void
    {
        Bus::fake();
        $this->saveLinkedBody(version: 9);
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $this->confirmPayload(['khóa kéo']), 7);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(9, $body['document_version']);
    }

    public function test_confirm_scope_checks(): void
    {
        $this->saveLinkedBody();
        $foreign = (int) DB::connection(self::C)->table('seo_semantic_tags')->insertGetId([
            'site_id' => 2, 'language' => 'vi', 'label' => 'x', 'label_key' => 'x', 'source' => 'confirmed',
        ]);
        $payload = $this->confirmPayload(['khóa kéo']);
        $payload['tag']['persisted_tag_id'] = $foreign;
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame([422, 'site_or_language_mismatch'], [$status, $body['error']]);

        $payload = $this->confirmPayload(['đầu khóa kéo']); // anchor 'khóa kéo' not in the group
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame([422, 'anchor_not_in_group'], [$status, $body['error']]);

        $payload = $this->confirmPayload(['khóa kéo']);
        $payload['link']['target_article_id'] = 6; // other language article
        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $payload, 7);
        $this->assertSame(422, $status);
        $this->assertContains($body['error'], ['site_or_language_mismatch', 'target_mismatch']);
        $this->assertSame(0, SeoSemanticTagKeyword::query()->count());
    }

    public function test_concurrent_confirm_reuses_tag_created_by_the_other_request(): void
    {
        Bus::fake();
        $this->saveLinkedBody();
        // the "other" request committed first with the same natural key
        $winner = (int) DB::connection(self::C)->table('seo_semantic_tags')->insertGetId([
            'site_id' => 1, 'language' => 'vi', 'label' => 'Khóa Kéo', 'label_key' => 'khóa kéo', 'source' => 'confirmed',
        ]);
        DB::connection(self::C)->table('seo_semantic_tag_keywords')->insert(['site_id' => 1, 'tag_id' => $winner, 'keyword_id' => 101]);

        [$status, $body] = $this->gate()->confirm(SeoArticle::query()->findOrFail(1), $this->confirmPayload(['khóa kéo', 'đầu khóa kéo']), 7);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame([$winner, false, 1], [$body['tag_id'], $body['created_tag'], $body['memberships_added']]);
        $this->assertSame(1, SeoSemanticTag::query()->count());
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::connection(self::C)->table('seo_semantic_tag_keywords')->insert(['site_id' => 1, 'tag_id' => $winner, 'keyword_id' => 101]);
    }

    public function test_label_key_is_diacritic_sensitive_and_case_insensitive(): void
    {
        $this->assertSame('vải bố', \Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\SemanticTagLabelKey::of('  Vải   BỐ '));
        $db = DB::connection(self::C);
        $db->table('seo_semantic_tags')->insert(['site_id' => 1, 'language' => 'vi', 'label' => 'Vải', 'label_key' => 'vải', 'source' => 'confirmed']);
        $db->table('seo_semantic_tags')->insert(['site_id' => 1, 'language' => 'vi', 'label' => 'Vai', 'label_key' => 'vai', 'source' => 'confirmed']);
        $this->assertSame(2, $db->table('seo_semantic_tags')->where('site_id', 1)->count());
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_03_120000_create_seo_semantic_tags.php');
        $this->assertStringContainsString("collation('utf8mb4_bin')", $source);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $db->table('seo_semantic_tags')->insert(['site_id' => 1, 'language' => 'vi', 'label' => 'VẢI', 'label_key' => 'vải', 'source' => 'confirmed']);
    }

    public function test_read_model_is_site_and_language_scoped(): void
    {
        $tagId = (int) DB::connection(self::C)->table('seo_semantic_tags')->insertGetId([
            'site_id' => 1, 'language' => 'en', 'label' => 'zip', 'label_key' => 'zip', 'source' => 'confirmed',
        ]);
        DB::connection(self::C)->table('seo_semantic_tag_keywords')->insert(['site_id' => 1, 'tag_id' => $tagId, 'keyword_id' => 101]);
        $read = app(SemanticTagReadModel::class);

        $this->assertSame([], $read->tagsForKeywords(1, 'vi', [101]));
        $this->assertNull($read->find(2, 'en', $tagId));
        $this->assertSame([101], $read->find(1, 'en', $tagId)['keyword_ids']);
    }

    public function test_routes_are_registered(): void
    {
        foreach (['discover', 'targets', 'confirm'] as $action) {
            $route = Route::getRoutes()->getByName('seo.articles.editor.links.semantic-tags.'.$action);
            $this->assertNotNull($route, $action);
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
        }
    }

    // ------------------------------------------------------------------------- Internal Link coverage priority
    public function test_distinct_source_counts_separate_zero_from_no_data(): void
    {
        $graph = new ArticleInboundLinkGraphService();
        // site 1 has no link-map row at all: no data, never "0"
        $this->assertSame(['available' => false, 'counts' => []], $graph->distinctSourceCounts(1, [3, 4]));
        $this->assertSame(['available' => null, 'counts' => []], $graph->distinctSourceCounts(1, []));

        $links = [
            [4, 3, 'internal', 'active'], [4, 3, 'internal', 'active'],   // two links from one article = 1
            [6, 3, 'internal', 'broken'],                                 // still an existing link
            [7, 3, 'internal', 'ignored'],                                // ignored never counts
            [8, 3, 'external', 'active'],                                 // not internal
            [5, 3, 'internal', 'active'],                                 // source on another site
            [3, 3, 'internal', 'active'],                                 // self link
        ];
        foreach ($links as [$source, $target, $type, $status]) {
            DB::connection(self::C)->table('seo_link_maps')->insert([
                'source_article_id' => $source, 'target_article_id' => $target, 'link_type' => $type, 'status' => $status, 'anchor_text' => 'x',
            ]);
        }

        $this->assertSame(['available' => true, 'counts' => [3 => 2, 4 => 0]], $graph->distinctSourceCounts(1, [3, 4]));

        // rows stored unresolved (target_article_id NULL, URL only) count when the URL is the target's permalink
        DB::connection(self::C)->table('seo_link_maps')->insert([
            ['source_article_id' => 1, 'target_article_id' => null, 'target_external_url' => 'https://s1.test/cach-thay-khoa-keo/', 'link_type' => 'internal', 'status' => 'active', 'anchor_text' => 'x'],
            ['source_article_id' => 4, 'target_article_id' => null, 'target_external_url' => 'https://s1.test/cach-thay-khoa-keo', 'link_type' => 'internal', 'status' => 'active', 'anchor_text' => 'x'], // already counted by id
            ['source_article_id' => 8, 'target_article_id' => null, 'target_external_url' => 'https://s1.test/a4', 'link_type' => 'internal', 'status' => 'active', 'anchor_text' => 'x'],
            ['source_article_id' => 3, 'target_article_id' => null, 'target_external_url' => 'https://s1.test/other', 'link_type' => 'internal', 'status' => 'active', 'anchor_text' => 'x'],
        ]);
        $this->assertSame(['available' => true, 'counts' => [3 => 3, 4 => 1]], $graph->distinctSourceCounts(1, [3, 4]));
        // the edited article (1) is left out
        // the article being edited is left out (its own links are read from the live editor)
        $this->assertSame(['available' => true, 'counts' => [3 => 2]], $graph->distinctSourceCounts(1, [3], 1));
        $this->assertSame(['available' => true, 'counts' => [3 => 2]], $graph->distinctSourceCounts(1, [3], 4));
    }

    public function test_discover_coverage_uses_eligible_keyword_focus_articles_only(): void
    {
        $this->fakeSemantic();
        DB::connection(self::C)->table('keyword_meta')->insert([
            ['keyword_id' => 101, 'meta_key' => 'site.1.main_article_id', 'meta_value' => '4'],
            ['keyword_id' => 102, 'meta_key' => 'site.1.main_article_id', 'meta_value' => '7'],  // unpublished
            ['keyword_id' => 101, 'meta_key' => 'site.2.main_article_id', 'meta_value' => '5'],  // other site key
        ]);
        DB::connection(self::C)->table('seo_link_maps')->insert([
            ['source_article_id' => 3, 'target_article_id' => 8, 'link_type' => 'internal', 'anchor_text' => 'x'],
            // saved link from the edited article itself: neither counted nor used to drop the target
            ['source_article_id' => 1, 'target_article_id' => 4, 'link_type' => 'internal', 'anchor_text' => 'x'],
        ]);
        $before = $this->businessCounts();

        $data = app(SemanticTagDiscoveryService::class)->discover(SeoArticle::query()->findOrFail(1), $this->sourceHtml())['data'];

        $this->assertSame(['101' => [4]], $data['coverage']['keyword_targets']);
        $this->assertTrue($data['coverage']['available']);
        $this->assertSame(['4' => 0], $data['coverage']['inbound']);  // known zero, not missing
        $this->assertSame(['4' => 'https://s1.test/a4'], $data['coverage']['urls']);
        $this->assertSame(2, $data['coverage']['medium_max']);
        $this->assertSame($before, $this->businessCounts());
        $this->assertSame(['/v1/semantic-tags/discover'], array_column($this->semanticCalls, 'path'));

        // fresh on every call (outside the result cache): a new link from another article is seen at once
        DB::connection(self::C)->table('seo_link_maps')->insert([
            'source_article_id' => 3, 'target_article_id' => 4, 'link_type' => 'internal', 'anchor_text' => 'x',
        ]);
        $again = app(SemanticTagDiscoveryService::class)->discover(SeoArticle::query()->findOrFail(1), $this->sourceHtml())['data'];
        $this->assertSame(['4' => 1], $again['coverage']['inbound']);
        $this->assertSame('hit', $again['diagnostics']['result_cache']);
    }

    public function test_coverage_only_refresh_reads_fresh_counts_without_semantic(): void
    {
        $this->fakeSemantic();
        DB::connection(self::C)->table('keyword_meta')->insert(['keyword_id' => 101, 'meta_key' => 'site.1.main_article_id', 'meta_value' => '4']);
        DB::connection(self::C)->table('seo_link_maps')->insert([
            ['source_article_id' => 3, 'target_article_id' => 4, 'link_type' => 'internal', 'anchor_text' => 'x'],
            ['source_article_id' => 8, 'target_article_id' => 4, 'link_type' => 'internal', 'anchor_text' => 'y'],
        ]);

        $coverage = app(SemanticTagDiscoveryService::class)->coverageForKeywords(SeoArticle::query()->findOrFail(1), [101, 'x', 0, 999]);

        $this->assertSame(['101' => [4]], $coverage['keyword_targets']);
        $this->assertSame(['4' => 2], $coverage['inbound']);
        $this->assertTrue($coverage['available']);
        $this->assertSame([], $this->semanticCalls);
    }

    public function test_targets_carry_distinct_inbound_without_changing_the_semantic_request(): void
    {
        $this->fakeSemantic();
        foreach ([[4, 3], [4, 3], [8, 3]] as [$source, $target]) {
            DB::connection(self::C)->table('seo_link_maps')->insert([
                'source_article_id' => $source, 'target_article_id' => $target, 'link_type' => 'internal', 'anchor_text' => 'x',
            ]);
        }

        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $this->sourceHtml(), [
            'label' => 'Khóa kéo', 'phrases' => ['khóa kéo', 'đầu khóa kéo'],
        ]);

        $this->assertTrue($result['data']['coverage']['available']);
        $inbound = array_column($result['data']['results'], 'inbound_sources', 'target_article_id');
        $this->assertSame(2, $inbound[3]);  // 3 rows, 2 distinct articles
        $this->assertSame(0, $inbound[4]);
        // Semantic still gets the unchanged pool signal (raw internal row count) and order is Semantic's
        $sent = array_column($this->semanticCalls[0]['body']['candidates'], 'inbound_count', 'ref');
        $this->assertSame(3, $sent['article:3']);
        $this->assertSame([4, 3], array_column($result['data']['results'], 'target_article_id'));  // Semantic order kept
    }

    public function test_targets_report_no_coverage_data_as_null_not_zero(): void
    {
        $this->fakeSemantic();
        $result = app(SemanticTagTargetService::class)->targets(SeoArticle::query()->findOrFail(1), $this->sourceHtml(), [
            'label' => 'Khóa kéo', 'phrases' => ['khóa kéo', 'đầu khóa kéo'],
        ]);

        $this->assertFalse($result['data']['coverage']['available']);
        $this->assertNotEmpty($result['data']['results']);
        foreach ($result['data']['results'] as $row) {
            $this->assertNull($row['inbound_sources']);
        }
    }

    // ------------------------------------------------------------------------------------------ helpers
    private function gate(): SemanticTagConfirmGate
    {
        return app(SemanticTagConfirmGate::class);
    }

    /** @param list<string> $phrases */
    private function confirmPayload(array $phrases): array
    {
        return [
            'document_version' => 6,
            'link' => ['href' => 'https://s1.test/cach-thay-khoa-keo', 'anchor_text' => 'khóa kéo', 'target_article_id' => 3],
            'tag' => ['persisted_tag_id' => null, 'label' => 'Khóa kéo', 'phrases' => $phrases],
        ];
    }

    private function saveLinkedBody(int $version = 6): void
    {
        $html = '<p>Balo dùng <a href="https://s1.test/cach-thay-khoa-keo">khóa kéo</a> răng cưa. Đầu khóa kéo bằng kim loại.</p>'
            .'<p>Khóa kéo YKK chạy êm, đầu khóa kéo không gỉ.</p>';
        DB::connection(self::C)->table('articles')->where('id', 1)->update(['body' => $html, 'document_version' => $version]);
    }

    private function sourceHtml(): string
    {
        return '<h2>Khóa kéo balo</h2><p>Balo dùng khóa kéo răng cưa. Đầu khóa kéo bằng kim loại, khóa kéo YKK chạy êm.</p>'
            .'<p>Vải oxford chống nước. Vải polyester nhẹ. Đầu khóa kéo không gỉ. Quai đeo êm vai, quai đeo bản rộng.</p>';
    }

    private function meta(int $keywordId, string $key): ?string
    {
        $v = DB::connection(self::C)->table('keyword_meta')->where('keyword_id', $keywordId)->where('meta_key', $key)->value('meta_value');

        return $v === null ? null : (string) $v;
    }

    /** @return array<string, int> */
    private function businessCounts(): array
    {
        $out = [];
        foreach (['keywords', 'keyword_meta', 'seo_semantic_tags', 'seo_semantic_tag_keywords', 'seo_link_maps', 'seo_keyword_group_keywords'] as $t) {
            $out[$t] = DB::connection(self::C)->table($t)->count();
        }

        return $out;
    }

    private function fakeSemantic(int $groups = 2): void
    {
        $this->semanticCalls = [];
        Http::fake(function (Request $request) use ($groups) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $body = $request->data();
            $this->semanticCalls[] = ['path' => $path, 'body' => $body];
            if ($path === '/v1/semantic-tags/discover') {
                $refs = array_column($body['phrases'], 'ref');
                $chunks = array_chunk($refs, max(2, (int) ceil(count($refs) / $groups)));
                $out = [];
                foreach ($chunks as $i => $members) {
                    if (count($members) >= 2) {
                        $out[] = ['ref' => 't:'.$i, 'label_ref' => $members[0], 'member_refs' => $members, 'multi_refs' => [],
                            'cohesion' => 0.5 + $i / 100, 'min_similarity' => 0.3];
                    }
                }
                // put the 'khóa kéo' candidate into the first group
                $kk = array_values(array_filter($body['phrases'], static fn (array $p): bool => $p['text'] === 'khóa kéo'));
                if ($kk !== [] && $out !== [] && ! in_array($kk[0]['ref'], $out[0]['member_refs'], true)) {
                    $out[0]['member_refs'][] = $kk[0]['ref'];
                }

                return Http::response(['groups' => $out, 'unassigned_refs' => [],
                    'embedding_cache' => ['hits' => 1, 'misses' => 2, 'embedded' => 2], 'timings_ms' => ['embed' => 1]]);
            }
            if ($path === '/v1/semantic-tags/targets') {
                $suggestions = [];
                $rejected = [];
                foreach ($body['candidates'] as $c) {
                    if ($c['already_linked_from_source']) {
                        $rejected[] = ['ref' => $c['ref'], 'reason' => 'duplicate_source_target'];

                        continue;
                    }
                    $suggestions[] = ['ref' => $c['ref'], 'url' => $c['url'], 'score' => 0.9,
                        'components' => ['relevance' => 0.8, 'cosine' => 0.6, 'lexical' => 0.15],
                        'evidence' => ['lexical_matches' => str_contains(mb_strtolower($c['title']), 'khóa kéo') ? ['khóa kéo'] : []]];
                }

                return Http::response(['source_ref' => $body['source_ref'], 'suggestions' => $suggestions, 'rejected' => $rejected,
                    'deferred_refs' => [], 'metrics' => [], 'embedding' => ['cached' => 1], 'timings_ms' => []]);
            }

            return Http::response('unexpected', 500);
        });
    }

    private function seedSites(): void
    {
        $db = DB::connection(self::C);
        $articles = [
            [1, 1, 'Balo khóa kéo bền', 'vi'],
            [3, 1, 'Cách thay khóa kéo balo', 'vi'],
            [4, 1, 'Đầu khóa kéo kim loại', 'vi'],
            [5, 2, 'Khóa kéo site khác', 'vi'],
            [6, 1, 'Balo english title', 'en'],
            [7, 1, 'Khóa kéo nháp', 'vi'],
            [8, 1, 'Khóa kéo chưa có link', 'vi'],
        ];
        foreach ($articles as [$id, $site, $title, $lang]) {
            $db->table('articles')->insert(['id' => $id, 'site_id' => $site, 'title' => $title, 'language' => $lang,
                'body' => '<p>x</p>', 'document_version' => 6, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('publishing_article_states')->insert(['article_id' => $id,
                'publication_status' => $id === 7 ? 'draft' : 'published', 'published_at' => $id === 7 ? null : now()]);
            if ($id !== 8) {
                $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => 'wp_permalink',
                    'meta_value' => $id === 3 ? 'https://s1.test/cach-thay-khoa-keo' : "https://s{$site}.test/a{$id}"]);
            }
        }
        $db->table('seo_article_headings')->insert(['article_id' => 3, 'heading_text' => 'Đầu khóa kéo', 'level' => 2, 'sort_order' => 1]);
        $db->table('keywords')->insert([
            ['id' => 101, 'phrase' => 'khóa kéo', 'type' => 'normal', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 102, 'phrase' => 'vải oxford', 'type' => 'suggest', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 201, 'phrase' => 'quai đeo', 'type' => 'normal', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $db->table('keyword_meta')->insert([
            ['keyword_id' => 101, 'meta_key' => 'site.1.target_url', 'meta_value' => 'https://s1.test/old'],
            ['keyword_id' => 101, 'meta_key' => 'site.1.system_tag.vocabulary', 'meta_value' => '1'],
            ['keyword_id' => 102, 'meta_key' => 'site.1.system_tag.vocabulary', 'meta_value' => '1'],
            ['keyword_id' => 201, 'meta_key' => 'site.2.target_url', 'meta_value' => 'https://s2.test/q'],
        ]);
        $db->table('seo_keyword_group_keywords')->insert(['site_id' => 1, 'group_id' => 9, 'keyword_id' => 101, 'language' => 'vi', 'source' => 'semantic']);
    }

    private function createSchema(): void
    {
        $schema = Schema::connection(self::C);
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
            $t->unsignedInteger('document_version')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('publishing_article_states', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('platform')->default('primary');
            $t->string('publication_status')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_headings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('heading_text', 255);
            $t->string('heading_slug')->nullable();
            $t->unsignedTinyInteger('level')->default(2);
            $t->unsignedInteger('sort_order')->default(0);
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->timestamps();
        });
        $schema->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->string('phrase')->unique();
            $t->string('type')->default('normal');
            $t->string('source')->nullable();
            $t->boolean('source_locked')->default(false);
            $t->string('review_status')->default('active');
            $t->timestamps();
        });
        $schema->create('keyword_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('keyword_id')->index();
            $t->string('meta_key', 191);
            $t->longText('meta_value')->nullable();
            $t->timestamps();
            $t->unique(['keyword_id', 'meta_key']);
        });
        $schema->create('seo_site_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('keyword_id');
            $t->timestamps();
        });
        $schema->create('seo_keyword_group_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('language', 16)->default('');
            $t->string('source', 32)->default('semantic');
            $t->timestamps();
        });
        $schema->create('seo_link_maps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('keyword_id')->nullable();
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->unsignedBigInteger('target_article_id')->nullable();
            $t->string('target_external_url')->nullable();
            $t->string('anchor_text')->nullable();
            $t->string('link_type')->default('internal');
            $t->string('status')->default('active');
            $t->timestamps();
        });
        $migration = require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_03_120000_create_seo_semantic_tags.php';
        $migration->up();
        (require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_03_150000_create_seo_semantic_feedback.php')->up();
    }
}
