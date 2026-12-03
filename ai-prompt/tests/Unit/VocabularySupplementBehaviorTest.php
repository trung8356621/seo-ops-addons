<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner;
use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\DefaultSplitOutlinePromptsInstaller;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\InternalVocabularyAssembler;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementMerger;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlan;
use Omnichannel\Addons\AiPrompt\Services\Vocabulary\VocabularySupplementPlanner;
use Omnichannel\Addons\AiPrompt\Support\Vocabulary\VocabularyRelevanceFilter;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentVocabularySnapshot;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticRetrievalService;
use ReflectionClass;
use Tests\TestCase;

/**
 * Task 1B.2 — Vocabulary Supplement (behavioral): one Internal assembly per Generate turn, External only
 * fills free slots, cross-group dedupe that keeps Vietnamese diacritics, on-topic Domain entities, stats
 * on the final Vocabulary, and Native turn reuse through the signed snapshot.
 */
final class VocabularySupplementBehaviorTest extends TestCase
{
    private const OUTLINE = "# Túi giữ nhiệt in logo\n## Túi giữ nhiệt là gì\n## Chất liệu cách nhiệt\n## Báo giá túi giữ nhiệt";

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
        $this->domainLinks([]);

        $seo = Schema::connection('omi_seo_ai');
        foreach (['keyword_meta', 'keywords', 'article_meta', 'articles'] as $table) {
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

        config([
            'semantic.enabled' => true,
            'semantic.url' => 'http://semantic.test',
            'semantic.vocabulary_retrieval.enabled' => true,
        ]);
        $this->app->singleton(VocabularySemanticRetrievalService::class);
        if ($this->name() !== 'test_semantic_unavailable_keeps_external_path') {
            Http::fake(['*/v1/vocabulary/search' => Http::response(['namespace' => 'vocabulary:x:vi', 'hits' => []])]);
        }
    }

    // ---- 1. Internal empty / External full -------------------------------------------------------

    public function test_internal_empty_external_is_normalized_and_fully_accepted(): void
    {
        $runner = new RecordingBindingRunner([$this->outlineResult(), ['output' => $this->external([
            'Synonyms' => ['1. túi cách nhiệt', '"túi bảo ôn"', 'túi trữ lạnh.', 'túi giữ lạnh', 'túi đá'],
            'Long-tail Keywords' => ['túi giữ nhiệt in logo giá rẻ', 'túi giữ nhiệt đựng cơm văn phòng', 'túi giữ nhiệt size lớn', 'túi giữ nhiệt quà tặng', 'túi giữ nhiệt có quai'],
            'Semantic Keywords' => ['màng nhôm cách nhiệt', 'mút xốp PE', 'khóa kéo', 'vải oxford', 'đường may kín'],
            'Relevant Entities' => ['hộp cơm', 'bình nước', 'đá khô', 'thực phẩm tươi', 'sữa mẹ'],
            'Related Topics' => ['bảo quản thực phẩm', 'quà tặng doanh nghiệp', 'in logo lụa', 'dã ngoại', 'giao đồ ăn'],
            'Business Context Keywords' => ['xưởng sản xuất túi giữ nhiệt', 'đặt may số lượng lớn', 'in logo theo yêu cầu', 'báo giá túi giữ nhiệt', 'giao hàng toàn quốc'],
        ]), 'prompt_result_id' => 77]]);

        // No site/article → nothing internal (store empty): External works as before, but normalized.
        $result = $this->executor($runner)->execute($this->prompts(), $this->prompts()['outline_prompt'], ['input' => 'túi giữ nhiệt'], []);

        self::assertSame('completed', $result['status']);
        self::assertTrue($result['vocabulary_ai_invoked']);
        $stats = $result['vocabulary_supplement'];
        self::assertSame(0, $stats['internal_accepted']);
        self::assertSame(30, $stats['external_generated']);
        // No business evidence (no site) -> Business Context is not eligible: its 5 External items are dropped.
        self::assertSame(25, $stats['external_accepted']);
        self::assertSame(5, $stats['business_context_ineligible_rejected']);
        self::assertFalse($stats['business_context_eligible']);
        self::assertSame(25, $stats['final_count']);
        self::assertSame(1.0, $stats['external_ratio']);
        self::assertSame([], $stats['missing_slots_after_merge']);
        self::assertStringNotContainsString('Business Context Keywords', $result['sections']['vocabulary']);
        self::assertTrue($stats['external_called']);
        // Normalized: numbering, quotes and trailing punctuation stripped; canonical heading casing.
        self::assertStringContainsString("### Synonyms\n- túi cách nhiệt\n- túi bảo ôn\n- túi trữ lạnh\n", $result['sections']['vocabulary']);
        self::assertStringContainsString('### Long-tail keywords', $result['sections']['vocabulary']);
        self::assertSame($stats, $result['vocabulary_result']['supplement_stats']);
    }

