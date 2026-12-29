<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCaseStudyDetector;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExistingPageMatcher;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkBreakdownService;
use PHPUnit\Framework\TestCase;

/**
 * Pure checks: candidate ranking / filtering and evidence-based cross-site ownership. No database.
 */
final class PlanningCandidatePoolTest extends TestCase
{
    private function pool(): PlanningCandidatePoolService
    {
        return new PlanningCandidatePoolService(new FoundationCaseStudyDetector);
    }

    private function kw(int $id, string $phrase, ?int $volume = null): array
    {
        return ['ref' => 'keyword:'.$id, 'object_type' => 'keyword', 'object_id' => $id, 'phrase' => $phrase, 'type' => 'normal', 'search_volume' => $volume];
    }

    private function strategy(): array
    {
        return $this->pool()->strategyFrom(['version' => 3, 'body' => [
            'core_topics' => ['balo laptop', 'x'],
            'directions' => [
                ['id' => 'dir_a', 'name' => 'Balo doanh nghiệp', 'audience' => 'Doanh nghiệp đặt quà tặng', 'keywords_hint' => ['balo quà tặng', 'balo in logo'], 'status' => 'active'],
                ['id' => 'dir_p', 'name' => 'Tạm dừng', 'keywords_hint' => ['balo du lịch'], 'status' => 'paused'],
            ],
        ]]);
    }

    public function test_new_pool_ranks_by_foundation_strategy_and_gsc_without_requiring_volume(): void
    {
        $raw = [
            $this->kw(1, 'balo du lịch nữ'),                   // no signal at all
            $this->kw(2, 'balo in logo công ty'),              // Master Strategy hint
            $this->kw(3, 'xưởng may balo laptop', 50),         // KF core + volume
            $this->kw(4, 'balo học sinh tiểu học'),            // GSC impressions only
            $this->kw(5, 'liên hệ xưởng may balo'),            // navigational
            $this->kw(6, 'túi rác'),                           // KF junk
            $this->kw(7, 'may hop phat'),                      // brand of the website
            $this->kw(8, 'balo'),                              // one word
            $this->kw(9, 'balo thể thao nam'),                 // KF outside the industry
            $this->kw(10, 'balo giá rẻ hà nội'),               // classified navigational
        ];
        $res = $this->pool()->rank(1, 'new', $raw, [
            'strategy' => $this->strategy(),
            'brand' => $this->pool()->brandTokens('mayhopphat.com'),
            'kf' => [
                3 => ['relevance' => 'core'],
                6 => ['relevance' => 'junk'],
                9 => ['relevance' => 'support', 'skill_mapping' => ['industry_zone' => 'outside']],
            ],
            'cls' => [10 => ['seo_intent' => 'navigational', 'phrase_kind' => 'keyword_phrase']],
            'gsc' => ['balo hoc sinh tieu hoc' => ['impressions' => 900, 'clicks' => 12, 'position' => 18.0]],
        ]);

        $this->assertSame(10, $res['scanned']);
        $this->assertSame(4, $res['eligible']);
        $this->assertSame(['junk_too_short' => 1, 'kf_junk' => 1, 'navigational' => 2, 'navigational_brand' => 1, 'off_direction' => 1], $res['excluded']);
        $order = array_map(static fn (array $i): int => $i['object_id'], $res['items']);
        $this->assertSame([3, 2, 4, 1], $order, 'approved strategy first (KF core, then hint), then GSC demand outside it; no-signal last');
        $this->assertSame(1, $res['signals']['with_search_volume'], 'volume is a bonus, not a requirement');
        $this->assertSame('dir_a', $res['items'][1]['signals']['strategy_match']['direction_id']);
        $this->assertSame('Doanh nghiệp đặt quà tặng', $res['items'][1]['signals']['strategy_match']['audience']);
        $this->assertNull($res['items'][3]['signals']['strategy_match'], 'paused direction never matches');
        foreach ($res['excluded_samples'] as $sample) {
            $this->assertNotSame('', $sample['evidence'], 'every exclusion carries its evidence');
        }
    }

