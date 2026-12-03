<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\Seo\Services\Access\ArticleRelationshipResolver;
use Tests\TestCase;

final class ArticleRelationshipResolverTest extends TestCase
{
    private const SITE = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = Schema::connection('omi_seo_ai');
        foreach (['articles', 'keyword_meta', 'keywords', 'seo_topics', 'seo_topic_keywords', 'seo_keyword_groups', 'seo_keyword_group_keywords', 'seo_topic_keyword_dna'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->string('title'); $t->string('status'); $t->softDeletes();
        });
        $schema->create('keyword_meta', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('keyword_id'); $t->string('meta_key'); $t->string('meta_value')->nullable();
        });
        $schema->create('keywords', function (Blueprint $t): void {
            $t->id(); $t->string('phrase');
        });
        $schema->create('seo_topics', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('keyword_group_id')->nullable(); $t->string('name');
        });
        $schema->create('seo_topic_keywords', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('topic_id'); $t->unsignedBigInteger('keyword_id');
        });
        $schema->create('seo_keyword_groups', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->string('name');
        });
        $schema->create('seo_keyword_group_keywords', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('group_id'); $t->unsignedBigInteger('keyword_id');
        });
        $schema->create('seo_topic_keyword_dna', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('topic_id'); $t->unsignedBigInteger('keyword_id')->nullable();
            $t->string('value'); $t->string('facet_type')->nullable(); $t->string('placement')->nullable(); $t->float('confidence')->nullable();
        });
    }

    public function test_confirmed_unlinked_group_dna_and_related_articles_from_stored_relations_only(): void
    {
        $db = DB::connection('omi_seo_ai');
        $db->table('articles')->insert([
            ['id' => 10, 'site_id' => self::SITE, 'title' => 'Balo laptop', 'status' => 'publish'],
            ['id' => 11, 'site_id' => self::SITE, 'title' => 'Balo laptop chống nước', 'status' => 'publish'],
            ['id' => 12, 'site_id' => self::SITE, 'title' => 'Túi chống sốc laptop', 'status' => 'draft'],
            ['id' => 99, 'site_id' => 8, 'title' => 'Other site', 'status' => 'publish'],
        ]);
        $db->table('keywords')->insert([['id' => 1, 'phrase' => 'balo laptop'], ['id' => 2, 'phrase' => 'túi chống sốc'], ['id' => 3, 'phrase' => 'foreign']]);
        $siteKey = KeywordMetaKey::siteMainArticleId(self::SITE);
        $db->table('keyword_meta')->insert([
            ['keyword_id' => 1, 'meta_key' => $siteKey, 'meta_value' => '10'],
            ['keyword_id' => 2, 'meta_key' => $siteKey, 'meta_value' => '12'],
            ['keyword_id' => 3, 'meta_key' => KeywordMetaKey::MainArticleId->value, 'meta_value' => '99'],
        ]);
        $db->table('seo_keyword_groups')->insert(['id' => 4, 'site_id' => self::SITE, 'name' => 'Balo']);
        $db->table('seo_keyword_group_keywords')->insert(['site_id' => self::SITE, 'group_id' => 4, 'keyword_id' => 1]);
        $db->table('seo_topics')->insert(['id' => 5, 'site_id' => self::SITE, 'keyword_group_id' => 4, 'name' => 'Balo laptop']);
        $db->table('seo_topic_keywords')->insert([
            ['site_id' => self::SITE, 'topic_id' => 5, 'keyword_id' => 1],
            ['site_id' => self::SITE, 'topic_id' => 5, 'keyword_id' => 2],
        ]);
        $db->table('seo_topic_keyword_dna')->insert([
            ['site_id' => self::SITE, 'topic_id' => 5, 'keyword_id' => 1, 'value' => 'chống nước', 'facet_type' => 'feature', 'placement' => 'h2', 'confidence' => 0.9],
            ['site_id' => self::SITE, 'topic_id' => 5, 'keyword_id' => 1, 'value' => 'giá', 'facet_type' => 'price', 'placement' => 'h3', 'confidence' => 0.4],
        ]);

        $result = app(ArticleRelationshipResolver::class)->forArticles(self::SITE, [10, 11, 99]);

        self::assertSame('bounded_lookup', $result['status']);
        self::assertCount(1, $result['edges']);
        self::assertSame(['article:10', 'keyword:1', 'topic:5', 'keyword_group:4'], [
            $result['edges'][0]['article_ref'], $result['edges'][0]['keyword_ref'],
            $result['edges'][0]['topic_ref'], $result['edges'][0]['keyword_group_ref'],
        ]);
        $coverage = array_column($result['article_coverage'], 'focus_binding', 'article_ref');
        // article:11 has a similar title but no stored binding → unlinked, never inferred.
        self::assertSame(['article:10' => 'confirmed', 'article:11' => 'unlinked', 'article:99' => 'unlinked'], $coverage);
        self::assertCount(1, $result['topics']);
        self::assertSame(2, $result['topics'][0]['dna']['total']);
        self::assertSame('chống nước', $result['topics'][0]['dna']['sample'][0]['value']);
        $related = $result['topics'][0]['related_articles']['items'];
        self::assertSame(['article:12'], array_column($related, 'article_ref'));
        self::assertSame('same_topic_focus_article', $related[0]['type']);
        self::assertSame([], $result['limitations']);
    }

    public function test_truncated_binding_lookup_marks_unresolved_articles_unknown(): void
    {
        $db = DB::connection('omi_seo_ai');
        $db->table('articles')->insert([
            ['id' => 20, 'site_id' => self::SITE, 'title' => 'A', 'status' => 'publish'],
            ['id' => 21, 'site_id' => self::SITE, 'title' => 'B', 'status' => 'publish'],
        ]);
        $siteKey = KeywordMetaKey::siteMainArticleId(self::SITE);
        $rows = [];
        for ($i = 1; $i <= ArticleRelationshipResolver::MAX_BINDING_ROWS + 5; $i++) {
            $rows[] = ['keyword_id' => $i, 'meta_key' => $siteKey, 'meta_value' => '20'];
        }
        $rows[] = ['keyword_id' => 9999, 'meta_key' => $siteKey, 'meta_value' => '21'];
        foreach (array_chunk($rows, 100) as $chunk) {
            $db->table('keyword_meta')->insert($chunk);
        }

        $result = app(ArticleRelationshipResolver::class)->forArticles(self::SITE, [20, 21]);

        $coverage = array_column($result['article_coverage'], 'focus_binding', 'article_ref');
        self::assertSame('confirmed', $coverage['article:20']);
        self::assertSame('unknown', $coverage['article:21']);
        self::assertContains('focus_binding_lookup_truncated', $result['limitations']);
        self::assertCount(ArticleRelationshipResolver::MAX_EDGES, $result['edges']);
        self::assertContains('relationship_edges_truncated', $result['limitations']);
        self::assertSame(ArticleRelationshipResolver::MAX_BINDING_ROWS + 6, $result['keyword_candidates']['matched']);
    }
}
