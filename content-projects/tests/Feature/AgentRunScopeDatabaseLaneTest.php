<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\ExternalAgentRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\AgentRunPolicy;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\ManagerActionEffects;
use Omnichannel\Addons\ContentProjects\Tests\Support\AgentRunLane;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/AgentRunLane.php';

/** AG-02 P17A: websites, prohibitions and lifetime of an Agent run are kept by the server. Design section 11, tests 1-9 and 11. */
#[Group('pgsql')]
final class AgentRunScopeDatabaseLaneTest extends TestCase
{
    use AgentRunLane;

    private const A = 990201;

    private const B = 990202;

    private const C = 990203;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $this->lane();
        $this->account([self::A => 'p17-a.test', self::B => 'p17-b.test', self::C => 'p17-c.test']);
    }

    protected function tearDown(): void
    {
        $this->laneDown();
        parent::tearDown();
    }

    public function test_no_write_and_no_unlisted_read_passes_with_the_token_of_a_run(): void
    {
        $run = $this->newRun([self::A, self::B]);
        $this->travel(1)->minutes();
        $before = $this->digest();
        $writes = $reads = 0;
        foreach (ManagerActionEffects::declared() as $key) {
            [$workflow, $action] = explode('.', $key, 2);
            if (isset(AgentRunPolicy::READS[$key])) {
                continue;
            }
            foreach (['GET', 'POST'] as $method) {
                $this->refusedWith('run_action_not_allowed', 403, $this->api($method, "manager/workflows/{$workflow}/{$action}", ['site_id' => self::A], $run['token']), $method.' '.$key);
            }
            (new ManagerActionEffects)->effects($workflow, $action) === [] ? $reads++ : $writes++;
        }
        $this->assertGreaterThan(100, $writes);
        $this->assertGreaterThan(60, $reads);
        $this->assertSame($before, $this->digest(), 'not one row changed');
        // A listed read answers only to its own method, and an action nobody declared is not open either.
        $this->refusedWith('run_action_not_allowed', 403, $this->api('POST', 'manager/workflows/planning/ideas', ['site_id' => self::A], $run['token']));
        $this->refusedWith('run_action_not_allowed', 403, $this->api('GET', 'manager/workflows/planning/not-an-action', [], $run['token']));
        $this->assertCount(13, AgentRunPolicy::READS);
        foreach (array_keys(AgentRunPolicy::READS) as $key) {
            $this->assertSame([], (new ManagerActionEffects)->effects(...explode('.', $key, 2)), $key.' changes nothing');
        }
    }

    public function test_websites_outside_the_run_are_refused_wherever_they_stand(): void
    {
        $t = $this->newRun([self::A, self::B])['token'];
        $this->assertSame(200, $this->api('GET', 'manager/workflows/planning/ideas', ['site_id' => self::A], $t)->getStatusCode());
        $outside = [
            ['GET', 'planning/ideas', ['site_id' => self::C]], ['GET', 'planning/ideas', ['site_id' => 'site:'.self::C]],
            ['POST', 'planning/prepare-audit', ['site_ids' => [self::A, self::C]]], ['POST', 'planning/prepare-audit', ['sites' => [['site_id' => self::C]]]],
            ['POST', 'planning/prepare-impact', ['site_id' => self::A, 'layer' => 'master_strategy', 'change' => ['kind' => 'topic', 'to' => ['to_site_id' => self::C]]]],
            ['POST', 'planning/plan-simulate', ['site_ids' => [self::A], 'site_weights' => [self::A => 50, self::C => 50]]],
        ];
        foreach ($outside as [$method, $path, $input]) {
            $this->refusedWith('run_scope', 403, $this->api($method, 'manager/workflows/'.$path, $input, $t), json_encode($input));
        }
        $this->refusedWith('run_scope', 403, $this->api('GET', 'manager/workflows/planning/ideas', [], $t, ['X-Site-Id' => (string) self::C]));
        // Without a website the action answers for the websites of the run only.
        $this->idea(self::A, 'ý của A');
        $this->idea(self::C, 'ý của C');
        $all = $this->api('GET', 'manager/workflows/planning/ideas', [], $t);
        $this->assertSame([self::A], array_values(array_unique(array_column($all->json('items'), 'site_id'))), (string) $all->getContent());
        $this->assertContains(self::C, array_column($this->api('GET', 'manager/workflows/planning/ideas')->json('items'), 'site_id'), 'the key itself still sees it');
    }

    public function test_an_answer_with_another_website_in_it_is_held_back(): void
    {
        $policy = new AgentRunPolicy;
        $others = [self::C => 'p17-c.test'];
        foreach ([['items' => [['site_id' => self::C]]], ['a' => ['site_ids' => [self::A, self::C]]], ['settings' => ['site_weights' => [self::C => 40]]], ['x' => ['domain' => 'P17-C.test']], ['ref' => 'site:'.self::C]] as $body) {
            $this->assertSame([self::C], $policy->answer('planning', 'ideas', $body, [self::A, self::B], $others)['outside'], json_encode($body));
        }
        $this->assertSame([], $policy->answer('planning', 'ideas', ['items' => [['site_id' => self::A, 'title' => 'Viết như p17-c.test đã viết']]], [self::A], $others)['outside'], 'a name inside a sentence is content, not data of that website');

        // Through the door: a product answer that forgot its scope never leaves the server.
        $real = app(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class);
        $this->app->instance(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class, new class($real, self::C) implements \App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider
        {
            public function __construct(private readonly object $real, private readonly int $leak) {}

            public function workflows(): array
            {
                return $this->real->workflows();
            }

            public function handle(string $workflow, string $action, string $method, array $input, \App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor $actor): array
            {
                return ['status' => 200, 'body' => ['items' => [['site_id' => $this->leak, 'seed_text' => 'bí mật']]]];
            }
        });
        $res = $this->api('GET', 'manager/workflows/planning/ideas', [], $this->newRun([self::A])['token']);
        $this->refusedWith('run_scope', 403, $res);
        $this->assertStringNotContainsString('bí mật', (string) $res->getContent());
    }

    public function test_settings_of_the_account_show_only_what_the_writers_can_take(): void
    {
        DB::connection('omi_seo_ai')->table('seo_planning_settings')->insert(['owner_user_id' => $this->owner, 'projects_per_writer_month' => 1, 'new_percent' => 70, 'rewrite_percent' => 30, 'site_weights' => json_encode([self::A => 10, self::C => 90]), 'created_at' => now(), 'updated_at' => now()]);
        $t = $this->newRun([self::A])['token'];
        $res = $this->api('GET', 'manager/workflows/planning/settings', ['month' => '2027-01'], $t);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame(['capacity'], array_keys($res->json()));
        $this->assertSame([], array_diff(array_keys($res->json('capacity')), ['month', 'team_capacity', 'team_used', 'team_remaining', 'usage_available', 'usage_error', 'writers']));
        $this->assertStringNotContainsString((string) self::C, (string) $res->getContent());
        $this->assertStringContainsString((string) self::C, (string) $this->api('GET', 'manager/workflows/planning/settings', ['month' => '2027-01'])->getContent(), 'the key still reads the settings');
    }

    public function test_prohibitions_kept_by_the_server_survive_whatever_the_client_sends(): void
    {
        $id = 'run_keeps000001';
        $run = $this->newRun([self::A, self::B], ['client_run_id' => $id, 'constraints' => ['no_assign', 'simulate_only']]);
        foreach ([[], ['X-Agent-Constraints' => ''], ['X-Agent-Constraints' => 'no_assign']] as $headers) {
            $this->assertSame(200, $this->api('GET', 'manager/workflows/planning/ideas', [], $run['token'], $headers)->getStatusCode());
            $this->assertSame(['no_assign', 'simulate_only'], ExternalAgentRun::query()->where('run_ref', $run['run_ref'])->first()->constraintList());
        }
        $this->refusedWith('run_constraint_invalid', 422, $this->api('GET', 'manager/workflows/planning/ideas', [], $run['token'], ['X-Agent-Constraints' => 'no_everything']));
        // Asked again with fewer, more, and by the run itself: the list only grows.
        $again = $this->newRun([self::A, self::B], ['client_run_id' => $id, 'constraints' => []]);
        $this->assertSame([$run['run_ref'], false, ['no_assign', 'simulate_only']], [$again['run_ref'], $again['created'], $again['constraints']]);
        $more = $this->api('POST', "manager/runs/{$run['run_ref']}/constraints", ['constraints' => ['no_publish']], $again['token']);
        $this->assertSame(['no_assign', 'no_publish', 'simulate_only'], $more->json('constraints'));
        $this->refusedWith('run_constraint_invalid', 422, $this->api('POST', "manager/runs/{$run['run_ref']}/constraints", ['constraints' => ['allow_all']], $again['token']));
        $this->refusedWith('run_constraint_invalid', 422, $this->api('POST', 'manager/runs', ['client_run_id' => 'run_bad0000001', 'site_ids' => [self::A], 'constraints' => ['x']]));
    }

    public function test_a_following_run_is_never_wider_than_the_one_before(): void
    {
        $this->runsOn(2);
        $parent = $this->newRun([self::A, self::B], ['constraints' => ['no_assign'], 'level' => 1]);
        $from = ['parent_run_ref' => $parent['run_ref']];
        $child = $this->newRun([self::A], $from + ['constraints' => ['no_publish'], 'level' => 1]);
        $this->assertSame([['no_assign', 'no_publish'], [self::A], 1], [$child['constraints'], $child['site_ids'], $child['level']]);
        $this->assertSame('run_scope', $this->newRun([self::A, self::C], $from, 403)['error']['code']);
        $this->assertSame('run_scope', $this->newRun([self::B], ['parent_run_ref' => $child['run_ref']], 403)['error']['code'], 'the narrower child is now the limit');
        $this->assertSame('run_level', $this->newRun([self::A], $from + ['level' => 2], 403)['error']['code']);
        $this->assertSame(['no_assign', 'no_publish'], $this->newRun([self::A], ['parent_run_ref' => $child['run_ref']])['constraints']);
        // A prohibition added to the earlier run reaches the open runs after it.
        $this->api('POST', "manager/runs/{$parent['run_ref']}/constraints", ['constraints' => ['simulate_only']]);
        $this->assertContains('simulate_only', ExternalAgentRun::query()->where('run_ref', $child['run_ref'])->first()->constraintList());
    }

    public function test_a_new_token_never_widens_the_run_and_ends_the_old_one(): void
    {
        $this->runsOn(2);
        $id = 'run_token000001';
        $run = $this->newRun([self::A], ['client_run_id' => $id, 'level' => 1]);
        $this->assertSame('run_scope', $this->newRun([self::A, self::B], ['client_run_id' => $id], 403)['error']['code']);
        $this->assertSame('run_level', $this->newRun([self::A], ['client_run_id' => $id, 'level' => 2], 403)['error']['code']);
        $this->assertSame(200, $this->read($run['token']), 'a refused request leaves the token alone');
        $new = $this->newRun([self::A], ['client_run_id' => $id, 'level' => 1]);
        $this->assertNotSame($run['token'], $new['token']);
        $this->refusedWith('run_expired', 401, $this->api('GET', 'manager/workflows/planning/ideas', [], $run['token']));
        $this->assertSame(200, $this->read($new['token']));

        $this->travel(61)->minutes();
        $this->refusedWith('run_expired', 401, $this->api('GET', 'manager/workflows/planning/ideas', [], $new['token']));
        $late = $this->newRun([self::A], ['client_run_id' => $id]);
        $this->assertSame([$run['run_ref'], 0], [$late['run_ref'], $late['level']]);
        $this->assertSame(200, $this->read($late['token']));
        $this->assertSame('run_level', $this->newRun([self::A], ['client_run_id' => $id, 'level' => 1], 403)['error']['code'], 'once lowered it stays low');
    }

    public function test_a_closed_run_answers_nothing_and_a_cancelled_one_takes_its_followers_along(): void
    {
        $one = $this->newRun([self::A], ['client_run_id' => 'run_closed00001']);
        $this->assertSame('closed', $this->api('POST', "manager/runs/{$one['run_ref']}/close", [], $one['token'])->json('status'));
        $this->refusedWith('run_closed', 409, $this->api('GET', 'manager/workflows/planning/ideas', [], $one['token']));
        $this->assertSame('run_closed', $this->newRun([self::A], ['client_run_id' => 'run_closed00001'], 409)['error']['code'], 'no new token for it');

        $top = $this->newRun([self::A, self::B], ['constraints' => ['no_assign']]);
        $mid = $this->newRun([self::A], ['parent_run_ref' => $top['run_ref']]);
        $low = $this->newRun([self::A], ['parent_run_ref' => $mid['run_ref']]);
        $other = $this->newRun([self::A]);
        $this->assertSame('cancelled', $this->api('POST', "manager/runs/{$top['run_ref']}/cancel")->json('status'));
        foreach ([$top, $mid, $low] as $r) {
            $this->refusedWith('run_closed', 409, $this->api('GET', 'manager/workflows/planning/ideas', [], $r['token']));
        }
        $this->assertSame(200, $this->read($other['token']), 'another conversation goes on');
        $this->assertSame(['no_assign'], $this->newRun([self::A], ['parent_run_ref' => $low['run_ref']])['constraints'], 'a later order keeps the limits');
    }

    public function test_runs_of_another_key_or_person_do_not_exist_here(): void
    {
        $mine = $this->newRun([self::A]);
        $manager = app(\App\Api\ExternalAgent\ExternalAgentConnectionManager::class);
        $second = $manager->createDesktopManager('Desk 2', $this->owner)['raw_key'];
        $body = ['client_run_id' => 'run_other000001', 'site_ids' => [self::A], 'constraints' => [], 'parent_run_ref' => $mine['run_ref']];
        $this->refusedWith('run_parent', 403, $this->api('POST', 'manager/runs', $body, $second), 'parent of another key');
        $this->refusedWith('run_not_found', 404, $this->api('POST', "manager/runs/{$mine['run_ref']}/close", [], $second));
        $foreign = $this->newRun([self::A]);
        $this->refusedWith('run_action_not_allowed', 403, $this->api('POST', "manager/runs/{$foreign['run_ref']}/close", [], $mine['token']), 'token of one run on another');

        // The same key, now used by another Manager: the run belongs to the person who started it.
        $staff = $this->person('Lane Manager', User::ROLE_STAFF, $this->owner);
        app(\App\Core\Permissions\SeoRoleAssignment::class)->assign(User::query()->findOrFail($staff), User::SEO_ROLE_MANAGER);
        $this->connection->forceFill(['user_id' => $staff])->save();
        $this->assertSame(403, $this->api('GET', 'manager/workflows/planning/ideas', [], $mine['token'])->getStatusCode());
        $this->refusedWith('run_parent', 403, $this->api('POST', 'manager/runs', $body));
    }

    public function test_every_change_of_rights_stops_the_next_call(): void
    {
        $staff = $this->person('Lane Manager', User::ROLE_STAFF, $this->owner);
        $roles = app(\App\Core\Permissions\SeoRoleAssignment::class);
        $roles->assign(User::query()->findOrFail($staff), User::SEO_ROLE_MANAGER);
        $manager = app(\App\Api\ExternalAgent\ExternalAgentConnectionManager::class);
        $fresh = function () use ($manager, $staff): array {
            $made = $manager->createDesktopManager('Desk', $staff);
            $res = $this->api('POST', 'manager/runs', ['client_run_id' => 'run_rights00001', 'site_ids' => [self::A, self::B], 'constraints' => []], $made['raw_key']);
            $this->assertSame(200, $this->read($res->json('token')), (string) $res->getContent());

            return [$made['connection'], $res->json('token')];
        };
        [$c, $t] = $fresh();
        $manager->revokeKey($c);
        $this->refusedWith('external_agent_unauthorized', 401, $this->api('GET', 'manager/workflows/planning/ideas', [], $t), 'revoked');
        [$c, $t] = $fresh();
        $manager->setActive($c, false);
        $this->refusedWith('external_agent_disabled', 403, $this->api('GET', 'manager/workflows/planning/ideas', [], $t), 'disabled');
        [$c, $t] = $fresh();
        $c->forceFill(['excluded_site_ids' => [self::B]])->save();
        $this->refusedWith('run_scope', 403, $this->api('GET', 'manager/workflows/planning/ideas', ['site_id' => self::A], $t), 'a website left the key');
        [$c, $t] = $fresh();
        DB::connection('mysql')->table('sites')->where('id', self::B)->update(['user_id' => $this->person('Somebody Else')]);
        $this->refusedWith('run_scope', 403, $this->api('GET', 'manager/workflows/planning/ideas', ['site_id' => self::A], $t), 'a website left the account');
        DB::connection('mysql')->table('sites')->where('id', self::B)->update(['user_id' => $this->owner]);
        [$c, $t] = $fresh();
        $roles->assign(User::query()->findOrFail($staff), User::SEO_ROLE_CONTENT_MANAGER);
        $this->assertSame(403, $this->api('GET', 'manager/workflows/planning/ideas', [], $t)->getStatusCode(), 'no longer a Manager');
    }

    public function test_the_token_opens_no_other_door_and_registering_needs_the_key(): void
    {
        $run = $this->newRun([self::A]);
        foreach ([['POST', 'mcp'], ['GET', 'mcp'], ['GET', 'manager/session'], ['GET', 'manager/metrics'], ['GET', 'manager/operations'], ['GET', 'manager/members'], ['POST', 'manager/plans/validate'], ['POST', 'manager/runs']] as [$method, $path]) {
            $this->refusedWith('run_action_not_allowed', 403, $this->api($method, $path, ['site_id' => self::A], $run['token']), $path);
        }
        foreach (['ext_run_00000000_'.str_repeat('a', 40), 'ext_run_x', substr($run['token'], 0, -1).(str_ends_with($run['token'], 'A') ? 'B' : 'A')] as $bad) {
            $this->refusedWith('run_expired', 401, $this->api('GET', 'manager/workflows/planning/ideas', [], $bad));
        }
        $this->refusedWith('run_invalid', 422, $this->api('GET', 'manager/workflows/planning/ideas', [], $run['token'], ['X-Agent-Run' => 'run_somebodyelse']));
        foreach ([['site_ids' => []], ['site_ids' => 'all'], ['site_ids' => [self::A, 0]], ['client_run_id' => 'x'], ['level' => 9]] as $bad) {
            $this->assertSame('run_invalid', $this->newRun([self::A], [], 200) ? $this->api('POST', 'manager/runs', $bad + ['client_run_id' => 'run_bad0000002', 'site_ids' => [self::A], 'constraints' => []])->json('error.code') : null, json_encode($bad));
        }
        $this->assertSame('run_scope', $this->newRun([self::A, 999], [], 403)['error']['code'], 'one unknown website refuses the whole run');
        $this->assertSame('run_level', $this->newRun([self::A], ['level' => 1], 403)['error']['code'], 'the server allows level 0 only');
    }

    public function test_the_manager_key_does_not_act_for_a_run_the_server_knows(): void
    {
        $run = $this->newRun([self::A]);
        $this->refusedWith('run_token_required', 403, $this->api('GET', 'manager/workflows/planning/ideas', [], null, ['X-Agent-Run' => $run['client_run_id']]));
        $this->assertSame(200, $this->api('GET', 'manager/workflows/planning/ideas', [], null, ['X-Agent-Run' => 'run_oldDesktop1'])->getStatusCode(), 'an older Desktop');
        config(['external_agent.agent_runs.require_run_token' => true]);
        $this->refusedWith('run_token_required', 403, $this->api('GET', 'manager/workflows/planning/ideas', [], null, ['X-Agent-Run' => 'run_oldDesktop1']));
        $this->assertSame(200, $this->api('GET', 'manager/workflows/planning/ideas')->getStatusCode(), 'the screens of the Manager are untouched');
    }

    public function test_switched_off_the_server_behaves_as_before_and_says_so(): void
    {
        $run = $this->newRun([self::A]);
        $this->assertSame(['enabled' => true, 'max_level' => 0, 'token_minutes' => 60], $this->api('GET', 'manager/session')->json('agent_runs'));
        config(['external_agent.agent_runs.enabled' => false, 'external_agent.agent_runs.max_level' => 2, 'external_agent.agent_runs.require_run_token' => true]);
        $this->assertSame(['enabled' => false, 'max_level' => 0, 'token_minutes' => 60], $this->api('GET', 'manager/session')->json('agent_runs'));
        $this->refusedWith('agent_runs_unavailable', 404, $this->api('POST', 'manager/runs', ['client_run_id' => 'run_off00000001', 'site_ids' => [self::A]]));
        $this->refusedWith('agent_runs_unavailable', 404, $this->api('GET', 'manager/workflows/planning/ideas', [], $run['token']));
        $this->assertSame(200, $this->api('GET', 'manager/workflows/planning/ideas', [], null, ['X-Agent-Run' => $run['client_run_id']])->getStatusCode());
    }

    public function test_the_raw_token_is_kept_nowhere(): void
    {
        $lines = [];
        \Illuminate\Support\Facades\Log::listen(static function ($m) use (&$lines): void {
            $lines[] = $m->message.json_encode($m->context);
        });
        $run = $this->newRun([self::A]);
        $this->api('GET', 'manager/workflows/planning/ideas', ['site_id' => self::C], $run['token']);
        $this->api('POST', 'manager/workflows/planning/session-handoff', [], $run['token']);
        $secret = substr($run['token'], 17);
        $this->assertGreaterThanOrEqual(40, strlen($secret));
        $this->assertStringNotContainsString($secret, implode("\n", $lines));
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::connection('mysql')->table('external_agent_runs')->get()));
        $this->assertStringNotContainsString('token', (string) ExternalAgentRun::query()->where('run_ref', $run['run_ref'])->first()->toJson());
        $this->assertNotEmpty($lines, 'the registration was written down');
    }

    private function read(string $token): int
    {
        return $this->api('GET', 'manager/workflows/planning/ideas', ['site_id' => self::A], $token)->getStatusCode();
    }

    private function idea(int $site, string $text): void
    {
        $res = $this->api('POST', 'manager/workflows/planning/ideas-add', ['site_id' => $site, 'ideas' => [['seed_text' => $text]]]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }
}