    public function test_a_direction_without_hints_matches_by_the_specific_words_of_its_name(): void
    {
        $strategy = $this->pool()->strategyFrom(['version' => 1, 'body' => ['directions' => [
            ['id' => 'dir_c', 'name' => 'Đặt may túi vải canvas, vải bố và túi tote in logo', 'keywords_hint' => [], 'status' => 'active'],
        ]]]);
        $res = $this->pool()->rank(3, 'new', [$this->kw(1, 'đặt may balo giá rẻ'), $this->kw(2, 'xưởng may túi vải canvas')], ['strategy' => $strategy]);

        $this->assertSame([2, 1], array_column($res['items'], 'object_id'));
        $this->assertSame('direction_name', $res['items'][0]['signals']['strategy_match']['by']);
        $this->assertNull($res['items'][1]['signals']['strategy_match'], 'generic production words tie to no direction');
    }

    public function test_one_topic_does_not_take_every_slot_and_repeats_come_last(): void
    {
        $raw = [$this->kw(1, 'may balo trẻ em hình con bò'), $this->kw(2, 'may balo trẻ em hình con cáo'), $this->kw(3, 'may balo trẻ em hình con voi'),
            $this->kw(4, 'con bò hình trẻ em may balo'), $this->kw(5, 'vải oxford chống nước')];
        $res = $this->pool()->rank(2, 'new', $raw, [
            'kf' => [1 => ['relevance' => 'core'], 2 => ['relevance' => 'core'], 3 => ['relevance' => 'core'], 4 => ['relevance' => 'core'], 5 => ['relevance' => 'core']],
            'topics' => [1 => 'Balo cho bé', 2 => 'Balo cho bé', 3 => 'Balo cho bé', 4 => 'Balo cho bé', 5 => 'Vải Oxford'],
        ]);
        $order = array_column($res['items'], 'object_id');

        $this->assertCount(5, $order, 'spreading never drops a candidate');
        $this->assertContains(5, array_slice($order, 0, 2), 'another topic comes before the second article of the same one');
        $this->assertCount(1, array_intersect([1, 4], array_slice($order, 0, 4)), 'the same words in another order are one search');
        $this->assertContains($order[4], [1, 4]);
    }

    public function test_new_pool_drops_pages_tagged_as_case_study(): void
    {
        $res = $this->pool()->rank(2, 'new', [$this->kw(1, 'may balo mẫu riêng'), $this->kw(2, 'may balo du lịch')], ['kf' => [1 => ['system_tags' => ['CASE_STUDY']]]]);

        $this->assertSame(['case_study' => 1], $res['excluded']);
        $this->assertSame([2], array_column($res['items'], 'object_id'));
    }

    public function test_customer_product_pages_and_pages_that_exist_are_not_new_articles(): void
    {
        $res = $this->pool()->rank(6, 'new', [
            $this->kw(1, 'May Túi Quảng Cáo Salonpas'),
            $this->kw(2, 'May Balo Trẻ Em Lumitel'),
            $this->kw(3, 'MAY TÚI NHỰA TRONG PVC'),
            $this->kw(4, 'May Túi Canvas Thời Trang'),
            $this->kw(5, 'may balo du lịch'),
        ], ['pages' => new PlanningExistingPageMatcher([
            ['id' => 1, 'title' => 'May Túi Nhựa Trong PVC', 'type' => 'product', 'status' => 'publish'],
            ['id' => 2, 'title' => 'Bí quyết', 'focus' => 'may túi canvas thời trang', 'type' => 'post', 'status' => 'publish'],
            ['id' => 3, 'title' => 'May túi canvas thời trang ở đâu', 'focus' => 'may túi canvas thời trang', 'type' => 'post', 'status' => 'published'],
        ])]);

        $this->assertSame([5], array_column($res['items'], 'object_id'));
        $this->assertSame(['case_study' => 2, 'existing_article' => 1, 'product_page' => 1], $res['excluded']);
    }

