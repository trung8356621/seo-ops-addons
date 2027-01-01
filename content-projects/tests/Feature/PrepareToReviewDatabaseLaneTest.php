<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Core\Permissions\SeoRoleAssignment;
use App\Models\User;
use App\Models\WpOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use Omnichannel\Addons\ContentProjects\Tests\Support\AgentRunLane;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/AgentRunLane.php';

/**
 * One piece of work through the real doors, from the approved Prepare to the approved article: the Agent reads the strategy
 * and proposes an Idea, the person confirms it, the Idea goes into a plan, is approved and assigned, and its article is
 * written and reviewed. Nothing leaves for WordPress.
 */
#[Group('pgsql')]
final class PrepareToReviewDatabaseLaneTest extends TestCase
{
    use AgentRunLane;

    private const A = 990321;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $this->lane();
        (new \App\Addons\SeoContentAi\SeoContentAiServiceProvider($this->app))->register();
        $this->runsOn(1);
        $this->account([self::A => 'chain-a.test']);
        Http::fake(['*' => Http::response([], 500)]);
        $this->app->instance(PrepareLayerReader::class, (new PrepareLayerReader)->withSource(static fn (string $layer, int $site): ?array => match ($layer) {
            'website_direction' => ['version' => 2, 'direction' => 'Chuyên túi vải cho doanh nghiệp', 'period_priorities' => [], 'confirmed_at' => '2026-12-23 08:00:00'],
            'master_strategy' => ['version' => 4, 'approved_at' => '2026-12-24 08:00:00', 'body' => ['directions' => [['id' => 'canvas', 'name' => 'Túi canvas', 'status' => 'active']]]],
            default => null,
        }));
        $gate = new PlanningPrepareGate;
        $gate->setStatusProvider(static fn (int $siteId): array => [
            'state' => 'applied', 'unlocked' => true, 'gate' => true, 'unlocked_at' => '2026-12-15 09:00:00', 'verified_at' => '2026-12-15 09:00:00', 'run_ref' => 'fr_1', 'legacy_execution' => false, 'requires_reinit' => false,
            'methodology_version' => 'm2', 'current_methodology' => 'm2', 'reasons' => [], 'strategy' => ['active_version' => 4, 'draft_version' => null, 'draft_legacy' => false, 'active_legacy' => false],
            'industry_init' => ['state' => 'confirmed', 'step0_ready' => true, 'website_direction_confirmed' => true, 'cluster_direction_ready' => true, 'cluster_direction_total_sites' => 1, 'cluster_direction_confirmed_count' => 1,
                'direction_confirmed_at' => '2026-12-10 10:00:00', 'industry_context_key' => 'balo', 'core_revision_id' => 5, 'confirmed_at' => '2026-12-01 10:00:00', 'reasons' => []],
            'strategy_init' => ['state' => 'confirmed', 'confirmed_version' => 4, 'confirmed_at' => '2026-12-12 10:00:00', 'audit_strategy_version' => 4],
        ]);
        $this->app->instance(PlanningPrepareGate::class, $gate);
        $writer = $this->person('Chain Writer', User::ROLE_STAFF, $this->owner);
        app(SeoRoleAssignment::class)->assign(User::query()->findOrFail($writer), User::SEO_ROLE_CONTENT_MANAGER);
        app(ContentProjectWriterCapacitySettingsService::class)->setUserOverride($writer, 10);
    }

    protected function tearDown(): void
    {
        $this->laneDown();
        parent::tearDown();
    }

    public function test_an_idea_of_the_agent_becomes_an_approved_article(): void
    {
        $seo = DB::connection('omi_seo_ai');

        // Prepare → Kho Idea, by the Agent and the person.
        $run = $this->newRun([self::A], ['level' => 1]);
        $basis = $this->read('GET', 'idea-basis', ['site_id' => self::A], $run['token']);
        $topic = 'ms:'.self::A.':4:dir:canvas';
        $this->assertContains($topic, $basis['cite']);
        $actions = 'manager/runs/'.$run['run_ref'].'/actions';
        $p = $this->api('POST', $actions, ['workflow' => 'planning', 'action' => 'ideas-add', 'idempotency_key' => 'chain-0001', 'input' => ['site_id' => self::A, 'basis_ref' => $basis['basis_ref'],
            'ideas' => [['name' => 'Túi canvas in logo', 'reason' => 'Doanh nghiệp đặt quà.', 'sources' => [$topic]]]]], $run['token'])->json();
        $done = $this->api('POST', $actions.'/'.$p['action_ref'].'/confirm', ['action_hash' => $p['action_hash']])->json();
        $this->assertSame('done', $done['status'] ?? null, (string) json_encode($done));
        $idea = collect($this->read('GET', 'ideas', ['site_id' => self::A])['items'])->firstWhere('cluster_ref', $done['result']['written'][0]['ref']);
        $this->assertSame('Túi canvas in logo', $idea['seed_text'] ?? null);

        // Kho Idea → Planning → task.
        $plan = $this->read('POST', 'plan-create', ['standalone' => true, 'site_ids' => [self::A], 'title' => 'Lô kiểm thử', 'plan_group' => 'new', 'count' => 1]);
        $made = $this->read('POST', 'ideas-propose', ['plan_ref' => $plan['plan_ref'], 'target_site_id' => self::A, 'ideas' => [$idea]]);
        $item = $seo->table('seo_content_plan_items')->where('site_id', self::A)->sole();
        $this->assertSame(['candidate', $idea['cluster_ref']], [$item->state, json_decode((string) $item->evidence, true)['idea_cluster_ref']], (string) json_encode($made));
        $undo = $this->api('POST', $actions.'/'.$p['action_ref'].'/undo');
        $this->assertSame(0, $undo->json('preview.count') ?? 0, 'an Idea a plan uses is not taken back: '.$undo->getContent());
        $this->read('POST', 'plan-approve-item', ['plan_ref' => $plan['plan_ref'], 'item_ref' => $item->object_type.':'.$item->object_id]);
        $this->assertSame(0, $seo->table('seo_project_tasks')->where('site_id', self::A)->count(), 'an approval assigns nothing');
        $given = $this->read('POST', 'standalone-deploy', ['plan_ref' => $plan['plan_ref']]);
        $this->assertSame(1, $given['assigned'], (string) json_encode($given));
        $task = $seo->table('seo_project_tasks')->where('site_id', self::A)->sole();
        $this->assertSame('create', $task->type);

        // Task → article → review.
        $queue = $this->call_('GET', 'generation', 'queue', ['site_id' => self::A]);
        $this->assertSame([(int) $task->id], array_column($queue['items'], 'task_id') ?: array_column($queue['items'], 'id'));
        $core = DB::connection('mysql');
        $prompt = (int) ($core->table('prompts')->min('id') ?? $core->table('prompts')->insertGetId(['user_id' => $this->owner, 'title' => 'Lane', 'created_at' => now(), 'updated_at' => now()]));
        WpOption::set(SeoCreateArticleSettingsService::OPTION_KEY, [SeoCreateArticleSettingsService::KEY_PROMPT_HOOK_BINDINGS => ['article.content.generate' => $prompt]]);
        $send = ['site_id' => self::A, 'task_id' => (int) $task->id, 'request_id' => 'chain-write-0001', 'outline' => '## Chọn vải', 'vocabulary' => 'vải bố', 'source_prompt' => 'Viết bài về túi canvas.',
            'article_body' => "## Chọn vải\n\n".trim(str_repeat('Vải bố dày và bền nên hợp làm túi canvas in logo cho doanh nghiệp. ', 160)),
            'provider' => 'claude', 'model' => 'claude-opus', 'prompt_sha256' => str_repeat('a', 64)];
        $this->assertSame('saved', $this->call_('POST', 'generation', 'submit', $send)['status']);
        $article = SeoArticle::query()->findOrFail($seo->table('seo_project_tasks')->where('id', $task->id)->value('article_id'));
        $this->assertSame('none', app(ArticleReleaseState::class)->of($article)['approval']);
        app(ArticleReviewService::class)->performAction($article->fresh(), User::query()->findOrFail($this->owner), ArticleReviewActionType::Approve);
        $state = app(ArticleReleaseState::class)->of($article->fresh());
        $this->assertSame(['valid', true], [$state['approval'], $state['evidence']['complete']]);

        // The receipt and the store still tell where the work came from; nothing was sent.
        $this->assertSame([$topic], array_column($done['result']['written'][0]['sources'], 'ref'));
        $this->assertSame(1, $seo->table('seo_external_agent_receipts')->where('site_id', self::A)->count());
        Http::assertNothingSent();
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function read(string $method, string $action, array $input, ?string $token = null): array
    {
        return $this->call_($method, 'planning', $action, $input, $token);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function call_(string $method, string $workflow, string $action, array $input, ?string $token = null): array
    {
        $res = $this->api($method, 'manager/workflows/'.$workflow.'/'.$action, $input, $token);
        $this->assertSame(200, $res->getStatusCode(), $workflow.'.'.$action.' '.mb_substr((string) $res->getContent(), 0, 600));

        return (array) $res->json();
    }
}
