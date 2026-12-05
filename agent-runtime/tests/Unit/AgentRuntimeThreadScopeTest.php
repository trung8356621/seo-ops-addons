<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AgentRuntime\Decision\RetrievalDecisionParser;
use Omnichannel\Addons\AgentRuntime\Http\AgentRuntimeController;
use Omnichannel\Addons\AgentRuntime\Model\AgentModelInputBuilder;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentThreadRepository;
use Omnichannel\Addons\AgentRuntime\Persistence\AgentTurnPersistence;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentMessage;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentRun;
use Omnichannel\Addons\AgentRuntime\Persistence\Models\AgentThread;
use Omnichannel\Addons\AgentRuntime\Projects\SiteDirectory;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponseParser;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalPlanner;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessCredential;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessUrlPolicy;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentTurnCoordinator;
use Tests\TestCase;

// Reuse the accepted Agent Core fakes (decision/answer gateways, SEO Access transport, prompt resolver).
require_once __DIR__.'/InternalAgentStructuredRagAdapterTest.php';

/**
 * CORE-F1: the web turn endpoint must keep an existing thread inside the scope it was created for.
 * Ownership, site access and thread scope are all checked server-side; the client cannot move a thread.
 * No real model, no network.
 */
final class AgentRuntimeThreadScopeTest extends TestCase
{
    use DatabaseTransactions;

    private const NO_RETRIEVAL_DECISION = '{"is_in_scope":true,"intent":"answer","primary_module":null,"modules":[],"parameters":{},"requires_parameter_extraction":false,"requires_user_confirmation":false,"response_template":"text"}';

    private AdapterTestDecisionGateway $decisions;

