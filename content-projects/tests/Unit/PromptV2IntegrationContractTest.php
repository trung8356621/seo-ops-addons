<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\AiPrompt\DataTransfer\ModelContextCapability;
use Omnichannel\Addons\AiPrompt\PromptBudget\KeywordDiscoveryBudgetStrategy;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\DefaultKeywordDiscoveryPromptInstaller;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\ContentPlanningIntelligenceService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionParser;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefInputBuilder;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefResultMapper;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * Prompt #25 V2 integration (business-only Prompt Definition; rules via brief; one backend OUTPUT CONTRACT).
 */
final class PromptV2IntegrationContractTest extends TestCase
{
    private const V22_SHA = 'a658924a77f9e714281107fe9bd8d27999ae41d1e6ef43f30e6bc0139e3c6ab2';

    public function test_manifest_canonical_is_v2_verbatim_and_v22_is_backed_up(): void
    {
        $dir = ProjectRoot::addonsPath().'/ai-prompt/resources/prompt-hooks/keyword-discovery';
        $v2 = rtrim((string) file_get_contents($dir.'/prompt25-v2.md'), "\n");
        self::assertSame($v2, DefaultKeywordDiscoveryPromptInstaller::canonicalDefaultMarkdown());
        self::assertSame(self::V22_SHA, hash_file('sha256', $dir.'/prompt25-v22.backup.md'));

        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $v2, $m);
        self::assertSame(['seed_topic', 'count', 'content_type', 'primary_language', 'brief'], array_values(array_unique($m[1])));
        self::assertStringNotContainsString('OUTPUT CONTRACT', $v2);
        self::assertStringNotContainsString('1–3', $v2);
        self::assertStringNotContainsString('Rewrite', $v2, 'Prompt Definition does not branch Create/Rewrite.');
    }

    public function test_compiled_create_and_rewrite_have_exactly_one_output_contract(): void
    {
        $v2 = DefaultKeywordDiscoveryPromptInstaller::canonicalDefaultMarkdown();
        foreach ([$this->createBrief('post'), $this->createBrief('product'), $this->rewriteBrief('post'), $this->rewriteBrief('product')] as $brief) {
            $compiled = strtr($v2, ['{{seed_topic}}' => 'x', '{{count}}' => '5', '{{content_type}}' => 'post', '{{primary_language}}' => 'vi', '{{brief}}' => $brief]);
            self::assertSame(1, substr_count($compiled, 'OUTPUT CONTRACT — STRICT'));
            self::assertStringNotContainsString('1–3', $compiled);
        }
    }

    public function test_backend_brief_rules_stay_in_their_own_flow(): void
    {
        $create = $this->createBrief('post');
        self::assertStringContainsString('auto_dna v4', $create);
        self::assertStringContainsString('DNA placement contract:', $create);
        self::assertStringContainsString('quà tặng · placement=after', $create);
        self::assertStringContainsString('ATTRIBUTION REQUIRED', $create);
        self::assertStringContainsString('Mode: POST', $create);
        self::assertStringContainsString('Root shape: a JSON array of about 3 objects.', $create);

        $productCreate = $this->createBrief('product');
        self::assertStringContainsString('Mode: PRODUCT', $productCreate);
        self::assertStringContainsString('"product_type":"..."', $productCreate);

        $rewrite = $this->rewriteBrief('post');
        foreach ([
            'Prefer uncovered / weak-coverage directions',
            'belong to Rewrite/Improve lanes',
            'Do not invent articles; propose planning suggestions only.',
            'auto_dna',
            'Planning Seed',
            'disambiguates short SEO keywords',
        ] as $createOnly) {
            self::assertStringNotContainsString($createOnly, $rewrite, 'Create rule leaked into Rewrite: '.$createOnly);
        }
        self::assertStringContainsString('EXACTLY ONE RESULT PER cluster_ref', $rewrite);
        self::assertStringContainsString('Mode: POST', $rewrite);

        $productRewrite = $this->rewriteBrief('product');
        self::assertStringContainsString('gallery_description = concise gallery/image direction', $productRewrite);
        self::assertStringContainsString('"gallery_description":"..."', $productRewrite);
    }

    public function test_parser_and_validation_accept_v2_detailed_briefs(): void
    {
        $long = str_repeat('Hướng dẫn chi tiết cho người đọc. ', 50); // ~1700 chars, multi-sentence
        $parsed = (new NewContentSuggestionParser)->parse(json_encode([[
            'keyword' => 'balo du lich',
            'suggested_title' => 'Balo du lịch nhẹ',
            'description' => $long,
            'product_type' => 'Balo',
            'gallery_description' => 'Ảnh góc nghiêng',
            'suggestion_reason' => 'gap',
            'source_signal' => 'keyword_gap',
            'cluster_ref' => 'article:1',
            'dna_phrases' => ['nhẹ'],
        ]]), 5);
        self::assertCount(1, $parsed['candidates']);
        self::assertSame(trim($long), $parsed['candidates'][0]['description']);
        self::assertSame('Balo', $parsed['candidates'][0]['product_type']);

        $mapped = (new SeoAuditRewriteBriefResultMapper)->map(json_encode([[
            'keyword' => 'balo du lich', 'suggested_title' => 'Balo du lịch nhẹ', 'description' => $long, 'cluster_ref' => 'article:1',
        ]]), ['article:1']);
        self::assertSame(['article:1'], array_keys($mapped['results']));
    }

    public function test_output_budget_fits_five_detailed_briefs_and_rewrite_count_is_exact(): void
    {
        $cap = new ModelContextCapability(contextWindow: 128_000, maxOutputTokens: 8192, capabilitySource: 'test', estimatorFamily: 'default', isReasoningModel: true);
        $strategy = new KeywordDiscoveryBudgetStrategy;
        self::assertGreaterThanOrEqual(5 * 700, $strategy->estimateOutputReserve(['batch_target' => 5], $cap));
        self::assertGreaterThanOrEqual(5, $strategy->resolveBatchTarget(5, 4000, 0, $cap));

        $vars = (new SeoAuditRewriteBriefInputBuilder)->build([$this->rewriteEntry('post')], 'example.test', 'vi', 'post')['legacy_variables'];
        self::assertSame('1', $vars['_planning_exact_count']);
    }

    private function createBrief(string $type): string
    {
        return (new ContentPlanningIntelligenceService)->renderBrief([
            'site' => ['id' => 1, 'domain' => 'example.com', 'primary_language' => 'vi'],
            'coverage' => ['covered' => 0, 'weakly_covered' => 0, 'uncovered' => 0, 'unknown' => 0],
            'principal_keywords' => [], 'clusters' => [], 'missing_directions' => [], 'existing_topics' => [],
            'planned_topics' => [], 'rejected_topics' => [], 'mcp_signals' => [], 'gsc_signals' => [], 'mcp_period' => null,
            'covered_keyword_norms' => [], 'planned_fingerprints' => [], 'rejected_fingerprints' => [],
            'diagnostics' => ['principal_keywords_count' => 0, 'cluster_count' => 0, 'missing_direction_count' => 0, 'mcp_period' => null, 'covered_keyword_count' => 0],
        ], [
            'quantity' => 3,
            'content_type' => $type,
            'post_type' => $type,
            'note_items' => [
                ['cluster_ref' => 'manual:a', 'source_type' => 'manual_seed', 'seed_text' => 'Seed A', 'target_dna_count' => 1, 'dna' => []],
                ['cluster_ref' => 'clu_b', 'cluster_name_snapshot' => 'Topic B', 'target_dna_count' => 2, 'dna' => [['phrase' => 'quà tặng', 'slots' => 1, 'placement' => 'after']]],
            ],
        ]);
    }

    private function rewriteBrief(string $type): string
    {
        return (new SeoAuditRewriteBriefInputBuilder)->build([$this->rewriteEntry($type)], 'example.test', 'vi', $type)['brief'];
    }

    /**
     * @return array<string, mixed>
     */
    private function rewriteEntry(string $type): array
    {
        $task = new SeoProjectTask;
        $task->forceFill(['id' => 5, 'article_id' => 42, 'post_type' => $type, 'title' => 'Old']);
        $article = new SeoArticle;
        $article->forceFill(['id' => 42, 'title' => 'Bài cũ', 'body' => '<h2>A</h2>']);

        return ['task' => $task, 'article' => $article, 'item' => ['article_id' => 42, 'audit' => ['labels' => ['Thiếu H2']]], 'focus_keyword' => 'kw', 'permalink' => null, 'seo_score' => 40];
    }
}
