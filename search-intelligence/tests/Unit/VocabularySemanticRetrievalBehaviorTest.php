<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Jobs\SyncVocabularySemanticIndexJob;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularyKeywordIngestionPolicy;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularyKeywordIntelligenceIngestionService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticIndexService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticRetrievalService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;
use Tests\TestCase;

/**
 * Task 1B.1 — Vocabulary Retrieval: PHP caller contract, index lifecycle, heading provenance, job dispatch.
 */
final class VocabularySemanticRetrievalBehaviorTest extends TestCase
{
    private const SITE = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $seo = Schema::connection('omi_seo_ai');
        foreach (['keyword_meta', 'keywords', 'seo_link_maps', 'articles'] as $table) {
            $seo->dropIfExists($table);
        }
        // Minimal tables read by Keyword::forSite() during ingestion.
        $seo->create('seo_link_maps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('keyword_id')->nullable();
            $table->unsignedBigInteger('source_article_id')->nullable();
            $table->unsignedBigInteger('target_article_id')->nullable();
            $table->string('link_type')->default('internal');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        $seo->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('title')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $seo->create('keywords', function (Blueprint $table): void {
            $table->id();
            $table->string('phrase');
            $table->string('type')->default('normal');
            $table->string('source')->nullable();
            $table->boolean('source_locked')->default(false);
            $table->string('review_status')->default('active');
            $table->string('target_url')->nullable();
            $table->timestamps();
        });
        $seo->create('keyword_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('keyword_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });

