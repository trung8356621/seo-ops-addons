<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\DataTransfer\PromptExecutionRequest;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionTransport;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairBatchService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairModelException;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairModelGateway;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairRoutingOwnerResolver;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairRunner;
use ReflectionMethod;
use Tests\TestCase;

/**
 * BLR routing owner = owner of the stored routing context (site → sites.user_id), validated by the
 * canonical AiRoutingOwnerResolver, passed explicitly to prompt + executor. No auth, no fixed id.
 */
final class LanguageRepairRoutingOwnerTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private RecordingRepairGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('language-repair.detection_enabled', true);
        config()->set('language-repair.batch_threshold', 6);
        config()->set('language-repair.repair_enabled', true);
        $this->createSchema();
        $this->gateway = new RecordingRepairGateway();
        $this->app->instance(LanguageRepairModelGateway::class, $this->gateway);

        // Two AI routing owners (2 and 9), one site without owner, one site owned by a deleted user.
        $this->user(2);
        $this->user(9);
        $this->site(5, 2);
        $this->site(7, 9);
        $this->site(8, null);
        $this->site(11, 404);
    }

    protected function tearDown(): void
    {
        foreach (['seo_article_language_issues', 'seo_article_language_repair_batches', 'articles', 'wordpress_article_links'] as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_owner_comes_from_stored_site_context_for_two_different_owners(): void
    {
        $resolver = app(LanguageRepairRoutingOwnerResolver::class);

        self::assertSame(2, $resolver->resolve($this->group(5))['owner_id']);
        self::assertSame(9, $resolver->resolve($this->group(7))['owner_id']);
        self::assertSame('site:5', $resolver->resolve($this->group(5))['source']);
    }

    public function test_acting_user_never_changes_the_owner(): void
    {
        $this->actingAs(User::query()->findOrFail(9));

        self::assertSame(2, app(LanguageRepairRoutingOwnerResolver::class)->resolve($this->group(5))['owner_id']);
        self::assertSame('routing_owner_not_found', app(LanguageRepairRoutingOwnerResolver::class)->resolve($this->group(8))['reason']);
    }

    public function test_missing_or_invalid_owner_is_unresolved(): void
    {
        $resolver = app(LanguageRepairRoutingOwnerResolver::class);

        self::assertNull($resolver->resolve($this->group(8))['owner_id'], 'site without owner');
        self::assertSame('routing_owner_invalid', $resolver->resolve($this->group(11))['reason'], 'owner user does not exist');
        self::assertSame('routing_owner_not_found', $resolver->resolve($this->group(999))['reason'], 'site does not exist');
        self::assertSame('routing_owner_id_missing', $resolver->resolve(['routing_owner_type' => 'site', 'routing_owner_id' => null])['reason']);
        self::assertSame('routing_owner_type_unsupported', $resolver->resolve(['routing_owner_type' => 'team', 'routing_owner_id' => 5])['reason']);
    }

    public function test_batches_dispatch_with_their_own_owner_isolated(): void
    {
        $this->seedSite(5, 1000);
        $this->seedSite(7, 2000);

        app(LanguageRepairRunner::class)->run(null, 'vi', [], false, false, false);

        $owners = array_column($this->gateway->contexts, 'routing_owner_id', 'site_id');
        ksort($owners);
        self::assertSame([5 => 2, 7 => 9], $owners);
        foreach ($this->gateway->contexts as $context) {
            $siteOfIssues = SeoArticleLanguageIssue::query()->whereIn('id', $context['issue_ids'])->distinct()->pluck('site_id')->all();
            self::assertSame([$context['site_id']], $siteOfIssues, 'a batch never mixes routing owners');
        }
    }

    public function test_unresolved_owner_never_claims_or_dispatches(): void
    {
        $this->seedSite(8, 3000);

        $reports = app(LanguageRepairRunner::class)->run(8, 'vi', [], false, false);

        self::assertSame('routing_owner_unresolved', $reports[0]['status']);
        self::assertSame(0, $this->gateway->calls);
        self::assertSame(0, SeoArticleLanguageRepairBatch::query()->count());
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'pending')->where('attempt_count', 0)->count());
    }

    public function test_dispatch_guard_releases_issues_without_consuming_an_attempt(): void
    {
        $this->seedSite(11, 4000);
        $batches = app(LanguageRepairBatchService::class);
        $batch = $batches->claim($this->group(11));
        $result = $batches->dispatch($batch, $batches->prepare($batch), $this->gateway);

        self::assertSame('routing_owner_unresolved', $result['reason']);
        self::assertSame(0, $this->gateway->calls);
        self::assertSame('failed', $batch->fresh()->status);
        self::assertStringStartsWith('routing_owner_unresolved', (string) $batch->fresh()->failure_message);
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'pending')->whereNull('repair_batch_id')->where('attempt_count', 0)->count());
    }

    public function test_gateway_refuses_missing_owner_and_routes_explicit_owner_through_executor(): void
    {
        $gateway = new LanguageRepairModelGateway(app(InteractivePromptExecutor::class));
        try {
            $gateway->complete('prompt', ['batch_id' => 1, 'site_id' => 5, 'issue_ids' => [1]]);
            self::fail('missing owner must throw before any model call');
        } catch (LanguageRepairModelException $exception) {
            self::assertSame('routing_owner_missing', $exception->failureCode);
            self::assertNull($exception->promptResultId);
        }

        // The executor's own context builder: owner prompt + explicit context → owner, even with another acting user.
        $this->actingAs(User::query()->findOrFail(9));
        $prompt = new SeoPrompt();
        $prompt->user_id = 2;
        $context = (new ReflectionMethod($gateway, 'routingContext'))->invoke($gateway, 2, ['batch_id' => 1]);
        $executor = app(InteractivePromptExecutor::class);
        $built = (new ReflectionMethod($executor, 'buildContext'))->invoke(
            $executor,
            new PromptExecutionRequest(
                hookKey: 'article.language.repair',
                compiledPrompt: 'x',
                prompt: $prompt,
                routingPolicy: AiRoutingPolicy::FreeOnly,
                transport: AiExecutionTransport::Interactive,
                routingContext: $context,
            ),
            'article.language.repair',
            AiExecutionProfile::TextFast,
            AiRoutingPolicy::FreeOnly,
            AiRoutingPolicy::FreeOnly,
        );
        self::assertSame(2, $built->userId);
        self::assertFalse($built->allowLegacyFallback);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{target_language: string, routing_owner_type: string, routing_owner_id: int, security_scope: string} */
    private function group(int $siteId): array
    {
        return ['target_language' => 'vi', 'routing_owner_type' => 'site', 'routing_owner_id' => $siteId, 'security_scope' => 'default'];
    }

    private function seedSite(int $siteId, int $firstArticleId): void
    {
        for ($i = 0; $i < 6; $i++) {
            $id = $firstArticleId + $i;
            DB::connection(self::C)->table('articles')->insert([
                'id' => $id, 'site_id' => $siteId, 'user_id' => 2, 'title' => 'Bài '.$id, 'slug' => 'bai-'.$id,
                'language' => 'vi', 'body' => '<p>Mở đầu.</p><p>Màu 대비 nhẹ cho bài '.$id.'.</p>', 'status' => 'draft',
                'document_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            app(ArticleLanguageIssueScanService::class)->rescanPersistedBody(SeoArticle::query()->findOrFail($id));
        }
    }

    private function user(int $id): void
    {
        $data = ['id' => $id, 'created_at' => now(), 'updated_at' => now()];
        $columns = Schema::connection((new User())->getConnectionName())->getColumnListing((new User())->getTable());
        foreach (['name' => 'User '.$id, 'email' => 'u'.$id.'@example.test', 'password' => 'x'] as $column => $value) {
            if (in_array($column, $columns, true)) {
                $data[$column] = $value;
            }
        }
        DB::connection((new User())->getConnectionName())->table((new User())->getTable())->insert($data);
    }

    private function site(int $id, ?int $ownerId): void
    {
        DB::connection((new Site())->getConnectionName())->table((new Site())->getTable())->insert([
            'id' => $id, 'user_id' => $ownerId, 'domain' => 'site'.$id.'.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createSchema(): void
    {
        $core = Schema::connection((new User())->getConnectionName());
        if (! $core->hasTable((new User())->getTable())) {
            $core->create((new User())->getTable(), function (Blueprint $t): void {
                $t->id();
                $t->string('name')->nullable();
                $t->string('email')->nullable();
                $t->string('password')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        $siteSchema = Schema::connection((new Site())->getConnectionName());
        $siteSchema->dropIfExists((new Site())->getTable());
        $siteSchema->create((new Site())->getTable(), function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('domain')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $schema = Schema::connection(self::C);
        foreach (['seo_article_language_issues', 'seo_article_language_repair_batches', 'articles', 'wordpress_article_links'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
            $t->unsignedInteger('document_version')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_language_repair_batches', function (Blueprint $t): void {
            $t->id();
            $t->string('target_language', 16);
            $t->string('routing_owner_type', 32)->default('site');
            $t->unsignedBigInteger('routing_owner_id')->nullable();
            $t->string('security_scope', 64)->default('default');
            $t->string('status', 32)->default('pending');
            $t->unsignedInteger('issue_count')->default(0);
            $t->boolean('forced')->default(false);
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->text('failure_message')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_language_issues', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('target_language');
            $t->string('routing_owner_type')->default('site');
            $t->unsignedBigInteger('routing_owner_id')->nullable();
            $t->string('security_scope')->default('default');
            $t->string('block_type');
            $t->string('block_locator');
            $t->text('source_text');
            $t->json('detected_scripts');
            $t->json('foreign_tokens');
            $t->string('confidence')->default('high');
            $t->char('content_fingerprint', 64);
            $t->char('issue_fingerprint', 64)->unique();
            $t->uuid('last_scan_uuid');
            $t->unsignedBigInteger('generation_run_id')->nullable();
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->unsignedBigInteger('repair_batch_id')->nullable();
            $t->string('status')->default('pending');
            $t->text('repair_output')->nullable();
            $t->unsignedInteger('attempt_count')->default(0);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamp('last_detected_at');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });
    }
}

/** Records the owner context each batch dispatches with; answers with an invalid payload. */
final class RecordingRepairGateway extends LanguageRepairModelGateway
{
    public int $calls = 0;

    /** @var list<array<string, mixed>> */
    public array $contexts = [];

    public function __construct() {}

    public function complete(string $compiledPrompt, array $context): array
    {
        $this->calls++;
        $this->contexts[] = $context;

        return ['text' => '{"repairs":[]}', 'prompt_result_id' => null, 'execution' => []];
    }
}
