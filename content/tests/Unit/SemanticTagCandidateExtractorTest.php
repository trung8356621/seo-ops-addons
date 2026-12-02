<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\ArticleBlockParser;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\ArticleTagCandidateExtractor;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagText;
use Omnichannel\Addons\Seo\Support\AnchorPhraseQuality;
use Tests\TestCase;

/**
 * Task 2A — lazy candidate extraction: segmentation, provenance, occurrence parity, Unicode, blocks,
 * headings, existing links, boilerplate.
 */
final class SemanticTagCandidateExtractorTest extends TestCase
{
    /** @var list<list<string>> */
    private array $lookups = [];

    private function extractor(array $global = []): ArticleTagCandidateExtractor
    {
        $this->lookups = [];

        return new ArticleTagCandidateExtractor(new ArticleBlockParser(), function (array $keys) use ($global): array {
            $this->lookups[] = $keys;

            return array_intersect_key(array_fill_keys($global, true), array_flip($keys));
        });
    }

    private static function evidence(array $dictionary = [], array $systemTag = [], array $light = [], array $titles = []): array
    {
        $postings = [];
        foreach ($titles as $i => $t) {
            foreach (array_unique(explode(' ', $t)) as $tok) {
                $postings[$tok][] = $i;
            }
        }

        return [
            'titles' => $titles,
            'postings' => $postings,
            'light' => array_fill_keys($light, true),
            'dictionary' => $dictionary,
            'system_tag' => array_fill_keys($systemTag, true),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function byKey(array $result): array
    {
        $out = [];
        foreach ($result['candidates'] as $c) {
            $out[$c['key']] = $c;
        }

        return $out;
    }

    public function test_minimal_delimiters_keep_vietnamese_compounds_intact(): void
    {
        $html = '<p>Túi vải không dệt giá rẻ. Vali cần kéo cho học sinh. Hộp nhựa trong suốt và bền.</p>'
            .'<p>Túi vải không dệt in logo. Vali cần kéo màu xanh. Hộp nhựa trong suốt chống nước.</p>';
        $c = self::byKey($this->extractor()->extract($html, self::evidence()));

        $this->assertArrayHasKey('túi vải không dệt giá rẻ', $c); // full run kept as one candidate
        $this->assertArrayHasKey('túi vải không dệt', $c);        // recurring sub-span validated by the article
        $this->assertArrayHasKey('vali cần kéo', $c);
        $this->assertArrayHasKey('hộp nhựa trong suốt', $c);
        foreach (array_keys($c) as $key) {
            $this->assertNotSame('vải', $key);
            $this->assertStringEndsNotWith(' không', $key);
            $this->assertStringStartsNotWith('dệt ', $key);
            $this->assertNotSame('suốt chống nước', $key);
        }
    }

    public function test_boilerplate_shortcodes_and_captions_are_filtered(): void
    {
        $html = '[caption id="a1"]<img src="x.jpg"> Ảnh balo mẫu đẹp[/caption]'
            .'<figure><img src="y.jpg"><figcaption>Chú thích balo laptop</figcaption></figure>'
            .'<p class="wp-caption-text">Balo du lịch caption</p>'
            .'<p>Liên hệ hotline 0909123456 hoặc email sale@example.com, xem https://example.com/balo-laptop</p>'
            .'<p>[gallery ids="1,2"] Balo laptop chống sốc cao cấp</p>';
        $keys = array_keys(self::byKey($this->extractor()->extract($html, self::evidence())));

        $this->assertContains('balo laptop chống sốc cao cấp', $keys);
        foreach ($keys as $key) {
            $this->assertStringNotContainsString('caption', $key);
            $this->assertStringNotContainsString('ảnh balo', $key);
            $this->assertStringNotContainsString('chú thích', $key);
            $this->assertStringNotContainsString('hotline', $key);
            $this->assertStringNotContainsString('example', $key);
            $this->assertStringNotContainsString('0909123456', $key);
            $this->assertStringNotContainsString('gallery', $key);
        }
    }

    public function test_headings_give_evidence_but_are_never_occurrences(): void
    {
        $html = '<h2>Khóa kéo YKK</h2><h3>Đầu kéo kim loại chính hãng</h3>'
            .'<p>Balo dùng khóa kéo YKK bền chắc, đường may khóa kéo YKK đẹp.</p>';
        $c = self::byKey($this->extractor()->extract($html, self::evidence()));

        $this->assertArrayHasKey('khóa kéo ykk', $c);
        $this->assertContains('title_heading', $c['khóa kéo ykk']['sources']);
        $this->assertSame(2, $c['khóa kéo ykk']['occurrence_count']); // the heading copy is not counted
        $this->assertArrayNotHasKey('đầu kéo kim loại chính hãng', $c); // heading-only phrase is no candidate
    }

    public function test_existing_links_count_as_linked_not_as_anchor_occurrences(): void
    {
        $html = '<p>Chọn <a href="https://s.test/a">balo chống gù</a> cho bé. Balo chống gù giúp lưng thẳng.</p>'
            .'<p>Mua <a href="https://s.test/b">túi đeo chéo nam</a> ngay.</p>';
        $ex = $this->extractor();
        $ex = $this->extractor(['balo chống gù']);
        $c = self::byKey($ex->extract($html, self::evidence(['túi đeo chéo nam' => 7])));

        $this->assertSame(1, $c['balo chống gù']['occurrence_count']);
        $this->assertSame(1, $c['balo chống gù']['linked_occurrences']);
        $this->assertTrue($c['balo chống gù']['linkable']);
        // a Dictionary phrase that only appears inside an existing link is not a candidate
        $this->assertArrayNotHasKey('túi đeo chéo nam', $c);
        $occ = $ex->occurrences($html, ['túi đeo chéo nam']);
        $this->assertSame([0, 1], [$occ['túi đeo chéo nam']['occurrence_count'], $occ['túi đeo chéo nam']['linked_occurrences']]);
        // n-grams never span a link boundary
        $this->assertArrayNotHasKey('chọn balo chống gù', $c);
    }

    public function test_phrases_never_span_block_boundaries(): void
    {
        $html = '<p>Sản xuất balo</p><p>vải bố dày dặn. Balo vải bố bền.</p><ul><li>balo</li><li>vải bố canvas</li></ul>';
        $occ = $this->extractor()->occurrences($html, ['balo vải bố', 'vải bố']);

        $this->assertSame(1, $occ['balo vải bố']['occurrence_count']);
        $this->assertSame(3, $occ['vải bố']['occurrence_count']);
    }

    public function test_unicode_nfd_input_and_diacritics_are_preserved(): void
    {
        $nfd = \Normalizer::normalize('Khóa kéo răng cưa bền. Khóa kéo răng cưa đẹp.', \Normalizer::FORM_D);
        $html = '<p>'.$nfd.'</p><p>Khoa keo rang cua khong dau.</p>';
        $occ = $this->extractor()->occurrences($html, ['khóa kéo răng cưa', 'khoa keo rang cua']);

        $this->assertSame(2, $occ['khóa kéo răng cưa']['occurrence_count']);
        $this->assertSame(1, $occ['khoa keo rang cua']['occurrence_count']);
        $this->assertSame(SemanticTagText::key('KHÓA KÉO'), 'khóa kéo');
    }

    public function test_occurrence_count_matches_editor_matcher_semantics(): void
    {
        // JS normalizePhraseForMatch: lowercase, strip apostrophes, punctuation -> space; per block; resumes after hit.
        $html = "<p>Balo laptop, balo-laptop; BALO LAPTOP! Balo laptop's</p><p>balo laptopx</p>";
        $occ = $this->extractor()->occurrences($html, ['balo laptop']);

        $this->assertSame(3, $occ['balo laptop']['occurrence_count']); // "laptop's" -> "laptops", "laptopx" differ
        $this->assertSame(2, SemanticTagText::countIn('a a a a', 'a a'));
    }

    public function test_dictionary_and_system_tag_provenance_use_site_keyword_only(): void
    {
        $html = '<p>In lụa trên túi canvas. In lụa giá tốt. Túi canvas trơn.</p>';
        $evidence = self::evidence(['in lụa' => 11, 'túi canvas' => 12], [12]);
        $c = self::byKey($this->extractor(['giá tốt'])->extract($html, $evidence));

        $this->assertSame(11, $c['in lụa']['keyword_id']);
        $this->assertContains('dictionary', $c['in lụa']['sources']);
        $this->assertFalse($c['in lụa']['system_tag']);
        $this->assertTrue($c['túi canvas']['system_tag']);
        $this->assertSame(2, $c['in lụa']['occurrence_count']);
    }

    public function test_global_keyword_is_boundary_evidence_without_keyword_id(): void
    {
        $html = '<p>Balo chống nước siêu nhẹ cho dân phượt.</p>';
        $c = self::byKey($this->extractor(['balo chống nước'])->extract($html, self::evidence()));

        $this->assertArrayHasKey('balo chống nước', $c);
        $this->assertContains('keyword', $c['balo chống nước']['sources']);
        $this->assertNull($c['balo chống nước']['keyword_id']); // nothing borrowed from other sites
        $this->assertCount(1, $this->lookups);                  // one batched lookup per extraction
    }

    public function test_priority_and_limit_report_truncation_without_hard_frequency_threshold(): void
    {
        $html = '<p>Balo học sinh tiểu học. Cặp sách chống gù lưng. Túi rút dây thể thao. Ví da bò thật.</p>';
        $r = $this->extractor()->extract($html, self::evidence(['ví da bò thật' => 5]), '', 2);

        $this->assertCount(2, $r['candidates']);
        $this->assertSame('ví da bò thật', $r['candidates'][0]['key']); // dictionary first
        $this->assertGreaterThan(0, $r['truncated']);
        $this->assertSame($r['total'], count($r['candidates']) + $r['truncated']);
        $singles = array_filter($r['candidates'], static fn (array $c): bool => $c['signals']['freq'] === 1);
        $this->assertNotEmpty($singles); // frequency 1 phrases are kept
    }

    public function test_generic_phrase_rules(): void
    {
        $this->assertTrue(AnchorPhraseQuality::isGenericPhrase('liên hệ ngay'));
        $this->assertTrue(AnchorPhraseQuality::isGenericPhrase('và của'));
        $this->assertFalse(AnchorPhraseQuality::isGenericPhrase('túi da'));
        // V2 rule unchanged (moved verbatim)
        $this->assertTrue(AnchorPhraseQuality::isGenericAnchor('túi da'));
        $this->assertFalse(AnchorPhraseQuality::isGenericAnchor('balo laptop chống sốc'));
        $this->assertTrue(AnchorPhraseQuality::isGenericAnchor('sản phẩm'));
    }
}
