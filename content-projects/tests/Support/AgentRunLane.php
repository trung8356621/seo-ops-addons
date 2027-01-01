<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Support;

use App\Api\ExternalAgent\ExternalAgentConnectionManager;
use App\Models\ExternalAgentConnection;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Omnichannel\Addons\ContentProjects\ContentProjectsServiceProvider;
use Tests\Support\TestDatabaseGuard;

/** PostgreSQL lane for runs of the Desktop Agent: real routes, real keys, real addon bindings. Rolled back after each test. */
trait AgentRunLane
{
    protected int $owner = 0;

    protected ExternalAgentConnection $connection;

    protected string $key = '';

    private int $runSeq = 0;

    protected function lane(): void
    {
        $env = static fn (string $k, string $d = ''): string => (string) (getenv('PG_LANE_'.$k) ?: $d);
        $base = ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable'];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.omi_seo_ai', $base + ['database' => $env('SEO_DB')]);
        Config::set(['database.core_connection' => 'mysql', 'database.default' => 'mysql', 'seo-content-ai.planning_v2.enabled' => true]);
        DB::purge('mysql');
        DB::purge('omi_seo_ai');
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', 'omi_seo_ai']);
        DB::connection('mysql')->beginTransaction();
        DB::connection('omi_seo_ai')->beginTransaction();
        $this->runsOn();
    }

    protected function laneDown(): void
    {
        if ($this->app !== null) {
            foreach (['omi_seo_ai', 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
    }

    protected function runsOn(int $level = 0): void
    {
        Config::set(['external_agent.agent_runs.enabled' => true, 'external_agent.agent_runs.max_level' => $level, 'external_agent.agent_runs.require_run_token' => false]);
        $this->app->register(ContentProjectsServiceProvider::class, true);
    }

    protected function person(string $name, string $role = User::ROLE_OWNER, ?int $parent = null): int
    {
        return (int) User::query()->create(['name' => $name, 'email' => 'p17-'.strtolower(str_replace(' ', '', $name)).'@test.local', 'password' => 'x', 'role' => $role, 'status' => User::STATUS_NORMAL, 'parent_id' => $parent])->id;
    }

    /** @param array<int, string> $sites */
    protected function account(array $sites): void
    {
        $this->owner = $this->person('Lane Owner');
        $this->websites($sites, $this->owner);
        $made = app(ExternalAgentConnectionManager::class)->createDesktopManager('Desk', $this->owner);
        [$this->connection, $this->key] = [$made['connection'], $made['raw_key']];
    }

    /** @param array<int, string> $sites */
    protected function websites(array $sites, int $owner): void
    {
        foreach ($sites as $id => $domain) {
            DB::connection('mysql')->table('sites')->insert(['id' => $id, 'user_id' => $owner, 'domain' => $domain, 'status' => 'active', 'ssl' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** One HTTP call with a key or a run token. @param array<string, mixed> $input @param array<string, string> $headers */
    protected function api(string $method, string $path, array $input = [], ?string $token = null, array $headers = []): TestResponse
    {
        $url = '/api/v1/external-agent/'.$path;
        if ($method === 'GET' && $input !== []) {
            $url .= '?'.http_build_query($input);
        }

        return $this->json($method, $url, $method === 'GET' ? [] : $input, ['Authorization' => 'Bearer '.($token ?? $this->key)] + $headers);
    }

    /** @param list<int> $sites @param array<string, mixed> $more @return array<string, mixed> the answer, with its token */
    protected function newRun(array $sites, array $more = [], int $status = 200): array
    {
        $res = $this->api('POST', 'manager/runs', $more + ['client_run_id' => 'run_lane'.sprintf('%06d', ++$this->runSeq), 'site_ids' => $sites, 'constraints' => [], 'level' => 0]);
        $this->assertSame($status, $res->getStatusCode(), (string) $res->getContent());

        return (array) $res->json();
    }

    protected function refusedWith(string $code, int $status, TestResponse $res, string $case = ''): void
    {
        $this->assertSame([$status, $code], [$res->getStatusCode(), $res->json('error.code')], trim($case.' '.$res->getContent()));
    }

    /** Fingerprint of every table of both databases, without the bookkeeping of the door itself. @return array<string, string> */
    protected function digest(): array
    {
        $out = [];
        foreach (['mysql', 'omi_seo_ai'] as $c) {
            foreach (DB::connection($c)->select("select table_name as t from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE' order by 1") as $row) {
                if (! in_array($row->t, ['external_agent_runs', 'external_agent_connections', 'cache', 'cache_locks', 'sessions'], true)) {
                    $out[$c.'.'.$row->t] = (string) DB::connection($c)->selectOne("select count(*) || ':' || md5(coalesce(string_agg(x::text, '|' order by x::text), '')) as h from \"{$row->t}\" x")->h;
                }
            }
        }

        return $out;
    }
}
