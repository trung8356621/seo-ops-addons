<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\AuditRankingUniverse;
use Omnichannel\Addons\Seo\Support\ArticlePublicationStatus;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use Omnichannel\Addons\Seo\Support\SeoScoringStatus;
use PHPUnit\Framework\TestCase;

/** V2.5 F5/F6: one eligible universe for low and high ranking, filters before ordering, deterministic ties. */
final class AuditRankingUniverseTest extends TestCase
{
    private const VIOLATIONS = SeoScoringRulesRegistry::META_KEY_VIOLATIONS;

    public function test_stored_score_without_violation_details_is_audited_and_eligible(): void
    {
        // Mirrors Round 3 5-K: score 90, published post, focus keyword, no seo_rule_violations meta.
        $result = AuditRankingUniverse::classify(
            [10, 11],
            [10 => 90.0, 11 => 71.0],
            [10 => ['seo_focus_keyword' => 'vải spunbond'], 11 => ['seo_focus_keyword' => 'tpu', self::VIOLATIONS => '["h2_missing"]']],
            [],
        );

        self::assertSame([10, 11], array_column($result['eligible'], 'id'));
        self::assertSame(2, $result['audited']);
        self::assertSame(1, $result['with_violations']);
        self::assertFalse($result['eligible'][0]['violations']);
    }

    public function test_low_and_high_rank_the_same_universe_in_opposite_directions_with_id_tie_breaker(): void
    {
        $ids = [5, 3, 9, 7, 1];
        $scores = [5 => 40.0, 3 => 40.0, 9 => 80.0, 7 => 80.0, 1 => 59.0];
        $metas = array_fill_keys($ids, ['seo_focus_keyword' => 'kw']);
        $classified = AuditRankingUniverse::classify($ids, $scores, $metas, []);

        $low = array_column(AuditRankingUniverse::order($classified['eligible'], false), 'id');
        $high = array_column(AuditRankingUniverse::order($classified['eligible'], true), 'id');

        self::assertSame([3, 5, 1, 7, 9], $low);
        self::assertSame([7, 9, 1, 3, 5], $high);
        self::assertEqualsCanonicalizing($low, $high);
        self::assertSame(3, $classified['below_threshold']);
        // Shuffled input order must not change the result (no dependence on database row order).
        $shuffled = AuditRankingUniverse::classify([1, 7, 9, 3, 5], $scores, $metas, []);
        self::assertSame($low, array_column(AuditRankingUniverse::order($shuffled['eligible'], false), 'id'));
    }

    public function test_null_is_unscored_but_zero_is_a_real_score(): void
    {
        $result = AuditRankingUniverse::classify(
            [1, 2],
            [1 => null, 2 => 0.0],
            [1 => ['seo_focus_keyword' => 'a'], 2 => ['seo_focus_keyword' => 'b']],
            [],
        );

        self::assertSame([2], array_column($result['eligible'], 'id'));
        self::assertSame(1, $result['excluded']['unscored']);
        self::assertSame(1, $result['zero']);
        self::assertSame(1, $result['scored']);
    }

    public function test_exclusion_reasons_are_applied_before_ranking(): void
    {
        $status = SeoScoringStatus::META_KEY_STATUS;
        $result = AuditRankingUniverse::classify(
            [1, 2, 3, 4, 5, 6],
            [1 => 99.0, 2 => 98.0, 3 => 97.0, 4 => 96.0, 5 => 95.0, 6 => 10.0],
            [
                1 => ['seo_focus_keyword' => 'a', 'wp_post_type' => 'page'],
                2 => ['seo_focus_keyword' => 'a', 'wp_post_type' => 'wp_block'],
                3 => ['seo_focus_keyword' => ''],
                4 => ['seo_focus_keyword' => 'a', $status => SeoScoringStatus::STATUS_PENDING],
                5 => [],
                6 => ['seo_focus_keyword' => 'a', $status => SeoScoringStatus::STATUS_COMPLETED],
            ],
            [5 => true], // focus binding through keyword_meta main_article_id
        );

        self::assertSame([5, 6], array_column(AuditRankingUniverse::order($result['eligible'], true), 'id'));
        self::assertSame(1, $result['excluded']['page']);
        self::assertSame(1, $result['excluded']['protected_wp_object']);
        self::assertSame(1, $result['excluded']['missing_focus_keyword']);
        self::assertSame(1, $result['excluded']['scoring_not_completed']);
        self::assertSame(5, $result['with_focus']);
    }

    public function test_publication_status_is_canonical_with_stored_value_preserved(): void
    {
        self::assertSame('published', ArticlePublicationStatus::canonical('publish'));
        self::assertSame('published', ArticlePublicationStatus::canonical('published'));
        self::assertSame('draft', ArticlePublicationStatus::canonical('draft'));
        self::assertSame('unknown', ArticlePublicationStatus::canonical(''));
        self::assertSame(['publish', 'published'], ArticlePublicationStatus::storedValuesFor('published'));
        self::assertSame(['publish', 'published'], ArticlePublicationStatus::storedValuesFor('publish'));
        self::assertSame(['draft'], ArticlePublicationStatus::storedValuesFor('draft'));
    }
}
