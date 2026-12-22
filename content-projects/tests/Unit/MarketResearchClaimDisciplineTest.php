<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchClaimDiscipline;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract;
use PHPUnit\Framework\TestCase;

/**
 * Claim discipline on a sanitized copy of a real 49-finding draft. The expected codes are produced by the Desktop
 * engine (test/market-research-quality.test.js reads the same rules and fixture): both sides must agree.
 */
final class MarketResearchClaimDisciplineTest extends TestCase
{
    /** @return array<string, mixed> */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/market-research/'.$name), true, 64, JSON_THROW_ON_ERROR);
    }

    public function test_same_codes_as_the_desktop_engine(): void
    {
        $result = $this->fixture('claim-49-findings.json')['session']['result'];
        $this->assertSame($this->fixture('claim-49-expected.json'), MarketResearchClaimDiscipline::check($result['sections'], $result['sources']));
    }

    public function test_reference_audit_dropped_claims_are_signalled_and_kept_ones_are_not(): void
    {
        $fixture = $this->fixture('claim-49-findings.json');
        $codes = MarketResearchClaimDiscipline::check($fixture['session']['result']['sections'], $fixture['session']['result']['sources']);
        foreach ($fixture['reference_audit'] as $finding => $verdict) {
            if ($verdict === 'keep' || $verdict === 'missing') {
                $this->assertArrayNotHasKey($finding, $codes);
            } elseif ($verdict === 'drop') {
                $this->assertArrayHasKey($finding, $codes);
            }
        }
    }

    public function test_an_opportunity_passes_and_a_capability_claim_does_not(): void
    {
        $sources = [['ref' => 'WEB-1', 'source_type' => 'website_public', 'url' => 'https://example.com/a']];
        $check = static fn (string $text): array => MarketResearchClaimDiscipline::check(['opportunities' => ['findings' => [
            ['key' => 'k', 'statement' => $text, 'claim_type' => 'inference', 'confidence' => 'medium', 'evidence_refs' => ['WEB-1']]]]], $sources)['opportunities/k'] ?? [];
        $this->assertSame([], $check('Có thể viết nội dung về balo vải rPET, balo phôi, túi máy ảnh và EDC cho người bán trên sàn.'));
        $this->assertSame(['capability_unverified'], $check('Doanh nghiệp đạt chứng nhận GRS và nhận MOQ 50 chiếc.'));
        $this->assertContains('bulk_url_action', $check('Noindex toàn bộ trang thẻ.'));
    }

    public function test_principles_reach_every_research_agent_and_consumers_keep_opportunity_apart_from_capability(): void
    {
        foreach (MarketResearchClaimDiscipline::principles() as $p) {
            $this->assertContains($p, MarketResearchContract::rules());
        }
        $this->assertStringContainsString('not a verified business capability', implode("\n", MarketResearchContract::consumerRules()));
    }
}