    public function test_one_search_is_one_article_and_general_or_named_phrases_come_last(): void
    {
        $key = PlanningCandidatePoolService::intentKey(...);
        $this->assertSame($key('Xưởng may balo giá rẻ TPHCM'), $key('công ty sản xuất ba lô uy tín'), 'one search for a workshop');
        $this->assertSame($key('túi vải canvas'), $key('các mẫu túi canvas cao cấp'));
        $this->assertSame($key('Vải Polyester là gì'), $key('Vải Polyester là gì? Ứng dụng và đặc điểm'));
        $this->assertSame($key('Bảo quản balo'), $key('Hướng dẫn cách bảo quản balo'));
        $this->assertSame($key('mẫu túi vải bố'), $key('500 mẫu túi vải canvas đẹp'));
        $this->assertNotSame($key('cách may balo'), $key('xưởng may balo'), 'a how-to is not a workshop search');
        $this->assertNotSame($key('balo laptop'), $key('balo du lịch'));

        $res = $this->pool()->rank(6, 'new', [
            $this->kw(1, 'xưởng may balo laptop'), $this->kw(2, 'công ty may ba lô laptop giá rẻ'), $this->kw(3, 'Bảo quản'),
            $this->kw(4, 'balo các loại'), $this->kw(5, 'May Balo Mầm Non Merak'), $this->kw(6, 'balo trường Trần Quang Khải'), $this->kw(7, 'vali kéo du lịch'),
        ], []);
        $last = array_column(array_filter($res['items'], static fn (array $i): bool => $i['last'] ?? false), 'object_id');
        sort($last);
        $this->assertSame([2, 3, 4, 5, 6], $last);
        $this->assertCount(7, $res['items'], 'nothing is lost: the last ones fill a shortage');
    }

    public function test_the_approved_strategy_comes_before_other_core_keywords(): void
    {
        $core = ['relevance' => 'core'];
        $res = $this->pool()->rank(6, 'new', [$this->kw(1, 'balo du lịch nữ'), $this->kw(2, 'balo quà tặng khách hàng')], [
            'strategy' => $this->strategy(), 'kf' => [1 => $core],
        ]);
        $this->assertSame([2, 1], array_column($res['items'], 'object_id'), 'role of the website first');
    }

    public function test_generic_domain_is_not_treated_as_a_brand(): void
    {
        $res = $this->pool()->rank(2, 'new', [$this->kw(1, 'công ty balo')], ['brand' => $this->pool()->brandTokens('congtybalo.com')]);
        $this->assertSame(1, $res['eligible']);
    }

