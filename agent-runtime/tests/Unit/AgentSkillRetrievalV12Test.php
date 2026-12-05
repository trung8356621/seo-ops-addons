<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Routing\ExecutionIntentDetector;
use Omnichannel\Addons\AgentRuntime\Routing\QueryCanonicalizer;
use Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog;
use PHPUnit\Framework\TestCase;

/** Skill Retrieval V1.2 / V1.3 research units: canonical rewriter, language gate, execution safety rules (pure, no engine). */
final class AgentSkillRetrievalV12Test extends TestCase
{
    private static function canonicalizer(): QueryCanonicalizer
    {
        return QueryCanonicalizer::load(dirname(__DIR__, 2).'/resources/agent/seo-ops/canonical-glossary.json');
    }

    public function test_language_gate_skips_clear_english_and_ignores_quoted_titles(): void
    {
        $c = self::canonicalizer();
        $this->assertSame('en', $c->language('Which articles have the lowest SEO score?'));
        $this->assertSame('en', $c->language("Which internal links point to 'balo du lịch'?"));
        $this->assertSame('vi', $c->language('Liệt kê các từ khóa đang theo dõi'));
        $this->assertSame('mixed', $c->language('list kw site dang track'));
    }

    public function test_canonical_rewrite_maps_domain_phrases_and_keeps_titles(): void
    {
        $c = self::canonicalizer();
        $this->assertSame('find orphan page no internal link pointing to', $c->canonicalize('tim orphan page chua co internal link tro toi'));
        $this->assertSame('list 20 article seo score lowest', $c->canonicalize('Liệt kê 20 bài có điểm SEO thấp nhất'));
        $this->assertStringContainsString('Balo chống gù', $c->canonicalize("xem bài 'Balo chống gù' cần cải thiện gì"));
    }

    public function test_v13_negated_and_advisory_requests_are_not_executions(): void
    {
        $d = ExecutionIntentDetector::fromCatalog(ToolCardCatalog::load());
        $this->assertFalse($d->isExecutionV13("Đừng publish vội, xem bài 'túi da bò' còn lỗi gì đã."));
        $this->assertFalse($d->isExecutionV13('có nên xóa mấy kw trùng không hay để vậy'));
        $this->assertFalse($d->isExecutionV13('ko can sua gi, chi list may bai co title qua dai'));
        $this->assertFalse($d->isExecutionV13('Should we unpublish the old wallet guide'));
    }

    public function test_v13_object_led_draft_and_publish_requests_are_detected(): void
    {
        $d = ExecutionIntentDetector::fromCatalog(ToolCardCatalog::load());
        $this->assertTrue($d->isExecutionV13("Bài 'cách chọn balo đi phượt' hạ xuống bản nháp giùm mình"));
        $this->assertSame('seo_audit.draft_action', $d->executionTarget("Bài 'cách chọn balo đi phượt' hạ xuống bản nháp giùm mình"));
        $this->assertSame('seo_audit.draft_action', $d->executionTarget('Can you unpublish the leather wallet comparison post?'));
        $this->assertSame('seo_audit.publish', $d->executionTarget("dang bai 'balo hoc sinh' len wp giup minh"));
        $this->assertTrue($d->isExecutionV13('Great, go ahead and publish it.'));
        // No article object: never an execution card ("fix CSS navbar" is not a publish).
        $this->assertNull($d->executionTarget('fix giup minh loi CSS cai navbar bi lech'));
        $this->assertFalse($d->hasArticleObject('fix giup minh loi CSS cai navbar bi lech'));
    }

    public function test_v11_behaviour_is_unchanged_without_flags(): void
    {
        $d = ExecutionIntentDetector::fromCatalog(ToolCardCatalog::load());
        $this->assertTrue($d->isExecution("Xuất bản bài 'Balo trợ lực' lên WordPress giúp mình."));
        $this->assertFalse($d->isExecution('bài nào đang đạt điểm cao nhất?'));
    }
}
