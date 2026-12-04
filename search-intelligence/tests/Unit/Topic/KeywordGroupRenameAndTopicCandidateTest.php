<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit\Topic;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Enums\KeywordGroup\KeywordGroupSource;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroup;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroupKeyword;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupManualService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupReadModel;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupSemanticRefreshService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupSemanticSearchService;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\TopicGroupingInputHasher;
use Tests\TestCase;

final class KeywordGroupRenameAndTopicCandidateTest extends TestCase
{
    private const SITE = 12;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'semantic.url' => 'http://semantic.test',
            'database.connections.omi_seo_ai' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);
        DB::purge('omi_seo_ai');
        $this->ensureTables();
        (require dirname(__DIR__, 3).'/database/migrations/2026_10_07_180000_create_seo_keyword_groups.php')->up();
        (require dirname(__DIR__, 3).'/database/migrations/2026_10_07_190000_add_is_topic_candidate_to_seo_keyword_group_keywords.php')->up();
        (require dirname(__DIR__, 3).'/database/migrations/2026_10_07_200000_add_topic_candidate_override_to_seo_keyword_group_keywords.php')->up();
    }

    public function test_rename_enrichment_appends_only_accepted_unassigned_matches(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $accepted = $this->createInventoryKeyword('xưởng may balo quà tặng giá rẻ tại Hợp Phát', $vi);
        // Lexically overlaps query tokens but Python marks nearest-only (not accepted).
        $neighbor = $this->createInventoryKeyword('balo học sinh quà tặng xa nghĩa', $vi);
        $assignedElsewhere = $this->createInventoryKeyword('xưởng may balo quà tặng tại tphcm', $vi);
        $other = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Other',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $other->id,
            'keyword_id' => $assignedElsewhere,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);

        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Xưởng may balo quà tặng',
            'source' => KeywordGroupSource::SEMANTIC,
            'is_locked' => false,
        ]);

        $searchCalls = 0;
        Http::fake([
            'semantic.test/v1/keyword-groups/search' => function ($request) use (
                &$searchCalls,
                $accepted,
                $neighbor,
                $assignedElsewhere,
            ) {
                $searchCalls++;
                $data = $request->data();
                $refs = array_column($data['keywords'] ?? [], 'ref');
                self::assertSame('balo quà tặng', $data['query'] ?? null);
                self::assertContains((string) $accepted, $refs);
                self::assertContains((string) $neighbor, $refs);
                self::assertNotContains((string) $assignedElsewhere, $refs);

                return Http::response([
                    'scope_ref' => (string) self::SITE,
                    'query' => 'balo quà tặng',
                    'language' => 'vi',
                    'candidate_count' => 2,
                    'acceptance_min_score' => 0.70,
                    'embedding_cache' => ['hits' => 0, 'misses' => 2],
                    'hits' => [
                        [
                            'ref' => (string) $accepted,
                            'text' => 'xưởng may balo quà tặng giá rẻ tại Hợp Phát',
                            'similarity_score' => 0.91,
                            'accepted' => true,
                        ],
                        [
                            'ref' => (string) $neighbor,
                            'text' => 'balo học sinh quà tặng xa nghĩa',
                            'similarity_score' => 0.42,
                            'accepted' => false,
                        ],
                    ],
                ], 200);
            },
        ]);

        $renamed = app(KeywordGroupManualService::class)->rename(
            self::SITE,
            (int) $group->id,
            'balo quà tặng',
        );
        self::assertSame('balo quà tặng', $renamed->name);

        $result = app(KeywordGroupSemanticSearchService::class)->enrichGroupFromSemantic(
            self::SITE,
            (int) $group->id,
            (string) $renamed->name,
            ['vi'],
        );

        self::assertSame(1, $searchCalls);
        self::assertFalse($result['semantic_failed']);
        self::assertSame([$accepted], $result['appended_ids']);
        self::assertTrue(
            SeoKeywordGroupKeyword::query()
                ->where('group_id', $group->id)
                ->where('keyword_id', $accepted)
                ->exists(),
        );
        self::assertFalse(
            SeoKeywordGroupKeyword::query()
                ->where('group_id', $group->id)
                ->where('keyword_id', $neighbor)
                ->exists(),
        );
        self::assertSame(
            (int) $other->id,
            (int) SeoKeywordGroupKeyword::query()
                ->where('keyword_id', $assignedElsewhere)
                ->value('group_id'),
        );
        self::assertSame(KeywordGroupSource::MANUAL, SeoKeywordGroup::query()->find($group->id)?->source);
    }

    public function test_rename_survives_when_semantic_enrichment_fails(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $this->createInventoryKeyword('balo quà tặng ứng viên', $vi);

        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Old name',
            'source' => KeywordGroupSource::SEMANTIC,
            'is_locked' => false,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/search' => Http::response(['error' => 'down'], 500),
        ]);

        $renamed = app(KeywordGroupManualService::class)->rename(self::SITE, (int) $group->id, 'Balo quà tặng');
        self::assertSame('Balo quà tặng', $renamed->name);
        self::assertSame(KeywordGroupSource::MANUAL, $renamed->source);

        $result = app(KeywordGroupSemanticSearchService::class)->enrichGroupFromSemantic(
            self::SITE,
            (int) $group->id,
            'Balo quà tặng',
            ['vi'],
        );
        self::assertTrue($result['semantic_failed']);
        self::assertSame([], $result['appended_ids']);
        self::assertSame('Balo quà tặng', SeoKeywordGroup::query()->find($group->id)?->name);
        self::assertSame(0, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
    }

    public function test_missing_accepted_flag_is_not_auto_appended(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $topNeighbor = $this->createInventoryKeyword('xưởng may balo quà tặng giá rẻ', $vi);
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/search' => Http::response([
                'scope_ref' => (string) self::SITE,
                'query' => 'balo',
                'hits' => [
                    [
                        'ref' => (string) $topNeighbor,
                        'text' => 'xưởng may balo quà tặng giá rẻ',
                        'similarity_score' => 0.95,
                        // no accepted → Laravel must not append
                    ],
                ],
                'candidate_count' => 1,
                'embedding_cache' => ['hits' => 0, 'misses' => 1],
            ], 200),
        ]);

        $result = app(KeywordGroupSemanticSearchService::class)->enrichGroupFromSemantic(
            self::SITE,
            (int) $group->id,
            'balo',
            ['vi'],
        );
        self::assertSame([], $result['appended_ids']);
        self::assertSame(0, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
    }

    public function test_semantic_search_returns_only_unassigned_sorted_and_limited(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $assigned = $this->createInventoryKeyword('balo quà tặng đã gán', $vi);
        $best = $this->createInventoryKeyword('xưởng may balo quà tặng giá rẻ', $vi);
        $second = $this->createInventoryKeyword('xưởng may balo quà tặng tại tphcm', $vi);
        $noise = $this->createInventoryKeyword('cách giặt áo thun cotton', $vi);
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => $assigned,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/search' => function ($request) use ($best, $second, $noise, $assigned) {
                $data = $request->data();
                $refs = array_column($data['keywords'] ?? [], 'ref');
                self::assertSame((string) self::SITE, $data['scope_ref'] ?? null);
                self::assertSame('balo quà tặng', $data['query'] ?? null);
                self::assertContains((string) $best, $refs);
                self::assertContains((string) $second, $refs);
                self::assertNotContains((string) $assigned, $refs);
                unset($noise);

                return Http::response([
                    'scope_ref' => (string) self::SITE,
                    'query' => 'balo quà tặng',
                    'language' => 'vi',
                    'candidate_count' => 3,
                    'embedding_cache' => ['hits' => 0, 'misses' => 3],
                    'hits' => [
                        [
                            'ref' => (string) $best,
                            'text' => 'xưởng may balo quà tặng giá rẻ',
                            'similarity_score' => 0.91,
                            'accepted' => true,
                        ],
                        [
                            'ref' => (string) $second,
                            'text' => 'xưởng may balo quà tặng tại tphcm',
                            'similarity_score' => 0.88,
                            'accepted' => true,
                        ],
                    ],
                ], 200);
            },
        ]);

        $hits = (new KeywordGroupSemanticSearchService(
            new SemanticAnalyticsClient,
            new TopicGroupingInputHasher,
            app(KeywordGroupReadModel::class),
            app(KeywordGroupManualService::class),
        ))->suggestUnassigned(self::SITE, 'balo quà tặng', ['vi'], 20);

        self::assertCount(2, $hits);
        self::assertSame($best, $hits[0]['keyword_id']);
        self::assertSame($second, $hits[1]['keyword_id']);
        self::assertTrue($hits[0]['accepted']);
        self::assertTrue($hits[0]['similarity_score'] >= $hits[1]['similarity_score']);
    }

    public function test_read_model_exposes_is_topic_candidate_false(): void
    {
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => 77,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => false,
            'topic_candidate_override' => false,
        ]);

        $chunk = app(KeywordGroupReadModel::class)->groupMembers(self::SITE, (int) $group->id, 50, 0);
        self::assertCount(1, $chunk['members']);
        self::assertArrayHasKey('is_topic_candidate', $chunk['members'][0]);
        self::assertFalse($chunk['members'][0]['is_topic_candidate']);
        self::assertFalse($chunk['members'][0]['topic_candidate_override']);
        self::assertFalse($chunk['members'][0]['effective_topic_candidate']);
    }

    public function test_topic_candidate_flag_toggles_without_leaving_group_or_changing_count(): void
    {
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => 77,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
            'topic_candidate_override' => null,
        ]);

        $manual = app(KeywordGroupManualService::class);
        $manual->setTopicCandidate(self::SITE, (int) $group->id, 77, false);
        $row = SeoKeywordGroupKeyword::query()->where('keyword_id', 77)->first();
        self::assertFalse((bool) $row?->is_topic_candidate);
        self::assertFalse($row?->topicCandidateOverride());
        self::assertSame((int) $group->id, (int) $row?->group_id);
        self::assertSame(1, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());

        $manual->setTopicCandidate(self::SITE, (int) $group->id, 77, true);
        $restored = SeoKeywordGroupKeyword::query()->where('keyword_id', 77)->first();
        self::assertTrue((bool) $restored?->is_topic_candidate);
        self::assertNull($restored?->topicCandidateOverride());
        self::assertSame(1, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
    }

    public function test_remove_still_clears_membership(): void
    {
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => 88,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => false,
            'topic_candidate_override' => false,
        ]);

        app(KeywordGroupManualService::class)->assignKeyword(self::SITE, 88, null);
        self::assertSame(0, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
    }

    public function test_semantic_refresh_preserves_false_flag_on_manual_group(): void
    {
        $manual = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Manual keep',
            'source' => KeywordGroupSource::MANUAL,
            'representative_keyword_id' => 10,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $manual->id,
            'keyword_id' => 10,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => false,
            'topic_candidate_override' => false,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/analyses' => Http::response([
                'analysis_id' => 'a1',
                'status' => 'completed',
                'scope_ref' => (string) self::SITE,
                'language' => 'vi',
                'input_hash' => str_repeat('cd', 32),
                'groups' => [[
                    'group_ref' => 'g-new',
                    'representative_ref' => '20',
                    'representative_text' => 'new semantic',
                    'member_count' => 1,
                    'mean_similarity' => 1,
                    'min_similarity' => 1,
                    'cohesion' => 1,
                    'members' => [
                        ['ref' => '20', 'text' => 'new semantic', 'similarity_score' => 1, 'is_representative' => true],
                    ],
                ]],
                'unassigned' => [],
                'diagnostics' => ['algorithm' => 'hybrid_semantic_lexical_v1'],
            ], 200),
        ]);

        (new KeywordGroupSemanticRefreshService(
            new SemanticAnalyticsClient,
            new TopicGroupingInputHasher,
            new \Omnichannel\Addons\SearchIntelligence\Services\KeywordGroup\KeywordGroupCandidateLoader,
        ))->refreshKeywords(self::SITE, 'vi', [
            ['keyword_id' => 10, 'phrase' => 'manual keep'],
            ['keyword_id' => 20, 'phrase' => 'new semantic'],
        ]);

        $kept = SeoKeywordGroupKeyword::query()
            ->where('group_id', $manual->id)
            ->where('keyword_id', 10)
            ->first();
        self::assertFalse((bool) $kept?->is_topic_candidate);
        self::assertFalse($kept?->topicCandidateOverride());
        $new = SeoKeywordGroup::query()->where('semantic_group_ref', 'g-new')->first();
        self::assertNotNull($new);
        $fresh = SeoKeywordGroupKeyword::query()
            ->where('group_id', $new->id)
            ->where('keyword_id', 20)
            ->first();
        self::assertTrue((bool) $fresh?->is_topic_candidate);
        self::assertNull($fresh?->topicCandidateOverride());
    }

    public function test_recheck_uses_current_name_and_same_enrichment_path(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $accepted = $this->createInventoryKeyword('xưởng may balo quà tặng giá rẻ', $vi);
        $assignedElsewhere = $this->createInventoryKeyword('balo quà tặng đã gán', $vi);
        $other = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'Other',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $other->id,
            'keyword_id' => $assignedElsewhere,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);

        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'balo quà tặng',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => $this->createInventoryKeyword('balo quà tặng sẵn có', $vi),
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);
        $beforeCount = SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count();

        $searchCalls = 0;
        Http::fake([
            'semantic.test/v1/keyword-groups/search' => function ($request) use (
                &$searchCalls,
                $accepted,
                $assignedElsewhere,
            ) {
                $searchCalls++;
                $data = $request->data();
                self::assertSame('balo quà tặng', $data['query'] ?? null);
                $refs = array_column($data['keywords'] ?? [], 'ref');
                self::assertContains((string) $accepted, $refs);
                self::assertNotContains((string) $assignedElsewhere, $refs);

                return Http::response([
                    'scope_ref' => (string) self::SITE,
                    'query' => 'balo quà tặng',
                    'hits' => [[
                        'ref' => (string) $accepted,
                        'text' => 'xưởng may balo quà tặng giá rẻ',
                        'similarity_score' => 0.92,
                        'accepted' => true,
                    ]],
                    'candidate_count' => 1,
                    'embedding_cache' => ['hits' => 0, 'misses' => 1],
                ], 200);
            },
        ]);

        $result = app(KeywordGroupSemanticSearchService::class)->enrichGroupFromSemantic(
            self::SITE,
            (int) $group->id,
            (string) $group->name,
            ['vi'],
        );

        self::assertSame(1, $searchCalls);
        self::assertFalse($result['semantic_failed']);
        self::assertSame([$accepted], $result['appended_ids']);
        self::assertSame($beforeCount + 1, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
        self::assertSame(
            (int) $other->id,
            (int) SeoKeywordGroupKeyword::query()->where('keyword_id', $assignedElsewhere)->value('group_id'),
        );
    }

    public function test_recheck_idempotent_when_rerun_with_same_hits(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $accepted = $this->createInventoryKeyword('xưởng may balo quà tặng giá rẻ', $vi);
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'balo quà tặng',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/search' => Http::response([
                'scope_ref' => (string) self::SITE,
                'query' => 'balo quà tặng',
                'hits' => [[
                    'ref' => (string) $accepted,
                    'text' => 'xưởng may balo quà tặng giá rẻ',
                    'similarity_score' => 0.92,
                    'accepted' => true,
                ]],
                'candidate_count' => 1,
                'embedding_cache' => ['hits' => 0, 'misses' => 1],
            ], 200),
        ]);

        $svc = app(KeywordGroupSemanticSearchService::class);
        $first = $svc->enrichGroupFromSemantic(self::SITE, (int) $group->id, 'balo quà tặng', ['vi']);
        $second = $svc->enrichGroupFromSemantic(self::SITE, (int) $group->id, 'balo quà tặng', ['vi']);

        self::assertSame([$accepted], $first['appended_ids']);
        self::assertSame([], $second['appended_ids']);
        self::assertSame(1, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
    }

    public function test_recheck_python_failure_does_not_mutate_membership(): void
    {
        $vi = $this->createArticle(self::SITE, 'vi');
        $this->createInventoryKeyword('balo quà tặng ứng viên', $vi);
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'balo quà tặng',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => $this->createInventoryKeyword('balo quà tặng sẵn có', $vi),
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);

        Http::fake([
            'semantic.test/v1/keyword-groups/search' => Http::response(['error' => 'down'], 500),
        ]);

        $result = app(KeywordGroupSemanticSearchService::class)->enrichGroupFromSemantic(
            self::SITE,
            (int) $group->id,
            'balo quà tặng',
            ['vi'],
        );

        self::assertTrue($result['semantic_failed']);
        self::assertSame([], $result['appended_ids']);
        self::assertSame(1, SeoKeywordGroupKeyword::query()->where('group_id', $group->id)->count());
        self::assertSame('balo quà tặng', SeoKeywordGroup::query()->find($group->id)?->name);
    }

    public function test_rename_keeps_stable_pagination_position_by_id(): void
    {
        $a = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'aaa early',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        $b = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'mmm middle',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        $c = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'zzz late',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);

        $reader = app(KeywordGroupReadModel::class);
        $before = $reader->paginateGroups(self::SITE, 1, 20);
        $idsBefore = array_column($before->items(), 'id');
        self::assertSame([(int) $a->id, (int) $b->id, (int) $c->id], $idsBefore);
        self::assertSame(1, $reader->pageForGroup(self::SITE, (int) $b->id, 20));

        app(KeywordGroupManualService::class)->rename(self::SITE, (int) $b->id, 'aaa first alphabetically');

        $after = $reader->paginateGroups(self::SITE, 1, 20);
        $idsAfter = array_column($after->items(), 'id');
        self::assertSame($idsBefore, $idsAfter);
        self::assertSame('aaa first alphabetically', $after->items()[1]['name']);
        self::assertSame(1, $reader->pageForGroup(self::SITE, (int) $b->id, 20));
    }

    public function test_delete_group_unassigns_keywords_and_detaches_topics(): void
    {
        $kw = Keyword::query()->create([
            'phrase' => 'balo quà tặng',
            'type' => Keyword::TYPE_NORMAL,
            'review_status' => 'active',
        ]);
        $group = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE,
            'name' => 'balo',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);
        SeoKeywordGroupKeyword::query()->create([
            'site_id' => self::SITE,
            'group_id' => $group->id,
            'keyword_id' => $kw->id,
            'source' => KeywordGroupSource::MANUAL,
            'is_topic_candidate' => true,
        ]);

        $topicId = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId([
            'site_id' => self::SITE,
            'name' => 'Topic keep',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('seo_topics')
            ->where('id', $topicId)
            ->update(['keyword_group_id' => $group->id]);

        $otherSite = SeoKeywordGroup::query()->create([
            'site_id' => self::SITE + 1,
            'name' => 'other site',
            'source' => KeywordGroupSource::MANUAL,
            'is_locked' => false,
        ]);

        $result = app(KeywordGroupManualService::class)->delete(self::SITE, (int) $group->id);
        self::assertSame(1, $result['deleted_members']);
        self::assertSame(1, $result['detached_topics']);
        self::assertNull(SeoKeywordGroup::query()->find($group->id));
        self::assertSame(0, SeoKeywordGroupKeyword::query()->where('keyword_id', $kw->id)->count());
        self::assertNotNull(Keyword::query()->find($kw->id));
        self::assertNull(DB::connection('omi_seo_ai')->table('seo_topics')->where('id', $topicId)->value('keyword_group_id'));
        self::assertSame('Topic keep', DB::connection('omi_seo_ai')->table('seo_topics')->where('id', $topicId)->value('name'));
        self::assertNotNull(SeoKeywordGroup::query()->find($otherSite->id));
    }

    public function test_ui_exposes_rename_enrichment_and_blocked_chip_state(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 3).'/src/Filament/Resources/KeywordResource/Pages/KeywordGroups.php');
        self::assertStringContainsString('enrichGroupFromSemantic', $page);
        self::assertStringContainsString('recheckGroup', $page);
        self::assertStringContainsString('deleteGroup', $page);
        self::assertStringContainsString('setTopicCandidateOverride', $page);
        self::assertStringContainsString('toggleTopicCandidate', $page);
        self::assertStringContainsString('keyword_group_rename_semantic_failed', $page);
        self::assertStringContainsString('keyword_group_recheck_failed', $page);
        self::assertStringContainsString('renameInFlight', $page);
        self::assertStringContainsString('recheckInFlight', $page);
        self::assertStringContainsString('isRecheckBusy', $page);
        self::assertStringContainsString('public function renameGroup(int $groupId, string $name): bool', $page);
        self::assertStringNotContainsString('focusGroupPageIfNeeded();', substr(
            $page,
            (int) strpos($page, 'function renameGroup'),
            800,
        ));

        $blade = (string) file_get_contents(dirname(__DIR__, 4).'/seo-content-ai-compat/resources/views/filament/resources/keywords/pages/keyword-groups.blade.php');
        self::assertStringContainsString('@dblclick', $blade);
        self::assertStringContainsString('setTopicCandidateOverride', $blade);
        self::assertStringContainsString('keyword-group-member-chip--topic-blocked', $blade);
        self::assertStringContainsString('keyword-group-member-chip--no-focus', $blade);
        self::assertStringContainsString('keyword-group-member-chip--force-allow', $blade);
        self::assertStringContainsString('+Topic', $blade);
        self::assertStringContainsString('data-topic-candidate', $blade);
        self::assertStringContainsString('data-has-focus', $blade);
        self::assertStringContainsString('keyword_group_rename_hint', $blade);
        self::assertStringContainsString('keyword_group_rename_saving', $blade);
        self::assertStringContainsString('keyword_group_recheck', $blade);
        self::assertStringContainsString('keyword_group_recheck_loading', $blade);
        self::assertStringContainsString('wire:click="recheckGroup({{ $groupId }})"', $blade);
        self::assertStringContainsString('wire:target="recheckGroup,', $blade);
        self::assertStringContainsString('wire:target="recheckGroup({{ $groupId }})"', $blade);
        self::assertStringContainsString('data-group-recheck="{{ $groupId }}"', $blade);
        self::assertStringContainsString('data-group-delete="{{ $groupId }}"', $blade);
        self::assertStringContainsString('wire:key="keyword-group-card-{{ $groupId }}-{{ $this->keywordLanguageFilter }}"', $blade);
        self::assertStringContainsString('wire:key="keyword-group-member-{{ $groupId }}-{{ $memberKey }}"', $blade);
        self::assertStringContainsString('keyword-group-action--recheck', $blade);
        self::assertStringContainsString('keyword-group-action--lock', $blade);
        self::assertStringContainsString('keyword-group-action--delete', $blade);
        self::assertStringContainsString('confirmDelete', $blade);
        self::assertStringContainsString('if (this.saving)', $blade);
        self::assertStringContainsString('wire:target="createGroup"', $blade);
        self::assertStringContainsString('wire:click="createGroup"', $blade);
        self::assertStringContainsString('wire:model.live.debounce.300ms="newGroupName"', $blade);
        self::assertStringContainsString('@keydown.enter.prevent="$wire.applyGroupSearch(($event.target.value || \'\').trim())"', $blade);
        self::assertStringContainsString('@submit.prevent="$wire.applyGroupSearch', $blade);
        self::assertStringContainsString('wire:target="applyGroupSearch, newGroupName"', $blade);
        self::assertStringContainsString('keyword_group_search_matches', $blade);
        self::assertStringNotContainsString('wire:model.live.debounce.300ms="searchTerm"', $blade);
        self::assertStringNotContainsString('keyword_group_matched_topic', $blade);
        $pageSource = (string) file_get_contents(
            dirname(__DIR__, 3).'/src/Filament/Resources/KeywordResource/Pages/KeywordGroups.php'
        );
        self::assertStringNotContainsString('public string $searchTerm', $pageSource);
        self::assertStringContainsString("AccentInsensitiveLike::raw('LOWER(name)')", (string) file_get_contents(
            dirname(__DIR__, 3).'/src/Services/KeywordGroup/KeywordGroupReadModel.php'
        ));
        self::assertStringContainsString('@keydown.enter.prevent="search()"', $blade);
        self::assertStringNotContainsString('wire:submit="createGroup"', $blade);
        self::assertStringNotContainsString("\$wire.renameGroup({{ \$groupId }}, name)", $blade);
        self::assertStringNotContainsString('<x-select', $blade);
        self::assertStringNotContainsString('keyword_group_move', $blade);

        $css = (string) file_get_contents(dirname(__DIR__, 4).'/seo/resources/css/keyword-workspace.css');
        self::assertStringContainsString(
            '.keyword-group-member-chip.keyword-group-member-chip--topic-blocked',
            $css,
        );
        self::assertStringContainsString('.keyword-group-rename-input--busy', $css);
        self::assertStringContainsString('.keyword-group-rename-status', $css);
        self::assertStringContainsString('.keyword-group-action--recheck', $css);
        self::assertStringContainsString('.keyword-group-action--lock', $css);
        self::assertStringContainsString('.keyword-group-action--delete', $css);
        self::assertStringContainsString('opacity: 0.45', $css);
        self::assertStringContainsString('orderBy(\'id\')', (string) file_get_contents(
            dirname(__DIR__, 3).'/src/Services/KeywordGroup/KeywordGroupReadModel.php'
        ));
    }

    public function test_rename_in_flight_guard_blocks_duplicate_submit(): void
    {
        $pageSource = (string) file_get_contents(
            dirname(__DIR__, 3).'/src/Filament/Resources/KeywordResource/Pages/KeywordGroups.php'
        );
        self::assertStringContainsString(
            'if (isset($this->renameInFlight[$groupId]) || $this->isRecheckBusy())',
            $pageSource,
        );
        self::assertStringContainsString('unset($this->renameInFlight[$groupId])', $pageSource);
        self::assertStringContainsString('unset($this->recheckInFlight[$groupId])', $pageSource);

        // Mirror the page guard contract (KeywordGroups is final — cannot subclass).
        $guard = new class
        {
            /** @var array<int, true> */
            public array $renameInFlight = [];

            public int $renameCalls = 0;

            public function renameGroup(int $groupId, string $name): bool
            {
                if (isset($this->renameInFlight[$groupId])) {
                    return false;
                }
                $this->renameInFlight[$groupId] = true;
                try {
                    $this->renameCalls++;

                    return true;
                } finally {
                    unset($this->renameInFlight[$groupId]);
                }
            }
        };

        $guard->renameInFlight[9] = true;
        self::assertFalse($guard->renameGroup(9, 'balo'));
        self::assertSame(0, $guard->renameCalls);

        unset($guard->renameInFlight[9]);
        self::assertTrue($guard->renameGroup(9, 'balo'));
        self::assertSame(1, $guard->renameCalls);
        self::assertArrayNotHasKey(9, $guard->renameInFlight);
    }

    private function createInventoryKeyword(string $phrase, int $sourceArticleId): int
    {
        $keyword = Keyword::query()->create([
            'phrase' => $phrase,
            'type' => Keyword::TYPE_NORMAL,
            'review_status' => 'active',
        ]);
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert([
            'keyword_id' => (int) $keyword->id,
            'source_article_id' => $sourceArticleId,
            'target_article_id' => $sourceArticleId,
            'anchor_text' => $phrase,
            'link_type' => 'internal',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $keyword->id;
    }

    private function createArticle(int $siteId, string $language): int
    {
        return (int) DB::connection('omi_seo_ai')->table('articles')->insertGetId([
            'site_id' => $siteId,
            'title' => 'A',
            'language' => $language,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureTables(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        $schema->create('keywords', function (Blueprint $table): void {
            $table->id();
            $table->string('phrase');
            $table->string('type')->default('normal');
            $table->string('review_status')->default('active');
            $table->timestamps();
        });
        $schema->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('title')->nullable();
            $table->string('language')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('seo_link_maps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('keyword_id');
            $table->unsignedBigInteger('source_article_id');
            $table->unsignedBigInteger('target_article_id')->nullable();
            $table->text('anchor_text');
            $table->string('link_type')->default('internal');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        $schema->create('keyword_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('keyword_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
        $schema->create('seo_topics', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('name');
            $table->unsignedBigInteger('keyword_group_id')->nullable();
            $table->timestamps();
        });
    }
}
