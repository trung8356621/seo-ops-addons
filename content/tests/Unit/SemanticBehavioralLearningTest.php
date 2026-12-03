<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticFeedbackContext;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagFeedbackGate;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticBehaviorScorer;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackRecorder;
use Tests\TestCase;

/**
 * Semantic Behavioral Learning V1 — feedback gate, recorder and scorer against an in-memory schema.
 * Fixture data only; nothing here touches production statistics.
 */
final class SemanticBehavioralLearningTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const TABLES = [
        'seo_semantic_feedback_batches', 'seo_semantic_feedback_evidence', 'seo_semantic_feedback_stats',
        'seo_semantic_tag_keywords', 'seo_semantic_tags', 'seo_keyword_group_keywords', 'keywords', 'article_meta', 'articles',
    ];

    private int $batch = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection(self::C);
        foreach (self::TABLES as $t) {
            $schema->dropIfExists($t);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->unsignedInteger('document_version')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->string('phrase')->unique();
            $t->string('type')->default('normal');
            $t->timestamps();
        });
        $schema->create('seo_keyword_group_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('language', 16)->default('');
            $t->timestamps();
        });
        $schema->create('seo_semantic_tags', function (Blueprint $t): void {
            $t->id();
            $t->string('label_key');
        });
        $schema->create('seo_semantic_tag_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tag_id');
        });
        (require dirname(__DIR__, 3).'/search-intelligence/database/migrations/2026_12_03_150000_create_seo_semantic_feedback.php')->up();

        config(['semantic_tags.feedback_enabled' => true, 'semantic_tags.behavior_ranking' => 'shadow',
            'semantic_tags.behavior_prior' => 2.0, 'semantic_tags.behavior_confidence_k' => 5.0,
            'semantic_tags.behavior_min_evidence' => 3, 'semantic_tags.behavior_max_adjust' => 0.15]);

        $db = DB::connection(self::C);
        // [id, site, language, focus keyword, group]
        foreach ([[1, 1, 'vi', 'tẩy áo trắng', 10], [2, 1, 'vi', 'phụ kiện balo', null], [3, 1, 'vi', 'tẩy vết ố', 10],
            [4, 2, 'vi', 'tẩy áo trắng', 10], [5, 1, 'en', 'tẩy áo trắng', 10], [6, 1, 'vi', null, null],
            [7, 1, 'vi', 'tẩy áo trắng', 10], [8, 1, 'vi', 'tẩy áo trắng', 10], [9, 1, 'vi', 'tẩy áo trắng', 10]] as [$id, $site, $lang, $focus, $group]) {
            $db->table('articles')->insert(['id' => $id, 'site_id' => $site, 'title' => 'A'.$id, 'language' => $lang,
                'body' => '<p>x</p>', 'document_version' => 5]);
            $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => 'wp_permalink', 'meta_value' => "https://s{$site}.test/a{$id}"]);
            if ($focus !== null) {
                $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => 'seo_focus_keyword', 'meta_value' => $focus]);
                $kid = (int) ($db->table('keywords')->where('phrase', $focus)->value('id') ?? $db->table('keywords')->insertGetId(['phrase' => $focus]));
                if ($group !== null) {
                    $db->table('seo_keyword_group_keywords')->insert(['site_id' => $site, 'group_id' => $group, 'keyword_id' => $kid, 'language' => $lang]);
                }
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $t) {
            Schema::connection(self::C)->dropIfExists($t);
        }
        parent::tearDown();
    }

    public function test_disabled_flag_writes_nothing(): void
    {
        config(['semantic_tags.feedback_enabled' => false]);
        [$status, $body] = $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        $this->assertSame([200, 'disabled'], [$status, $body['status']]);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_stats')->count());
    }

    public function test_batch_validation(): void
    {
        $gate = app(SemanticTagFeedbackGate::class);
        $article = SeoArticle::query()->findOrFail(1);
        $this->assertSame('batch_id_invalid', $gate->record($article, ['batch_id' => 'bad id!', 'events' => [['type' => 'tag']]], 1)[1]['error']);
        $this->assertSame('events_invalid', $gate->record($article, ['batch_id' => 'b1', 'events' => []], 1)[1]['error']);
        config(['semantic_tags.feedback_max_events' => 2]);
        $this->assertSame('events_invalid', $gate->record($article, ['batch_id' => 'b1', 'events' => [[], [], []]], 1)[1]['error']);

        [, $body] = $this->send(1, [
            ['type' => 'nope'],
            ['type' => 'tag', 'tag_label' => '', 'state' => 'dismissed'],
        ]);
        $this->assertSame(2, $body['rejected']);
        [, $body] = $this->send(1, [
            ['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'liked'],
            ['type' => 'phrase', 'tag_label' => 'kim loại', 'phrase' => '12345', 'state' => 'pos'],
        ]);
        $this->assertSame(['state_invalid', 'phrase_quality'], $body['rejected_reasons']);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_evidence')->count());
    }

    public function test_identity_normalizes_nfc_whitespace_and_case(): void
    {
        $decomposed = \Normalizer::normalize('Kim  Loại', \Normalizer::FORM_D);
        $this->send(1, [['type' => 'tag', 'tag_label' => $decomposed, 'state' => 'dismissed']]);
        $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        $rows = DB::connection(self::C)->table('seo_semantic_feedback_stats')->where('kind', 'tag_context')->get();
        $this->assertSame(['a:1', 'f:tẩy áo trắng', 'g:10'], $rows->pluck('context_key')->sort()->values()->all());
        $this->assertSame(['kim loại'], $rows->pluck('subject_key')->unique()->values()->all());
        $this->assertSame([1.0], $rows->pluck('negative')->map(static fn ($v) => (float) $v)->unique()->values()->all());
    }

    public function test_replayed_batch_is_idempotent_and_counted(): void
    {
        $events = [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']];
        [, $first] = $this->send(1, $events, 'same-batch');
        [, $second] = $this->send(1, $events, 'same-batch', 2);
        $this->assertSame(['ok', 3], [$first['status'], $first['applied']]);
        $this->assertSame(['replay', 0], [$second['status'], $second['applied']]);
        $batch = DB::connection(self::C)->table('seo_semantic_feedback_batches')->first();
        $this->assertSame([1, 2], [(int) $batch->replays, (int) $batch->client_attempt]);
        $this->assertSame(1.0, (float) $this->stat('tag_context', 'g:10', 'kim loại')->negative);
    }

    public function test_repeated_clicks_and_retries_never_inflate_one_article(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        }
        $stat = $this->stat('tag_context', 'g:10', 'kim loại');
        $this->assertSame([1.0, 1, 1], [(float) $stat->negative, (int) $stat->evidence_articles, (int) $stat->events]);
        $this->assertSame(3, DB::connection(self::C)->table('seo_semantic_feedback_evidence')->count()); // a:1, f:, g:
    }

    public function test_restore_retracts_the_article_contribution(): void
    {
        $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        [, $body] = $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'none']]);
        $this->assertSame(3, $body['applied']);
        $stat = $this->stat('tag_context', 'g:10', 'kim loại');
        $this->assertSame([0.0, 0], [(float) $stat->negative, (int) $stat->evidence_articles]);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_evidence')->count());
        // the emptied aggregates are pruned only once idle long enough
        $recorder = app(SemanticFeedbackRecorder::class);
        $this->assertSame(0, $recorder->pruneEmptyStats());
        $this->assertSame(3, $recorder->pruneEmptyStats(0));
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_stats')->count());
        // restore with nothing stored is a no-op (no empty stats are created)
        [, $none] = $this->send(2, [['type' => 'tag', 'tag_label' => 'nhựa', 'state' => 'none']]);
        $this->assertSame([0, 2], [$none['applied'], $none['unchanged']]); // a:2 + f:…
    }

    public function test_context_isolation_negative_does_not_reach_unrelated_contexts(): void
    {
        $this->send(1, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        $scorer = app(SemanticBehaviorScorer::class);
        $ctx = app(SemanticFeedbackContext::class);
        $unrelated = $ctx->forArticle(SeoArticle::query()->findOrFail(2), 1, 'vi');   // phụ kiện balo, no group
        $sameGroup = $ctx->forArticle(SeoArticle::query()->findOrFail(3), 1, 'vi');   // tẩy vết ố, group 10
        $noFocus = $ctx->forArticle(SeoArticle::query()->findOrFail(6), 1, 'vi');
        $pairs = [['kim loại', '']];
        $this->assertSame([], $scorer->scores(1, 'vi', 'tag_context', $unrelated['contexts'], $pairs));
        $this->assertSame([], $scorer->scores(1, 'vi', 'tag_context', $noFocus['contexts'], $pairs));
        $this->assertSame([], $noFocus['contexts']);
        $hit = $scorer->scores(1, 'vi', 'tag_context', $sameGroup['contexts'], $pairs)["kim loại\x1f"];
        $this->assertSame(['g:10', 1, false, 0.0], [$hit['context'], $hit['evidence'], $hit['eligible'], $hit['adjustment']]);
        // tag context is never scored site-wide, and article-local rows are never used for other articles
        $this->assertSame([], $scorer->scores(1, 'vi', 'tag_context', ['a:1'], $pairs, true));
    }

    public function test_site_and_language_isolation(): void
    {
        $this->send(4, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]); // site 2
        $this->send(5, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]); // en
        $scorer = app(SemanticBehaviorScorer::class);
        $this->assertSame([], $scorer->scores(1, 'vi', 'tag_context', ['f:tẩy áo trắng', 'g:10'], [['kim loại', '']]));
        $this->assertSame(1, $scorer->scores(2, 'vi', 'tag_context', ['g:10'], [['kim loại', '']])["kim loại\x1f"]['evidence']);
        $this->assertSame(1, $scorer->scores(1, 'en', 'tag_context', ['g:10'], [['kim loại', '']])["kim loại\x1f"]['evidence']);
    }

    public function test_cold_start_and_score_direction_with_bounded_low_evidence(): void
    {
        $cold = SemanticBehaviorScorer::score(0, 0, 0);
        $this->assertSame([0.0, 0.0, 0.0, false], [$cold['behavioral'], $cold['confidence'], $cold['adjustment'], $cold['eligible']]);
        $oneNeg = SemanticBehaviorScorer::score(0, 1, 1);
        $this->assertSame(-0.2, $oneNeg['behavioral']);
        $this->assertSame(0.0, $oneNeg['adjustment']); // below min evidence: no adjustment
        $pos = SemanticBehaviorScorer::score(4, 0, 4);
        $neg = SemanticBehaviorScorer::score(0, 4, 4);
        $this->assertGreaterThan(0, $pos['adjustment']);
        $this->assertLessThan(0, $neg['adjustment']);
        $many = SemanticBehaviorScorer::score(0, 500, 500);
        $this->assertGreaterThanOrEqual(-0.15, $many['adjustment']);
        $this->assertLessThan(abs($many['adjustment']), abs($neg['adjustment']));
        // site-level fallback counts half
        $this->assertEqualsWithDelta($pos['adjustment'] / 2, SemanticBehaviorScorer::score(4, 0, 4, 0.5)['adjustment'], 0.0002);
    }

    public function test_many_articles_agreeing_become_eligible(): void
    {
        foreach ([1, 3, 7, 8, 9] as $id) {
            $this->send($id, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        }
        $hit = app(SemanticBehaviorScorer::class)->scores(1, 'vi', 'tag_context', ['g:10'], [['kim loại', '']])["kim loại\x1f"];
        $this->assertSame([5, true], [$hit['evidence'], $hit['eligible']]);
        $this->assertLessThan(0, $hit['adjustment']);
        // stats equal a recompute from evidence (atomic deltas stay consistent)
        $stat = $this->stat('tag_context', 'g:10', 'kim loại');
        app(SemanticFeedbackRecorder::class)->recompute((int) $stat->id);
        $again = $this->stat('tag_context', 'g:10', 'kim loại');
        $this->assertSame([(float) $stat->negative, (int) $stat->evidence_articles], [(float) $again->negative, (int) $again->evidence_articles]);
    }

    public function test_phrase_feedback_is_per_tag_and_creates_no_keywords_or_tags(): void
    {
        $keywords = DB::connection(self::C)->table('keywords')->count();
        $this->send(1, [
            ['type' => 'phrase', 'tag_label' => 'kim loại', 'phrase' => 'khóa kéo nhựa', 'state' => 'neg'],
            ['type' => 'phrase', 'tag_label' => 'kim loại', 'phrase' => 'đầu khóa kim loại', 'state' => 'pos'],
        ]);
        $this->assertSame($keywords, DB::connection(self::C)->table('keywords')->count());
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_tags')->count());
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_tag_keywords')->count());
        $neg = DB::connection(self::C)->table('seo_semantic_feedback_stats')->where('kind', 'tag_phrase')->where('context_key', 'tag')
            ->where('object_key', 'khóa kéo nhựa')->first();
        $this->assertSame(['kim loại', 0.6], [$neg->subject_key, (float) $neg->negative]); // only for THIS tag
    }

    public function test_server_verified_link_outranks_client_positive_but_not_explicit_negative(): void
    {
        $recorder = app(SemanticFeedbackRecorder::class);
        $signal = static fn (string $state): array => ['kind' => 'tag_phrase', 'state' => $state, 'subject_key' => 'kim loại', 'object_key' => 'đầu khóa', 'contexts' => ['tag']];
        $recorder->apply(1, 'vi', 1, 1, [$signal('linked')]);
        $this->assertSame(['applied' => 0, 'unchanged' => 1], $recorder->apply(1, 'vi', 1, 1, [$signal('pos')]));
        $this->assertSame(['applied' => 0, 'unchanged' => 1], $recorder->apply(1, 'vi', 1, 1, [$signal('none')]));
        $this->assertSame(['applied' => 1, 'unchanged' => 0], $recorder->apply(1, 'vi', 1, 1, [$signal('neg')]));
        $row = DB::connection(self::C)->table('seo_semantic_feedback_evidence')->first();
        $this->assertSame(['neg', 0.0, 0.6], [$row->state, (float) $row->positive, (float) $row->negative]);
    }

    public function test_link_removed_requires_saved_removal_and_is_weak(): void
    {
        $db = DB::connection(self::C);
        $db->table('articles')->where('id', 1)->update(['body' => '<p>Dùng <a href="https://s1.test/a3">vải oxford</a> bền.</p>', 'document_version' => 5]);
        $event = ['type' => 'link_removed', 'anchor_text' => 'vải oxford', 'href' => 'https://s1.test/a3/', 'document_version' => 5];
        $this->assertSame(['link_still_saved'], $this->send(1, [$event])[1]['rejected_reasons']);
        $db->table('articles')->where('id', 1)->update(['body' => '<p>Dùng vải oxford bền.</p>', 'document_version' => 6]);
        $this->assertSame(['document_version_behind'], $this->send(1, [['document_version' => 7] + $event])[1]['rejected_reasons']);
        $this->assertSame(['target_unresolved'], $this->send(1, [['href' => 'https://other.test/x'] + $event])[1]['rejected_reasons']);
        $this->send(1, [['document_version' => 6] + $event]);
        $site = $db->table('seo_semantic_feedback_stats')->where('kind', 'anchor_target')->where('context_key', '*')->first();
        $this->assertSame(['vải oxford', '3', 0.15], [$site->subject_key, $site->object_key, (float) $site->negative]);

        // removal of a link this article had confirmed is a withdrawal, not a negative
        $recorder = app(SemanticFeedbackRecorder::class);
        $linked = ['kind' => 'anchor_target', 'state' => 'linked', 'subject_key' => 'vải oxford', 'object_key' => '4', 'contexts' => ['*']];
        $recorder->apply(1, 'vi', 1, 1, [$linked]);
        $recorder->apply(1, 'vi', 1, 1, [['state' => 'removed'] + $linked]);
        $stat = $db->table('seo_semantic_feedback_stats')->where('object_key', '4')->first();
        $this->assertSame([0.0, 0.0, 0], [(float) $stat->positive, (float) $stat->negative, (int) $stat->evidence_articles]);
    }

    public function test_article_memory_and_purge_keep_shared_knowledge(): void
    {
        $this->send(1, [
            ['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed'],
            ['type' => 'tag', 'tag_label' => 'Chất tẩy oxy', 'state' => 'custom'],
            ['type' => 'phrase', 'tag_label' => 'Chất tẩy oxy', 'phrase' => 'bột tẩy oxy', 'state' => 'pos'],
            ['type' => 'phrase', 'tag_label' => 'vải', 'phrase' => 'vải thô', 'state' => 'neg'],
        ]);
        $this->send(3, [['type' => 'tag', 'tag_label' => 'kim loại', 'state' => 'dismissed']]);
        $memory = app(SemanticBehaviorScorer::class)->articleMemory(1, 'vi', 1);
        $this->assertSame([['key' => 'kim loại', 'label' => 'kim loại']], $memory['dismissed_tags']);
        $this->assertSame([['key' => 'chất tẩy oxy', 'label' => 'Chất tẩy oxy', 'phrases' => ['bột tẩy oxy']]], $memory['custom_tags']);
        $this->assertCount(2, $memory['phrase_edits']);
        $this->assertSame([], app(SemanticBehaviorScorer::class)->articleMemory(1, 'vi', 2)['dismissed_tags']);

        $keywords = DB::connection(self::C)->table('keywords')->count();
        $r = app(SemanticFeedbackRecorder::class)->purgeArticle(1);
        $this->assertGreaterThan(0, $r['evidence_removed']);
        $this->assertSame(0, DB::connection(self::C)->table('seo_semantic_feedback_evidence')->where('article_id', 1)->count());
        $this->assertSame(1, (int) $this->stat('tag_context', 'g:10', 'kim loại')->evidence_articles); // article 3 stays
        $this->assertNull(DB::connection(self::C)->table('seo_semantic_feedback_stats')->where('context_key', 'a:1')->first());
        $this->assertSame($keywords, DB::connection(self::C)->table('keywords')->count());
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function send(int $articleId, array $events, ?string $batchId = null, int $attempt = 1): array
    {
        return app(SemanticTagFeedbackGate::class)->record(
            SeoArticle::query()->findOrFail($articleId),
            ['batch_id' => $batchId ?? 'b-'.(++$this->batch), 'attempt' => $attempt, 'events' => $events],
            7,
        );
    }

    private function stat(string $kind, string $context, string $subject): object
    {
        return DB::connection(self::C)->table('seo_semantic_feedback_stats')
            ->where('kind', $kind)->where('context_key', $context)->where('subject_key', $subject)->firstOrFail();
    }
}