    // ---- 2. Internal sufficient → no External call ----------------------------------------------

    public function test_internal_sufficient_skips_external_call(): void
    {
        $articleId = $this->articleWithVocabulary([
            'Synonyms' => ['ba lô', 'cặp đeo lưng'],
            'Long-tail keywords' => ['balo du lịch chống nước', 'balo du lịch 40 lít'],
            'Related topics' => ['chất liệu vải oxford', 'cách xếp đồ vào balo'],
            'Holonymy' => ['phụ kiện du lịch', 'đồ dùng cá nhân'],
        ]);
        $runner = new RecordingBindingRunner([$this->outlineResult()]);

        $result = $this->executor($runner)->execute(
            $this->prompts(), $this->prompts()['outline_prompt'],
            ['input' => 'balo du lịch', 'focus_keyword' => 'balo du lịch'],
            ['article_id' => $articleId, 'site_id' => $this->siteId],
        );

        self::assertSame('completed', $result['status']);
        self::assertFalse($result['vocabulary_ai_invoked']);
        self::assertCount(1, $runner->calls, 'only the Outline prompt ran');
        $stats = $result['vocabulary_supplement'];
        self::assertFalse($stats['external_called']);
        self::assertTrue($stats['external_skipped']);
        self::assertSame('internal_sufficient', $stats['external_skip_reason']);
        self::assertSame(0, $stats['external_accepted']);
        self::assertSame(1.0, $stats['internal_ratio']);
        self::assertSame($stats['final_count'], $stats['internal_accepted']);
        Http::assertSentCount(1); // one Semantic retrieval for the turn
    }

    // ---- 3. Internal partial → External supplements exact free slots -----------------------------

    public function test_internal_partial_external_fills_only_free_slots_and_gets_supplement_inputs(): void
    {
        $articleId = $this->articleWithVocabulary([
            'Synonyms' => ['túi cách nhiệt', 'túi bảo ôn'],
            'Long-tail keywords' => ['túi giữ nhiệt in logo theo yêu cầu'],
        ]);
        $runner = new RecordingBindingRunner([$this->outlineResult(), ['output' => $this->external([
            'Synonyms' => ['túi trữ lạnh', 'túi giữ lạnh', 'túi đá', 'túi thứ sáu', 'túi thứ bảy'],
            'Long-tail Keywords' => ['túi giữ nhiệt đựng cơm', 'túi giữ nhiệt size lớn'],
        ])]]);

        $result = $this->executor($runner)->execute(
            $this->prompts(), $this->prompts()['outline_prompt'],
            ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'],
            ['article_id' => $articleId, 'site_id' => $this->siteId],
        );

        $vocab = $result['sections']['vocabulary'];
        self::assertStringContainsString("### Synonyms\n- túi cách nhiệt\n- túi bảo ôn\n- túi trữ lạnh\n- túi giữ lạnh\n- túi đá\n", $vocab);
        self::assertStringNotContainsString('túi thứ sáu', $vocab);
        $stats = $result['vocabulary_supplement'];
        self::assertSame(2, $stats['slot_full_rejected']);
        self::assertSame(3, $stats['gaps_before_merge']['Synonyms']);
        self::assertArrayNotHasKey('Synonyms', $stats['missing_slots_after_merge']);
        self::assertSame(2, $stats['missing_slots_after_merge']['Long-tail keywords']);

        // The (new) prompt receives Internal, gaps and the avoid list; the outline as before.
        $vars = $runner->calls[1]['variables'];
        self::assertStringContainsString("### Synonyms\n- túi cách nhiệt", $vars['internal_vocabulary']);
        self::assertStringContainsString('- Synonyms: 3', $vars['vocabulary_gaps']);
        self::assertStringContainsString('- Long-tail keywords: 4', $vars['vocabulary_gaps']);
        self::assertStringContainsString('- túi bảo ôn', $vars['vocabulary_existing']);
        self::assertStringStartsWith(self::OUTLINE, $vars['outline']);
    }

    // ---- 4–6. Short / duplicate External, cross-group, Vietnamese diacritics ------------------------

