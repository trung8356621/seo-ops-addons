<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecision;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalBundle;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessTransport;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\StructuredRag\EvidenceContextBuilder;
use Omnichannel\Addons\AgentRuntime\StructuredRag\QueryUnderstandingService;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagPipeline;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRagResult;
use Omnichannel\Addons\AgentRuntime\StructuredRag\StructuredRetrievalPlanner;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Seo\Contracts\ResolvesSettingsPromptHook;
use PHPUnit\Framework\TestCase;

/**
 * V2.5 regression for Round 3 patterns F1–F4 and F10. Fixtures use neutral ids and phrases; behaviour must come from
 * the resolution rules, not from benchmark ids.
 */
final class StructuredRagV25ResolutionTest extends TestCase
{
    // ---- Query Understanding: explicit type, unknown type, publication filter -------------------------------

    public function test_explicit_type_word_before_quote_or_named_source_wins(): void
    {
        $qu = new QueryUnderstandingService();
        $keyword = $qu->understand('Tra cụm chính xác “  ZETA ALPHA  ” trong kho từ khóa của site. Chỉ trả topic và bài đã gắn.');
        $topic = $qu->understand('Chủ đề “may túi đeo” còn thiếu nội dung gì? Hãy ghép cụm từ khóa và các bài đã gắn.');

        self::assertSame('keyword', $keyword->parameters['entity_type']);
        self::assertSame('explicit', $keyword->parameters['entity_type_source']);
        self::assertSame('ZETA ALPHA', $keyword->parameters['entity_query']);
        self::assertSame('topic', $topic->parameters['entity_type']);
        self::assertSame('topic', $topic->resolutionTrace['explicit_type']);
    }

    public function test_quoted_span_without_type_is_not_defaulted_to_topic(): void
    {
        // Contains "topic" and "chủ đề" words elsewhere; Round 3 defaulted such spans to topic.
        $query = (new QueryUnderstandingService())->understand(
            'Tra chính xác cụm “: Hướng dẫn may túi vải tại nhà”. Nếu có, trả mã, topic và bài thực sự được liên kết; chủ đề nào cũng được.',
        );

        self::assertArrayNotHasKey('entity_type', $query->parameters);
        self::assertTrue($query->parameters['entity_discovery']);
        self::assertSame('unknown', $query->resolutionTrace['inferred_type']);
        self::assertTrue($query->requiresRetrieval);
        self::assertContains('keyword_inventory', (new StructuredRetrievalPlanner())->plan($query)->modules);
    }

    public function test_publication_filter_is_explicit_and_not_defaulted(): void
    {
        $qu = new QueryUnderstandingService();
        $bulk = $qu->understand('Tải cho tôi 125 bài xuất bản dưới dạng JSONL, mỗi dòng là một bài với tiêu đề và URL hoặc mã.');
        self::assertSame('published', $bulk->parameters['status']);
        self::assertSame('explicit', $bulk->parameters['status_source']);
        self::assertTrue($bulk->parameters['dataset_export']);

        self::assertSame('published', $qu->understand('Bỏ trang chức năng, bài nháp và bài chưa có điểm. Cho 5 bài điểm thấp nhất.')->parameters['status']);
        self::assertSame('draft', $qu->understand('Liệt kê 30 bài nháp của website.')->parameters['status']);
        self::assertSame('draft', $qu->understand('Liệt kê 30 bài chưa xuất bản.')->parameters['status']);
        $all = $qu->understand('Xuất 200 bài ở mọi trạng thái, kể cả bài nháp, dạng JSONL.');
        self::assertArrayNotHasKey('status', $all->parameters);
        self::assertSame('all', $all->parameters['status_scope']);
        self::assertArrayNotHasKey('status', $qu->understand('Website có bao nhiêu bài viết?')->parameters);
    }

    public function test_current_message_type_beats_history(): void
    {
        $query = (new QueryUnderstandingService())->understand('Vậy từ khóa “túi đeo chéo” này thuộc topic nào?', [
            ['role' => 'user', 'content' => 'Phân tích topic:12 và article:42'],
        ]);

        self::assertArrayNotHasKey('topic_ref', $query->parameters);
        self::assertArrayNotHasKey('article_ref', $query->parameters);
        self::assertSame('keyword', $query->parameters['entity_type']);
    }

    // ---- Entity resolution through the pipeline --------------------------------------------------------------

