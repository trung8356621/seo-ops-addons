<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAutoAllowPolicy as Policy;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSemanticCheck;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSemanticEvidence;
use Omnichannel\Addons\ContentProjects\Services\Foundation\KeywordTextRepair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Quality step before Auto Allow (pure). Two unrelated industries: nothing may depend on one website's words. */
final class FoundationSemanticCheckTest extends TestCase
{
    private const MATCH = [
        'bags' => ['taxonomy' => [
            'products' => [['canonical' => 'balo laptop', 'aliases' => ['balo máy tính']], ['canonical' => 'balo học sinh', 'aliases' => []], ['canonical' => 'túi vải', 'aliases' => ['túi canvas']], ['canonical' => 'túi trống', 'aliases' => []]],
            'materials' => [['canonical' => 'vải dù', 'aliases' => []], ['canonical' => 'vải canvas', 'aliases' => []]],
            'features' => [['canonical' => 'chống nước', 'aliases' => []]],
            'audiences' => [['canonical' => 'phòng gym', 'aliases' => []]],
        ]],
        'coffee' => ['taxonomy' => [
            'products' => [['canonical' => 'cà phê hạt', 'aliases' => []], ['canonical' => 'cà phê bột', 'aliases' => []], ['canonical' => 'máy pha cà phê', 'aliases' => []], ['canonical' => 'máy xay cà phê', 'aliases' => []]],
            'materials' => [['canonical' => 'hạt robusta', 'aliases' => []], ['canonical' => 'hạt arabica', 'aliases' => []]],
        ]],
    ];

    private const TOPICS = [
        'bags' => [1 => 'Balo Laptop', 2 => 'Balo Học Sinh', 3 => 'Túi Vải', 4 => 'Vải Dù', 5 => 'Balo Quà Tặng', 6 => 'Balo Laptop Chống Nước'],
        'coffee' => [1 => 'Cà Phê Hạt', 2 => 'Máy Pha Cà Phê', 3 => 'Hạt Robusta', 4 => 'Máy Xay Cà Phê'],
    ];

    private static function text(string $industry, array $corpus = []): KeywordTextRepair
    {
        return new KeywordTextRepair($corpus, [...array_values(self::TOPICS[$industry]), ...FoundationSemanticEvidence::names(self::MATCH[$industry])]);
    }

    private static function checker(string $industry, array $tags = [], array $corpus = [], array $twins = []): FoundationSemanticCheck
    {
        return new FoundationSemanticCheck(self::TOPICS[$industry], $tags, self::MATCH[$industry], self::text($industry, $corpus), $twins);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string}> */
    public static function damaged(): array
    {
        return [
            'joined words' => ['bags', 'sản xuấtbalo laptop', 'sản xuất balo laptop', 'joined'],
            'joined before a capital' => ['bags', 'vải dùYKK', 'vải dù ykk', 'joined'],
            'another industry' => ['coffee', 'mua cà phêhạt', 'mua cà phê hạt', 'joined'],
            'spaces only' => ['bags', "  balo \u{00A0}  laptop ", 'balo laptop', null],
            'sound text' => ['coffee', 'máy pha cà phê', 'máy pha cà phê', null],
            'brand name is not a spelling error' => ['bags', 'balo laptop TANIPHARCO', 'balo laptop tanipharco', null],
        ];
    }

    #[DataProvider('damaged')]
    public function test_text_is_read_correctly_and_every_repair_is_listed(string $industry, string $raw, string $expected, ?string $type): void
    {
        $fix = self::text($industry, ['sản xuất balo', 'mua cà phê', 'sản xuất túi', 'sản xuất vải', 'mua hạt', 'mua máy'])->repair($raw);
        self::assertSame($expected, $fix['text']);
        self::assertSame($type === null ? [] : [$type], array_column($fix['repairs'], 'type'));
    }

    public function test_a_supported_topic_is_verified_with_its_evidence(): void
    {
        $bags = self::checker('bags');
        $byText = $bags->check('xưởng may balo laptop giá sỉ', 'keep', ['topic_ref' => 'topic:1']);
        self::assertSame(['verified', [], ['keyword', 'no_previous_topic']], [$byText['verdict'], $byText['codes'], $byText['evidence']]);
        $byPage = $bags->check('may balo Honda Sông Trà', 'keep', ['topic_ref' => 'topic:5'], ['live_target' => true, 'url' => 'https://x.test/may-balo-qua-tang-honda-song-tra/']);
        self::assertSame(['verified', true], [$byPage['verdict'], in_array('page', $byPage['evidence'], true)]);
        self::assertSame('verified', self::checker('coffee')->check('bán máy pha cà phê cũ', 'keep', ['topic_ref' => 'topic:2'])['verdict']);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>, 4: string}> */
    public static function wrong(): array
    {
        $viaTag = static fn (int $t): array => ['topic_ref' => 'topic:'.$t, 'topic_source' => 'canonical_tag', 'range_tag_ids' => [9]];

        return [
            'Topic only from one Tag' => ['bags', 'balo giữ nhiệt', $viaTag(4), [], 'topic_from_tag_only'],
            'another product' => ['bags', 'túi trống', ['topic_ref' => 'topic:1'], [], 'different_product'],
            'a narrower Topic exists' => ['bags', 'balo laptop chống nước', ['topic_ref' => 'topic:1'], [], 'other_topic_fits_better'],
            'the page is about another Topic' => ['bags', 'balo đẹp cho bé', ['topic_ref' => 'topic:1'], ['live_target' => true, 'title' => 'Balo học sinh'], 'page_fits_other_topic'],
            'nothing of the industry' => ['bags', 'thời tiết hôm nay', ['topic_ref' => 'topic:1'], [], 'no_industry_link'],
            'one bare product word' => ['bags', 'balo', ['topic_ref' => 'topic:1'], [], 'too_broad'],
            'a ranking page would move' => ['bags', 'balo laptop', ['topic_ref' => 'topic:1'], ['live_target' => true, 'topic_id' => 5, 'title' => 'Mẫu mới 2026'], 'page_already_in_topic'],
            'another industry, another product' => ['coffee', 'máy xay cà phê', ['topic_ref' => 'topic:2'], [], 'other_topic_fits_better'],
            'unknown Topic' => ['coffee', 'cà phê hạt', ['topic_ref' => 'topic:99'], [], 'topic_not_supported'],
        ];
    }