    public function test_product_pages_and_ordinary_articles_are_rewrite_candidates_customer_stories_are_not(): void
    {
        $raw = [
            ['ref' => 'article:1', 'object_type' => 'article', 'object_id' => 1, 'title' => 'May Balo Trẻ Em Mead Johnson', 'focus_keyword' => null, 'wp_post_type' => 'product', 'seo_score' => null, 'updated_at' => '2024-01-01 00:00:00'],
            ['ref' => 'article:2', 'object_type' => 'article', 'object_id' => 2, 'title' => 'Cách chọn balo laptop bền', 'focus_keyword' => 'chọn balo laptop', 'wp_post_type' => 'post', 'seo_score' => 42.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:3', 'object_type' => 'article', 'object_id' => 3, 'title' => 'Tin tức 2019', 'focus_keyword' => 'tin tức', 'wp_post_type' => 'post', 'seo_score' => 80.0, 'updated_at' => '2026-11-01 00:00:00'],
            ['ref' => 'article:4', 'object_type' => 'article', 'object_id' => 4, 'title' => 'Balo laptop chống nước', 'focus_keyword' => 'balo laptop chống nước', 'wp_post_type' => 'product', 'seo_score' => 50.0, 'updated_at' => '2025-01-01 00:00:00'],
            // Every word capitalised is a heading, not a customer; a bank or a foreign brand name is one.
            ['ref' => 'article:5', 'object_type' => 'article', 'object_id' => 5, 'title' => 'Báo Giá May Balo Anh Văn Theo Yêu Cầu', 'focus_keyword' => 'Báo Giá May Balo Anh Văn', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:6', 'object_type' => 'article', 'object_id' => 6, 'title' => 'Top 10 Mẫu Balo Cho Bé Đi Nhà Trẻ Đẹp', 'focus_keyword' => 'Balo Cho Bé Đi Nhà Trẻ Đẹp', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:7', 'object_type' => 'article', 'object_id' => 7, 'title' => 'Ngân hàng Eximbank-Đối tác thân thiết của Hợp Phát', 'focus_keyword' => 'Ngân hàng Eximbank', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:8', 'object_type' => 'article', 'object_id' => 8, 'title' => 'Hai mẫu Balo quảng cáo Crow Beer', 'focus_keyword' => 'Balo Quảng Cáo Crow Beer', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:9', 'object_type' => 'article', 'object_id' => 9, 'title' => 'Top 5 Mẫu Balo Michael Kors Hot Nhất', 'focus_keyword' => 'mẫu balo Michael Kors', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            // A material nobody listed is no customer; the same words with a real name still are.
            ['ref' => 'article:10', 'object_type' => 'article', 'object_id' => 10, 'title' => 'Túi Vải Không Dệt & Bông Polartherm: Giải Pháp Bao Bì Thông Minh', 'focus_keyword' => 'Túi Vải Không Dệt & Bông Polartherm', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
            ['ref' => 'article:11', 'object_type' => 'article', 'object_id' => 11, 'title' => 'Túi Vải Không Dệt & Bông Eximbank', 'focus_keyword' => 'Túi Vải Không Dệt & Bông Eximbank', 'wp_post_type' => 'post', 'seo_score' => 60.0, 'updated_at' => '2025-01-01 00:00:00'],
        ];
        $res = $this->pool()->rank(1, 'rewrite', $raw, ['strategy' => $this->strategy(), 'kf' => [2 => ['system_tags' => ['CASE_STUDY']], 3 => ['system_tags' => ['OUTDATED']]]]);
        $this->assertSame(['case_study' => 3, 'outdated' => 1], $res['excluded']);
        $types = array_column($res['items'], 'content_type', 'object_id');
        ksort($types);
        $this->assertSame([1 => 'product', 2 => 'article', 4 => 'product', 5 => 'article', 6 => 'article', 9 => 'article', 10 => 'article'], $types);
    }

    public function test_the_agent_mix_picks_the_items_and_never_changes_how_many(): void
    {
        foreach (['balo laptop chống nước', 'túi canvas in hoa cúc', 'cặp học sinh chống gù'] as $p) {
            $this->assertTrue(PlanningCandidatePoolService::productPhrase($p), $p);
        }
        foreach (['balo laptop', 'cách giặt balo laptop chống nước', 'xưởng may balo học sinh', 'vải canvas chống nước', 'balo laptop loại nào tốt', 'bảng size balo chi tiết', 'shop bán balo đẹp', 'các hãng balo nổi tiếng giới trẻ', 'thông số cặp học sinh cấp 2', '5 mẫu balo du lịch chống nước', 'Máy may balo dây rút công nghiệp', 'những phông chữ in thêu túi đẹp'] as $p) {
            $this->assertFalse(PlanningCandidatePoolService::productPhrase($p), $p);
        }
        $this->assertFalse(PlanningCandidatePoolService::productPhrase('balo laptop chống nước', 'informational'));

        $article = static fn (int $id, string $lang): array => ['ref' => 'article:'.$id, 'object_type' => 'article', 'object_id' => $id, 'title' => 'Túi vải '.$id, 'language' => $lang, 'wp_post_type' => 'product'];
        $rank = $this->pool()->rank(5, 'rewrite', [$article(1, 'en'), $article(2, 'vi')], ['language' => 'vi'])['items'];
        $this->assertSame([2, 1], array_column($rank, 'object_id'));
        $this->assertTrue($rank[1]['last'], 'a translation waits until the primary language runs out');

        $row = static fn (int $id, string $type, bool $last = false): array => ['object_id' => $id, 'object_type' => 'keyword', 'content_type' => $type] + ($last ? ['last' => true] : []);
        $rows = [$row(1, 'product'), $row(2, 'product'), $row(3, 'article'), $row(4, 'article'), $row(5, 'product', true)];
        $pick = static fn (int $products, int $count): array => array_column(array_slice(PlanningCandidatePoolService::byContentMix($rows, $products, $count), 0, $count), 'content_type', 'object_id');
        $this->assertSame([1 => 'product', 3 => 'article', 4 => 'article'], $pick(1, 3));
        $this->assertSame([3 => 'article', 4 => 'article', 1 => 'article'], $pick(0, 3), 'no product asked: the keyword becomes an article');
        $this->assertCount(4, $pick(4, 4), 'short of products: filled, never fewer items');
        $this->assertSame(['candidates' => 2, 'in_strategy' => 0, 'impressions' => 0], PlanningCandidatePoolService::typeEvidence($rows)['product']);
    }

    private function item(int $site, string $ref, string $kind, string $keyword, array $signals = [], ?int $volume = null, array $existing = []): array
    {
        return ['ref' => $ref, 'plan_ref' => 'cp', 'site_id' => $site, 'domain' => 's'.$site.'.test', 'kind' => $kind, 'keyword' => $keyword, 'title' => $keyword,
            'search_volume' => $volume, 'seo_score' => null, 'topic' => null, 'signals' => $signals, 'score' => null, 'existing_sites' => $existing];
    }

    private function writers(): array
    {
        return [['id' => 1, 'name' => 'A', 'remaining' => 30, 'counted' => true], ['id' => 2, 'name' => 'B', 'remaining' => 30, 'counted' => true]];
    }

    public function test_same_keyword_different_intent_or_audience_is_not_a_duplicate(): void
    {
        $plan = (new PlanningWorkBreakdownService)->build([
            $this->item(1, 'keyword:1', 'new', 'balo in logo', ['seo_intent' => 'transactional']),
            $this->item(2, 'keyword:1', 'new', 'balo in logo', ['seo_intent' => 'informational']),
            $this->item(1, 'keyword:2', 'new', 'túi vải quà tặng', ['strategy_match' => ['name' => 'B2B', 'audience' => 'Doanh nghiệp tổ chức sự kiện']]),
            $this->item(3, 'keyword:2', 'new', 'túi vải quà tặng', ['strategy_match' => ['name' => 'Cá nhân', 'audience' => 'Học sinh sinh viên']]),
        ], $this->writers(), ['month' => '2027-01', 'today' => '2026-12-21']);

        $types = array_count_values(array_map(static fn (array $e): string => $e['type'], $plan['exceptions']));
        $this->assertSame(2, $types['cross_site_same_keyword_different_intent'] ?? 0);
        $this->assertArrayNotHasKey('cross_site_duplicate', $types);
        $this->assertSame(0, $plan['totals']['held']);
        $this->assertTrue($plan['owner_review']['ready_to_assign']);
    }

    public function test_duplicate_owner_comes_from_evidence_and_never_from_site_id(): void
    {
        $s = new PlanningWorkBreakdownService;
        $items = [
            // Same intent; site 2 has GSC impressions → responsible, even though site 1 has the lower id.
            $this->item(1, 'keyword:10', 'new', 'balo chống nước', ['seo_intent' => 'commercial']),
            $this->item(2, 'keyword:10', 'new', 'balo chống nước', ['seo_intent' => 'commercial', 'gsc_impressions' => 300]),
            // No evidence on either side → no recommendation, Owner names the website.
            $this->item(1, 'keyword:11', 'new', 'túi canvas trơn'),
            $this->item(3, 'keyword:11', 'new', 'túi canvas trơn'),
            // Existing focus article on site 3 beats a higher volume on site 1.
            $this->item(1, 'keyword:12', 'new', 'hộp quà cao cấp', [], 5000, [3]),
            $this->item(3, 'keyword:12', 'new', 'hộp quà cao cấp', [], 10, [3]),
        ];
        $plan = $s->build($items, $this->writers(), ['month' => '2027-01', 'today' => '2026-12-21']);
        $dups = array_values(array_filter($plan['exceptions'], static fn (array $e): bool => $e['type'] === 'cross_site_duplicate'));
        $this->assertCount(3, $dups);
        $byLabel = [];
        foreach ($dups as $d) {
            $byLabel[$d['message']] = $d;
        }
        $gsc = $this->find($dups, 'balo');
        $this->assertSame('2:keyword:10', $gsc['recommended_keep']);
        $this->assertStringContainsString('GSC', $gsc['recommendation']);
        $none = $this->find($dups, 'canvas');
        $this->assertNull($none['recommended_keep']);
        $this->assertNotContains('recommended', $none['options']);
        $this->assertContains('keep_site:3', $none['options']);
        $existing = $this->find($dups, 'quà');
        $this->assertSame('3:keyword:12', $existing['recommended_keep']);
        // GSC and existing content are a basis: resolved without the Owner. No evidence: the Owner decides.
        $this->assertSame('evidence', $gsc['decision_source']);
        $this->assertSame('evidence', $existing['decision_source']);
        $this->assertTrue($none['decision_required']);
        $this->assertNull($none['decision']);
        $this->assertFalse($plan['owner_review']['ready_to_assign']);
        $this->assertSame(1, $plan['owner_review']['decisions_open']);
        $this->assertSame(2, $plan['totals']['held'], 'only the evidence-backed duplicates hold the other website');

        // "recommended" without evidence is ignored; keep_site names the website explicitly.
        $ignored = $s->build($items, $this->writers(), ['month' => '2027-01', 'today' => '2026-12-21', 'decisions' => [$none['key'] => 'recommended']]);
        $this->assertSame(1, $ignored['owner_review']['decisions_open']);
        $decided = $s->build($items, $this->writers(), ['month' => '2027-01', 'today' => '2026-12-21', 'decisions' => [
            $none['key'] => 'keep_site:3',
        ]]);
        $this->assertTrue($decided['owner_review']['ready_to_assign']);
        $this->assertSame(3, $decided['totals']['held']);
        $held = array_map(static fn (array $i): string => $i['key'], array_values(array_filter($decided['items'], static fn (array $i): bool => $i['status'] === 'held')));
        sort($held);
        $this->assertSame(['1:keyword:10', '1:keyword:11', '1:keyword:12'], $held);
        $this->assertFalse(PlanningWorkBreakdownService::validDecision('keep_site:0'));
        $this->assertFalse(PlanningWorkBreakdownService::validDecision('drop'));
    }

    private function find(array $dups, string $needle): array
    {
        foreach ($dups as $d) {
            if (str_contains($d['message'], $needle)) {
                return $d;
            }
        }
        $this->fail('No duplicate for '.$needle);
    }

    public function test_priority_uses_planning_score_when_present(): void
    {
        $rows = [];
        foreach (range(1, 5) as $i) {
            $rows[] = ['ref' => 'keyword:'.$i, 'plan_ref' => 'cp', 'site_id' => 1, 'domain' => 's1', 'kind' => 'new', 'keyword' => 'chu de so '.$i, 'title' => 'x',
                'search_volume' => null, 'seo_score' => null, 'topic' => null, 'score' => (float) (10 * $i), 'signals' => ['why' => ['KF core']]];
        }
        $plan = (new PlanningWorkBreakdownService)->build($rows, $this->writers(), ['month' => '2027-01', 'today' => '2026-12-21']);
        $byRef = [];
        foreach ($plan['items'] as $it) {
            $byRef[$it['ref']] = $it;
        }
        $this->assertSame('P1', $byRef['keyword:5']['priority']);
        $this->assertSame('P3', $byRef['keyword:1']['priority']);
        $this->assertStringContainsString('KF core', $byRef['keyword:5']['priority_reason']);
        $this->assertNotContains('priority:no_signal', array_map(static fn (array $e): string => $e['key'], $plan['exceptions']));
    }
}
