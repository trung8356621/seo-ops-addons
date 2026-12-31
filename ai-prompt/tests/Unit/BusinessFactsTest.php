<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BusinessFactsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fact(string $kind, string $value, array $more = []): array
    {
        return $more + ['kind' => $kind, 'value' => $value, 'status' => 'confirmed'];
    }

    /** @return iterable<string, array{string, string, ?array{0: float, 1: float}}> */
    public static function measures(): iterable
    {
        yield 'years' => ['experience', 'hơn 20 năm', [20.0, 20.0]];
        yield 'people' => ['workforce', 'hơn 50 công nhân', [50.0, 50.0]];
        yield 'thousands' => ['moq', '1.000 sản phẩm', [1000.0, 1000.0]];
        yield 'day range' => ['production_time', '7–14 ngày', [7.0, 14.0]];
        yield 'words between' => ['production_time', '7 đến 10 ngày làm việc', [7.0, 10.0]];
        yield 'weeks' => ['production_time', '2-3 tuần', [14.0, 21.0]];
        yield 'warranty in years' => ['warranty', '1 năm', [12.0, 12.0]];
        yield 'no figure' => ['warranty', 'theo thỏa thuận', null];
    }

    /** @param ?array{0: float, 1: float} $range */
    #[DataProvider('measures')]
    public function test_measure(string $kind, string $text, ?array $range): void
    {
        $this->assertSame($range, ($m = BusinessFacts::measure($kind, $text)) === null ? null : [$m['lo'], $m['hi']]);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function unsound(): iterable
    {
        yield 'unknown kind' => [[self::fact('price', '5')], 'Loại dữ kiện'];
        yield 'no value' => [[self::fact('shipping', ' ')], 'chưa có giá trị'];
        yield 'no figure' => [[self::fact('moq', 'ít')], 'số lượng'];
        yield 'two general values' => [[self::fact('moq', '300 sản phẩm'), self::fact('moq', '100 sản phẩm')], 'hai giá trị'];
        yield 'same condition twice' => [[self::fact('moq', '300 cái', ['condition' => 'Mẫu có sẵn']), self::fact('moq', '100 cái', ['condition' => 'mẫu  có sẵn.'])], 'hai giá trị'];
        yield 'locked with a condition' => [[self::fact('moq', '300 cái', ['mode' => 'locked', 'condition' => 'mẫu có sẵn'])], 'khóa'];
        yield 'exception to a locked fact' => [[self::fact('moq', '300 cái', ['mode' => 'locked']), self::fact('moq', '100 cái', ['condition' => 'mẫu có sẵn'])], 'khóa'];
        yield 'foreign website' => [[self::fact('moq', '300 cái', ['site_ids' => [9]])], 'website'];
    }

    /** @param list<array<string, mixed>> $rows */
    #[DataProvider('unsound')]
    public function test_a_list_that_leaves_a_doubt_is_refused(array $rows, string $why): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($why);
        BusinessFacts::validated($rows, [1, 2]);
    }

    public function test_the_value_of_a_website_replaces_the_general_one_and_a_condition_stays_a_condition(): void
    {
        $facts = BusinessFacts::validated([
            self::fact('moq', '300 sản phẩm'),
            self::fact('moq', '100 sản phẩm', ['condition' => 'mẫu có sẵn']),
            self::fact('moq', '50 sản phẩm', ['site_ids' => [2]]),
            self::fact('warranty', '12 tháng', ['status' => 'pending']),
        ], [1, 2]);
        $values = static fn (int $site): array => array_column(BusinessFacts::forSite($facts, $site), 'value');
        $this->assertSame(['300 sản phẩm', '100 sản phẩm'], $values(1));
        $this->assertSame(['100 sản phẩm', '50 sản phẩm'], $values(2));
        $text = BusinessFacts::promptText('x@1', BusinessFacts::forSite($facts, 1));
        $this->assertStringContainsString('- Số lượng đặt tối thiểu (only when: mẫu có sẵn): 100 sản phẩm', $text);
        $this->assertStringContainsString('If it is not clear, use the value without a condition', $text);
        $this->assertStringNotContainsString('12 tháng', $text);
        $this->assertSame('', BusinessFacts::promptText('x@1', []));
    }
}
