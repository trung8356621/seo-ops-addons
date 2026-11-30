<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\ContentPlanningIntelligenceService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentGenerationBatchPolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentPlanningSlotSplitter;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionPlannerService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionStructuredResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefInputBuilder;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefResultMapper;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class SharedPlanningBatchAndRewriteContractTest extends TestCase
{
    public function test_every_request_is_capped_at_five_results(): void
    {
        self::assertSame(5, NewContentGenerationBatchPolicy::MAX_ITEMS_PER_REQUEST);
        self::assertSame(5, NewContentGenerationBatchPolicy::clampToRequestCeiling(20));
        self::assertSame(3, NewContentGenerationBatchPolicy::clampToRequestCeiling(3));
        self::assertSame(1, NewContentGenerationBatchPolicy::clampToRequestCeiling(0));
        self::assertLessThanOrEqual(5, (new NewContentGenerationBatchPolicy)->resolveBatchSize(null, 'brief', 40)['batch_size']);

        $one = static fn (string $ref): array => ['cluster_ref' => $ref, 'cluster_name_snapshot' => $ref, 'target_dna_count' => 1];
        $twenty = array_map(static fn (int $i): array => $one('article:'.$i), range(1, 20));
        $batches = (new NewContentPlanningSlotSplitter)->split($twenty, NewContentGenerationBatchPolicy::MAX_ITEMS_PER_REQUEST);
        self::assertSame([5, 5, 5, 5], array_map(static fn (array $b): int => (int) $b['requested'], $batches));
        $seven = (new NewContentPlanningSlotSplitter)->split(array_slice($twenty, 0, 7), 5);
        self::assertSame([5, 2], array_map(static fn (array $b): int => (int) $b['requested'], $seven));
        self::assertSame('article:1', $seven[0]['note_items'][0]['cluster_ref']);

        // Planner loop clamps after oversampling too (source contract).
        $src = (string) file_get_contents((string) (new ReflectionClass(NewContentSuggestionPlannerService::class))->getFileName());
        self::assertStringContainsString('NewContentGenerationBatchPolicy::clampToRequestCeiling($batchSize)', $src);
    }

    public function test_create_brief_lists_each_note_item_once_without_losing_dna_business_data(): void
    {
        $brief = (new ContentPlanningIntelligenceService)->renderBrief($this->ctx(), [
            'quantity' => 2,
            'note_items' => [
                ['cluster_ref' => 'manual:a', 'source_type' => 'manual_seed', 'seed_text' => 'Seed A', 'target_dna_count' => 1, 'dna' => []],
                ['cluster_ref' => 'clu_b', 'cluster_name_snapshot' => 'Topic B', 'target_dna_count' => 2, 'dna' => [['phrase' => 'quà tặng', 'slots' => 1, 'placement' => 'after']]],
            ],
        ]);

        self::assertSame(1, substr_count($brief, 'Seed A'), 'Note item appears once (no duplicated per-item policy line).');
        self::assertStringNotContainsString('derive 1 additional useful', $brief);
        self::assertStringContainsString('Missing slots: 1', $brief);
        self::assertStringContainsString('Target DNA: 2', $brief);
        self::assertStringContainsString('quà tặng · placement=after', $brief);
        self::assertStringContainsString('DNA placement contract:', $brief);
        self::assertStringNotContainsString('DNA is guided BEFORE the base topic/keyword; placement=after → AFTER', $brief);
        self::assertStringContainsString('auto_dna v4', $brief);
        self::assertStringContainsString('cluster_ref exactly equal to one of: manual:a | clu_b', $brief);
        self::assertSame(1, substr_count($brief, 'OUTPUT CONTRACT — STRICT'), 'Single backend-owned output contract.');
    }

    public function test_output_contract_default_is_unchanged_and_rewrite_requires_one_per_ref(): void
    {
        $create = NewContentSuggestionStructuredResult::outputContractFooter('post', 3, ['a', 'b']);
        self::assertStringNotContainsString('EXACTLY ONE RESULT', $create);
        $rewrite = NewContentSuggestionStructuredResult::outputContractFooter('post', 2, ['article:1', 'article:2'], true);
        self::assertStringContainsString('EXACTLY ONE RESULT PER cluster_ref: return exactly 2 objects', $rewrite);
        self::assertStringStartsWith($create === '' ? '' : "\nOUTPUT CONTRACT", $rewrite);
    }

    public function test_rewrite_input_separates_existing_data_from_audit_reasons(): void
    {
        $task = new SeoProjectTask;
        $task->forceFill(['id' => 5, 'article_id' => 42, 'post_type' => 'post', 'title' => 'Old', 'keyword' => 'old kw']);
        $article = new SeoArticle;
        $article->forceFill(['id' => 42, 'title' => 'Balo cũ', 'body' => '<h2>Giới thiệu</h2><p>một hai ba bốn</p>']);

        $out = (new SeoAuditRewriteBriefInputBuilder)->build([[
            'task' => $task,
            'article' => $article,
            'item' => ['article_id' => 42, 'audit' => ['codes' => ['x'], 'labels' => ['Thiếu liên kết ngoài'], 'summary' => 'Rewrite: Thiếu liên kết ngoài.']],
            'focus_keyword' => 'balo cu',
            'permalink' => 'https://example.test/balo-cu',
            'seo_score' => 35,
        ]], 'example.test', 'vi', 'post');

        $brief = $out['brief'];
        self::assertSame(['article:42'], $out['allowed_refs']);
        self::assertSame(['article:42' => 5], $out['ref_to_task']);
        self::assertSame('1', $out['legacy_variables']['count']);
        self::assertSame($brief, $out['legacy_variables']['planning_context']);
        self::assertStringContainsString('Direction: rewrite_existing', $brief);
        self::assertStringContainsString("  Existing article data:\n  - URL: https://example.test/balo-cu\n  - Current title: Balo cũ\n  - Current focus keyword: balo cu\n  - Approx. word count: 5\n  - Current headings: H2 Giới thiệu", $brief);
        self::assertStringContainsString("  SEO Audit improvement reasons (diagnostics only — not the Content Brief):\n  - Thiếu liên kết ngoài\n  - SEO score: 35", $brief);
        self::assertStringNotContainsString('Rewrite: Thiếu liên kết ngoài.', $brief, 'Audit summary is never offered as brief.');
        self::assertStringContainsString('EXACTLY ONE RESULT PER cluster_ref', $brief);
    }

    public function test_result_mapper_requires_exactly_one_valid_result_per_article_ref(): void
    {
        $row = static fn (string $ref, string $kw): array => ['keyword' => $kw, 'suggested_title' => 'T '.$kw, 'description' => 'B '.$kw, 'cluster_ref' => $ref];
        $mapped = (new SeoAuditRewriteBriefResultMapper)->map(json_encode([
            $row('article:1', 'a'),
            $row('article:2', 'b'),
            $row('article:2', 'b2'),
            $row('article:9', 'foreign'),
            ['keyword' => 'c', 'suggested_title' => 'T c', 'description' => '', 'cluster_ref' => 'article:3'],
        ]), ['article:1', 'article:2', 'article:3', 'article:4']);

        self::assertSame(['article:1'], array_keys($mapped['results']));
        self::assertSame(SeoAuditRewriteBriefResultMapper::ERROR_DUPLICATE, $mapped['errors']['article:2']);
        self::assertSame(SeoAuditRewriteBriefResultMapper::ERROR_INVALID, $mapped['errors']['article:3']);
        self::assertSame(SeoAuditRewriteBriefResultMapper::ERROR_MISSING, $mapped['errors']['article:4']);
        self::assertArrayNotHasKey('article:9', $mapped['results']);
    }

    public function test_legacy_rewrite_canonical_input_is_byte_identical(): void
    {
        self::assertSame(
            "Tiêu đề bài hiện có: TOP 8 Balo dành cho dân đi phượt, du lịch chống nước tốt nhất\nTừ khóa chính: Balo dành cho dân đi phượt",
            ContentProjectTaskCanonicalInputBuilder::forRewrite([
                'post_title' => 'TOP 8 Balo dành cho dân đi phượt, du lịch chống nước tốt nhất',
                'focus_keyword' => 'Balo dành cho dân đi phượt',
                'secondary_description' => 'ignored for legacy rewrite',
            ]),
        );
        self::assertSame(
            'Ý tưởng: Balo mới'."\n".'Tiêu đề bài hiện có: Balo cũ'."\n".'Từ khóa chính: balo moi'."\n".'Mô tả: Brief.'."\n".'Loại sản phẩm: Balo',
            ContentProjectTaskCanonicalInputBuilder::forRewrite([
                ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_BRIEF_APPROVED => '1',
                ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_APPROVED_TITLE => 'Balo mới',
                ContentProjectTaskCanonicalInputBuilder::VAR_EXISTING_ARTICLE_TITLE => 'Balo cũ',
                'focus_keyword' => 'balo moi',
                'secondary_description' => 'Brief.',
                'loai_san_pham' => 'Balo',
                'rewrite_notes' => 'Rewrite: audit reason',
            ]),
        );
    }

    public function test_publish_uses_approved_title_but_keeps_article_identity_and_slug(): void
    {
        $article = new SeoArticle;
        $article->forceFill(['id' => 42, 'title' => 'Balo cũ', 'slug' => 'balo-cu']);
        $article->exists = true;
        $m = new ReflectionMethod(CreateArticlesFromTaskService::class, 'protectExistingArticleMetadata');
        $svc = (new ReflectionClass(CreateArticlesFromTaskService::class))->newInstanceWithoutConstructor();

        $approved = $m->invoke($svc, new TaskTestContext($article, false, 'id', [
            ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_BRIEF_APPROVED => '1',
            ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_APPROVED_TITLE => 'Balo mới',
        ], 's'));
        self::assertSame('Balo mới', $approved->variables['post_title']);
        self::assertSame('reviewed', $approved->variables['_item_title_protection']);
        self::assertSame('1', $approved->variables[PromptTestPublishService::VAR_PROTECT_METADATA]);
        self::assertSame(42, (int) $approved->article->id);

        $legacy = $m->invoke($svc, new TaskTestContext($article, false, 'id', [], 's'));
        self::assertSame('Balo cũ', $legacy->variables['post_title']);
        self::assertSame('existing_article', $legacy->variables['_item_title_protection']);
    }

    /**
     * @return array<string, mixed>
     */
    private function ctx(): array
    {
        return [
            'site' => ['id' => 1, 'domain' => 'example.com', 'primary_language' => 'vi'],
            'coverage' => ['covered' => 0, 'weakly_covered' => 0, 'uncovered' => 0, 'unknown' => 0],
            'principal_keywords' => [], 'clusters' => [], 'missing_directions' => [], 'existing_topics' => [],
            'planned_topics' => [], 'rejected_topics' => [], 'mcp_signals' => [], 'gsc_signals' => [], 'mcp_period' => null,
            'covered_keyword_norms' => [], 'planned_fingerprints' => [], 'rejected_fingerprints' => [],
            'diagnostics' => ['principal_keywords_count' => 0, 'cluster_count' => 0, 'missing_direction_count' => 0, 'mcp_period' => null, 'covered_keyword_count' => 0],
        ];
    }
}
