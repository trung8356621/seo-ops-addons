<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Drafts of the topic strategy on the production engine: the survey drafts found on 2026-12-31 (a copy of the active
 * revision + "Topic mới đề xuất: 0 nhóm."), what counts as a change, and closing. Every row is rolled back.
 */
#[Group('pgsql')]
final class StrategyDraftDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const SITE = 990601;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $env = static fn (string $k, string $d = ''): string => (string) (getenv('PG_LANE_'.$k) ?: $d);
        $base = ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable'];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1') {
            while (DB::connection(self::SEO)->transactionLevel() > 0) {
                DB::connection(self::SEO)->rollBack();
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function row(int $version, string $status, array $extra = [], string $source = 'strategy_orientation_confirm', ?array $directions = null, ?int $ratio = null): void
    {
        $topic = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name, 'goal' => 'Mục tiêu '.$name, 'status' => 'active', 'origin' => 'initialization', 'created_in' => 0, 'skill_node_ids' => ['n1', 'n2'], 'content_ideas' => ['Một ý tưởng']];
        $body = $extra + ['business_profile' => 'Xưởng may', 'goals' => 'GEO', 'skill_node_ids' => ['n1', 'n2'], 'directions' => $directions ?? [$topic('dir_aaaaaaaa', 'Túi canvas'), $topic('dir_bbbbbbbb', 'Vải canvas')]];
        DB::connection(self::SEO)->table('seo_master_strategies')->insert(['site_id' => self::SITE, 'version' => $version, 'status' => $status, 'new_article_ratio' => $ratio, 'body' => json_encode($body, JSON_UNESCAPED_UNICODE),
            'provenance' => json_encode(['source' => $source]), 'created_by' => 2, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function statuses(): array
    {
        return DB::connection(self::SEO)->table('seo_master_strategies')->where('site_id', self::SITE)->orderBy('version')->pluck('status', 'version')->all();
    }

    public function test_the_survey_drafts_on_production_have_nothing_to_approve_and_can_be_closed(): void
    {
        $s = app(MasterStrategyService::class);
        $this->row(1, 'active');
        $this->row(2, 'draft', ['foundation_summary' => 'Topic mới đề xuất: 0 nhóm.'], 'agent_post_audit_twostage');
        $before = $s->active(self::SITE);
        self::assertFalse($s->draftHasChanges(self::SITE, $s->draft(self::SITE), $before));

        // The Agent's proposed topics are approved first: the old survey draft is still empty, not "removes one topic".
        $s->addDirections(self::SITE, [['name' => 'Chủ đề Agent đề xuất', 'goal' => 'GEO', 'skill_node_ids' => ['n3']]], [], 2);
        self::assertSame([1 => 'superseded', 2 => 'draft', 3 => 'active'], $this->statuses());
        self::assertFalse($s->draftHasChanges(self::SITE, $s->draft(self::SITE), $s->active(self::SITE)));

        $active = $s->active(self::SITE);
        $context = $s->agentContext(self::SITE);
        $closed = $s->closeEmptyDraft(self::SITE, 2, 2);
        self::assertSame(['withdrawn', 'agent_post_audit_twostage', 'draft'], [$closed['status'], $closed['provenance']['source'], $closed['provenance']['withdrawn']['previous_status']]);
        self::assertSame([1 => 'superseded', 2 => 'withdrawn', 3 => 'active'], $this->statuses());
        self::assertSame($active, $s->active(self::SITE), 'the revision Planning reads is the same');
        self::assertSame($context, $s->agentContext(self::SITE));
        self::assertNull($s->draft(self::SITE));
    }

    /** @return array<string, array{0: callable, 1: bool}> */
    public static function edits(): array
    {
        $topic = static fn (callable $f): callable => static function (array $b) use ($f): array {
            $b['directions'][0] = $f($b['directions'][0]);

            return $b;
        };

        return [
            'summary only' => [static fn (array $b): array => ['foundation_summary' => 'Ghi chú'] + $b, false],
            'statistics only' => [static fn (array $b): array => ['scope_counts' => ['topics' => 0]] + $b, false],
            'topic order' => [static fn (array $b): array => ['directions' => array_reverse($b['directions'])] + $b, false],
            'group order' => [$topic(static fn (array $d): array => ['skill_node_ids' => ['n2', 'n1']] + $d), false],
            'topic goal' => [$topic(static fn (array $d): array => ['goal' => 'Khác'] + $d), true],
            'topic scope' => [$topic(static fn (array $d): array => ['content_scope' => 'Chỉ túi vải'] + $d), true],
            'topic groups' => [$topic(static fn (array $d): array => ['skill_node_ids' => ['n1']] + $d), true],
            'topic paused' => [$topic(static fn (array $d): array => ['status' => 'paused'] + $d), true],
            'topic ideas' => [$topic(static fn (array $d): array => ['content_ideas' => ['Ý khác']] + $d), true],
            'topic left out' => [static fn (array $b): array => ['directions' => [$b['directions'][0]]] + $b, true],
            'new topic' => [static fn (array $b): array => ['directions' => [...$b['directions'], ['name' => 'Mới']]] + $b, true],
            'strategy goals' => [static fn (array $b): array => ['goals' => 'Traffic'] + $b, true],
            'strategy limits' => [static fn (array $b): array => ['restrictions' => 'Không viết bán lẻ'] + $b, true],
            'strategy groups' => [static fn (array $b): array => ['skill_node_ids' => ['n1']] + $b, true],
        ];
    }

    #[DataProvider('edits')]
    public function test_what_counts_as_a_change(callable $edit, bool $changes): void
    {
        $s = app(MasterStrategyService::class);
        $this->row(1, 'active');
        $r = $s->saveDraftIfChanged(self::SITE, ['body' => $edit($s->active(self::SITE)['body'])], 2);
        self::assertSame(! $changes, $r['unchanged']);
        self::assertSame($changes ? [1 => 'active', 2 => 'draft'] : [1 => 'active'], $this->statuses());
    }

    public function test_the_article_ratio_is_a_change_and_a_manager_taking_over_a_survey_draft_owns_it(): void
    {
        $s = app(MasterStrategyService::class);
        $this->row(1, 'superseded');
        $this->row(2, 'active', ['goals' => 'Traffic']);
        $this->row(3, 'draft', ['foundation_summary' => 'x'], 'agent_post_audit_twostage');
        $body = $s->active(self::SITE)['body'];
        self::assertTrue($s->saveDraftIfChanged(self::SITE, ['body' => $body, 'new_article_ratio' => 70], 2)['draft']['has_changes']);
        // Going back to the goals of v1 on purpose is the Manager's decision, although v1 was in effect once.
        $r = $s->saveDraftIfChanged(self::SITE, ['body' => ['goals' => 'GEO'] + $body], 2);
        self::assertSame(['manual', true], [$r['draft']['provenance']['source'], $r['draft']['has_changes']]);
    }
}