    private AdapterTestAnswerGateway $answers;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('agent-runtime.local_tool_router.enabled', false);
        if (! Schema::hasTable('agent_apps')) {
            $this->artisan('migrate', ['--path' => realpath(dirname(__DIR__, 2).'/database/migrations'), '--realpath' => true]);
        }
    }

    public function test_follow_up_with_another_site_scope_is_rejected_before_anything_runs(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5, 6]);
        self::assertSame(200, $first['status']);
        $ulid = $first['data']['thread_ulid'];
        [$messages, $runs] = $this->counts($ulid);

        $moved = $this->turn(['scope' => $this->site(6), 'thread_ulid' => $ulid, 'message' => 'Còn site này thì sao?'], [5, 6]);

        self::assertSame(422, $moved['status']);
        self::assertSame('thread_scope_mismatch', $moved['json']['error_code'] ?? null);
        self::assertSame([$messages, $runs], $this->counts($ulid), 'No message or run is stored for a rejected turn.');
        self::assertSame(0, $this->decisions->calls + $this->answers->calls, 'No model call for a rejected turn.');
        self::assertSame('site:5', AgentThread::where('ulid', $ulid)->value('scope_ref'), 'Thread scope is never rewritten by the client.');
        self::assertStringNotContainsString('site:5', $moved['raw'], 'The error does not echo the other scope.');
    }

    public function test_thread_turn_route_applies_the_same_check(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5, 6]);
        $ulid = $first['data']['thread_ulid'];

        $moved = $this->turn(['scope' => $this->site(6), 'message' => 'Còn site này thì sao?'], [5, 6], threadRoute: $ulid);

        self::assertSame(422, $moved['status']);
        self::assertSame('thread_scope_mismatch', $moved['json']['error_code'] ?? null);
    }

    public function test_site_thread_cannot_be_continued_as_global_scope(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5]);

        $moved = $this->turn(['scope' => ['type' => 'global'], 'thread_ulid' => $first['data']['thread_ulid'], 'message' => 'Tất cả site?'], [5]);

        self::assertSame(422, $moved['status']);
        self::assertSame('thread_scope_mismatch', $moved['json']['error_code'] ?? null);
    }

    public function test_thread_of_a_site_the_user_can_no_longer_access_is_refused(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5]);

        $revoked = $this->turn(['scope' => $this->site(5), 'thread_ulid' => $first['data']['thread_ulid'], 'message' => 'Tiếp tục'], [6]);

        self::assertSame(403, $revoked['status']);
        self::assertSame(0, $this->decisions->calls + $this->answers->calls);
    }

    public function test_thread_of_another_user_is_not_found(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5]);

        $foreign = $this->turn(['scope' => $this->site(5), 'thread_ulid' => $first['data']['thread_ulid'], 'message' => 'Tiếp tục'], [5], userId: 2);

        self::assertSame(404, $foreign['status']);
        self::assertSame(0, $this->decisions->calls + $this->answers->calls);
    }

    public function test_follow_up_in_the_same_scope_still_works(): void
    {
        $first = $this->turn(['scope' => $this->site(5), 'message' => 'Có bao nhiêu bài viết?'], [5]);

        $second = $this->turn(['scope' => $this->site(5), 'thread_ulid' => $first['data']['thread_ulid'], 'message' => 'Tiếp tục'], [5]);

        self::assertSame(200, $second['status']);
        self::assertSame($first['data']['thread_ulid'], $second['data']['thread_ulid']);
    }

    // ---------------------------------------------------------------------

    private function coordinator(): AgentTurnCoordinator
    {
        $this->decisions = new AdapterTestDecisionGateway(self::NO_RETRIEVAL_DECISION);
        $this->answers = new AdapterTestAnswerGateway();

        return new AgentTurnCoordinator(
            new AgentModelInputBuilder(promptBindings: new AdapterTestPromptResolver()),
            $this->decisions,
            new RetrievalDecisionParser(),
            new RetrievalExecutor(new RetrievalPlanner(), new SeoAccessExecutor(
                new AdapterTestTransport(),
                new class implements SeoAccessCredential {
                    public function bearer(): ?string
                    {
                        return 'svc_test_secret';
                    }
                },
                new SeoAccessUrlPolicy(),
                'https://seo-ops.test',
            )),
            $this->answers,
            new AgentResponseParser(),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $visibleSites
     * @return array{status: int, data: array<string, mixed>, json: array<string, mixed>, raw: string}
     */
    private function turn(array $payload, array $visibleSites, int $userId = 1, ?string $threadRoute = null): array
    {
        $coordinator = $this->coordinator();
        $request = Request::create('/agent-runtime/turns', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($payload + ['tier' => 'free'], JSON_THROW_ON_ERROR));
        $user = new class($userId) {
            public function __construct(public int $id) {}
        };
        $request->setUserResolver(static fn () => $user);
        $sites = new class($visibleSites) implements SiteDirectory {
            /** @param list<int> $ids */
            public function __construct(private readonly array $ids) {}

            public function listActiveSites(?int $userId = null): array
            {
                return array_map(static fn (int $id): array => ['id' => $id, 'domain' => "site-{$id}.test"], $this->ids);
            }

            public function isSiteVisible(int $siteId, ?int $userId = null): bool
            {
                return in_array($siteId, $this->ids, true);
            }
        };

        $controller = new AgentRuntimeController();
        $response = $threadRoute !== null
            ? $controller->threadTurn($request, $threadRoute, $coordinator, $sites, app(AgentThreadRepository::class), app(AgentTurnPersistence::class))
            : $controller->turn($request, $coordinator, $sites, app(AgentThreadRepository::class), app(AgentTurnPersistence::class));
        $raw = (string) $response->getContent();
        $json = (array) (json_decode($raw, true) ?? []);

        return ['status' => $response->getStatusCode(), 'data' => (array) ($json['data'] ?? []), 'json' => $json, 'raw' => $raw];
    }

    /** @return array{0: int, 1: int} */
    private function counts(string $ulid): array
    {
        $threadId = (int) AgentThread::where('ulid', $ulid)->value('id');

        return [AgentMessage::where('thread_id', $threadId)->count(), AgentRun::where('thread_id', $threadId)->count()];
    }

    /** @return array<string, mixed> */
    private function site(int $id): array
    {
        return ['type' => 'site', 'siteId' => $id];
    }
}
