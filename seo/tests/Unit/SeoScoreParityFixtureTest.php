<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Omnichannel\Addons\Seo\Services\SeoScoringCalculator;
use Omnichannel\Addons\Seo\Services\SeoScoringEngine;
use Omnichannel\Addons\Seo\Support\ArticleHtmlStructure;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use Tests\Support\ProjectRoot;
use Tests\TestCase;

/**
 * PHP side of the score parity cases; the editor runs the same file in tests/js/score-parity.mjs.
 * After a wanted rule change: SEO_PARITY_WRITE=1 writes the expected values again, then read the diff.
 */
final class SeoScoreParityFixtureTest extends TestCase
{
    public function test_php_gives_the_expected_scores_of_the_shared_cases(): void
    {
        $path = dirname(__DIR__).'/Fixtures/seo_score_parity_cases.json';
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $write = getenv('SEO_PARITY_WRITE') === '1';
        if ($write) {
            $fixture['rules'] = array_map(static fn (array $r): array => $r + ['enabled' => true], SeoScoringRulesRegistry::defaultRules());
        }
        foreach ($fixture['cases'] as $i => $row) {
            $c = $row + $fixture['base'];
            $violations = app(SeoScoringEngine::class)->analyzeViolations($c['html'], $c['keyword'], $c['faqs'], [
                'seo_title' => $c['title'], 'meta_description' => $c['meta'], 'slug' => $c['slug'], 'domain' => $c['domain'], 'article_length_target' => $c['length'],
            ]);
            $got = ['expected_score' => SeoScoringCalculator::scoreFromViolations($violations)];
            sort($violations);
            $got += ['expected_violations' => $violations, 'expected_words' => count(ArticleHtmlStructure::words($c['html']))];
            if ($write) {
                $fixture['cases'][$i] = array_merge($row, $got);
                continue;
            }
            self::assertSame($got, array_intersect_key($row, $got), $row['name']);
        }
        if ($write) {
            file_put_contents($path, json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");
            self::markTestIncomplete('Expected values written.');
        }
    }

    public function test_sections_are_ranges_of_the_original(): void
    {
        $html = "<p>Mở bài</p>\n<h2 class=\"a\">Chất liệu</h2><p>Vải</p><h2>Giá</h2><table><tr><td>1</td></tr></table><h2>FAQ</h2><p>x</p><h2>Kết luận</h2><p>y</p>";
        $sections = ArticleHtmlStructure::sections($html);
        self::assertSame($html, implode('', array_column($sections, 'html')));
        self::assertSame(['intro', 'body', 'body', 'faq', 'closing'], array_column($sections, 'kind'));
        self::assertSame([false, true, false, false, false], array_map(ArticleHtmlStructure::wantsImage(...), $sections));
        self::assertSame(1, ArticleHtmlStructure::imageCap($html));
    }

    public function test_list_summary_does_not_parse_body(): void
    {
        $source = file_get_contents(
            ProjectRoot::addonsPath().'/content/src/Support/ArticleListSeoSummary.php'
        );
        self::assertIsString($source);
        self::assertStringNotContainsString('analyzeSubmittedContent', $source);
        self::assertStringNotContainsString('Http::', $source);
        self::assertStringContainsString('score_stale', $source);
    }
}
