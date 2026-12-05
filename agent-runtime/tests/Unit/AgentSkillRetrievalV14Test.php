<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Routing\LexicalReranker;
use Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog;
use PHPUnit\Framework\TestCase;

/** Skill Retrieval V1.4 research units: lexical reranker / gate over the rev 5 tool cards (pure, no engine). */
final class AgentSkillRetrievalV14Test extends TestCase
{
    private static function reranker(): LexicalReranker
    {
        return new LexicalReranker(ToolCardCatalog::load(dirname(__DIR__, 2).'/resources/agent/seo-ops/tool-cards-rev5.json'));
    }

    public function test_overlap_is_high_for_domain_words_and_near_zero_for_off_topic_text(): void
    {
        $r = self::reranker();
        $this->assertGreaterThan(0.3, $r->overlap('liệt kê liên kết nội bộ của bài review balo', 'links.internal'));
        $this->assertGreaterThan(0.3, $r->overlap('how many keywords are we tracking', 'keywords.inventory'));
        $this->assertLessThan(0.15, $r->overlap('Header web bị lệch trên điện thoại, sửa CSS thế nào?', 'gsc.cross_read'));
        // Known limit: short diacritic-free chat can hit rare card words ('an', 'nay') and pass the gate.
        $this->assertGreaterThan(0.15, $r->overlap('toi nay an gi ngon ta', 'links.internal'));
        $this->assertLessThan(0.15, $r->overlap('checkout button is misaligned on Safari', 'gsc.cross_read'));
    }

    public function test_pick_only_reorders_retrieved_candidates_and_skips_reject_and_simulated(): void
    {
        $r = self::reranker();
        $c = [
            ['tool' => 'keywords.inventory', 'skill' => 'keyword-intelligence', 'score' => 0.70, 'simulated' => false, 'reject' => false],
            ['tool' => 'links.internal', 'skill' => 'internal-linking', 'score' => 0.68, 'simulated' => false, 'reject' => false],
            ['tool' => 'oos.general', 'skill' => 'none', 'score' => 0.99, 'simulated' => false, 'reject' => true],
        ];
        $this->assertSame('links.internal', $r->pick('liệt kê liên kết nội bộ của site', $c, 0.16)['tool']);
        $this->assertSame('keywords.inventory', $r->pick('liệt kê liên kết nội bộ của site', $c, 0.0)['tool']);
        $this->assertNull($r->pick('x', [$c[2]], 0.16));
    }
}
