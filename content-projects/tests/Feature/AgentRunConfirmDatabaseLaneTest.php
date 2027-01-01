<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\AgentRunActions;
use App\Api\ExternalAgent\Contracts\ExternalAgentRunOperations;
use App\Api\ExternalAgent\ExternalAgentConnectionManager;
use App\Models\ExternalAgentRunAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\RunReceipts;
use Omnichannel\Addons\ContentProjects\Tests\Support\AgentRunLane;
use Omnichannel\Addons\ContentProjects\Tests\Support\FakeRunOperation;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/AgentRunLane.php';
require_once dirname(__DIR__).'/Support/FakeRunOperation.php';

/** AG-02 P17B: propose, preview, confirm, settle. Design section 11 (P17B 1-7) and the cases GPT Planner added for round 3. */
#[Group('pgsql')]
final class AgentRunConfirmDatabaseLaneTest extends TestCase
{
    use AgentRunLane;

    private const A = 990211;

    private const B = 990212;

    private const C = 990213;

    private FakeRunOperation $op;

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
        $this->account([self::A => 'p17b-a.test', self::B => 'p17b-b.test', self::C => 'p17b-c.test']);
        DB::connection('omi_seo_ai')->statement('create table agent_run_lane_things (id bigserial primary key, name text)');
        $this->op = new FakeRunOperation(app(RunReceipts::class));
        $this->app->instance(ExternalAgentRunOperations::class, $this->op);
        $this->run = $this->newRun([self::A, self::B], ['level' => 1]);
    }

    protected function tearDown(): void
    {
        $this->laneDown();
        parent::tearDown();
    }

    public function test_the_person_confirms_what_the_server_previewed_and_the_run_itself_cannot(): void
    {
        $p = $this->proposed(['một', 'hai']);
        $this->assertSame(['proposed', 2, ['một', 'hai'], [self::A]], [$p['status'], $p['preview']['count'], $p['preview']['names'], $p['site_ids']]);
        $this->assertSame([], $this->names(), 'a preview writes nothing');
        foreach (['confirm', 'select', 'undo'] as $what) {
            $this->refusedWith('run_action_not_allowed', 403, $this->act($p, $what, ['action_hash' => $p['action_hash'], 'selection' => []], $this->run['token']), $what);
        }
        $this->refusedWith('run_token_required', 403, $this->propose(['ba'], [], $this->key));
        $this->assertSame([], $this->names());

        $done = $this->confirm($p);
        $this->assertSame([200, 'done', ['names' => ['một', 'hai']]], [$done->getStatusCode(), $done->json('status'), $done->json('result')]);
        $row = ExternalAgentRunAction::query()->where('action_ref', $p['action_ref'])->first();
        $this->assertSame([$this->owner, true], [$row->confirmed_by, $row->confirmed_at !== null]);
        $receipt = DB::connection('omi_seo_ai')->table('seo_external_agent_receipts')->where('action_ref', $p['action_ref'])->first();
        $this->assertSame(['written', $this->owner], [$receipt->state, (int) $receipt->actor_user_id]);
        // The second click: the first answer, no second write.
        $this->assertSame($done->json('result'), $this->confirm($p)->json('result'));
        $this->assertSame([1, ['một', 'hai']], [$this->op->executed, $this->names()]);
    }

    public function test_the_second_of_two_windows_finds_the_first_one_at_work(): void
    {
        $p = $this->proposed(['một']);
        $second = null;
        $this->op->on['before_commit'] = function () use ($p, &$second): void {
            $this->op->on = [];
            $second = $this->confirm($p);
        };
        $first = $this->confirm($p);
        $this->assertSame('done', $first->json('status'));
        // Seen from the same transaction here; two real processes are in the integration test.
        $this->assertContains($second->getStatusCode(), [200, 409]);
        $this->assertSame([1, ['một']], [$this->op->executed, $this->names()]);
    }

    public function test_changed_data_is_not_written_and_the_person_gets_a_new_preview(): void
    {
        $p = $this->proposed(['một', 'hai']);
        FakeRunOperation::things()->insert(['name' => 'hai']);
        $this->refusedWith('action_changed', 409, $this->confirm($p));
        $this->assertSame(['hai'], $this->names());
        $this->refusedWith('action_changed', 409, $this->confirm($p), 'still not');
        $again = $this->act($p, 'select', ['selection' => ['i1', 'i2']]);
        $this->assertSame([200, ['một'], 'proposed'], [$again->getStatusCode(), $again->json('preview.names'), $again->json('status')]);
        $this->assertSame('done', $this->confirm($again->json())->json('status'));
        $this->assertEqualsCanonicalizing(['một', 'hai'], $this->names());
        // Something unrelated changes only the context: the same preview, so the confirmation stands.
        $q = $this->proposed(['ba']);
        FakeRunOperation::things()->insert(['name' => 'khác']);
        $this->assertSame('done', $this->confirm($q)->json('status'));
        $this->refusedWith('action_changed', 409, $this->act($this->proposed(['bốn']), 'confirm', ['action_hash' => str_repeat('0', 64)]), 'another hash');
    }

    public function test_another_choice_is_previewed_again_by_the_server_and_replaces_the_first_one(): void
    {
        $p = $this->proposed(['một', 'hai', 'ba']);
        $less = $this->act($p, 'select', ['selection' => ['i1', 'i3']])->json();
        $this->assertSame([2, ['một', 'ba']], [$less['preview']['count'], $less['preview']['names']]);
        $this->assertNotSame($p['action_hash'], $less['action_hash']);
        $this->refusedWith('action_void', 409, $this->confirm($p));
        $this->refusedWith('action_void', 409, $this->act($p, 'select', ['selection' => ['i1']]), 'only the newest one');
        $more = $this->act($less, 'select', ['selection' => ['i1', 'i2', 'i3']])->json();
        $this->assertSame(3, $more['preview']['count'], 'what was left out can come back');
        $this->refusedWith('action_empty', 409, $this->act($more, 'select', ['selection' => []]));
        $this->refusedWith('action_invalid', 422, $this->act($more, 'select', ['selection' => ['i9']]));
        $one = $this->act($more, 'select', ['selection' => ['i2']])->json();
        $this->confirm($one);
        $this->assertSame(['hai'], $this->names());
        $row = fn (array $a): ExternalAgentRunAction => ExternalAgentRunAction::query()->where('action_ref', $a['action_ref'])->first();
        $this->assertSame([$row($more)->id, 'void'], [$row($one)->supersedes_id, $row($more)->status], 'every version stays in the history');
    }

    public function test_expired_cancelled_closed_and_foreign_proposals_write_nothing(): void
    {
        $p = $this->proposed(['một']);
        $this->travel(11)->minutes();
        $this->refusedWith('action_expired', 409, $this->confirm($p));
        $this->assertSame('expired', $this->act($p, '', [], null, 'GET')->json('status'));
        $renewed = $this->act($p, 'select', ['selection' => ['i1']])->json();
        $this->assertSame('proposed', $renewed['status'], 'looked at again, it is a new card');

        $second = app(ExternalAgentConnectionManager::class)->createDesktopManager('Desk 2', $this->owner)['raw_key'];
        $this->refusedWith('run_not_found', 404, $this->act($renewed, 'confirm', ['action_hash' => $renewed['action_hash']], $second));

        $stop = $this->api('POST', "manager/runs/{$this->run['run_ref']}/cancel");
        $this->assertSame([1, 0, 'cancelled'], [$stop->json('voided'), $stop->json('executing'), $stop->json('status')]);
        $this->refusedWith('action_void', 409, $this->confirm($renewed));
        $this->refusedWith('action_void', 409, $this->act($renewed, 'select', ['selection' => ['i1']]));
        $this->refusedWith('run_closed', 409, $this->propose(['x']));

        // A proposal of a following run ends with the run before it, and a new order replaces a waiting card.
        $top = $this->newRun([self::A], ['level' => 1]);
        $low = $this->newRun([self::A], ['level' => 1, 'parent_run_ref' => $top['run_ref']]);
        $q = $this->propose(['hai'], [], $low['token'], $low['run_ref'])->json();
        $this->api('POST', "manager/runs/{$top['run_ref']}/cancel");
        $this->refusedWith('action_void', 409, $this->confirm($q, $low['run_ref']));
        $one = $this->newRun([self::A], ['level' => 1]);
        $r = $this->propose(['ba'], [], $one['token'], $one['run_ref'])->json();
        $this->newRun([self::A], ['level' => 1, 'parent_run_ref' => $one['run_ref']]);
        $this->refusedWith('action_void', 409, $this->confirm($r, $one['run_ref']));
        $this->assertSame([0, []], [$this->op->executed, $this->names()]);
    }

    public function test_a_prohibition_added_after_the_proposal_wins(): void
    {
        $p = $this->proposed(['một']);
        $this->api('POST', "manager/runs/{$this->run['run_ref']}/constraints", ['constraints' => ['simulate_only']], $this->run['token']);
        $this->refusedWith('run_constraint', 409, $this->confirm($p));
        $this->refusedWith('run_constraint', 409, $this->propose(['hai']));
        $no = $this->newRun([self::A], ['level' => 1, 'constraints' => ['no_assign']]);
        $ok = $this->propose(['ba'], [], $no['token'], $no['run_ref']);
        $this->assertSame(200, $ok->getStatusCode(), 'a draft assigns nobody');
        $this->assertSame([], $this->names());
    }

    public function test_rights_lost_between_preview_and_confirmation(): void
    {
        $staff = $this->person('Lane Manager', User::ROLE_STAFF, $this->owner);
        $roles = app(\App\Core\Permissions\SeoRoleAssignment::class);
        $manager = app(ExternalAgentConnectionManager::class);
        $fresh = function () use ($roles, $manager, $staff): array {
            $roles->assign(User::query()->findOrFail($staff), User::SEO_ROLE_MANAGER);
            $made = $manager->createDesktopManager('Desk', $staff);
            $this->key = $made['raw_key'];
            $run = $this->newRun([self::A, self::B], ['level' => 1]);

            return [$made['connection'], $run, $this->propose(['một'], [], $run['token'], $run['run_ref'])->json()];
        };
        $cases = [
            'role' => fn () => $roles->assign(User::query()->findOrFail($staff), User::SEO_ROLE_CONTENT_MANAGER),
            'key' => fn ($c) => $manager->revokeKey($c),
            'switched off' => fn ($c) => $manager->setActive($c, false),
            'website' => fn ($c) => $c->forceFill(['excluded_site_ids' => [self::A]])->save(),
        ];
        $now = null; // runs once, when the transaction that writes has just begun
        DB::connection('omi_seo_ai')->beforeExecuting(static function (string $sql) use (&$now): void {
            if ($now !== null && str_contains($sql, 'seo_external_agent_receipts') && str_starts_with(strtolower($sql), 'insert')) {
                [$go, $now] = [$now, null];
                $go();
            }
        });
        foreach ($cases as $case => $lose) {
            [$c, $run, $p] = $fresh();
            $lose($c);
            $this->assertContains($this->confirm($p, $run['run_ref'])->getStatusCode(), [401, 403], $case);
            // And when it happens after the confirmation was accepted, just before the data is written.
            [$c, $run, $p] = $fresh();
            $op = $this->op;
            $this->app->instance(ExternalAgentRunOperations::class, $late = new FakeRunOperation(app(RunReceipts::class)));
            $real = app(AgentRunActions::class);
            $user = User::query()->findOrFail($staff);
            $model = \App\Models\ExternalAgentRun::query()->where('run_ref', $run['run_ref'])->first();
            $now = static fn () => $lose($c);
            try {
                $real->confirm($c, $model, $user, $p['action_ref'], $p['action_hash']);
                $this->fail($case);
            } catch (\App\Api\ExternalAgent\AgentRunRefusal $e) {
                $this->assertContains($e->reason, ['manager_lost', 'run_scope'], $case);
            }
            $this->assertSame(0, $late->executed);
            $this->app->instance(ExternalAgentRunOperations::class, $op);
        }
        $this->assertSame([], $this->names());
    }

    public function test_a_connection_lost_after_the_write_is_settled_from_the_receipt(): void
    {
        $p = $this->proposed(['một']);
        $this->op->on['after_commit'] = static fn () => throw new \RuntimeException('server closed the connection');
        $this->assertSame('done', $this->confirm($p)->json('status'), 'the receipt answers at once');
        $this->assertSame([1, ['một']], [$this->op->executed, $this->names()]);

        // The business database cannot be asked either: unclear, and it stays unclear until it can.
        $q = $this->proposed(['hai']);
        $gone = static fn () => throw new \PDOException('connection refused');
        $this->op->on = ['after_commit' => $gone, 'written' => $gone];
        $this->refusedWith('action_unclear', 409, $this->confirm($q));
        $this->travel(30)->minutes();
        $this->assertSame(['executing', true], [$this->act($q, '', [], null, 'GET')->json('status'), $this->act($q, '', [], null, 'GET')->json('unclear')]);
        $this->refusedWith('action_unclear', 409, $this->confirm($q), 'confirming again writes nothing');
        $this->op->on = [];
        $this->assertSame(['done', ['names' => ['hai']]], [$this->act($q, '', [], null, 'GET')->json('status'), $this->act($q, '', [], null, 'GET')->json('result')]);
        $this->assertSame([2, ['một', 'hai']], [$this->op->executed, $this->names()]);
    }

    public function test_a_write_that_never_happened_is_sealed_and_can_not_happen_later(): void
    {
        $p = $this->proposed(['một']);
        $this->op->on['before_commit'] = static fn () => throw new \RuntimeException('server closed the connection');
        $this->refusedWith('action_failed', 409, $this->confirm($p));
        $this->assertSame([], $this->names(), 'rolled back');

        // The process died in the middle: nobody knows for two minutes, then the product is asked.
        $q = $this->proposed(['hai']);
        $row = ExternalAgentRunAction::query()->where('action_ref', $q['action_ref'])->first();
        $row->forceFill(['status' => 'executing', 'confirmed_at' => now(), 'confirmed_by' => $this->owner])->save();
        $this->assertTrue($this->act($q, '', [], null, 'GET')->json('unclear'));
        $this->travel(121)->seconds();
        $this->assertSame(['failed', 'action_failed'], [$this->act($q, '', [], null, 'GET')->json('status'), $this->act($q, '', [], null, 'GET')->json('error_code')]);
        $this->op->on = [];
        try {
            $this->op->execute('planning', 'ideas-add', $q['action_ref'], $row->input, static fn () => null, new \App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor($this->owner, 1, [self::A]));
            $this->fail('the late write has to hit the sealed receipt');
        } catch (\App\Api\ExternalAgent\AgentRunRefusal $e) {
            $this->assertSame('action_failed', $e->reason);
        }
        $this->assertSame([], $this->names());
    }

    public function test_the_core_database_is_lost_right_after_the_write(): void
    {
        $p = $this->proposed(['một']);
        $this->op->on['after_commit'] = function (): void {
            DB::connection('mysql')->beforeExecuting(static function (string $sql): void {
                static $left = 1;
                if ($left > 0 && str_starts_with(strtolower($sql), 'update') && str_contains($sql, 'external_agent_run_actions')) {
                    $left--;
                    throw new \PDOException('core connection lost');
                }
            });
        };
        $this->assertSame('done', $this->confirm($p)->json('status'), 'what was written is what is answered');
        $this->assertSame('executing', DB::connection('mysql')->table('external_agent_run_actions')->where('action_ref', $p['action_ref'])->value('status'));
        $this->assertSame('done', $this->act($p, '', [], null, 'GET')->json('status'));
        $this->assertSame('done', DB::connection('mysql')->table('external_agent_run_actions')->where('action_ref', $p['action_ref'])->value('status'), 'brought in line without writing again');
        $this->assertSame(1, $this->op->executed);
    }

    public function test_the_token_may_run_out_or_be_replaced_while_the_person_decides(): void
    {
        config(['external_agent.agent_runs.token_minutes' => 2]);
        $run = $this->newRun([self::A], ['level' => 1, 'client_run_id' => 'run_lifetime001']);
        $p = $this->propose(['một'], [], $run['token'], $run['run_ref'])->json();
        $this->travel(3)->minutes();
        $this->refusedWith('run_expired', 401, $this->act($p, '', [], $run['token'], 'GET', $run['run_ref']));
        $new = $this->newRun([self::A], ['level' => 1, 'client_run_id' => 'run_lifetime001']);
        $this->assertSame('proposed', $this->act($p, '', [], $new['token'], 'GET', $run['run_ref'])->json('status'), 'the card outlives the token');
        $this->op->on['before_commit'] = fn () => $this->newRun([self::A], ['level' => 1, 'client_run_id' => 'run_lifetime001']);
        $this->assertSame('done', $this->confirm($p, $run['run_ref'])->json('status'));
        $this->assertSame([1, ['một']], [$this->op->executed, $this->names()]);
        // Proposing switched off on the server meanwhile.
        $q = $this->propose(['hai'], [], $this->run['token'])->json();
        config(['external_agent.agent_runs.max_level' => 0]);
        $this->refusedWith('run_level', 403, $this->confirm($q));
    }

    public function test_the_same_proposal_sent_twice_is_one_and_other_content_is_refused(): void
    {
        $key = ['idempotency_key' => 'key-00000001'];
        $p = $this->propose(['một'], $key)->json();
        $this->assertSame($p['action_ref'], $this->propose(['một'], $key)->json('action_ref'));
        $this->refusedWith('action_conflict', 409, $this->propose(['hai'], $key));
        $this->confirm($p);
        $this->assertSame('done', $this->propose(['một'], $key)->json('status'), 'after an interruption the Agent hears what became of it');
        $this->refusedWith('action_empty', 409, $this->propose(['một']));
    }

    public function test_level_websites_and_shape_of_a_proposal(): void
    {
        $zero = $this->newRun([self::A], ['level' => 0]);
        $this->refusedWith('run_level', 403, $this->propose(['một'], [], $zero['token'], $zero['run_ref']));
        $this->refusedWith('run_scope', 403, $this->propose(['một'], ['input' => ['site_id' => self::C, 'names' => ['một']]]));
        foreach (['session-handoff', 'ideas-undo', 'settings-save', 'ideas'] as $action) {
            $this->refusedWith('run_action_not_allowed', 403, $this->propose(['một'], ['action' => $action]), $action);
        }
        $this->refusedWith('action_invalid', 422, $this->propose(['một'], ['idempotency_key' => 'x']));
        $this->refusedWith('action_invalid', 422, $this->propose(['một'], ['input' => 'x']));
        $this->op->effects = ['approves'];
        $this->refusedWith('run_action_not_allowed', 403, $this->propose(['một']));
        unset($this->app[ExternalAgentRunOperations::class]);
        $this->refusedWith('run_action_not_allowed', 403, $this->propose(['một']));
    }

    public function test_undo_is_its_own_confirmed_action_also_after_the_run_is_over(): void
    {
        $p = $this->proposed(['một', 'hai', 'ba']);
        $this->confirm($p);
        FakeRunOperation::things()->where('name', 'hai')->delete();
        $this->api('POST', "manager/runs/{$this->run['run_ref']}/close");
        $this->travel(5)->days();
        config(['external_agent.agent_runs.max_level' => 0]);
        $u = $this->act($p, 'undo')->json();
        $this->assertSame([true, 'proposed', ['một', 'ba']], [$u['undo'], $u['status'], $u['preview']['names']]);
        $this->assertEqualsCanonicalizing(['một', 'ba'], $this->names(), 'nothing is undone before the person says so');
        $this->assertSame('done', $this->confirm($u)->json('status'));
        $this->assertSame([], $this->names());
        $this->refusedWith('undo_unavailable', 409, $this->act($p, 'undo'));
        $this->refusedWith('undo_unavailable', 409, $this->act($u, 'undo'), 'an undo has no undo');
        $this->assertSame('done', $this->act($p, '', [], null, 'GET')->json('status'), 'the history stays');
        $this->assertSame($p['action_ref'], DB::connection('omi_seo_ai')->table('seo_external_agent_receipts')->where('action_ref', $u['action_ref'])->value('of_action_ref'));
    }

    public function test_old_runs_are_removed_and_unsettled_ones_never(): void
    {
        $plain = $this->newRun([self::A]);
        $p = $this->proposed(['một']);
        $this->confirm($p);
        $open = $this->newRun([self::A], ['level' => 1]);
        $lost = $this->propose(['hai'], [], $open['token'], $open['run_ref'])->json();
        ExternalAgentRunAction::query()->where('action_ref', $lost['action_ref'])->update(['status' => 'executing', 'confirmed_at' => now()]);
        $left = fn (): array => DB::connection('mysql')->table('external_agent_runs')->where('account_owner_id', $this->owner)->orderBy('id')->pluck('run_ref')->all();
        $this->travel(29)->days();
        $this->artisan('external-agent:prune-runs')->assertSuccessful();
        $this->assertContains($plain['run_ref'], $left());
        $this->travel(2)->days();
        $this->artisan('external-agent:prune-runs', ['--dry-run' => true])->assertSuccessful();
        $this->assertContains($plain['run_ref'], $left());
        $this->artisan('external-agent:prune-runs')->assertSuccessful();
        $this->assertSame([$this->run['run_ref'], $open['run_ref']], $left());
        $this->travel(13)->months();
        $this->artisan('external-agent:prune-runs')->assertSuccessful();
        $this->assertSame([$open['run_ref']], $left(), 'nobody knows yet what became of this one');
        $this->assertSame('written', DB::connection('omi_seo_ai')->table('seo_external_agent_receipts')->where('action_ref', $p['action_ref'])->value('state'), 'the receipt stays with the data');
    }

    /** @param list<string> $names @param array<string, mixed> $more */
    private function propose(array $names, array $more = [], ?string $token = null, ?string $ref = null): TestResponse
    {
        return $this->api('POST', 'manager/runs/'.($ref ?? $this->run['run_ref']).'/actions', $more + ['workflow' => 'planning', 'action' => 'ideas-add', 'idempotency_key' => 'lane-key-'.(++$this->asked), 'input' => ['site_id' => self::A, 'names' => $names]], $token ?? $this->run['token']);
    }

    /** @param list<string> $names @return array<string, mixed> */
    private function proposed(array $names): array
    {
        $res = $this->propose($names);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        return (array) $res->json();
    }

    /** @param array<string, mixed> $action */
    private function confirm(array $action, ?string $run = null): TestResponse
    {
        return $this->act($action, 'confirm', ['action_hash' => $action['action_hash']], null, 'POST', $run);
    }

    /** @param array<string, mixed> $action @param array<string, mixed> $body */
    private function act(array $action, string $what, array $body = [], ?string $token = null, string $method = 'POST', ?string $run = null): TestResponse
    {
        return $this->api($method, 'manager/runs/'.($run ?? $this->run['run_ref']).'/actions/'.$action['action_ref'].($what !== '' ? '/'.$what : ''), $body, $token);
    }

    /** @return list<string> */
    private function names(): array
    {
        return FakeRunOperation::things()->orderBy('id')->pluck('name')->all();
    }
}