    public function test_unknown_type_exact_keyword_match_resolves_after_bounded_discovery(): void
    {
        $transport = new V25FixtureTransport([
            'keyword_inventory' => self::keywordExact('keyword:501', ': Hướng dẫn may túi vải tại nhà', [['topic_ref' => 'topic:70']]),
            'keywords' => self::topicLookup([]),
            'articles' => self::articleSearch([], 0),
            'topic:70' => ['topic' => ['topic_ref' => 'topic:70', 'focus_articles' => [['article_ref' => 'article:9', 'status' => 'published']]]],
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), 'Tra chính xác cụm “: Hướng dẫn may túi vải tại nhà”. Nếu có, trả mã keyword, topic và bài thực sự được liên kết.');
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('resolved', $trace['status']);
        self::assertSame('keyword:501', $trace['selected']['ref']);
        self::assertSame('keyword', $trace['inferred_type']);
        self::assertSame(['keyword', 'topic', 'article'], array_column($trace['lookup_sources'], 'type'));
        self::assertSame('keyword:501', $result->plan->parameters['keyword_ref']);
        self::assertContains('/keywords/topics/topic:70', $transport->paths, 'dependent topic step follows the stored membership');
        self::assertNotContains('entity_resolution:not_found', $result->limitations);
        self::assertSame('model_input_ready', $result->status);
    }

    public function test_explicit_type_not_found_reports_other_type_match_instead_of_silent_fallback(): void
    {
        $transport = new V25FixtureTransport([
            'keywords' => self::topicLookup([]),
            'keyword_inventory' => self::keywordExact('keyword:88', 'may túi đeo', []),
            'articles' => self::articleSearch([], 0),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), 'Chủ đề “may túi đeo” còn thiếu nội dung gì trong kho hiện có? Hãy ghép cụm từ khóa và các bài đã gắn.');
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('topic', $trace['explicit_type']);
        self::assertTrue($trace['cross_type_checked']);
        self::assertSame('resolved_other_type', $trace['status']);
        self::assertSame('keyword:88', $trace['selected']['ref']);
        self::assertContains('explicit_type_not_found:topic', $trace['limitations']);
        self::assertContains('entity_resolution:resolved_other_type', $result->limitations);
    }

    public function test_several_exact_matches_are_ambiguous_with_stable_refs_and_no_choice(): void
    {
        $transport = new V25FixtureTransport([
            'keyword_inventory' => self::keywordExact('keyword:3', 'balo laptop', []),
            'keywords' => self::topicLookup([['topic_ref' => 'topic:4', 'name' => 'Balo laptop']]),
            'articles' => self::articleSearch([], 0),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), 'Tra “balo laptop” giúp tôi, liên kết với bài nào?');
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('ambiguous', $trace['status']);
        self::assertNull($trace['selected']);
        self::assertSame(['keyword:3', 'topic:4'], array_column(array_filter($trace['candidates'], static fn (array $c): bool => $c['match'] === 'exact'), 'ref'));
        self::assertContains('exact_match_in_multiple_entity_types', $trace['limitations']);
        self::assertArrayNotHasKey('keyword_ref', $result->plan->parameters);
    }

    public function test_named_article_with_many_title_candidates_is_ambiguous_and_exact_title_resolves(): void
    {
        $many = new V25FixtureTransport(['articles' => self::articleSearch([
            ['article_ref' => 'article:20', 'title' => 'Balo quà tặng hội nghị', 'title_match' => 'contains'],
            ['article_ref' => 'article:21', 'title' => 'Mẫu balo quà tặng', 'title_match' => 'contains'],
        ], 0, 247)]);
        $result = $this->pipeline($many)->prepare(AgentProjectScope::site(6), 'Cho tôi xem những điểm on-page đáng kiểm tra của bài balo quà tặng.');
        self::assertSame('ambiguous', $result->understanding->resolutionTrace['status']);
        self::assertSame('article', $result->understanding->resolutionTrace['explicit_type']);
        self::assertSame(['article:20', 'article:21'], array_column($result->understanding->resolutionTrace['candidates'], 'ref'));

        $exact = new V25FixtureTransport([
            'articles' => self::articleSearch([['article_ref' => 'article:30', 'title' => 'Balo quà tặng', 'title_match' => 'exact']], 1, 5),
            'article:30' => ['article' => ['article_ref' => 'article:30', 'seo_score' => 44]],
        ]);
        $resolved = $this->pipeline($exact)->prepare(AgentProjectScope::site(6), 'Cho tôi xem những điểm on-page đáng kiểm tra của bài balo quà tặng.');
        self::assertSame('resolved', $resolved->understanding->resolutionTrace['status']);
        self::assertContains('/articles/article:30', $exact->paths);
    }