    #[DataProvider('wrong')]
    public function test_an_unsupported_topic_goes_to_the_agent_never_to_auto_allow_or_the_owner(string $industry, string $phrase, array $p, array $row, string $code): void
    {
        $p += ['confidence' => 0.99];
        $check = self::checker($industry, [4 => [9 => 'Vải dù']])->check($phrase, 'keep', $p, $row);
        self::assertSame('agent', $check['verdict']);
        self::assertContains($code, $check['codes']);
        self::assertArrayHasKey($code, FoundationSemanticCheck::LABELS);
        self::assertSame('agent', Policy::outcome('keep', $p, ['semantic' => $check])['outcome']);
    }

    public function test_a_damaged_commercial_keyword_is_never_quarantined_automatically(): void
    {
        $bags = self::checker('bags', corpus: ['sản xuất balo', 'sản xuất túi', 'sản xuất vải'], twins: ['balo quà tặng' => ['ref' => 'keyword:7', 'topic_id' => 5]]);
        $p = ['confidence' => 0.95, 'reason' => 'Lỗi chữ'];

        $sure = $bags->check('balo laptopchống nước', 'quarantine', $p);
        self::assertSame(['corrected', 'topic:6', 'balo laptop chống nước'], [$sure['verdict'], $sure['correction']['topic_ref'], $sure['correction']['canonical_phrase']]);
        $twin = $bags->check('baloquà tặng', 'quarantine', $p);
        self::assertSame(['corrected', 'topic:5', 'keyword:7'], [$twin['verdict'], $twin['correction']['topic_ref'], $twin['correction']['canonical_ref']]);
        $current = $bags->check('balo laptopTANIPHARCO', 'quarantine', $p, ['topic_id' => 1]);
        self::assertSame('corrected', $current['verdict']);
        self::assertArrayNotHasKey('topic_ref', $current['correction'], 'the Topic it already has stays');
        $unclear = $bags->check('sản xuấtbalo xanh', 'quarantine', $p);
        self::assertSame(['agent', ['text_error_not_junk']], [$unclear['verdict'], $unclear['codes']]);
        // Even on a live page: the Agent reads it first; it is only a conflict when the Agent still wants it out.
        self::assertSame('agent', Policy::outcome('quarantine', $p, ['semantic' => $unclear, 'live_target' => true, 'semantic_flags' => ['MALFORMED_TEXT']])['outcome']);
        self::assertSame(['outcome' => 'owner', 'code' => 'live_seo_target'], Policy::outcome('quarantine', $p + ['semantic_review' => ['basis' => 'x']], ['semantic' => $unclear, 'live_target' => true]));

        self::assertSame('verified', $bags->check('xem thêm tại đây', 'quarantine', $p)['verdict'], 'real junk still leaves without anyone');
        self::assertSame(['quarantine_has_industry_term'], $bags->check('balo học sinh lớp 1', 'quarantine', $p)['codes']);
    }

    public function test_missing_sources_are_not_an_error(): void
    {
        $bare = new FoundationSemanticCheck([1 => 'Balo Laptop'], [], null, new KeywordTextRepair([], []));
        self::assertSame('verified', $bare->check('balo laptop nam', 'keep', ['topic_ref' => 'topic:1'])['verdict']);
        self::assertSame('agent', $bare->check('túi trống', 'keep', ['topic_ref' => 'topic:1'])['verdict']);
    }

    public function test_policy_outcomes_after_the_agent_looked_again(): void
    {
        $wrong = ['verdict' => 'agent', 'codes' => ['topic_from_tag_only']];
        $moves = ['verdict' => 'agent', 'codes' => ['page_already_in_topic']];
        $p = ['topic_ref' => 'topic:1', 'confidence' => 0.8];
        $reviewed = $p + ['semantic_review' => ['basis' => 'Trang mô tả đúng Topic']];
        self::assertSame(['outcome' => 'agent', 'code' => 'topic_from_tag_only'], Policy::outcome('keep', $p, ['semantic' => $wrong]));
        self::assertSame('auto', Policy::outcome('keep', $reviewed, ['semantic' => $wrong])['outcome']);
        self::assertSame(['outcome' => 'owner', 'code' => 'page_topic_conflict'], Policy::outcome('keep', $reviewed, ['semantic' => $moves]));
        self::assertSame(['outcome' => 'agent', 'code' => 'low_confidence'], Policy::outcome('keep', ['confidence' => 0.2] + $p, ['semantic' => ['verdict' => 'verified', 'codes' => []]]));
        self::assertSame(['outcome' => 'owner', 'code' => 'low_confidence'], Policy::outcome('keep', ['confidence' => 0.2] + $reviewed, ['semantic' => $wrong]));
        foreach (['doubt' => ['doubt' => ['reason' => 'x']], 'reopened' => [], 'locked_topic' => []] as $code => $extra) {
            self::assertSame(['outcome' => 'owner', 'code' => $code], Policy::outcome('keep', $p + $extra, ['semantic' => $wrong, 'reopened' => $code === 'reopened', 'locked_topic' => $code === 'locked_topic']), 'a real conflict never waits for the Agent');
        }
    }
}