    public function test_short_or_duplicate_external_keeps_internal_and_reports_missing_slots(): void
    {
        $plan = $this->plan(['Semantic keywords' => ['túi giữ nhiệt', 'túi cách nhiệt đựng cơm']]);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Semantic Keywords' => ['  TÚI   giữ nhiệt ', 'túi cách nhiệt - đựng cơm', "tu\u{0301}i ma\u{0300}ng nhôm"],
        ]));

        self::assertSame(['túi giữ nhiệt', 'túi cách nhiệt đựng cơm', 'túi màng nhôm'], $result->groups['Semantic keywords']);
        self::assertSame(1, $result->stats['exact_duplicate_rejected']);
        self::assertSame(1, $result->stats['near_duplicate_rejected']);
        self::assertSame(1, $result->stats['external_accepted']);
        self::assertSame(2, $result->stats['missing_slots_after_merge']['Semantic keywords']);
        self::assertSame(5, $result->stats['missing_slots_after_merge']['Synonyms']);
    }

    public function test_cross_group_duplicates_are_rejected_without_touching_internal(): void
    {
        $plan = $this->plan(['Semantic keywords' => ['túi giữ nhiệt'], 'Salient keywords' => ['túi giữ nhiệt']]);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Related Topics' => ['Túi giữ nhiệt', 'bảo quản thực phẩm'],
            'Relevant Entities' => ['bảo quản thực phẩm', 'hộp cơm'],
            'Notes' => ['ghi chú của model'],
        ]));

        // Internal (Focus in two groups by design) is never replaced or dropped.
        self::assertSame(['túi giữ nhiệt'], $result->groups['Salient keywords']);
        self::assertSame(['bảo quản thực phẩm'], $result->groups['Related topics']);
        self::assertSame(['hộp cơm'], $result->groups['Relevant entities']);
        self::assertSame(2, $result->stats['exact_duplicate_rejected']);
        self::assertSame(1, $result->stats['unassigned_rejected']);
        self::assertArrayNotHasKey('Notes', $result->groups);
    }

    public function test_vietnamese_phrases_differing_only_by_diacritics_are_not_duplicates(): void
    {
        $plan = $this->plan(['Semantic keywords' => ['túi may', 'xưởng may balo']]);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Semantic Keywords' => ['túi mây', 'Túi May', 'xương may balo', 'xưởng mây balo'],
        ]));

        self::assertSame(['túi may', 'xưởng may balo', 'túi mây', 'xương may balo', 'xưởng mây balo'], $result->groups['Semantic keywords']);
        self::assertSame(1, $result->stats['exact_duplicate_rejected']);
    }

    // ---- 7. Domain Context relevance -----------------------------------------------------------------

    public function test_irrelevant_domain_entities_are_dropped_and_identity_kept(): void
    {
        $this->domainLinks([
            'Xưởng May Cặp', 'Xưởng May Khẩu Trang', 'Xưởng May Túi Xách', 'Xưởng may túi xách nhựa dẻo',
            'Xưởng Sản Xuất Vali Kéo', 'cặp sách học sinh', 'Xưởng may túi xách du lịch', 'Xưởng May Túi Giữ Nhiệt',
        ], 'Công ty Balo Thiên Phú');

        $detailed = app(InternalVocabularyAssembler::class)->assembleDetailed(
            ['site_id' => $this->siteId],
            ['focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'],
            self::OUTLINE,
        );

        self::assertSame(['Xưởng May Túi Giữ Nhiệt'], $detailed['groups']['Relevant entities']);
        self::assertSame(['Công ty Balo Thiên Phú'], $detailed['groups']['Holonymy']);
        self::assertSame(['total' => 8, 'kept' => 1, 'business_evidence' => ['Xưởng May Túi Giữ Nhiệt']], $detailed['domain_links']);
        Http::assertSentCount(1); // the filter makes no Semantic call of its own
    }

    public function test_relevance_filter_drops_undecidable_candidates(): void
    {
        $filter = new VocabularyRelevanceFilter;
        $links = ['Xưởng May Cặp', 'Xưởng May Khẩu Trang', 'Xưởng May Túi Xách', 'Xưởng May'];

        self::assertSame([], $filter->filter($links, 'balo laptop chống sốc'));
        self::assertSame([], $filter->filter($links, ''));
        // Generic-only candidate needs all its tokens in context; "mây" never matches "may".
        self::assertSame(['Xưởng May Cặp', 'Xưởng May'], $filter->filter($links, 'xưởng may cặp da'));
        self::assertSame([], $filter->filter(['Xưởng mây tre'], 'may balo'));
    }

    // ---- 8. Semantic unavailable -----------------------------------------------------------------------

    public function test_semantic_unavailable_keeps_external_path(): void
    {
        Http::fake(['*' => Http::response(['detail' => 'boom'], 500)]);
        $runner = new RecordingBindingRunner([$this->outlineResult(), ['output' => $this->external([
            'Synonyms' => ['túi cách nhiệt', 'túi bảo ôn'],
            'Related Topics' => ['bảo quản thực phẩm', 'quà tặng doanh nghiệp', 'in logo lụa'],
        ])]]);

        $result = $this->executor($runner)->execute(
            $this->prompts(), $this->prompts()['outline_prompt'],
            ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt'],
            ['site_id' => $this->siteId],
        );

        self::assertSame('completed', $result['status']);
        self::assertTrue($result['vocabulary_supplement']['external_called']);
        self::assertSame(0, $result['vocabulary_supplement']['internal_sources']['vocabulary_retrieval']);
        self::assertSame(5, $result['vocabulary_supplement']['external_accepted']);
    }

    // ---- 9. Old and new prompt ---------------------------------------------------------------------------

    public function test_old_and_new_prompt_versions_both_compile_from_bound_variables(): void
    {
        $plan = $this->plan(['Synonyms' => ['túi cách nhiệt']]);
        $bound = $this->executor(new RecordingBindingRunner([]))
            ->bindVocabularyVariables(['input' => 'túi giữ nhiệt'], [], self::OUTLINE, $plan);
        $legacy = $this->executor(new RecordingBindingRunner([]))
            ->bindVocabularyVariables(['input' => 'túi giữ nhiệt'], [], self::OUTLINE);

        $draft = (string) file_get_contents(__DIR__.'/../Fixtures/Prompts/vocabulary-supplement-1b2-draft.md');
        foreach ([$draft, DefaultSplitOutlinePromptsInstaller::VOCABULARY_MARKDOWN] as $prompt) {
            preg_match_all('/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/', $prompt, $m);
            foreach (array_unique($m[1]) as $placeholder) {
                self::assertNotSame('', trim((string) ($bound[$placeholder] ?? '')), "{{{$placeholder}}} bound");
            }
        }
        // Old prompt path (no plan) is unchanged; new variables only added with a plan.
        self::assertArrayNotHasKey('internal_vocabulary', $legacy);
        self::assertSame(VocabularySupplementPlan::EMPTY_TEXT, $this->plan([])->promptVariables()['vocabulary_existing']);
        self::assertStringContainsString('{{internal_vocabulary}}', $draft);
        self::assertStringContainsString('6. **Business Context Keywords:**', $draft);
    }

    // ---- 10. Generator and Native ------------------------------------------------------------------------

    public function test_generator_and_native_produce_the_same_final_vocabulary_and_stats(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt', 'túi bảo ôn']]);
        $external = $this->external([
            'Synonyms' => ['túi trữ lạnh', 'Túi cách nhiệt'],
            'Related Topics' => ['bảo quản thực phẩm'],
        ]);
        $variables = ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'];

        $generator = $this->executor(new RecordingBindingRunner([$this->outlineResult(), ['output' => $external]]))->execute(
            $this->prompts(), $this->prompts()['outline_prompt'], $variables, ['article_id' => $articleId, 'site_id' => $this->siteId],
        );
        $native = $this->native()->finalVocabularyResult($this->base($articleId, $variables), $external, self::OUTLINE);

        self::assertSame($generator['sections']['vocabulary'], $native->markdown);
        self::assertSame($generator['vocabulary_supplement'], $native->stats);
    }

    // ---- 11–12. Native turn reuse / invalidation -------------------------------------------------------

    public function test_native_reuses_internal_vocabulary_within_the_turn(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt']]);
        $base = $this->base($articleId, ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt']);
        $native = $this->native();

        $vocabularyStep = $native->supplementPlan($base, self::OUTLINE);          // step_input(vocabulary)
        $writingStep = $native->supplementPlan($base, self::OUTLINE."\r\n", $vocabularyStep['snapshot']); // paid_writing
        $resultWrite = $native->supplementPlan($base, self::OUTLINE, $writingStep['snapshot']);          // result_write

        Http::assertSentCount(1);
        self::assertFalse($vocabularyStep['snapshot_reused']);
        self::assertSame('absent', $vocabularyStep['snapshot_status']);
        self::assertTrue($writingStep['snapshot_reused']);
        self::assertTrue($resultWrite['snapshot_reused']);
        self::assertSame($vocabularyStep['plan']->internalGroups, $resultWrite['plan']->internalGroups);
        self::assertSame($vocabularyStep['plan']->gaps, $resultWrite['plan']->gaps);
        self::assertSame($vocabularyStep['plan']->candidates, $resultWrite['plan']->candidates);

        // Same Internal set for the Vocabulary Prompt, the Writing Prompt and the Result Write.
        $prompt = $native->stepVariables($base, ExternalAgentGenerationInputService::STEP_VOCABULARY, self::OUTLINE, '', $writingStep['plan']);
        self::assertSame($vocabularyStep['plan']->internalMarkdown(), $prompt['internal_vocabulary']);
        Http::assertSentCount(1);
    }

    public function test_native_snapshot_is_invalidated_when_input_changes(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt']]);
        $otherArticle = $this->articleWithVocabulary(['Synonyms' => ['ba lô']]);
        $variables = ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt'];
        $native = $this->native();
        $first = $native->supplementPlan($this->base($articleId, $variables), self::OUTLINE);

        $cases = [
            'outline changed' => [$this->base($articleId, $variables), self::OUTLINE."\n## FAQ", $first['snapshot'], 'input_changed'],
            'focus changed' => [$this->base($articleId, ['focus_keyword' => 'túi giữ lạnh'] + $variables), self::OUTLINE, $first['snapshot'], 'input_changed'],
            'other article' => [$this->base($otherArticle, $variables), self::OUTLINE, $first['snapshot'], 'input_changed'],
            'tampered' => [$this->base($articleId, $variables), self::OUTLINE, $first['snapshot'].'x', 'invalid_signature'],
            'malformed' => [$this->base($articleId, $variables), self::OUTLINE, 'not-a-snapshot', 'malformed'],
        ];
        $calls = 1;
        foreach ($cases as $name => [$base, $outline, $snapshot, $status]) {
            $again = $native->supplementPlan($base, $outline, $snapshot);
            self::assertFalse($again['snapshot_reused'], $name);
            self::assertSame($status, $again['snapshot_status'], $name);
            Http::assertSentCount(++$calls);
        }
        self::assertSame(['ba lô'], $native->supplementPlan($this->base($otherArticle, $variables), self::OUTLINE, $first['snapshot'])['plan']->internalGroups['Synonyms']);

        $fingerprint = ExternalAgentVocabularySnapshot::fingerprint($this->base($articleId, $variables), self::OUTLINE);
        $expired = ExternalAgentVocabularySnapshot::decode($first['snapshot'], $fingerprint, time() + ExternalAgentVocabularySnapshot::TTL_SECONDS + 60);
        self::assertSame('expired', $expired['status']);
    }

    // ---- Final verification (Task 1 close) -----------------------------------------------------------

    public function test_item_preview_makes_no_semantic_call_and_keeps_field_shape(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt']]);

        $preview = $this->native()->internalVocabularyPreview($this->base($articleId, ['focus_keyword' => 'túi giữ nhiệt']));

        Http::assertNothingSent();
        foreach (['markdown', 'groups', 'sufficient', 'ai_step_required', 'gaps'] as $key) {
            self::assertArrayHasKey($key, $preview);
        }
        self::assertTrue($preview['preview']);
        self::assertFalse($preview['semantic_retrieval']);
        self::assertStringContainsString('túi cách nhiệt', $preview['markdown']);
    }

    public function test_native_turn_calls_semantic_once_across_vocabulary_writing_and_result_write(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt', 'túi bảo ôn']]);
        $base = $this->base($articleId, ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo']);
        $native = $this->native();
        $agentOutput = $this->external(['Synonyms' => ['túi trữ lạnh'], 'Related Topics' => ['bảo quản thực phẩm']]);

        $native->internalVocabularyPreview($base);                                   // project.object_item
        $vocab = $native->supplementPlan($base, self::OUTLINE);                      // step_input(vocabulary)
        $prompt = $native->stepVariables($base, ExternalAgentGenerationInputService::STEP_VOCABULARY, self::OUTLINE, '', $vocab['plan']);
        $writing = $native->supplementPlan($base, self::OUTLINE, $vocab['snapshot']); // step_input(paid_writing)
        $writingFinal = $native->finalVocabularyResult($base, $agentOutput, self::OUTLINE, $writing['plan']);
        $write = $native->supplementPlan($base, self::OUTLINE, $writing['snapshot']);  // article.result_write
        $writeFinal = $native->finalVocabularyResult($base, $agentOutput, self::OUTLINE, $write['plan']);

        Http::assertSentCount(1);
        self::assertSame([false, true, true], [$vocab['snapshot_reused'], $writing['snapshot_reused'], $write['snapshot_reused']]);
        self::assertSame($vocab['plan']->internalMarkdown(), $prompt['internal_vocabulary']);
        self::assertSame($writingFinal->markdown, $writeFinal->markdown);
        self::assertSame($writingFinal->stats, $writeFinal->stats);

        // Older agent: no snapshot anywhere → still correct, just one retrieval per call.
        $legacy = $native->finalVocabularyResult($base, $agentOutput, self::OUTLINE);
        self::assertSame($writeFinal->markdown, $legacy->markdown);
        self::assertSame('absent', $native->supplementPlan($base, self::OUTLINE, null)['snapshot_status']);
    }

    public function test_native_snapshot_is_invalidated_when_site_changes(): void
    {
        $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt']]);
        $variables = ['focus_keyword' => 'túi giữ nhiệt'];
        $first = $this->native()->supplementPlan($this->base($articleId, $variables), self::OUTLINE);
        $otherSite = ['site_id' => $this->siteId + 1] + $this->base($articleId, $variables);

        $again = $this->native()->supplementPlan($otherSite, self::OUTLINE, $first['snapshot']);

        self::assertSame('input_changed', $again['snapshot_status']);
        self::assertFalse($again['snapshot_reused']);
    }

    public function test_planner_never_skips_external_while_the_gate_is_not_satisfied(): void
    {
        $full = [];
        foreach (VocabularySupplementPlan::ASSIGNED_GROUPS as $group) {
            $full[$group] = array_map(static fn (int $i): string => "{$group} mục {$i}", range(1, 5));
        }
        $plan = $this->plan($full);
        // All six groups full ⇒ the Gate is satisfied (4 of its anchors are among them): no conflict.
        self::assertSame([], $plan->gaps);
        self::assertTrue($plan->sufficient);
        self::assertFalse($plan->externalRequired());

        // Gate not satisfied ⇒ External runs, even with no free slot left in the six groups.
        $forced = new VocabularySupplementPlan($full, false, [], 30);
        self::assertTrue($forced->externalRequired());
        self::assertNull($forced->skipReason());

        // Thin Internal ⇒ Gate fails ⇒ External required; Gate passes ⇒ skipped with that reason only.
        self::assertTrue($this->plan(['Semantic keywords' => ['túi giữ nhiệt']])->externalRequired());
        $sufficient = $this->plan([
            'Synonyms' => ['ba lô', 'cặp đeo lưng'], 'Long-tail keywords' => ['balo du lịch chống nước', 'balo du lịch 40 lít'],
            'Related topics' => ['chất liệu vải oxford', 'cách xếp đồ vào balo'], 'Holonymy' => ['phụ kiện du lịch', 'đồ dùng cá nhân'],
        ]);
        self::assertFalse($sufficient->externalRequired());
        self::assertSame('internal_sufficient', $sufficient->skipReason());
        self::assertNotSame([], $sufficient->gaps, 'free slots alone never force or skip External');
    }

    // ---- 13. Business Context eligibility (2026-12-03 hotfix) -----------------------------------------

    public function test_no_business_evidence_means_no_business_context_gap_and_no_external_trigger(): void
    {
        $fiveFull = [];
        foreach (['Synonyms', 'Long-tail keywords', 'Semantic keywords', 'Relevant entities', 'Related topics'] as $group) {
            $fiveFull[$group] = array_map(static fn (int $i): string => "{$group} mục {$i}", range(1, 5));
        }

        // Only Business Context "missing", no evidence → nothing to supplement, External not triggered.
        $plan = $this->plan($fiveFull);
        self::assertFalse($plan->businessContextEligible);
        self::assertSame([], $plan->gaps);
        self::assertSame(VocabularySupplementPlan::EMPTY_TEXT, $plan->gapsText());
        self::assertSame(VocabularySupplementPlan::EMPTY_TEXT, $plan->promptVariables()['vocabulary_business_evidence']);
        self::assertFalse($plan->externalRequired());
        $internalOnly = (new VocabularySupplementMerger)->internalOnly($plan);
        self::assertSame([], $internalOnly->stats['missing_slots_after_merge'], 'Business Context is not a required missing group');

        // Partial Internal, no evidence → other groups keep their gaps; Business Context gets none.
        $partial = $this->plan(['Synonyms' => ['túi cách nhiệt']]);
        self::assertArrayNotHasKey('Business Context Keywords', $partial->gaps);
        self::assertSame(4, $partial->gaps['Synonyms']);
        self::assertSame(5, $partial->gaps['Related topics']);
        self::assertTrue($partial->externalRequired(), 'the Gate (not Business Context) decides External');
    }

    public function test_model_business_context_is_dropped_when_not_eligible_but_other_groups_supplement(): void
    {
        $plan = $this->plan(['Synonyms' => ['túi cách nhiệt'], 'Related topics' => ['bảo quản thực phẩm']]);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Synonyms' => ['túi trữ lạnh', 'túi giữ lạnh'],
            'Related Topics' => ['dã ngoại cuối tuần'],
            'Business Context Keywords' => ['túi giữ nhiệt chính hãng', 'bảo hành 12 tháng', 'freeship toàn quốc', 'giá túi giữ nhiệt', 'đặt may số lượng lớn'],
        ]));

        self::assertArrayNotHasKey('Business Context Keywords', $result->groups);
        self::assertSame(5, $result->stats['business_context_ineligible_rejected']);
        self::assertSame(0, $result->stats['slot_full_rejected']);
        self::assertSame(['túi cách nhiệt', 'túi trữ lạnh', 'túi giữ lạnh'], $result->groups['Synonyms']);
        self::assertSame(['bảo quản thực phẩm', 'dã ngoại cuối tuần'], $result->groups['Related topics']);
        self::assertArrayNotHasKey('Business Context Keywords', $result->stats['missing_slots_after_merge']);
    }

    public function test_on_topic_domain_offerings_make_business_context_eligible(): void
    {
        $this->domainLinks(['Xưởng May Túi Giữ Nhiệt', 'Xưởng Sản Xuất Vali Kéo', 'cặp sách học sinh']);

        $plan = app(VocabularySupplementPlanner::class)->plan(
            ['site_id' => $this->siteId],
            ['focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'],
            self::OUTLINE,
        );

        self::assertTrue($plan->businessContextEligible);
        self::assertSame(['Xưởng May Túi Giữ Nhiệt'], $plan->businessEvidence, 'only on-topic offerings are evidence');
        self::assertSame(5, $plan->gaps['Business Context Keywords']);
        self::assertSame('- Xưởng May Túi Giữ Nhiệt', $plan->promptVariables()['vocabulary_business_evidence']);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Business Context Keywords' => ['xưởng may túi giữ nhiệt theo yêu cầu', 'may túi giữ nhiệt in logo'],
        ]));
        self::assertSame(['xưởng may túi giữ nhiệt theo yêu cầu', 'may túi giữ nhiệt in logo'], $result->groups['Business Context Keywords']);
        self::assertSame(0, $result->stats['business_context_ineligible_rejected']);
        self::assertSame(3, $result->stats['missing_slots_after_merge']['Business Context Keywords']);
    }

    public function test_verified_internal_business_context_is_kept_and_counts_as_evidence(): void
    {
        $plan = $this->plan(['Business Context Keywords' => ['đặt may túi giữ nhiệt số lượng lớn'], 'Synonyms' => ['túi cách nhiệt']]);

        self::assertTrue($plan->businessContextEligible);
        self::assertSame(['đặt may túi giữ nhiệt số lượng lớn'], $plan->businessEvidence);
        self::assertSame(4, $plan->gaps['Business Context Keywords']);

        $result = (new VocabularySupplementMerger)->merge($plan, $this->external([
            'Business Context Keywords' => ['xưởng may túi giữ nhiệt'],
        ]));
        self::assertSame(['đặt may túi giữ nhiệt số lượng lớn', 'xưởng may túi giữ nhiệt'], $result->groups['Business Context Keywords']);

        // Even with nothing accepted from External, verified internal Business Context is never dropped.
        $none = (new VocabularySupplementMerger)->internalOnly($plan);
        self::assertSame(['đặt may túi giữ nhiệt số lượng lớn'], $none->groups['Business Context Keywords']);
    }

    public function test_generator_and_native_share_the_business_context_contract(): void
    {
        $external = $this->external([
            'Synonyms' => ['túi trữ lạnh'],
            'Business Context Keywords' => ['xưởng may túi giữ nhiệt theo yêu cầu', 'freeship toàn quốc'],
        ]);
        $variables = ['input' => 'túi giữ nhiệt', 'focus_keyword' => 'túi giữ nhiệt', 'post_title' => 'Túi giữ nhiệt in logo'];

        foreach (['with evidence' => ['Xưởng May Túi Giữ Nhiệt'], 'no evidence' => []] as $case => $links) {
            $this->domainLinks($links);
            $articleId = $this->articleWithVocabulary(['Synonyms' => ['túi cách nhiệt']]);
            $base = $this->base($articleId, $variables);

            $generator = $this->executor(new RecordingBindingRunner([$this->outlineResult(), ['output' => $external]]))->execute(
                $this->prompts(), $this->prompts()['outline_prompt'], $variables, ['article_id' => $articleId, 'site_id' => $this->siteId],
            );
            $native = $this->native();
            $step = $native->supplementPlan($base, self::OUTLINE);
            $reused = $native->supplementPlan($base, self::OUTLINE, $step['snapshot']);
            $nativeFinal = $native->finalVocabularyResult($base, $external, self::OUTLINE, $reused['plan']);

            self::assertTrue($reused['snapshot_reused'], $case);
            self::assertSame($step['plan']->businessContextEligible, $reused['plan']->businessContextEligible, $case);
            self::assertSame($step['plan']->businessEvidence, $reused['plan']->businessEvidence, $case);
            self::assertSame($generator['sections']['vocabulary'], $nativeFinal->markdown, $case);
            self::assertSame($generator['vocabulary_supplement'], $nativeFinal->stats, $case);
            self::assertSame($links !== [], $nativeFinal->stats['business_context_eligible'], $case);
            self::assertSame($links === [] ? 2 : 0, $nativeFinal->stats['business_context_ineligible_rejected'], $case);
        }
    }

    // ---- helpers ------------------------------------------------------------------------------------------

    /** @param array<string, list<string>> $groups */
    private function plan(array $groups): VocabularySupplementPlan
    {
        return app(VocabularySupplementPlanner::class)->fromGroups($groups, array_sum(array_map('count', $groups)));
    }

    private function executor(PromptHookBindingRunner $runner): ArticleOutlineVocabularySplitExecutor
    {
        $settings = (new ReflectionClass(SeoCreateArticleSettingsService::class))->newInstanceWithoutConstructor();

        return new ArticleOutlineVocabularySplitExecutor($runner, $settings);
    }

    private function native(): ExternalAgentGenerationInputService
    {
        return (new ReflectionClass(ExternalAgentGenerationInputService::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function base(int $articleId, array $variables): array
    {
        return [
            'variables' => $variables,
            'article' => SeoArticle::query()->find($articleId),
            'site_id' => $this->siteId,
            'task_type' => null,
            'error' => null,
        ];
    }

    /** @return array{outline_prompt: SeoPrompt, vocabulary_prompt: SeoPrompt} */
    private function prompts(): array
    {
        $make = static function (int $id, string $hook, string $markdown): SeoPrompt {
            $prompt = new SeoPrompt;
            $prompt->forceFill(['id' => $id, 'hook_key' => $hook, 'hook_version' => '0.1.0', 'name' => 'p'.$id, 'markdown_content' => $markdown]);

            return $prompt;
        };

        return [
            'outline_prompt' => $make(22, ArticleOutlineVocabularySplitExecutor::OUTLINE_STRUCTURE_HOOK, DefaultSplitOutlinePromptsInstaller::OUTLINE_MARKDOWN),
            'vocabulary_prompt' => $make(23, ArticleOutlineVocabularySplitExecutor::VOCABULARY_HOOK, DefaultSplitOutlinePromptsInstaller::VOCABULARY_MARKDOWN),
        ];
    }

    /** @return array<string, mixed> */
    private function outlineResult(): array
    {
        return ['output' => self::OUTLINE."\n".str_repeat('nội dung ', 20), 'prompt_result_id' => 76];
    }

    /** @param array<string, list<string>> $groups */
    private function external(array $groups): string
    {
        $lines = [];
        foreach ($groups as $heading => $items) {
            $lines[] = '### '.$heading;
            foreach ($items as $item) {
                $lines[] = '- '.$item;
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<string, list<string>> $groups */
    private function articleWithVocabulary(array $groups): int
    {
        $db = DB::connection('omi_seo_ai');
        $id = (int) $db->table('articles')->insertGetId([
            'site_id' => $this->siteId, 'title' => 'Bài '.uniqid(), 'body' => '<p>Body</p>', 'language' => 'vi', 'status' => 'draft',
        ]);
        $db->table('article_meta')->insert([
            'article_id' => $id,
            'meta_key' => ArticleKeywordDistinctCounter::META_KEY,
            'meta_value' => json_encode($groups, JSON_UNESCAPED_UNICODE),
        ]);

        return $id;
    }

    /** @param list<string> $keywords */
    private function domainLinks(array $keywords, string $identity = 'Acme'): void
    {
        app()->instance(SiteDomainPromptContextService::class, SiteDomainPromptContextService::withTestPayload([
            'company_short_identity' => $identity,
            'links' => array_map(static fn (string $k): array => ['keyword' => $k, 'link' => 'https://example.test/'.md5($k)], $keywords),
        ]));
    }
}

final class RecordingBindingRunner implements PromptHookBindingRunner
{
    /** @var list<array{prompt: SeoPrompt, variables: array<string, mixed>}> */
    public array $calls = [];

    /** @param list<array<string, mixed>> $queue */
    public function __construct(private array $queue) {}

    public function execute(SeoPrompt $prompt, array $variables = [], array $contextExtras = [], array $previousOutputs = []): array
    {
        $this->calls[] = ['prompt' => $prompt, 'variables' => $variables];
        if ($this->queue === []) {
            throw new \RuntimeException('RecordingBindingRunner exhausted.');
        }

        return array_shift($this->queue);
    }
}