    public function test_not_found_only_after_all_sources_and_unavailable_source_is_unresolved(): void
    {
        $empty = new V25FixtureTransport([
            'keyword_inventory' => ['items' => [], 'lookup' => ['status' => 'not_found'], 'contains_candidates' => ['matched' => 0, 'items' => []], 'pagination' => ['total' => 0]],
            'keywords' => self::topicLookup([]),
            'articles' => self::articleSearch([], 0),
        ]);
        $notFound = $this->pipeline($empty)->prepare(AgentProjectScope::site(5), 'Tra “zzqa túi neutron 9v22” giúp tôi.');
        self::assertSame('not_found', $notFound->understanding->resolutionTrace['status']);
        self::assertCount(3, $notFound->understanding->resolutionTrace['lookup_sources']);

        $partial = new V25FixtureTransport([
            'keyword_inventory' => ['items' => [], 'lookup' => ['status' => 'not_found'], 'contains_candidates' => ['matched' => 0, 'items' => []], 'pagination' => ['total' => 0]],
            'articles' => self::articleSearch([], 0),
        ]);
        $unresolved = $this->pipeline($partial)->prepare(AgentProjectScope::site(5), 'Tra “zzqa túi neutron 9v22” giúp tôi.');
        self::assertSame('unresolved', $unresolved->understanding->resolutionTrace['status']);
        self::assertContains('lookup_source_unavailable:topic', $unresolved->understanding->resolutionTrace['limitations']);
    }

    // ---- Relationship-aware planner (F4) ---------------------------------------------------------------------

