<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\InternalVocabularyAssembler;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySufficiencyGate;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyMarkdownCodec;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticRetrievalService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySystemTagService;
use ReflectionClass;
use Tests\TestCase;

/**
 * Task 1B.0 — Vocabulary Pipeline Correctness (behavioral), updated for Task 1B.1:
 * the keyword_score Site Keyword source is replaced by Semantic retrieval over the Vocabulary System Tag.
 */
final class InternalVocabularyPipelineCorrectnessTest extends TestCase
{
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();

        $core = (new Site)->getConnectionName();
        Schema::connection($core)->dropIfExists('sites');
        Schema::connection($core)->create('sites', function (Blueprint $table): void {
            $table->id();
            $table->string('domain');
            $table->softDeletes();
            $table->timestamps();
        });
        $this->siteId = (int) Site::query()->create(['domain' => 'example.test'])->id;

        app()->instance(SiteDomainPromptContextService::class, SiteDomainPromptContextService::withTestPayload([
            'company_short_identity' => 'Acme Industrial',
            'links' => [['keyword' => 'precision metal fabrication', 'link' => 'https://example.test/fabrication']],
        ]));

        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_site_keywords', 'keyword_meta', 'keywords', 'article_meta', 'articles'] as $table) {
            $seo->dropIfExists($table);
        }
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
        $seo->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('title')->nullable();
            $table->longText('body')->nullable();
            $table->string('language')->nullable();
            $table->string('status')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $seo->create('article_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->string('meta_key');
            $table->longText('meta_value')->nullable();
            $table->timestamps();
        });
        // Legacy table kept present to prove the keyword_score source is no longer read.
        $seo->create('seo_site_keywords', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->unsignedBigInteger('keyword_id');
            $table->string('phrase_kind', 32)->nullable();
            $table->boolean('is_seo_keyword')->default(true);
            $table->decimal('keyword_score', 6, 4)->default(0);
            $table->timestamps();
        });

        config([
            'semantic.enabled' => true,
            'semantic.url' => 'http://semantic.test',
            'semantic.vocabulary_retrieval.enabled' => true,
        ]);
        $this->app->singleton(VocabularySemanticRetrievalService::class);
    }

    public function test_failing_source_is_logged_with_context_and_no_longer_erases_other_groups(): void
    {
        // article_meta source throws (table missing) — the other sources must survive and the failure is logged.
        $articleId = $this->article('Industrial fabrication', '<p>Body</p>');
        Schema::connection('omi_seo_ai')->drop('article_meta');
        Http::fake(['*' => Http::response(['hits' => []])]);
        Log::spy();

        $groups = app(InternalVocabularyAssembler::class)
            ->assemble(['article_id' => $articleId, 'site_id' => $this->siteId], ['focus_keyword' => 'industrial fabrication']);

        self::assertSame(['industrial fabrication'], $groups['Semantic keywords']);
        self::assertSame(['industrial fabrication'], $groups['Salient keywords']);
        self::assertSame(['precision metal fabrication'], $groups['Relevant entities']);
        self::assertSame(['Acme Industrial'], $groups['Holonymy']);

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($articleId): bool {
            return $message === 'Internal vocabulary source failed'
                && $context['source'] === 'article_meta'
                && $context['site_id'] === $this->siteId
                && $context['article_id'] === $articleId
                && is_string($context['exception']) && $context['exception'] !== ''
                && mb_strlen((string) $context['message']) <= 300
                && array_keys($context) === ['source', 'article_id', 'site_id', 'exception', 'message', 'at'];
        });
    }

    public function test_semantic_retrieval_replaces_site_keyword_source_and_keeps_canonical_headings(): void
    {
        $this->legacySiteKeyword('balo du lịch keyword score cao', 0.99);
        $longTail = $this->taggedKeyword('túi giữ nhiệt in logo theo yêu cầu', 'long_tail_keywords');
        $heading = $this->taggedKeyword('túi cách nhiệt đựng cơm', 'heading');
        $related = $this->taggedKeyword('bảo quản thực phẩm', 'related_topics');
        $untagged = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => 'túi đã mất tag']);
        $articleId = $this->article('Túi giữ nhiệt in logo', '<p>Body</p>');
        $this->fakeSearch([$longTail, $heading, $untagged, $related]);

        $groups = app(InternalVocabularyAssembler::class)->assemble(
            ['article_id' => $articleId, 'site_id' => $this->siteId],
            ['focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'],
            "## Túi giữ nhiệt là gì\nghi chú\n### **Chất liệu cách nhiệt**",
        );

        self::assertSame(['túi giữ nhiệt in logo theo yêu cầu'], $groups['Long-tail keywords']);
        self::assertSame(['túi giữ nhiệt', 'túi cách nhiệt đựng cơm'], $groups['Semantic keywords']);
        self::assertSame(['bảo quản thực phẩm'], $groups['Related topics']);
        $all = array_merge(...array_values($groups));
        self::assertNotContains('túi đã mất tag', $all);
        self::assertNotContains('balo du lịch keyword score cao', $all);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return str_ends_with($request->url(), '/v1/vocabulary/search')
                && $body['scope_ref'] === (string) $this->siteId
                && $body['query'] === 'túi giữ nhiệt'
                && $body['context_text'] === "Túi giữ nhiệt in logo\nTúi giữ nhiệt là gì\nChất liệu cách nhiệt"
                && $body['floor'] === 0.70 && $body['margin'] === 0.12 && $body['dup_cosine'] === 0.90
                && $body['guard'] === true && $body['guard_bypass_score'] === 0.85
                && $body['top_k'] === 50 && $body['limit'] === 20;
        });
    }

    public function test_vocabulary_thresholds_are_configurable(): void
    {
        config(['semantic.vocabulary_retrieval.floor' => 0.75, 'semantic.vocabulary_retrieval.limit' => 12]);
        $this->fakeSearch([]);

        app(InternalVocabularyAssembler::class)->assemble(['site_id' => $this->siteId], ['focus_keyword' => 'túi vải']);

        Http::assertSent(static fn (Request $r): bool => $r->data()['floor'] === 0.75 && $r->data()['limit'] === 12);
    }

    public function test_semantic_error_or_empty_inventory_keeps_external_vocabulary_path(): void
    {
        $this->taggedKeyword('túi cách nhiệt đựng cơm', 'semantic_keywords');
        Log::spy();

        foreach ([Http::response(['detail' => 'boom'], 500), Http::response(['hits' => []])] as $response) {
            Http::fake(['*' => $response]);
            $groups = app(InternalVocabularyAssembler::class)
                ->assemble(['site_id' => $this->siteId], ['focus_keyword' => 'túi giữ nhiệt']);

            self::assertSame(['túi giữ nhiệt'], $groups['Semantic keywords']);
            self::assertSame(['Acme Industrial'], $groups['Holonymy']);
            // Thin internal set → the gate keeps the AI (External) Vocabulary step.
            self::assertFalse(app(VocabularySufficiencyGate::class)->isSufficient($groups));
        }

        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context): bool => $message === 'Vocabulary semantic retrieval unavailable'
                && $context['reason'] === 'search_failed' && ! array_key_exists('query', $context),
        );
    }

    public function test_disabled_retrieval_makes_no_semantic_call(): void
    {
        config(['semantic.vocabulary_retrieval.enabled' => false]);
        Http::fake();

        $groups = app(InternalVocabularyAssembler::class)
            ->assemble(['site_id' => $this->siteId], ['focus_keyword' => 'túi giữ nhiệt']);

        self::assertSame(['túi giữ nhiệt'], $groups['Semantic keywords']);
        Http::assertNothingSent();
    }

    public function test_new_article_without_vocabulary_metadata_on_site_without_vocabulary_tag(): void
    {
        $this->fakeSearch([]);
        $articleId = $this->article('Balo du lịch', '<p>Nội dung balo du lịch.</p>');

        $groups = $this->assembleForArticle($articleId, 'balo du lịch');

        self::assertSame(['balo du lịch'], $groups['Semantic keywords']);
        self::assertArrayNotHasKey('Synonyms', $groups);
        self::assertFalse(app(VocabularySufficiencyGate::class)->isSufficient($groups));
    }

    public function test_old_article_with_vocabulary_metadata_is_reused_first(): void
    {
        $this->fakeSearch([]);
        $articleId = $this->article('Balo du lịch', '<p>Body</p>');
        DB::connection('omi_seo_ai')->table('article_meta')->insert([
            'article_id' => $articleId,
            'meta_key' => ArticleKeywordDistinctCounter::META_KEY,
            'meta_value' => json_encode([
                'Synonyms' => ['ba lô', 'cặp đeo lưng'],
                'Long-tail keywords' => ['balo du lịch chống nước', 'balo du lịch 40 lít'],
                'Related topics' => ['chất liệu vải oxford', 'cách xếp đồ vào balo'],
                'Holonymy' => ['phụ kiện du lịch', 'đồ dùng cá nhân'],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $groups = $this->assembleForArticle($articleId, 'balo du lịch');

        self::assertSame(['ba lô', 'cặp đeo lưng'], $groups['Synonyms']);
        self::assertSame(['balo du lịch chống nước', 'balo du lịch 40 lít'], array_slice($groups['Long-tail keywords'], 0, 2));
        self::assertSame(['phụ kiện du lịch', 'đồ dùng cá nhân', 'Acme Industrial'], $groups['Holonymy']);
    }

    public function test_article_without_metadata_reads_only_content_matched_vocabulary_tags(): void
    {
        $this->fakeSearch([]);
        $this->app->singleton(VocabularySystemTagService::class);
        $articleId = $this->article('Balo du lịch', '<p>Chọn balo chống nước và vải oxford bền.</p>');
        foreach (['balo chống nước', 'vải oxford', 'túi tote canvas'] as $phrase) {
            $this->taggedKeyword($phrase, null);
        }

        $groups = $this->assembleForArticle($articleId, 'balo du lịch');

        self::assertContains('balo chống nước', $groups['Semantic keywords']);
        self::assertContains('vải oxford', $groups['Semantic keywords']);
        self::assertNotContains('túi tote canvas', array_merge(...array_values($groups)));
    }

    public function test_generator_and_native_agent_share_the_same_retrieval(): void
    {
        $hit = $this->taggedKeyword('balo du lịch chống nước', 'long_tail_keywords');
        $articleId = $this->article('Balo du lịch', '<p>Body</p>');
        $variables = ['focus_keyword' => 'balo du lịch giá tốt'];
        $this->fakeSearch([$hit]);

        $generator = app(InternalVocabularyAssembler::class)
            ->assemble(['article_id' => $articleId, 'site_id' => $this->siteId], $variables);

        $external = (new ReflectionClass(ExternalAgentGenerationInputService::class))->newInstanceWithoutConstructor();
        $native = $external->internalVocabulary([
            'variables' => $variables,
            'article' => \Omnichannel\Addons\Content\Models\SeoArticle::query()->find($articleId),
            'site_id' => $this->siteId,
            'error' => null,
        ]);

        self::assertSame(['balo du lịch chống nước'], $generator['Long-tail keywords']);
        self::assertSame(count($generator), $native['groups']);
        self::assertSame(app(VocabularyMarkdownCodec::class)->render($generator), $native['markdown']);
        // One Semantic call per assembly; Native has no outline → Title-only guard context.
        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $r): bool => $r->data()['context_text'] === 'Balo du lịch');
    }

    /**
     * @param  list<int>  $keywordIds
     */
    private function fakeSearch(array $keywordIds): void
    {
        $hits = [];
        foreach (array_values($keywordIds) as $i => $id) {
            $hits[] = ['ref' => (string) $id, 'score' => round(0.9 - $i * 0.02, 4), 'guard' => 'overlap'];
        }
        Http::fake(['*/v1/vocabulary/search' => Http::response(['namespace' => 'vocabulary:x:vi', 'hits' => $hits])]);
    }

    private function taggedKeyword(string $phrase, ?string $evidenceGroup): int
    {
        $db = DB::connection('omi_seo_ai');
        $id = (int) $db->table('keywords')->insertGetId(['phrase' => $phrase, 'type' => 'suggest', 'source' => 'ai_generated']);
        $db->table('keyword_meta')->insert([
            'keyword_id' => $id,
            'meta_key' => KeywordMetaKey::siteSystemTagVocabulary($this->siteId),
            'meta_value' => '1',
        ]);
        if ($evidenceGroup !== null) {
            $db->table('keyword_meta')->insert([
                'keyword_id' => $id,
                'meta_key' => 'site.'.$this->siteId.'.vocab_evidence.'.$evidenceGroup,
                'meta_value' => json_encode([['article_id' => 1, 'vocabulary_group' => $evidenceGroup]]),
            ]);
        }

        return $id;
    }

    private function legacySiteKeyword(string $phrase, float $score): void
    {
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => $phrase]);
        DB::connection('omi_seo_ai')->table('seo_site_keywords')->insert([
            'site_id' => $this->siteId,
            'keyword_id' => $id,
            'phrase_kind' => 'keyword_phrase',
            'is_seo_keyword' => true,
            'keyword_score' => $score,
        ]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function assembleForArticle(int $articleId, string $focus): array
    {
        return app(InternalVocabularyAssembler::class)
            ->assemble(['article_id' => $articleId, 'site_id' => $this->siteId], ['focus_keyword' => $focus]);
    }

    private function article(string $title, string $body): int
    {
        return (int) DB::connection('omi_seo_ai')->table('articles')->insertGetId([
            'site_id' => $this->siteId,
            'title' => $title,
            'body' => $body,
            'language' => 'vi',
            'status' => 'draft',
        ]);
    }
}