        config([
            'semantic.enabled' => true,
            'semantic.url' => 'http://semantic.test',
            'semantic.vocabulary_retrieval.enabled' => true,
        ]);
        foreach ([VocabularySemanticRetrievalService::class, VocabularySemanticIndexService::class, VocabularySystemTagService::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function test_retrieval_keeps_rank_filters_lost_tags_and_maps_groups(): void
    {
        $a = $this->keyword('túi giữ nhiệt in logo', tagged: true, evidence: ['heading', 'long_tail_keywords']);
        $b = $this->keyword('túi cách nhiệt', tagged: true, evidence: ['heading']);
        $c = $this->keyword('túi hết tag', tagged: false, evidence: ['semantic_keywords']);
        $d = $this->keyword('túi bảo quản', tagged: true, evidence: []);
        $other = $this->keyword('túi site khác', tagged: false, evidence: []);
        $this->tag($other, 99);
        Http::fake(['*/v1/vocabulary/search' => Http::response(['hits' => [
            ['ref' => (string) $b, 'score' => 0.91], ['ref' => (string) $c, 'score' => 0.9],
            ['ref' => (string) $a, 'score' => 0.88], ['ref' => (string) $other, 'score' => 0.87],
            ['ref' => (string) $d, 'score' => 0.8], ['ref' => (string) $a, 'score' => 0.7],
        ]])]);

        $hits = app(VocabularySemanticRetrievalService::class)->retrieve(self::SITE, 'Túi giữ nhiệt', 'context');

        self::assertSame([
            ['keyword_id' => $b, 'phrase' => 'túi cách nhiệt', 'score' => 0.91, 'heading' => 'Semantic keywords'],
            ['keyword_id' => $a, 'phrase' => 'túi giữ nhiệt in logo', 'score' => 0.88, 'heading' => 'Long-tail keywords'],
            ['keyword_id' => $d, 'phrase' => 'túi bảo quản', 'score' => 0.8, 'heading' => 'Semantic keywords'],
        ], $hits);
        Http::assertSent(static fn (Request $r): bool => $r->data()['scope_ref'] === '3' && $r->data()['query'] === 'Túi giữ nhiệt');
    }

    public function test_retrieval_fails_open(): void
    {
        $service = app(VocabularySemanticRetrievalService::class);

        Http::fake(['*' => Http::response('nope', 503)]);
        self::assertSame([], $service->retrieve(self::SITE, 'túi'));

        Http::fake(['*' => Http::response(['unexpected' => true])]);
        self::assertSame([], $service->retrieve(self::SITE, 'túi'));

        self::assertSame([], $service->retrieve(self::SITE, '   '));
        self::assertSame([], $service->retrieve(0, 'túi'));
        config(['semantic.enabled' => false]);
        self::assertSame([], $service->retrieve(self::SITE, 'túi'));
        // Only the invalid-payload call above reached the service (Http::fake() resets the recorder).
        Http::assertSentCount(1);
    }

    public function test_index_sync_sends_tagged_inventory_in_batches_then_prunes(): void
    {
        config(['semantic.vocabulary_retrieval.index_batch_size' => 2]);
        $ids = [];
        foreach (['túi một', 'túi hai', 'túi ba'] as $phrase) {
            $ids[] = $this->keyword($phrase, tagged: true, evidence: []);
        }
        $this->keyword('không tag', tagged: false, evidence: []);
        Http::fake([
            '*/v1/vocabulary/index' => Http::response(['unchanged' => 0, 'reused' => 1, 'embedded' => 1, 'written' => 2]),
            '*/v1/vocabulary/prune' => Http::response(['deleted' => 4]),
        ]);

        $stats = app(VocabularySemanticIndexService::class)->syncSite(self::SITE);

        self::assertSame(['site_id' => 3, 'tagged' => 3, 'batches' => 2, 'unchanged' => 0, 'reused' => 2, 'embedded' => 2, 'written' => 4, 'deleted' => 4], $stats);
        $sent = [];
        Http::assertSent(function (Request $r) use (&$sent): bool {
            $sent[] = [basename($r->url()), $r->data()];

            return true;
        });
        self::assertSame(['index', 'index', 'prune'], array_column($sent, 0));
        self::assertSame([['ref' => (string) $ids[0], 'text' => 'túi một'], ['ref' => (string) $ids[1], 'text' => 'túi hai']], $sent[0][1]['items']);
        self::assertSame(array_map('strval', $ids), $sent[2][1]['keep_refs']);
        self::assertSame('vi', $sent[2][1]['language']);
    }

    public function test_index_sync_prunes_everything_when_no_tag_remains(): void
    {
        Http::fake(['*/v1/vocabulary/prune' => Http::response(['deleted' => 7])]);

        $stats = app(VocabularySemanticIndexService::class)->syncSite(self::SITE);

        self::assertSame(0, $stats['batches']);
        self::assertSame(7, $stats['deleted']);
        Http::assertSent(static fn (Request $r): bool => $r->data()['keep_refs'] === []);
    }

    public function test_job_is_unique_per_site_on_seo_queue_and_noop_when_disabled(): void
    {
        $job = new SyncVocabularySemanticIndexJob(self::SITE);
        self::assertSame('vocabulary-semantic-index:3', $job->uniqueId());
        self::assertSame('seo', $job->queue);

        config(['semantic.vocabulary_retrieval.enabled' => false]);
        Http::fake();
        $job->handle(app(VocabularySemanticIndexService::class));
        Http::assertNothingSent();
    }

    public function test_heading_provenance_policy(): void
    {
        $policy = new VocabularyKeywordIngestionPolicy;

        self::assertSame('heading', $policy->resolveIngestionGroup('## Cách chọn túi giữ nhiệt'));
        self::assertSame('long_tail_keywords', $policy->resolveIngestionGroup('Long-tail keywords'));
        foreach (['Synonyms', 'Antonyms', 'LSI Keywords', 'Salient LSI keywords', 'Semantic LSI entities', 'Bigrams', 'N-grams', 'Business Context Keywords', ''] as $excluded) {
            self::assertNull($policy->resolveIngestionGroup($excluded), $excluded);
        }
        // Existing contract unchanged: headings are not a canonical classification.
        self::assertNull($policy->resolveCanonicalGroup('Cách chọn túi giữ nhiệt'));
        self::assertTrue($policy->isEnabled(VocabularyKeywordIngestionPolicy::GROUP_HEADING));
    }

    public function test_ingestion_stamps_heading_phrases_with_provenance_and_schedules_index_sync(): void
    {
        Queue::fake();
        $article = (new SeoArticle)->forceFill(['id' => 501, 'site_id' => self::SITE]);

        $feedback = app(VocabularyKeywordIntelligenceIngestionService::class)->ingestFromVocabularyGroups($article, [
            'Cách chọn túi giữ nhiệt' => ['túi giữ nhiệt văn phòng'],
            'Synonyms' => ['túi ủ nhiệt'],
        ], ['prompt_result_id' => 9]);

        self::assertSame(1, $feedback['ingested']);
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->where('phrase', 'túi giữ nhiệt văn phòng')->value('id');
        self::assertGreaterThan(0, $id);
        self::assertFalse(DB::connection('omi_seo_ai')->table('keywords')->where('phrase', 'túi ủ nhiệt')->exists());
        self::assertTrue(app(VocabularySystemTagService::class)->has(\Omnichannel\Addons\SearchFoundation\Models\Keyword::query()->findOrFail($id), self::SITE));
        $evidence = json_decode((string) DB::connection('omi_seo_ai')->table('keyword_meta')
            ->where('keyword_id', $id)->where('meta_key', 'site.3.vocab_evidence.heading')->value('meta_value'), true);
        self::assertSame('heading', $evidence[0]['vocabulary_group']);
        self::assertSame('cách chọn túi giữ nhiệt', $evidence[0]['heading']);
        self::assertSame(501, $evidence[0]['article_id']);

        Queue::assertPushed(SyncVocabularySemanticIndexJob::class, static fn (SyncVocabularySemanticIndexJob $j): bool => $j->siteId === self::SITE);

        // Idempotent re-run: duplicate keyword, no new row, tag kept.
        app(VocabularyKeywordIntelligenceIngestionService::class)->ingestFromVocabularyGroups($article, [
            'Cách chọn túi giữ nhiệt' => ['túi giữ nhiệt văn phòng'],
        ]);
        self::assertSame(1, DB::connection('omi_seo_ai')->table('keywords')->where('phrase', 'túi giữ nhiệt văn phòng')->count());
    }

    public function test_ingestion_does_not_schedule_sync_when_retrieval_is_disabled(): void
    {
        config(['semantic.vocabulary_retrieval.enabled' => false]);
        Queue::fake();
        $article = (new SeoArticle)->forceFill(['id' => 502, 'site_id' => self::SITE]);

        app(VocabularyKeywordIntelligenceIngestionService::class)->ingestFromVocabularyGroups($article, [
            'Related topics' => ['bảo quản thực phẩm'],
        ]);

        Queue::assertNothingPushed();
    }

    /**
     * @param  list<string>  $evidence
     */
    private function keyword(string $phrase, bool $tagged, array $evidence): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => $phrase, 'type' => 'suggest']);
        if ($tagged) {
            $this->tag($id, self::SITE);
        }
        foreach ($evidence as $group) {
            DB::connection('omi_seo_ai')->table('keyword_meta')->insert([
                'keyword_id' => $id,
                'meta_key' => 'site.'.self::SITE.'.vocab_evidence.'.$group,
                'meta_value' => json_encode([['vocabulary_group' => $group]]),
            ]);
        }

        return $id;
    }

    private function tag(int $keywordId, int $siteId): void
    {
        DB::connection('omi_seo_ai')->table('keyword_meta')->insert([
            'keyword_id' => $keywordId,
            'meta_key' => KeywordMetaKey::siteSystemTagVocabulary($siteId),
            'meta_value' => '1',
        ]);
    }
}