    public function test_unquoted_business_subject_uses_keyword_topic_article_chain_instead_of_landscape_scan(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [['keyword_ref' => 'keyword:13', 'phrase' => 'balo quà tặng', 'word_count' => 3]]]],
            'keyword_inventory' => self::keywordExact('keyword:13', 'balo quà tặng', [['topic_ref' => 'topic:300']]),
            'topic:300' => ['topic' => ['topic_ref' => 'topic:300', 'focus_articles' => [['article_ref' => 'article:7', 'status' => 'published']]]],
            'articles' => self::articleSearch([['article_ref' => 'article:7', 'title' => 'Balo quà tặng doanh nghiệp']], 1),
        ]);
        $result = $this->pipeline($transport)->prepare(
            AgentProjectScope::site(3),
            'Tôi muốn người mua doanh nghiệp hỏi báo giá balo quà tặng đặt may theo yêu cầu. Tìm tối đa hai cơ hội nội dung bằng cách ghép chủ đề đang quản lý với các bài phục vụ nhu cầu đặt hàng.',
        );
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('resolved', $trace['status']);
        self::assertSame('managed_keyword_mention', $trace['search_mode']);
        self::assertSame(['keyword_inventory:keyword:13', 'topics:topic:300'], $trace['dependent_steps']);
        self::assertNotContains('/keywords', $transport->paths, 'no full topic landscape scan for one subject');
        self::assertContains('/keywords/topics/topic:300', $transport->paths);
        // V2.5.1 (R4-01): the planned articles capability is completed in the entity scope, not dropped.
        self::assertSame(['task' => 'relationship_context', 'search' => 'balo quà tặng', 'limit' => '10'], $transport->queryFor('/articles'));
        $names = array_map(static fn (RetrievalSource $s): string => $s->name, $result->context->bundle->sources);
        self::assertSame(['keyword_inventory', 'articles', 'topics'], $names, 'raw mention lookup is summarised by the trace, articles fit the source budget');
    }

    public function test_token_coverage_candidates_are_followed_as_labelled_candidates_without_becoming_the_keyword(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => [
                'status' => 'not_found',
                'items' => [],
                'token_candidates' => ['status' => 'candidates', 'items' => [
                    ['keyword_ref' => 'keyword:41', 'phrase' => 'balo quà tặng doanh nghiệp', 'word_count' => 5, 'match' => 'all_keyword_words_in_message'],
                    ['keyword_ref' => 'keyword:42', 'phrase' => 'đặt may balo', 'word_count' => 3, 'match' => 'all_keyword_words_in_message'],
                    ['keyword_ref' => 'keyword:43', 'phrase' => 'balo quà tặng', 'word_count' => 3, 'match' => 'all_keyword_words_in_message'],
                ]],
            ]],
            'keyword_inventory' => self::keywordExact('keyword:41', 'balo quà tặng doanh nghiệp', [['topic_ref' => 'topic:8']]),
            'topic:8' => ['topic' => ['topic_ref' => 'topic:8', 'focus_articles' => [['article_ref' => 'article:2', 'status' => 'published']]]],
        ]);
        $result = $this->pipeline($transport)->prepare(
            AgentProjectScope::site(3),
            'Tôi muốn người mua doanh nghiệp hỏi báo giá balo quà tặng đặt may theo yêu cầu. Tìm cơ hội nội dung bằng cách ghép chủ đề đang quản lý với các bài phục vụ nhu cầu đặt hàng.',
        );
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('lexical_candidates', $trace['status']);
        self::assertSame(['keyword:41', 'keyword:42'], array_column($trace['selected'], 'ref'), 'bounded to two candidates');
        self::assertSame(['all_keyword_words_in_message', 'all_keyword_words_in_message'], array_column($trace['selected'], 'match'));
        self::assertArrayNotHasKey('keyword_ref', $result->plan->parameters, 'a candidate is never promoted to the resolved keyword');
        self::assertContains('entity_resolution:lexical_candidates', $result->limitations);
        self::assertContains('entity_resolution:no_verbatim_keyword_mention_using_token_coverage_candidates', $result->limitations);
        self::assertNotContains('/keywords', $transport->paths);
        self::assertContains('/keywords/topics/topic:8', $transport->paths);
    }

    public function test_no_mentioned_keyword_falls_back_to_plan_with_limitation(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'not_found', 'items' => []]],
            'articles' => ['articles' => [], 'pagination' => ['total' => 0]],
            'keywords' => ['topics' => [], 'pagination' => ['total' => 0]],
        ]);
        $result = $this->pipeline($transport)->prepare(
            AgentProjectScope::site(3),
            'Tìm cơ hội nội dung bằng cách ghép chủ đề đang quản lý với các bài phục vụ nhu cầu đặt hàng số lượng lớn.',
        );

        self::assertContains('entity_resolution:not_found', $result->limitations);
        self::assertContains('/keywords', $transport->paths);
    }

    // ---- V2.5.1 R4-01: retrieval completeness after entity resolution ---------------------------------------

    private const B2B = 'Tôi muốn khách doanh nghiệp hỏi báo giá túi tote canvas in logo số lượng lớn. Tìm tối đa hai cơ hội nội dung bằng cách ghép chủ đề đang quản lý với các bài/trang phục vụ nhu cầu đặt hàng; nếu chưa ghép được URL thì ghi rõ.';

    public function test_mention_resolution_completes_planned_articles_and_records_execution_with_evidence(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:71', 'phrase' => 'túi tote canvas', 'word_count' => 3, 'position' => 8],
            ]]],
            'keyword_inventory' => self::keywordExact('keyword:71', 'túi tote canvas', [['topic_ref' => 'topic:9']]),
            'topic:9' => ['topic' => ['topic_ref' => 'topic:9', 'focus_articles' => []]],
            'articles' => self::articleSearch([['article_ref' => 'article:31', 'title' => 'Túi tote canvas in logo']], 1),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(5), self::B2B);
        $execution = $result->understanding->resolutionTrace['retrieval_execution'];

        self::assertEqualsCanonicalizing(['keywords', 'articles'], $execution['planned']);
        self::assertSame(['keywords'], array_column($execution['skipped'], 'module'));
        self::assertSame('satisfied_by_entity_resolution', $execution['skipped'][0]['reason']);
        self::assertStringStartsWith('keyword_lookup.relationship_status=available', $execution['skipped'][0]['evidence']);
        $articles = array_values(array_filter($execution['executed'], static fn (array $e): bool => $e['module'] === 'articles'));
        self::assertSame(['plan_completion', 'entity', 'keyword:71', 1], [$articles[0]['stage'], $articles[0]['scope'], $articles[0]['subject_ref'], $articles[0]['returned']]);
        self::assertSame([], $execution['missing']);
        self::assertSame('túi tote canvas', $transport->queryFor('/articles')['search']);
        self::assertNotContains('/keywords', $transport->paths, 'no unconditional full-site scan');
        self::assertContains('articles', array_map(static fn (RetrievalSource $s): string => $s->name, $result->context->bundle->sources));
    }

    public function test_keyword_without_topic_membership_still_runs_articles_and_does_not_claim_site_has_none(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:72', 'phrase' => 'túi tote canvas', 'word_count' => 3, 'position' => 8],
            ]]],
            'keyword_inventory' => self::keywordExact('keyword:72', 'túi tote canvas', []),
            'articles' => self::articleSearch([['article_ref' => 'article:40', 'title' => 'Báo giá túi tote canvas']], 0, 3),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(5), self::B2B);

        self::assertContains('entity_resolution:mentioned_keyword_has_no_topic_membership', $result->limitations);
        self::assertContains('/articles', $transport->paths);
        self::assertSame([], $result->understanding->resolutionTrace['retrieval_execution']['missing']);
        self::assertNotContains('retrieval:articles:no_article_matched_resolved_subject', $result->limitations);
    }

    public function test_entity_scoped_articles_try_each_subject_then_report_missing_without_generic_fallback(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:73', 'phrase' => 'túi tote canvas', 'word_count' => 3, 'position' => 8],
                ['keyword_ref' => 'keyword:74', 'phrase' => 'in logo', 'word_count' => 2, 'position' => 11],
            ]]],
            'keyword_inventory' => self::keywordExact('keyword:73', 'túi tote canvas', []),
            'articles' => self::articleSearch([], 0, 0),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(5), self::B2B);
        $searches = array_column($transport->queriesFor('/articles'), 'search');

        self::assertSame(['túi tote canvas', 'in logo'], $searches, 'bounded: one attempt per resolved subject, no unscoped call');
        self::assertContains('retrieval:articles:no_article_matched_resolved_subject', $result->limitations);
        self::assertNotContains('/keywords', $transport->paths);
    }

    public function test_quoted_entity_resolution_keeps_relationship_only_articles_and_does_not_add_generic_calls(): void
    {
        $transport = new V25FixtureTransport([
            'keyword_inventory' => self::keywordExact('keyword:900', 'túi tote canvas', [['topic_ref' => 'topic:5']]),
            'keywords' => ['topics' => [], 'pagination' => ['total' => 0]],
            'articles' => self::articleSearch([], 0, 0),
            'topic:5' => ['topic' => ['topic_ref' => 'topic:5', 'focus_articles' => [['article_ref' => 'article:3', 'status' => 'published']]]],
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(5), 'Tra chính xác cụm “túi tote canvas”: trả mã keyword, topic và bài đã gắn.');
        $execution = $result->understanding->resolutionTrace['retrieval_execution'];
        $skips = array_column($execution['skipped'], 'reason', 'module');

        self::assertSame('resolved', $result->understanding->resolutionTrace['status']);
        self::assertSame('entity_articles_from_confirmed_relationship', $skips['articles']);
        self::assertSame(1, count(array_filter($transport->paths, static fn (string $p): bool => $p === '/articles')), 'only the bounded discovery lookup, no completion call');
    }

    // ---- V2.5.1 R4-02: implicit mention needs evidence of its role -----------------------------------------

    public function test_function_word_mention_outside_subject_clause_is_optional_and_never_fetched(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:75', 'phrase' => 'túi tote canvas', 'word_count' => 3, 'position' => 8],
                ['keyword_ref' => 'keyword:5000', 'phrase' => 'quản lý', 'word_count' => 2, 'position' => 33],
            ]]],
            'keyword_inventory' => self::keywordExact('keyword:75', 'túi tote canvas', []),
            'articles' => self::articleSearch([['article_ref' => 'article:1']], 1),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), self::B2B);
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('resolved', $trace['status']);
        self::assertSame(['keyword:75'], array_column($trace['selected'], 'ref'));
        self::assertSame([['ref' => 'keyword:5000', 'type' => 'keyword', 'label' => 'quản lý', 'match' => 'exact_phrase_in_message', 'reason' => 'outside_subject_clause']], $trace['optional_mentions']);
        self::assertSame('first_sentence_with_demand_cue', $trace['subject_clause']['rule']);
        self::assertNotContains('keyword:5000', array_column($transport->queriesFor('/keyword-inventory'), 'keyword_ref'));
        self::assertNotContains('quản lý', array_column($transport->queriesFor('/articles'), 'search'));
    }

    public function test_strategic_question_with_only_function_word_mentions_uses_site_wide_plan(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:5000', 'phrase' => 'quản lý', 'word_count' => 2, 'position' => 9],
            ]]],
            'keywords' => ['topics' => [['topic_ref' => 'topic:1']], 'pagination' => ['total' => 1]],
            'articles' => self::articleSearch([['article_ref' => 'article:1']], 0, 1),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), 'Tìm tối đa hai cơ hội nội dung bằng cách ghép chủ đề đang quản lý với các bài phục vụ nhu cầu đặt hàng của khách doanh nghiệp.');
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('not_found', $trace['status']);
        self::assertStringEndsWith('_before_relationship_instruction', $trace['subject_clause']['rule']);
        self::assertSame('keyword:5000', $trace['optional_mentions'][0]['ref']);
        self::assertArrayNotHasKey('keyword_ref', $result->plan->parameters, 'a strategic question is not narrowed to one entity');
        self::assertContains('/keywords', $transport->paths);
        self::assertArrayNotHasKey('search', $transport->queryFor('/articles'));
    }

    public function test_speaker_framing_mention_before_the_demand_cue_is_optional(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:5000', 'phrase' => 'quản lý', 'word_count' => 2, 'position' => 2],
            ], 'token_candidates' => ['items' => [
                ['keyword_ref' => 'keyword:5001', 'phrase' => 'quản lý nội dung', 'word_count' => 4],
            ]]]],
            'keywords' => ['topics' => [['topic_ref' => 'topic:1']], 'pagination' => ['total' => 1]],
            'articles' => self::articleSearch([['article_ref' => 'article:1']], 0, 1),
        ]);
        $result = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), 'Tôi đang quản lý nội dung và cần biết chủ đề nào phục vụ nhu cầu đặt hàng của khách doanh nghiệp tốt nhất. Ghép chủ đề đang quản lý với các bài/trang có sẵn.');
        $trace = $result->understanding->resolutionTrace;

        self::assertSame('not_found', $trace['status']);
        self::assertSame(['keyword:5000', 'keyword:5001'], array_column($trace['optional_mentions'], 'ref'));
        self::assertGreaterThan(2, $trace['subject_clause']['demand_object_from']);
        self::assertArrayNotHasKey('keyword_ref', $result->plan->parameters);
        self::assertContains('/keywords', $transport->paths, 'falls back to the site-wide strategic plan');
    }

    public function test_legacy_mention_without_position_is_located_by_first_occurrence(): void
    {
        $transport = new V25FixtureTransport([
            'mentions' => ['mentions' => ['status' => 'found', 'items' => [
                ['keyword_ref' => 'keyword:5000', 'phrase' => 'quản lý', 'word_count' => 2],
                ['keyword_ref' => 'keyword:76', 'phrase' => 'túi tote canvas', 'word_count' => 3],
            ]]],
            'keyword_inventory' => self::keywordExact('keyword:76', 'túi tote canvas', []),
            'articles' => self::articleSearch([['article_ref' => 'article:1']], 1),
        ]);
        $trace = $this->pipeline($transport)->prepare(AgentProjectScope::site(6), self::B2B)->understanding->resolutionTrace;

        self::assertSame(['keyword:76'], array_column($trace['selected'], 'ref'));
        self::assertSame(['keyword:5000'], array_column($trace['optional_mentions'], 'ref'));
    }

    // ---- V2.5.1 R4-04: typed reference status follows its scoped lookup ------------------------------------

    public function test_typed_reference_status_comes_from_the_scoped_lookup(): void
    {
        $missing = new V25FixtureTransport([
            'keyword_inventory?keyword:2147483000' => ['items' => [], 'lookup' => ['status' => 'not_found'], 'pagination' => ['total' => 0]],
        ]);
        $notFound = $this->pipeline($missing)->prepare(AgentProjectScope::site(6), 'Cho tôi biết keyword:2147483000 có thuộc đúng website này không, nếu không có thì ghi không tìm thấy.');
        $trace = $notFound->understanding->resolutionTrace;

        self::assertSame('not_found', $trace['status']);
        self::assertSame('scoped_lookup', $trace['verified_by']);
        self::assertSame('typed_reference_in_message_not_confirmed', $trace['selected']['reason']);
        self::assertContains('entity_resolution:typed_reference_not_found', $notFound->limitations);

        $foreign = new V25FixtureTransport(['keyword_inventory?keyword:77' => ['_http' => 404]]);
        self::assertSame('not_found', $this->pipeline($foreign)->prepare(AgentProjectScope::site(6), 'keyword:77 có trong kho từ khóa của site không?')->understanding->resolutionTrace['status']);

        $found = new V25FixtureTransport(['keyword_inventory?keyword:78' => self::keywordExact('keyword:78', 'túi tote', [])]);
        self::assertSame('resolved', $this->pipeline($found)->prepare(AgentProjectScope::site(6), 'keyword:78 có trong kho từ khóa của site không?')->understanding->resolutionTrace['status']);
    }

    // ---- V2.5.1 R4-03: lossless context dedupe ---------------------------------------------------------------

    public function test_context_builder_removes_derivable_duplicates_and_records_rules(): void
    {
        $edge = static fn (string $a): array => ['article_ref' => $a, 'type' => 'keyword_focus_article', 'status' => 'confirmed', 'provenance' => ['focus' => 'keyword_meta', 'topic_membership' => 'seo_topic_keywords']];
        $built = (new EvidenceContextBuilder())->build(new RetrievalBundle(AgentProjectScope::site(3), [
            new RetrievalSource('articles', 'ok', 'GET /articles?task=relationship_context', [
                'items' => [
                    ['article_ref' => 'article:1', 'reason_labels' => ['A', 'B'], 'reason_details' => [['code' => 'a', 'label' => 'A'], ['code' => 'b', 'label' => 'B']]],
                    ['article_ref' => 'article:2', 'reason_labels' => ['C'], 'reason_details' => [['code' => 'x', 'label' => 'X']]],
                ],
                'relationships' => ['edges' => [$edge('article:1'), $edge('article:2')]],
                'pagination' => ['total' => 2],
            ]),
        ]));
        $data = $built->bundle->sources[0]->data;

        self::assertArrayNotHasKey('reason_labels', $data['items'][0]);
        self::assertSame(['C'], $data['items'][1]['reason_labels'], 'kept when not derivable');
        self::assertSame(['focus' => 'keyword_meta', 'topic_membership' => 'seo_topic_keywords'], $data['relationships']['edge_provenance']);
        self::assertArrayNotHasKey('provenance', $data['relationships']['edges'][1]);
        self::assertSame(['items[].reason_labels' => 'equals reason_details[].label', 'relationships.edges[].provenance' => 'equals relationships.edge_provenance'], $data['_context_meta']['deduplicated']);
    }

    // ---- Pagination contract (F10) ---------------------------------------------------------------------------

    public function test_downstream_truncation_reports_delivered_count_and_offset_continuation_without_gap(): void
    {
        $rows = array_map(static fn (int $id): array => ['article_ref' => 'article:'.$id], range(1, 100));
        $built = (new EvidenceContextBuilder(maxRecordsPerList: 25))->build(new RetrievalBundle(AgentProjectScope::site(5), [
            new RetrievalSource('articles', 'ok', 'GET /articles?limit=100', [
                'articles' => $rows,
                'pagination' => ['requested' => 100, 'offset' => 200, 'returned' => 100, 'total' => 400, 'next_offset' => 300],
            ]),
        ]));
        $pagination = $built->bundle->sources[0]->data['pagination'];

        self::assertSame(25, $pagination['returned']);
        self::assertSame(100, $pagination['retrieved_count']);
        self::assertSame(25, $pagination['delivered_count']);
        self::assertSame(225, $pagination['next_offset']);
        self::assertTrue($pagination['has_more']);
    }

    public function test_step_builder_passes_page_offset_and_explicit_page_size(): void
    {
        $planner = new RetrievalPlanner();
        $decision = static fn (string $module, array $parameters): RetrievalDecision => new RetrievalDecision(true, 'factual', null, [], $module, [$module], $parameters, false, false, 'table', 'vi');
        $articles = $planner->plan($decision('articles', ['limit_max' => 25, 'offset' => 50, 'task' => 'high_score']), AgentProjectScope::site(5))->steps[0];
        $topics = $planner->plan($decision('topics', ['limit_max' => 25, 'limit_explicit' => true, 'page' => 3]), AgentProjectScope::site(5))->steps[0];
        $internalDefault = $planner->plan($decision('keywords', ['limit_max' => 10]), AgentProjectScope::site(5))->steps[0];

        self::assertSame(['task' => 'high_score', 'limit' => '25', 'offset' => '50'], $articles->query);
        self::assertSame(['per_page' => '25', 'page' => '3'], $topics->query);
        self::assertSame([], $internalDefault->query, 'internal plans keep the SEO Access default page size');
    }

    // ---- helpers ---------------------------------------------------------------------------------------------

    private function pipeline(V25FixtureTransport $transport): StructuredRagPipeline
    {
        return new StructuredRagPipeline(
            new QueryUnderstandingService(),
            new StructuredRetrievalPlanner(),
            new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
                $transport,
                new class implements SeoAccessCredential {
                    public function bearer(): ?string { return 'server-test-token'; }
                },
                new SeoAccessUrlPolicy(),
                'https://seo-ops.test',
            )),
            new EvidenceContextBuilder(maxSources: 5, maxRecordsPerList: 25, maxEvidenceBytes: 80_000),
            new AgentModelInputBuilder(promptBindings: new class implements ResolvesSettingsPromptHook {
                public function resolveSettingsHook(string $hookKey): SeoPrompt
                {
                    $prompt = new SeoPrompt();
                    $prompt->forceFill(['hook_key' => $hookKey, 'markdown_content' => 'Use only the structured retrieval evidence.']);

                    return $prompt;
                }
            }),
        );
    }

    /** @param list<array<string, string>> $topics */
    private static function keywordExact(string $ref, string $phrase, array $topics): array
    {
        return [
            'items' => [['keyword_ref' => $ref, 'phrase' => $phrase]],
            'lookup' => ['status' => 'found', 'relationship' => ['topics' => $topics, 'focus_articles' => []], 'relationship_status' => 'available'],
            'contains_candidates' => ['matched' => 1, 'items' => [['keyword_ref' => $ref, 'phrase' => $phrase]]],
            'pagination' => ['page' => 1, 'per_page' => 10, 'total' => 1, 'total_pages' => 1],
        ];
    }

    /** @param list<array<string, string>> $topics */
    private static function topicLookup(array $topics): array
    {
        return ['topics' => $topics, 'lookup' => ['status' => $topics === [] ? 'not_found' : 'found'], 'pagination' => ['total' => count($topics)]];
    }

    /** @param list<array<string, string>> $articles */
    private static function articleSearch(array $articles, int $exact, ?int $total = null): array
    {
        return [
            'articles' => $articles,
            'pagination' => ['offset' => 0, 'returned' => count($articles), 'total' => $total ?? count($articles)],
            'selection' => ['title_match' => ['exact' => $exact, 'contains' => $total ?? count($articles)]],
        ];
    }
}

