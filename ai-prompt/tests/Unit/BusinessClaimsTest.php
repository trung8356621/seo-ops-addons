<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessClaims;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The sentences are of real articles, or made after them. The company of the test is “Xưởng Mẫu Hợp Phát”. */
final class BusinessClaimsTest extends TestCase
{
    private const NAMES = ['Xưởng May Balo Hợp Phát'];

    /** @return list<array<string, mixed>> */
    private static function facts(): array
    {
        $f = static fn (string $kind, string $value, string $condition = '', string $mode = 'default'): array => compact('kind', 'value', 'condition', 'mode') + ['status' => 'confirmed'];

        return BusinessFacts::forSite(BusinessFacts::validated([
            $f('experience', 'hơn 20 năm', '', 'locked'),
            $f('moq', '300 sản phẩm'),
            $f('moq', '100 sản phẩm', 'mẫu có sẵn'),
            $f('sample_time', '3–5 ngày'),
            $f('production_time', '15–25 ngày'),
            $f('warranty', '12 tháng'),
            $f('shipping', 'miễn phí giao hàng nội thành TP.HCM'),
            $f('address', '46 Đường Số 3, Bình Hưng Hòa, TP.HCM'),
            $f('forbidden', 'rẻ nhất thị trường'),
        ], [1]), 1);
    }

