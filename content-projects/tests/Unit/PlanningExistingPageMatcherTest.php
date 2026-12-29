<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExistingPageMatcher as Matcher;
use Omnichannel\Addons\ContentProjects\Services\Planning\VietnamesePhrase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Which keyword is a second article for a page the website already has: phrases and pages from production. */
final class PlanningExistingPageMatcherTest extends TestCase
{
    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: array<string, string>}> */
    public static function phrases(): array
    {
        $post = ['type' => 'post', 'status' => 'publish'];

        return [
            'exact title' => ['Chất liệu may balo trẻ em', 'block', 'same_keyword', ['title' => 'Chất liệu may balo trẻ em'] + $post],
            'exact focus keyword' => ['balo học sinh tiểu học', 'block', 'same_keyword', ['title' => 'Top 9 balo học sinh tiểu học cho bé gái', 'focus' => 'Balo học sinh tiểu học'] + $post],
            'other words for one workshop search' => ['công ty sản xuất ba lô giá rẻ', 'block', 'same_intent', ['title' => 'Xưởng may balo giá rẻ TPHCM'] + $post],
            'focus keyword filled in wrongly' => ['túi đeo chéo', 'warn', 'similar_intent', ['title' => 'Cặp laptop và balo laptop, phụ kiện nào tối ưu', 'focus' => 'túi đeo chéo'] + $post],
            'draft: continue it' => ['cơ sở may balo xuất khẩu', 'warn', 'existing_draft', ['title' => 'Xưởng may balo xuất khẩu', 'type' => 'post', 'status' => 'draft']],
            'product page, its own name' => ['May túi nhựa trong PVC', 'block', 'product_page', ['title' => 'May Túi Nhựa Trong PVC', 'type' => 'product', 'status' => 'publish']],
            'product page, only the same focus keyword' => ['túi quà tặng', 'warn', 'product_page', ['title' => 'Túi Quà Tặng Trà Sữa', 'focus' => 'túi quà tặng', 'type' => 'product', 'status' => 'publish']],
            'product page, close name' => ['Mẫu túi giữ nhiệt màu xanh lá tại Hợp Phát', 'warn', 'product_page', ['title' => 'Túi Giữ Nhiệt Màu Xanh Lá', 'type' => 'product', 'status' => 'publish']],
            'category page, close name' => ['may túi xách mỹ phẩm', 'warn', 'same_intent', ['title' => 'May Túi Đựng Mỹ Phẩm', 'type' => 'product_cat', 'status' => 'publish']],
            'tag archive never blocks' => ['xưởng may ba lô', 'warn', 'archive_page', ['title' => 'xưởng may ba lô', 'type' => 'post_tag', 'status' => 'publish']],
            '2108: sewing machine' => ['túi vải canvas tại xưởng may Hợp Phát', null, null, ['title' => 'Máy May Túi Canvas'] + $post],
            '2188: fabric for bags' => ['Công ty may túi vải Hợp Phát', null, null, ['title' => 'Top 8 Loại Vải May Túi Tốt Nhất', 'focus' => 'vải may túi'] + $post],
            '2221: uses of the bag' => ['may túi xách mỹ phẩm', null, null, ['title' => 'Những công dụng của túi đựng mỹ phẩm'] + $post],
            '2230: how it works' => ['Mẫu túi giữ nhiệt màu xanh lá tại Hợp Phát', null, null, ['title' => 'Túi Giữ Nhiệt Hoạt Động Như Thế Nào?', 'focus' => 'túi giữ nhiệt'] + $post],
            'a ranking of workshops is not a workshop' => ['xưởng may túi canvas tại tphcm', 'warn', 'similar_intent', ['title' => 'Top 5 xưởng may túi vải canvas uy tín tại tphcm', 'focus' => 'xưởng may túi vải canvas'] + $post],
            'a page for one district' => ['xưởng gia công túi vải không dệt', 'warn', 'similar_intent', ['title' => 'Xưởng Sản Xuất Túi Vải Không Dệt Bình Tân', 'focus' => 'xưởng sản xuất túi vải không dệt uy tín'] + $post],
            'two names of a fabric' => ['Vải canvas là gì', 'warn', 'similar_intent', ['title' => 'Vải bố là gì? Tổng quan về chất liệu vải bố'] + $post],
            'one bag, not a workshop' => ['may một chiếc balo', 'warn', 'similar_intent', ['title' => 'May Ba Lô Túi Xách Giá Rẻ Tp HCM', 'focus' => 'may balo giá rẻ'] + $post],
            'a page in English' => ['vải đũi', 'warn', 'similar_intent', ['title' => 'What Is Vải Đũi (Linen Fabric)? Origin, Characteristics & Production Process', 'focus' => 'vải đũi'] + $post],
            'a question whose answer lists the best ones' => ['Vải nỉ là gì', 'block', 'same_intent', ['title' => 'Vải nỉ là gì ? Top loại vải nỉ phổ biến nhất nên mua'] + $post],
            'a Vietnamese title with "thế"' => ['Vải bố là gì', 'block', 'same_intent', ['title' => 'Vải bố là gì? Vải bố may balo túi xách như thế nào?'] + $post],
            'how-to is not a workshop' => ['xưởng may balo mini', null, null, ['title' => 'Cách may balo mini', 'focus' => 'cách may balo mini'] + $post],
            'another attribute' => ['balo laptop chống nước', null, null, ['title' => 'Balo laptop da'] + $post],
        ];
    }

    /** @param array<string, string> $page */
    #[DataProvider('phrases')]
    public function test_verdict(string $phrase, ?string $level, ?string $code, array $page): void
    {
        $match = (new Matcher([['id' => 7] + $page]))->match($phrase);

        $this->assertSame([$level, $code], [$match['level'] ?? null, $match['code'] ?? null], VietnamesePhrase::intent($phrase, true).' / '.Matcher::key($page['title']));
        $this->assertSame($level === null ? null : 7, $match['article_id'] ?? null);
    }

    public function test_a_certain_duplicate_wins_over_a_draft(): void
    {
        $match = (new Matcher([
            ['id' => 1, 'title' => 'Vải canvas là gì', 'type' => 'post', 'status' => 'draft'],
            ['id' => 2, 'title' => 'Vải canvas là gì? Ứng dụng', 'type' => 'post', 'status' => 'published'],
        ]))->match('vải canvas là gì');

        $this->assertSame(['block', 2], [$match['level'], $match['article_id']]);
    }

    public function test_marks_that_change_the_word_keep_two_searches_apart(): void
    {
        $key = PlanningCandidatePoolService::intentKey(...);
        foreach ([['máy may balo', 'may balo'], ['vải lụa', 'vải lựa chọn'], ['túi đựng sữa', 'sửa túi đựng'], ['túi giả da', 'túi giá da'], ['balo công sở', 'xưởng balo'], ['túi cách nhiệt', 'cách may túi nhiệt']] as [$a, $b]) {
            $this->assertNotSame($key($a), $key($b), $a.' / '.$b);
        }
        $this->assertSame($key('tui vai canvas'), $key('túi vải canvas'), 'typed without marks');
        $this->assertSame($key('các loại balo laptop'), $key('balo laptop'));
        $this->assertSame($key('túi vải hoà bình'), $key('túi vải hòa bình'));
    }

    public function test_a_possible_repeat_stays_in_the_pool_last_with_its_reason(): void
    {
        $kw = static fn (int $id, string $phrase): array => ['ref' => 'keyword:'.$id, 'object_type' => 'keyword', 'object_id' => $id, 'phrase' => $phrase, 'search_volume' => null];
        $res = app(PlanningCandidatePoolService::class)->rank(1, 'new', [$kw(1, 'cơ sở may balo xuất khẩu'), $kw(2, 'may balo du lịch')], [
            'kf' => [1 => ['relevance' => 'core']], 'topics' => [1 => 'Balo', 2 => 'Balo'],
            'pages' => new Matcher([['id' => 9, 'title' => 'Xưởng may balo xuất khẩu', 'type' => 'post', 'status' => 'draft']]),
        ]);

        $this->assertSame([2, 1], array_column($res['items'], 'object_id'), 'same Topic is no reason to drop either');
        $this->assertTrue($res['items'][1]['last']);
        $this->assertSame(9, $res['items'][1]['signals']['existing_page']['article_id']);
        $this->assertStringContainsString('viết tiếp bản nháp', $res['items'][1]['signals']['why'][0]);
        $this->assertSame([], $res['excluded']);
    }

    public function test_focus_keyword_is_read_from_the_current_key_first(): void
    {
        $focus = ContentPlanCandidateService::focusKeyword(...);
        $this->assertSame('balo laptop', $focus(['seo_focus_keyword' => 'balo laptop, túi laptop', 'focus_keyword' => 'cũ']));
        $this->assertSame('cũ', $focus(['seo_focus_keyword' => ' ', 'focus_keyword' => 'cũ']));
        $this->assertNull($focus([]));
    }
}