/** Routes SEO Access GETs to fixtures by resource; unknown resources are unavailable. */
final class V25FixtureTransport implements SeoAccessTransport
{
    /** @var list<string> */
    public array $paths = [];

    /** @var list<array{path: string, query: array<string, mixed>}> */
    public array $calls = [];

    /** @param array<string, array<string, mixed>> $fixtures */
    public function __construct(private readonly array $fixtures) {}

    public function request(string $method, string $url, array $query = [], ?string $bearer = null, ?array $jsonBody = null): array
    {
        if ($method === 'POST') {
            return ['status' => 200, 'json' => ['data' => ['access_url' => 'https://seo-ops.test/api/v1/access/test', 'expires_at' => '2026-12-04T16:00:00+07:00']]];
        }
        $path = str_replace('/api/v1/access/test', '', (string) parse_url($url, PHP_URL_PATH));
        $this->paths[] = $path;
        $this->calls[] = ['path' => $path, 'query' => $query];
        if ($path === '/articles' && isset($query['search'], $this->fixtures['articles?search='.$query['search']])) {
            return ['status' => 200, 'json' => ['data' => $this->fixtures['articles?search='.$query['search']]]];
        }
        if ($path === '/keyword-inventory' && isset($query['keyword_ref'], $this->fixtures['keyword_inventory?'.$query['keyword_ref']])) {
            $fixture = $this->fixtures['keyword_inventory?'.$query['keyword_ref']];

            return isset($fixture['_http']) ? ['status' => $fixture['_http'], 'json' => ['message' => 'not found']] : ['status' => 200, 'json' => ['data' => $fixture]];
        }
        $key = match (true) {
            $path === '/keyword-inventory' && isset($query['mentioned_in']) => 'mentions',
            $path === '/keyword-inventory' => 'keyword_inventory',
            str_starts_with($path, '/keywords/topics/') => substr($path, strlen('/keywords/topics/')),
            str_starts_with($path, '/articles/') => substr($path, strlen('/articles/')),
            $path === '/keywords' => 'keywords',
            $path === '/articles' => 'articles',
            default => '',
        };
        $data = $this->fixtures[$key] ?? ['available' => false, 'reason' => 'fixture_unavailable'];

        return ['status' => 200, 'json' => ['data' => $data]];
    }

    /** @return array<string, mixed>|null query of the first call to $path */
    public function queryFor(string $path): ?array
    {
        foreach ($this->calls as $call) {
            if ($call['path'] === $path) {
                return $call['query'];
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function queriesFor(string $path): array
    {
        return array_values(array_map(static fn (array $c): array => $c['query'], array_filter($this->calls, static fn (array $c): bool => $c['path'] === $path)));
    }
}