    /** @return list<string> “level kind value” */
    private static function run_(string $html, ?array $facts = null, array $faqs = []): array
    {
        return array_map(static fn (array $r): string => "{$r['level']} {$r['kind']} {$r['value']}", array_values(array_filter(BusinessClaims::check($html, $faqs, self::NAMES, $facts ?? self::facts()), static fn (array $r): bool => $r['level'] !== 'ok')));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function sentences(): iterable
    {
        yield 'approved experience' => ['Xưởng Hợp Phát có hơn 20 năm kinh nghiệm sản xuất balo.', []];
        yield 'old experience' => ['Hợp Phát có hơn 10 năm kinh nghiệm và nhận may balo.', ['red experience hơn 10 năm']];
        yield 'experience in decades' => ['Với hơn một thập kỷ kinh nghiệm, chúng tôi hiểu vải.', ['red experience hơn một thập kỷ']];
        yield 'experience of a person' => ['Anh Hùng, thợ may 15 năm kinh nghiệm tại xưởng, chia sẻ cách chọn vải.', ['yellow experience 15 năm']];
        yield 'experience of an expert' => ['Theo chuyên gia có 12 năm kinh nghiệm của chúng tôi, vải dù bền hơn.', ['yellow experience 12 năm']];
        yield 'other workshops' => ['Nhiều xưởng trên thị trường có 5 năm kinh nghiệm và nhận từ 50 cái.', []];
        yield 'advice' => ['Bạn nên chọn xưởng có ít nhất 5 năm kinh nghiệm.', []];
        yield 'life of a product' => ['Balo vải dù dùng tốt khoảng 5 năm.', []];
        yield 'approved minimum' => ['Hợp Phát nhận đặt tối thiểu 300 sản phẩm.', []];
        yield 'wrong minimum' => ['Hợp Phát nhận đặt tối thiểu 150 sản phẩm.', ['red moq 150 sản phẩm']];
        yield 'minimum of nobody named' => ['Số lượng đặt may tối thiểu là 50 chiếc.', ['yellow moq 50 chiếc']];
        yield 'exception with its condition' => ['Với mẫu có sẵn, xưởng nhận đơn từ 100 cái.', []];
        yield 'exception without its condition' => ['Xưởng nhận đơn từ 100 cái.', ['yellow moq 100 cái']];
        yield 'price steps' => ['Xưởng giảm giá 5% khi đặt từ 500 cái, 10% khi đặt từ 1.000 cái.', []];
        yield 'minimum followed by a price step' => ['Số lượng tối thiểu tại Hợp Phát: 100 túi mỗi đơn, có chiết khấu cho đơn từ 500 túi.', ['yellow moq 100 túi']];
        yield 'price at a quantity' => ['Giá 85.000đ cho đơn 300 cái.', []];
        yield 'no minimum' => ['Chúng tôi không giới hạn số lượng đặt hàng.', ['red moq không giới hạn số lượng đặt hàng']];
        yield 'size of a product' => ['Ngăn chính rộng tối thiểu 30 cm.', []];
        yield 'sample time' => ['Hợp Phát may mẫu trong 3–5 ngày.', []];
        yield 'wrong sample time' => ['Hợp Phát may mẫu trong 10 ngày.', ['red sample_time 10 ngày']];
        yield 'production after the sample' => ['Hợp Phát hoàn thành đơn hàng trong 7 ngày kể từ khi duyệt mẫu.', ['red production_time 7 ngày']];
        yield 'part of the approved time' => ['Hợp Phát sản xuất trong 10–20 ngày.', ['yellow production_time 10–20 ngày']];
        yield 'time of one order size' => ['Hợp Phát sản xuất đơn 500 túi trong 5–7 ngày.', ['yellow production_time 5–7 ngày']];
        yield 'time of a trip' => ['Balo 40L hợp với chuyến đi 7 ngày.', []];
        yield 'time to return goods' => ['Đổi trả: miễn phí với lỗi từ nhà sản xuất trong vòng 30 ngày.', []];
        yield 'wrong warranty' => ['Hợp Phát bảo hành 24 tháng cho đường may.', ['red warranty 24 tháng']];
        yield 'warranty in years' => ['Hợp Phát bảo hành 1 năm.', []];
        yield 'warranty without a term' => ['Balo của chúng tôi có bảo hành đường may.', []];
        yield 'approved delivery' => ['Xưởng miễn phí giao hàng trong nội thành.', []];
        yield 'joke with free' => ['Không có bữa trưa nào miễn phí, chiếc balo cũng vậy.', []];
        yield 'other house in the street' => ['Địa chỉ xưởng: 48/3 Đường Số 3, Bình Hưng Hòa.', ['red address 48/3 Đường Số 3, Bình Hưng Hòa.']];
        yield 'same house' => ['Địa chỉ xưởng: 46 Đường Số 3, Khu Phố 6, Bình Hưng Hòa.', []];
        yield 'promise nobody approved' => ['Chúng tôi cam kết hoàn tiền nếu lỗi.', ['yellow commitment cam kết hoàn tiền nếu lỗi']];
        yield 'forbidden words' => ['Hợp Phát có giá rẻ nhất thị trường.', ['red forbidden rẻ nhất thị trường']];
        yield 'forbidden words about others' => ['Đừng tin lời quảng cáo rẻ nhất thị trường.', ['yellow forbidden rẻ nhất thị trường']];
        yield 'staff of a customer' => ['Xưởng từng may balo cho công ty 200 nhân viên.', []];
        yield 'material' => ['Vải 100% cotton, mật độ 600D.', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('sentences')]
    public function test_a_sentence(string $sentence, array $expected): void
    {
        $this->assertSame($expected, self::run_("<p>{$sentence}</p>"));
    }

    public function test_the_place_the_sentence_and_the_approved_value_are_told(): void
    {
        $html = '<p>Mở bài.</p><h2>Về xưởng Hợp Phát</h2><p>Lý do chọn:</p><ul><li>Hơn 10 năm kinh nghiệm.</li><li>Vải tốt.</li></ul>';
        $rows = BusinessClaims::check($html, [['question' => 'Hợp Phát nhận tối thiểu bao nhiêu?', 'answer' => '<p>Tối thiểu 50 cái mỗi mẫu.</p>']], self::NAMES, self::facts());
        $this->assertCount(2, $rows);
        $this->assertSame(['red', 'experience', 'hơn 20 năm', 'Hơn 10 năm kinh nghiệm.', 'body', 1, 'Về xưởng Hợp Phát'], [$rows[0]['level'], $rows[0]['kind'], $rows[0]['approved'], $rows[0]['quote'], $rows[0]['place'], $rows[0]['section'], $rows[0]['heading']]);
        $this->assertSame(['red', 'moq', 'faq', null, 'Hợp Phát nhận tối thiểu bao nhiêu?'], [$rows[1]['level'], $rows[1]['kind'], $rows[1]['place'], $rows[1]['section'], $rows[1]['heading']]);
        $this->assertSame('300 sản phẩm; 100 sản phẩm (khi mẫu có sẵn)', $rows[1]['approved']);
    }

    public function test_a_table_is_read_with_its_row_and_column(): void
    {
        $table = '<table><thead><tr><th>Loại vải</th><th>Số lượng tối thiểu</th><th>Thời gian sản xuất</th></tr></thead><tbody><tr><td>Canvas</td><td>100 cái</td><td>10–15 ngày</td></tr></tbody></table>';
        $this->assertSame(['yellow moq 100 cái', 'yellow production_time 10–15 ngày'], self::run_($table));
        $prices = '<table><thead><tr><th>Số lượng</th><th>Đơn giá</th><th>Ghi chú</th></tr></thead><tbody><tr><td>100–299 cái</td><td>85.000đ</td><td>Chưa in</td></tr></tbody></table>';
        $this->assertSame([], self::run_($prices));
    }

    public function test_what_agrees_is_reported_as_ok_and_names_have_a_short_form(): void
    {
        $this->assertSame(['ok'], array_column(BusinessClaims::check('<p>Hợp Phát có hơn 20 năm kinh nghiệm.</p>', [], ['Xưởng May Balo Túi Xách Hợp Phát'], self::facts()), 'level'));
        $this->assertSame(['Xưởng May Balo Túi Xách Hợp Phát', 'Hợp Phát', 'Balo Quà Tặng'], BusinessClaims::aliases(['Xưởng May Balo Túi Xách Hợp Phát', 'Balo Quà Tặng', '']));
    }

    public function test_without_facts_every_claim_waits_for_somebody(): void
    {
        $this->assertSame(['yellow experience hơn 10 năm', 'yellow moq 150 sản phẩm'], self::run_('<p>Hợp Phát có hơn 10 năm kinh nghiệm.</p><p>Hợp Phát nhận đặt tối thiểu 150 sản phẩm.</p>', []));
    }

    public function test_only_an_exception_is_known(): void
    {
        $facts = [['kind' => 'moq', 'value' => '100 sản phẩm', 'condition' => 'mẫu có sẵn', 'site_ids' => [], 'mode' => 'default', 'status' => 'confirmed']];
        $this->assertSame(['yellow moq 500 cái'], self::run_('<p>Xưởng nhận đơn từ 500 cái.</p>', $facts));
    }
}
