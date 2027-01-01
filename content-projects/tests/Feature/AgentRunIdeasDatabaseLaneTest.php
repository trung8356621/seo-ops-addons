<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\IdeaTakenBack;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\AuditNotes\AuditNoteDnaNormalizer;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaManager\IdeaWorkspacePersistenceService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Planner\ContentProjectPlannerRunService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningIdeaBridge;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use Omnichannel\Addons\ContentProjects\Tests\Support\AgentRunLane;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/AgentRunLane.php';

/** AG-02 P11: the store of Ideas through an Agent run, from the approved Prepare to the undo. Real routes, real operation. */
#[Group('pgsql')]
final class AgentRunIdeasDatabaseLaneTest extends TestCase
{
    use AgentRunLane;

    private const A = 990311;

    private const B = 990312;

    /** @var array<string, mixed> */
    private array $run;

    private int $asked = 0;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $this->lane();
        $this->runsOn(1);
        $this->account([self::A => 'p11-a.test', self::B => 'p11-b.test']);
        $this->prepare();
        $this->run = $this->newRun([self::A, self::B], ['level' => 1]);
    }

    protected function tearDown(): void
    {
        $this->laneDown();
        parent::tearDown();
    }

    public function test_from_the_approved_prepare_to_the_store(): void
    {
        $this->webIdeas(self::A, ['Túi canvas có sẵn']);
        $read = $this->api('GET', 'manager/workflows/planning/idea-basis', ['site_id' => self::A], $this->run['token']);
        $this->assertSame(200, $read->getStatusCode(), (string) $read->getContent());
        $basis = $read->json();
        $this->assertSame(['Túi canvas'], array_column($basis['layers']['master_strategy']['topics'], 'name'));
        $topic = 'ms:'.self::A.':4:dir:canvas';
        $this->assertContains($topic, $basis['cite']);
        $this->refusedWith('run_scope', 403, $this->api('GET', 'manager/workflows/planning/idea-basis', ['site_id' => self::A], $this->newRun([self::B])['token']));

        $before = $this->digest();
        $p = $this->propose([['name' => '  Túi canvas   quà tặng cuối năm ', 'reason' => 'Doanh nghiệp đặt quà cuối năm.', 'dna' => ['quà tặng', 'cuối năm'], 'sources' => [$topic, 'ms:999:1:dir:bia-dat']], ['name' => 'túi canvas CÓ sẵn', 'reason' => 'x']], ['basis_ref' => $basis['basis_ref']])->json();
        $changed = array_keys(array_diff_assoc($this->digest(), $before));
        $this->assertSame(['mysql.external_agent_run_actions'], $changed, 'a proposal touches no business data');
        $preview = $p['preview'];
        $this->assertSame(['ideas_add', 1, 2, 1, 'current', 'p11-a.test', 1, 2], [$preview['kind'], $preview['count'], $preview['proposed'], $preview['duplicates'], $preview['basis']['state'], $preview['site']['domain'], $preview['context']['store_before'], $preview['context']['store_after']]);
        $this->assertSame([['ref' => $topic, 'label' => 'Chủ đề “Túi canvas”']], $preview['items'][0]['sources'], 'an invented source is dropped');
        $this->assertSame(['Túi canvas quà tặng cuối năm', 'new', true], [$preview['items'][0]['name'], $preview['items'][0]['verdict'], $preview['items'][0]['writes']]);
        $this->assertSame(['duplicate', 'Đã có trong Kho Idea của website này', false], [$preview['items'][1]['verdict'], $preview['items'][1]['why'], $preview['items'][1]['writes']]);

        $done = $this->confirm($p)->json();
        $this->assertSame(['done', 1, 1, 2], [$done['status'], $done['result']['count'], $done['result']['store_before'], $done['result']['store_after']]);
        $written = $done['result']['written'][0];
        $note = $this->store(self::A)[1];
        $this->assertSame([$written['ref'], 'Túi canvas quà tặng cuối năm', 'manual_seed', ['cuối năm', 'quà tặng']], [$note['cluster_ref'], $note['seed_text'], $note['source_type'], array_column($note['dna'], 'phrase')]);
        $this->assertSame([$topic], array_column($written['sources'], 'ref'), 'why it is there stays in the receipt');
        // The Web sees an ordinary Idea, and saving the store there does not touch it.
        $this->assertSame([$note], AuditNoteDnaNormalizer::normalizeNoteItems([$note]));
        $row = $this->row(self::A);
        $this->assertSame([2, IdeaWorkspacePersistenceService::contentHash($this->store(self::A)), $this->owner], [(int) $row->revision, $row->content_hash, (int) $row->updated_by]);
        $this->assertSame([], $this->store(self::B));
        $this->assertSame('done', $this->confirm($p)->json('status'));
        $this->assertCount(2, $this->store(self::A));
    }

    public function test_duplicates_are_found_everywhere_and_said_in_words(): void
    {
        $this->webIdeas(self::A, ['Túi vải không dệt giá rẻ']);
        $this->webIdeas(self::B, ['Balo học sinh tiểu học']);
        DB::connection('omi_seo_ai')->table('seo_projects')->insert(['id' => 990311, 'site_id' => self::A, 'user_id' => $this->owner, 'name' => 'Lane', 'status' => 'draft', 'month' => '2027-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->task('Cặp laptop nam', now()->subMonth());
        $p = $this->propose([
            ['name' => 'Tui vai khong det gia re'], ['name' => 'túi vải không dệt giá rẻ đẹp'], ['name' => 'balo học sinh Tiểu học'], ['name' => 'Cặp laptop nam'], ['name' => 'Áo mưa bộ'], ['name' => 'áo  mưa BỘ'],
        ])->json('preview');
        $this->assertSame(['new', 'new', 'new', 'new', 'new', 'repeated'], array_column($p['items'], 'verdict'));
        $this->assertSame([5, 1], [$p['count'], $p['duplicates']]);
        $said = array_column($p['items'], 'notes');
        $this->assertSame(['Gần giống Idea “Túi vải không dệt giá rẻ”'], $said[0]);
        $this->assertStringContainsString('Gần giống', $said[1][0]);
        $this->assertSame(['Cũng có trong Kho Idea của p11-b.test'], $said[2]);
        $this->assertSame(['Website đã có bài viết mới cho từ khóa này'], $said[3]);
        $this->assertSame([], $said[4]);
        $this->assertSame('not_given', $p['basis']['state']);
        // A run that is not about the other website does not hear of it.
        $one = $this->newRun([self::A], ['level' => 1]);
        $this->assertSame([], $this->propose([['name' => 'Balo học sinh tiểu học']], [], $one)->json('preview.items.0.notes'));
    }

    public function test_part_of_it_and_a_duplicate_that_became_free(): void
    {
        $p = $this->propose([['name' => 'Áo mưa bộ'], ['name' => 'áo mưa bộ'], ['name' => 'Áo gió']])->json();
        $this->assertSame([true, false, true], array_column($p['preview']['items'], 'writes'));
        $two = $this->act($p, 'select', ['selection' => ['i2', 'i3']])->json();
        $this->assertSame([false, true, true], array_column($two['preview']['items'], 'writes'), 'the server works the duplicates out again');
        $one = $this->act($two, 'select', ['selection' => ['i3']])->json();
        $this->assertSame([1, 1, 3], [$one['preview']['count'], $one['preview']['selected'], $one['preview']['proposed']]);
        $this->confirm($one);
        $this->assertSame(['Áo gió'], $this->names(self::A));
    }

    public function test_what_changes_between_preview_and_confirmation(): void
    {
        $p = $this->propose([['name' => 'Áo gió', 'sources' => ['ms:'.self::A.':4']]], ['basis_ref' => 'x'])->json();
        $this->webIdeas(self::A, ['Mũ vải']);
        $q = $this->confirm($p);
        $this->assertSame('done', $q->json('status'), 'an unrelated Idea of somebody else is kept and changes nothing');
        $this->assertSame(['Mũ vải', 'Áo gió'], $this->names(self::A));

        $p = $this->propose([['name' => 'Túi rút'], ['name' => 'Túi hộp']])->json();
        $this->webIdeas(self::A, ['túi rút']);
        $this->refusedWith('action_changed', 409, $this->confirm($p));
        $this->assertCount(3, $this->names(self::A));
        $p = $this->act($p, 'select', ['selection' => ['i1', 'i2']])->json();
        $this->assertSame(['duplicate', 'new'], array_column($p['preview']['items'], 'verdict'));
        // Prepare approved anew: the person decides on the sources of now.
        $this->prepare(5);
        $this->refusedWith('action_changed', 409, $this->confirm($p));
        $this->assertCount(3, $this->names(self::A));
    }

    public function test_undo_takes_back_only_its_own_untouched_and_unused_ideas(): void
    {
        $this->webIdeas(self::A, ['Của người khác']);
        $p = $this->saved(['Một', 'Hai', 'Ba', 'Bốn', 'Năm', 'Sáu', 'Bảy']);
        $other = $this->saved(['Của lượt khác']);
        $refs = array_column($p['result']['written'], 'ref', 'name');
        $this->travel(2)->minutes();
        // Hai was renamed on the Web, Ba went into a plan, Bốn was proposed for a plan, Năm was removed, Sáu got a task by its words.
        $notes = $this->store(self::A);
        foreach ($notes as $i => $n) {
            if ($n['cluster_ref'] === $refs['Hai']) {
                $notes[$i]['seed_text'] = $notes[$i]['cluster_name_snapshot'] = 'Hai sửa';
            }
        }
        $this->putStore(self::A, array_values(array_filter($notes, static fn (array $n): bool => $n['cluster_ref'] !== $refs['Năm'])));
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_p11', 'site_id' => self::A, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new', 'requested_count' => 3, 'rewrite_percent' => 0,
            'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => $this->owner, 'owner_user_id' => $this->owner, 'meta' => []]);
        $proposal = app(PlanningIdeaBridge::class)->proposalsFromIdeas([['cluster_ref' => $refs['Ba'], 'seed_text' => 'Ba']], self::A)[0];
        SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'state' => SeoContentPlanItem::STATE_IDEA, 'reservation_key' => null] + $proposal);
        app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::A, [['cluster_ref' => $refs['Bốn'], 'seed_text' => 'Bốn', 'source_type' => 'manual_seed']], null, $this->owner);
        DB::connection('omi_seo_ai')->table('seo_projects')->insert(['id' => 990311, 'site_id' => self::A, 'user_id' => $this->owner, 'name' => 'Lane', 'status' => 'draft', 'month' => '2027-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->task('sáu', now());

        $u = $this->act($p, 'undo')->json();
        $said = array_column($u['preview']['items'], null, 'name');
        $this->assertSame(['ideas_undo', 2, 7, 5], [$u['preview']['kind'], $u['preview']['count'], $u['preview']['written'], $u['preview']['kept']]);
        $this->assertSame(['Một' => 'removable', 'Hai' => 'changed', 'Ba' => 'used', 'Bốn' => 'used', 'Năm' => 'gone', 'Sáu' => 'used', 'Bảy' => 'removable'], array_map(static fn (array $i): string => $i['verdict'], $said));
        $this->assertSame(['Đã vào kế hoạch nội dung', 'Đã dùng để lập đề xuất kế hoạch', 'Đã có bài viết dùng đúng từ khóa này'], [$said['Ba']['why'], $said['Bốn']['why'], $said['Sáu']['why']]);

        // Used in the meantime: not taken back, a new preview says so.
        app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::A, [['cluster_ref' => $refs['Bảy'], 'seed_text' => 'Bảy', 'source_type' => 'manual_seed']], null, $this->owner);
        $this->refusedWith('action_changed', 409, $this->confirm($u));
        $this->assertContains('Một', $this->names(self::A));
        $u = $this->act($p, 'undo')->json();
        $done = $this->confirm($u)->json();
        $this->assertSame([['Một'], 6], [array_column($done['result']['removed'], 'name'), count($done['result']['kept'])]);
        $this->assertSame(['Của người khác', 'Hai sửa', 'Ba', 'Bốn', 'Sáu', 'Bảy', 'Của lượt khác'], $this->names(self::A));
        $again = $this->act($p, 'undo');
        $this->refusedWith('undo_unavailable', 409, $again);
        $this->assertSame(['undone', 'used'], array_slice(array_values(array_intersect_key(array_column($again->json('error.details.preview.items'), 'verdict', 'name'), ['Một' => 1, 'Ba' => 1])), 0, 2), 'the refusal says why, Idea by Idea');
        $this->assertSame('done', $this->confirm($this->act($other, 'undo')->json())->json('status'));
        $this->assertNotContains('Của lượt khác', $this->names(self::A));
        // The history: both writes, both undos, every proposal.
        $this->assertSame(4, DB::connection('omi_seo_ai')->table('seo_external_agent_receipts')->where('state', 'written')->where('site_id', self::A)->count());
        $this->assertCount(7, $this->act($p, '', [], 'GET')->json('result.written'));
    }

    public function test_an_idea_taken_back_cannot_be_used_from_an_old_screen(): void
    {
        $p = $this->saved(['Một', 'Hai']);
        [$one, $two] = array_column($p['result']['written'], 'ref');
        $this->confirm($this->act($p, 'undo')->json());
        $this->assertSame([], $this->names(self::A));
        $plan = $this->plan();
        $selected = [['cluster_ref' => $one, 'seed_text' => 'Một', 'source_type' => 'manual_seed']];
        $before = $this->digest();
        foreach ([
            'ideas-generate' => fn () => app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::A, $selected, null, $this->owner),
            'for another website' => fn () => app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::B, $selected, null, $this->owner),
            'Web distribution' => fn () => app(ContentProjectPlannerRunService::class)->recordQueued(SeoProject::query()->findOrFail(990311), 'ai_new_content', 1, ['site_id' => self::A, 'note_items' => $selected]),
        ] as $case => $use) {
            try {
                $use();
                $this->fail($case.' used an Idea that is gone');
            } catch (IdeaTakenBack $e) {
                $this->assertSame('Idea “Một” vừa được thu hồi khỏi Kho Idea. Tải lại Kho Idea rồi chọn lại.', $e->getMessage(), $case);
            }
        }
        $items = app(PlanningIdeaBridge::class)->proposalsFromIdeas([['cluster_ref' => $two, 'seed_text' => 'Hai'], ['seed_text' => 'Gõ tay'], ['cluster_ref' => 'manual:typed', 'seed_text' => 'Gõ tay khác']], self::A);
        $this->assertSame($before, $this->digest(), 'nothing was written by the refused uses');
        $added = app(PlanningContentService::class)->addItems($this->owner, $plan->plan_ref, [self::A], $items, $this->owner);
        $this->assertSame([2, ['idea_taken_back']], [$added['added'], array_column($added['rejected'], 'reason')], 'Ideas typed by hand were never in the store and stay usable');
    }

    public function test_a_use_for_another_website_counts(): void
    {
        $p = $this->saved(['Một', 'Hai', 'Ba']);
        $refs = array_column($p['result']['written'], 'ref', 'name');
        app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::B, [['cluster_ref' => $refs['Một'], 'seed_text' => 'Một', 'source_type' => 'manual_seed']], null, $this->owner);
        $this->webIdeas(self::B, ['x']);
        $this->putStore(self::B, [array_column($this->store(self::A), null, 'seed_text')['Hai']]);
        // The same words on another website are another Idea.
        app(PlanningIdeaBridge::class)->generatePlanProposals($this->owner, self::B, [['seed_text' => 'Ba']], null, $this->owner);
        $u = $this->act($p, 'undo')->json('preview');
        $this->assertSame([['Một', 'used', 'Đã dùng để lập đề xuất kế hoạch'], ['Hai', 'used', 'Đã được chuyển sang Kho Idea của website khác'], ['Ba', 'removable', null]], array_map(static fn (array $i): array => [$i['name'], $i['verdict'], $i['why']], $u['items']));
    }

    public function test_a_model_cannot_ask_for_a_removal_or_choose_references(): void
    {
        $this->webIdeas(self::A, ['Có trước']);
        $ref = $this->store(self::A)[0]['cluster_ref'];
        foreach (['ideas-undo', 'ideas-consume', 'plan-remove-item'] as $action) {
            $this->refusedWith('run_action_not_allowed', 403, $this->propose([], ['action' => $action, 'items' => [['ref' => $ref]]]), $action);
        }
        $this->assertSame(404, $this->api('POST', 'manager/workflows/planning/ideas-undo', ['site_id' => self::A])->getStatusCode(), 'there is no such action on the API either');
        $p = $this->propose([['name' => 'Mới', 'ref' => $ref, 'cluster_ref' => $ref]])->json();
        $this->confirm($p);
        $u = $this->confirm($this->act($p, 'undo')->json())->json();
        $this->assertSame(['done', ['Có trước']], [$u['status'], $this->names(self::A)]);
        $this->assertNotSame($ref, $u['result']['removed'][0]['ref']);
    }

    public function test_sizes_are_limited(): void
    {
        $this->refusedWith('action_invalid', 422, $this->propose([]));
        $this->refusedWith('action_invalid', 422, $this->propose(array_fill(0, 31, ['name' => 'x'])));
        $this->refusedWith('action_invalid', 422, $this->propose([['name' => ' ']]));
        $this->refusedWith('action_invalid', 422, $this->propose([['name' => str_repeat('a', 301)]]));
        $this->refusedWith('action_invalid', 422, $this->propose([['name' => 'x']], ['site_id' => '990311']));
        $this->webIdeas(self::A, array_map(static fn (int $i): string => 'Idea đầy '.$i, range(1, 499)));
        $p = $this->propose([['name' => 'Áo gió'], ['name' => 'Áo mưa']])->json();
        $this->assertSame([['new', 'store_full'], 1], [array_column($p['preview']['items'], 'verdict'), $p['preview']['count']]);
        $this->confirm($p);
        $this->assertCount(500, $this->store(self::A));
    }

    // ---- helpers --------------------------------------------------------------------------------------------------------

    private function prepare(int $version = 4): void
    {
        $this->app->instance(PrepareLayerReader::class, (new PrepareLayerReader)->withSource(static fn (string $layer, int $site): ?array => $site !== self::A ? null : match ($layer) {
            'website_direction' => ['version' => 2, 'direction' => 'Chuyên túi vải cho doanh nghiệp', 'period_priorities' => ['Quà tặng cuối năm'], 'confirmed_at' => '2026-12-23 08:00:00'],
            'master_strategy' => ['version' => $version, 'approved_at' => '2026-12-24 08:00:00', 'body' => ['goals' => 'Tăng đơn', 'directions' => [['id' => 'canvas', 'name' => 'Túi canvas', 'status' => 'active']]]],
            default => null,
        }));
    }

    /** @param list<array<string, mixed>> $ideas @param array<string, mixed> $more @param array<string, mixed>|null $run */
    private function propose(array $ideas, array $more = [], ?array $run = null): TestResponse
    {
        $run ??= $this->run;
        $action = $more['action'] ?? 'ideas-add';
        unset($more['action']);

        return $this->api('POST', 'manager/runs/'.$run['run_ref'].'/actions', ['workflow' => 'planning', 'action' => $action, 'idempotency_key' => 'ideas-key-'.(++$this->asked), 'input' => $more + ['site_id' => self::A, 'ideas' => $ideas]], $run['token']);
    }

    /** @param list<string> $names @return array<string, mixed> */
    private function saved(array $names): array
    {
        $done = $this->confirm($this->propose(array_map(static fn (string $n): array => ['name' => $n], $names))->json());
        $this->assertSame('done', $done->json('status'), (string) $done->getContent());

        return (array) $done->json();
    }

    /** @param array<string, mixed> $action */
    private function confirm(array $action): TestResponse
    {
        return $this->act($action, 'confirm', ['action_hash' => $action['action_hash']]);
    }

    /** @param array<string, mixed> $action @param array<string, mixed> $body */
    private function act(array $action, string $what, array $body = [], string $method = 'POST'): TestResponse
    {
        return $this->api($method, 'manager/runs/'.$this->run['run_ref'].'/actions/'.$action['action_ref'].($what !== '' ? '/'.$what : ''), $body);
    }

    /** @param list<string> $names */
    private function webIdeas(int $site, array $names): void
    {
        app(PlanningIdeaBridge::class)->addManual($site, array_map(static fn (string $n): array => ['seed_text' => $n], $names), $this->owner);
    }

    private function plan(): SeoContentPlan
    {
        DB::connection('omi_seo_ai')->table('seo_projects')->insert(['id' => 990311, 'site_id' => self::A, 'user_id' => $this->owner, 'name' => 'Lane', 'status' => 'draft', 'month' => '2027-01-01', 'created_at' => now(), 'updated_at' => now()]);

        return SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_gate', 'site_id' => self::A, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new', 'requested_count' => 3, 'rewrite_percent' => 0,
            'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => $this->owner, 'owner_user_id' => $this->owner, 'meta' => []]);
    }

    private function task(string $keyword, \DateTimeInterface $at): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert(['project_id' => 990311, 'site_id' => self::A, 'status' => 'pending', 'type' => 'create', 'post_type' => 'post', 'target_date' => '2027-01-01', 'rewrite_mode' => 'keyword', 'source_key' => uniqid(), 'keyword' => $keyword, 'source_content' => $keyword, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function row(int $site): ?object
    {
        return DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('site_id', $site)->first();
    }

    /** @return list<array<string, mixed>> */
    private function store(int $site): array
    {
        return json_decode((string) ($this->row($site)?->note_items ?? '[]'), true);
    }

    /** @param list<array<string, mixed>> $notes */
    private function putStore(int $site, array $notes): void
    {
        DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('site_id', $site)->update(['note_items' => json_encode($notes), 'content_hash' => IdeaWorkspacePersistenceService::contentHash($notes), 'revision' => DB::raw('revision + 1')]);
    }

    /** @return list<string> */
    private function names(int $site): array
    {
        return array_column($this->store($site), 'seed_text');
    }
}
