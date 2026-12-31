<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\ExternalAgentContext;
use App\Models\ExternalAgentConnection;
use App\Models\User;
use App\Models\WpOption;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\PromptResultRoutingAttempt;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Http\Controllers\ArticleEditorSessionController;
use Omnichannel\Addons\Content\Http\Requests\ArticleEditorActionRequest;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleEditorSession;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Models\SeoArticleReleaseEvent;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Omnichannel\Addons\Content\Models\SeoArticleRevision;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionService;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Content\Exceptions\ArticleReviewException;
use Omnichannel\Addons\Content\Services\Releases\ArticleLearningTrail;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectAiWorkspaceDestroyer;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\EditorRevisionWorkspaceCleaner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\PromptWorkspaceCleaner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceCleanupRegistry;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectWorkflowRunService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** Releases of an article from writing to WordPress and through archiving, on real engines. Nothing is sent anywhere. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class ArticleReleaseDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const BODY = '<p>Mở bài.</p><h2>Chọn vải</h2><p>Vải bố dày.</p><h2>Kết luận</h2><p>Tóm lại.</p>';

    private const ORIGIN = ['provider' => 'claude', 'model' => 'claude-opus', 'prompt_sha256' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
        Storage::fake('public');
        Http::fake(['*' => Http::response([], 500)]);
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: SeoProjectTask, 2: SeoArticle, 3: User} */
    private function article(string $body = self::BODY): array
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => uniqid('lane-').'.test', 'created_at' => now(), 'updated_at' => now()]);
        $project = SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site, 'type' => 'create', 'post_type' => 'post', 'status' => 'pending', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'source_content' => 'túi canvas', 'target_date' => now()->format('Y-m-d')]);
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, 'post');
        $task->update(['article_id' => $article->id, 'status' => 'completed']);
        $article->update(['body' => $body, 'title' => 'Túi canvas in logo', 'slug' => 'tui-canvas']);

        return [$site, $task->fresh(), $article->fresh(), User::query()->findOrFail($user)];
    }

    private function recorder(): ArticleReleaseRecorder
    {
        return app(ArticleReleaseRecorder::class);
    }

    /** @return array<string, mixed> */
    private function state(SeoArticle $article): array
    {
        return (array) app(ArticleReleaseState::class)->of($article);
    }

    /** @return list<string> */
    private function kinds(SeoArticle $article): array
    {
        return SeoArticleRelease::query()->where('article_id', $article->id)->orderBy('number')->pluck('kind')->all();
    }

    private function approve(SeoArticle $article, User $user): SeoArticleReview
    {
        return app(ArticleReviewService::class)->performAction($article->fresh(), $user, ArticleReviewActionType::Approve);
    }

    private function prompt(User $user): int
    {
        $db = DB::connection('mysql');

        return (int) ($db->table('prompts')->min('id') ?? $db->table('prompts')->insertGetId(['user_id' => $user->id, 'title' => 'Lane', 'created_at' => now(), 'updated_at' => now()]));
    }

    /** What the sync does once WordPress has answered. */
    private function sync(SeoArticle $article, string $sent): array
    {
        return app(WordPressArticleSyncService::class)->completeEditorSyncResponse($article->fresh(), ['post_content' => $sent, 'request_payload' => []], ['slug' => 'tui-canvas', 'post_type' => 'post', 'message' => 'ok']);
    }

    public function test_the_whole_way_of_an_article_leaves_every_milestone_with_its_maker(): void
    {
        [, $task, $article, $user] = $this->article();
        $r = $this->recorder();
        $first = $r->record($article, SeoArticleRelease::AI_WRITE, null, ['channel' => 'native', 'request_id' => 'req-00001'] + self::ORIGIN, ['article_body' => '# Bản gốc']);
        $this->assertNotNull($first);
        $this->assertSame([1, 'ai', $task->id, null], [$first->number, $first->actor_type, $first->task_id, $first->gaps]);
        $this->assertStringContainsString('# Bản gốc', $first->raw_output);
        $this->assertSame($first->id, $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN)->id, 'the same content again is no new milestone');

        $this->assertSame('none', $this->state($article)['approval']);
        $article->update(['body' => str_replace('Vải bố dày.', 'Vải bố dày và bền.', self::BODY)]);
        $this->assertSame(['content_not_recorded'], $this->state($article)['evidence']['reasons'], 'a change nobody recorded is seen by comparing');
        $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id, ['channel' => 'web_editor']);
        $review = $this->approve($article, $user);
        $s = $this->state($article);
        $this->assertSame(['valid', true, $review->release_id], [$s['approval'], $s['evidence']['complete'], $s['approved_release_id']]);
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::STAFF_EDIT], $this->kinds($article));

        $done = $this->sync($article, '<p>Bản WordPress nhận, đã thay shortcode.</p>');
        $this->assertTrue($done['success'], $done['message']);
        $this->assertSame('', (string) $article->fresh()->body, 'WordPress holds the text now');
        $this->assertSame('valid', $this->state($article)['approval'], 'a sync does not end an approval');
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::STAFF_EDIT], $this->kinds($article));
        $this->assertSame($review->release_id, SeoArticleReleaseEvent::query()->where('article_id', $article->id)->where('type', 'synced')->sole()->release_id);

        // Live on WordPress and edited again: revisions skip such an article, releases do not.
        $article->fresh()->update(['title' => 'Túi canvas in logo 2027']);
        $this->assertSame('expired', $this->state($article)['approval']);
        $article->fresh()->update(['title' => 'Túi canvas in logo', 'body' => '<p>Sửa sau khi đăng.</p>']);
        $this->assertSame(3, $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id)->number);
        $this->assertSame('expired', $this->state($article)['approval']);
        $this->assertNoAutomation();
    }

    /** Directive 30/12: brief, AI text, staff versions, every decision and the difference, over more than one rewrite. */
    public function test_two_rounds_of_a_rewrite_can_be_read_back_with_every_decision(): void
    {
        [, $task, $article, $user] = $this->article();
        $task->update(['type' => 'rewrite', 'keyword' => 'túi canvas', 'secondary_description' => 'So sánh vải bố và canvas', 'rewrite_notes' => 'Vị trí 14, CTR thấp', 'planning_month' => '2027-01-01']);
        $r = $this->recorder();
        $trail = app(ArticleLearningTrail::class);
        $service = app(ArticleReviewService::class);
        $this->assertSame([], $trail->of((int) $article->id), 'nothing is made up for an old article');

        $old = $r->ensureCurrent($article, 'content_project_run');
        $article->update(['body' => '<h2>Chọn vải</h2><p>Bản AI một.</p><p>Giữ nguyên.</p>']);
        $ai = $r->record($article, SeoArticleRelease::AI_WRITE, null, ['channel' => 'native', 'task_id' => $task->id] + self::ORIGIN, ['article_body' => 'thô', 'prompt' => 'Đề bài']);
        $ask = fn (?string $note) => $service->performAction($article->fresh(), $user, ArticleReviewActionType::RequestChanges, $note);
        try {
            $ask(' ');
            $this->fail('A request without words teaches nothing');
        } catch (ArticleReviewException) {
        }
        $sent = $ask('Mở bài chung chung, thêm số liệu.');
        $this->assertSame([$ai->id, 'draft'], [$sent->release_id, $article->fresh()->review_status]);
        $this->assertNotSame('request_changes', $service->availableActions($article->fresh(), $user)[0]['type'], 'quick approve still takes the first action');

        $article->fresh()->update(['title' => 'Túi canvas in logo giá xưởng', 'body' => '<h2>Chọn vải</h2><p>Canvas 12oz chịu 15 kg.</p><p>Giữ nguyên.</p>']);
        $edit = $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id, ['channel' => 'web_editor']);
        $this->assertSame($edit->id, $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id)->id, 'saving again keeps one version');
        $service->performAction($article->fresh(), $user, ArticleReviewActionType::Approve, 'Đạt, số liệu rõ.');
        // An approved article sent back is no longer approved.
        $ask('Thiếu ảnh thật.');
        $this->assertSame(['draft', null, 'none'], [$article->fresh()->review_status, $article->fresh()->reviewed_at, $this->state($article)['approval']]);
        $this->approve($article, $user);
        $service->performAction($article->fresh(), $user, ArticleReviewActionType::Archive);
        $service->performAction($article->fresh(), $user, ArticleReviewActionType::Reopen, 'Viết lại lần hai');

        $task->update(['keyword' => 'túi canvas giá xưởng']);
        $article->fresh()->update(['body' => '<p>Bản AI hai.</p>']);
        $second = $r->record($article, SeoArticleRelease::AI_WRITE, null, ['task_id' => $task->id] + self::ORIGIN);

        [$one, $two] = $trail->of((int) $article->id);
        $this->assertSame([$old->id, $ai->id, $edit->id, true, []], [$one['replaced_release_id'], $one['ai']['release_id'], $one['approved_release_id'], $one['ai']['prompt_kept'], $one['missing']]);
        $this->assertSame(['rewrite', 'túi canvas', 'So sánh vải bố và canvas', 'Vị trí 14, CTR thấp', '2027-01'], [$one['brief']['work'], $one['brief']['keyword'], $one['brief']['brief'], $one['brief']['rewrite_reason'], $one['brief']['month']], 'the words of that time, though the task changed since');
        $this->assertSame([['Bản AI một.'], ['Canvas 12oz chịu 15 kg.'], 2, ['title']], [$one['changes']['removed'], $one['changes']['added'], $one['changes']['blocks_kept'], $one['changes']['fields']]);
        $this->assertSame(['request_changes', 'approve', 'request_changes', 'approve', 'archive', 'reopen'], array_column($one['decisions'], 'action'));
        $this->assertSame(['Mở bài chung chung, thêm số liệu.', 'Đạt, số liệu rõ.'], array_slice(array_column($one['decisions'], 'note'), 0, 2));
        $this->assertSame([(int) $user->id], array_values(array_unique(array_column($one['decisions'], 'actor_id'))));
        $this->assertSame([$second->id, 'túi canvas giá xưởng', [], true], [$two['ai']['release_id'], $two['brief']['keyword'], $two['decisions'], $two['changes']['same']]);
        $this->assertNoAutomation();
    }

    public function test_an_approval_ends_with_any_change_and_does_not_come_back(): void
    {
        [, , $article, $user] = $this->article();
        $r = $this->recorder();
        $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        foreach ([
            'body' => fn () => $article->fresh()->update(['body' => self::BODY.'<p>Thêm.</p>']),
            'title' => fn () => $article->fresh()->update(['title' => 'Khác']),
            'meta' => fn () => $article->articleMetas()->updateOrCreate(['meta_key' => 'seo_meta_description'], ['meta_value' => 'Mô tả mới']),
            'faq' => fn () => DB::connection(self::SEO)->table('seo_faqs')->insert(['article_id' => $article->id, 'question' => 'Giặt được không?', 'answer' => 'Được.', 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]),
            'featured' => fn () => $article->articleMetas()->updateOrCreate(['meta_key' => 'wp_featured_image_url'], ['meta_value' => 'https://lane-a.test/moi.jpg']),
        ] as $what => $change) {
            $this->approve($article->fresh(), $user);
            $this->assertSame('valid', $this->state($article)['approval'], $what);
            $change();
            $this->assertSame('expired', $this->state($article)['approval'], $what);
        }
        // Back to the approved text by hand: a person has to approve again.
        $this->approve($article->fresh(), $user);
        $body = $article->fresh()->body;
        $article->fresh()->update(['body' => '<p>Tạm.</p>']);
        $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id);
        $article->fresh()->update(['body' => $body]);
        $r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id);
        $this->assertSame('expired', $this->state($article)['approval']);
        // Scores and sync marks are not content.
        $this->approve($article->fresh(), $user);
        $article->articleMetas()->updateOrCreate(['meta_key' => 'seo_rule_violations'], ['meta_value' => '[]']);
        $article->fresh()->update(['document_version' => 99, 'body' => str_replace('<h2>', "\n <h2>", $body)]);
        $this->assertSame('valid', $this->state($article)['approval'], 'no reader sees a line break between two blocks');
        $article->fresh()->update(['body' => str_replace('Vải bố', 'Vảibố', $body)]);
        $this->assertSame('expired', $this->state($article)['approval'], 'a space inside a sentence is seen');
        $article->fresh()->update(['body' => $body]);
        $this->assertSame('valid', $this->state($article)['approval']);
    }

    /** Found in the real editor: a save without a change writes "no category" as [] and must be neither a version nor the end of an approval. */
    public function test_an_empty_category_list_is_no_change_and_a_real_category_is(): void
    {
        [, , $article, $user] = $this->article();
        $category = static fn (string $v) => $article->articleMetas()->updateOrCreate(['meta_key' => 'category_ids'], ['meta_value' => $v]);
        $first = $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->approve($article, $user);
        $category('[]');
        $this->assertSame($first->id, $this->recorder()->record($article, SeoArticleRelease::STAFF_EDIT, $user->id)->id);
        $this->assertSame('valid', $this->state($article)['approval']);
        $this->sync($article, self::BODY);
        $category('');
        $this->assertSame('valid', $this->state($article)['approval'], 'also once WordPress holds the text');
        $category('[12]');
        $this->assertSame('expired', $this->state($article)['approval']);
        $this->assertSame(2, $this->recorder()->record($article, SeoArticleRelease::STAFF_EDIT, $user->id)->number);
    }

    public function test_an_image_is_its_file_and_not_its_address(): void
    {
        [$site, , $article, $user] = $this->article();
        $path = 'uploads/seo_media/lane.jpg';
        Storage::disk('public')->put($path, 'BYTES-1');
        $media = SeoMedia::query()->create(['site_id' => $site, 'article_id' => $article->id, 'path' => $path, 'filename' => 'lane.jpg', 'slug' => 'lane', 'url' => '/storage/'.$path, 'source' => 'local', 'status' => 'completed']);
        $img = static fn (string $src, string $alt = 'Túi'): string => self::BODY.'<figure><img src="'.$src.'" alt="'.$alt.'" /></figure>';
        $article->update(['body' => $img('/storage/'.$path)]);
        $release = $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->assertSame([(int) $media->id, hash('sha256', 'BYTES-1')], [$release->snapshot['images'][0]['media_id'], $release->snapshot['images'][0]['sha256']]);
        $this->approve($article, $user);

        DB::connection(self::SEO)->table('seo_media_meta')->insert(['media_id' => $media->id, 'meta_key' => 'wp_url', 'meta_value' => 'https://lane-a.test/wp-content/uploads/lane.webp', 'created_at' => now(), 'updated_at' => now()]);
        $article->fresh()->update(['body' => $img('https://lane-a.test/wp-content/uploads/lane.webp')]);
        $this->assertSame('valid', $this->state($article)['approval'], 'the same picture at its WordPress address');
        Storage::disk('public')->delete($path);
        $this->assertSame('valid', $this->state($article)['approval'], 'the local copy was cleaned up');
        Storage::disk('public')->put($path, 'BYTES-2');
        $this->assertSame('expired', $this->state($article)['approval'], 'another picture behind the same address');
        Storage::disk('public')->put($path, 'BYTES-1');
        $article->fresh()->update(['body' => $img('/storage/'.$path, 'Alt khác')]);
        $this->assertSame('expired', $this->state($article)['approval'], 'the alt text is content');
    }

    public function test_archiving_and_reopening_keep_the_evidence_and_start_a_new_cycle(): void
    {
        [, $task, $article, $user] = $this->article();
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN, ['article_body' => 'gốc']);
        SeoArticleRevision::query()->create(['article_id' => $article->id, 'title' => 'x', 'content' => 'cũ', 'user_id' => $user->id]);
        $review = $this->approve($article, $user);
        $service = app(ArticleReviewService::class);

        $service->performAction($article->fresh(), $user, ArticleReviewActionType::Archive);
        $this->assertSame(['archive'], $service->history($article)->pluck('action_type')->all(), 'only the archiving itself is shown, as before');
        $this->assertSame('archive', $article->fresh()->latestReview->action_type);
        $kept = SeoArticleReview::withClosedCycles()->where('article_id', $article->id)->where('action_type', 'approve')->sole();
        $this->assertSame([$review->id, $review->release_id], [$kept->id, $kept->release_id]);
        $s = $this->state($article);
        $this->assertSame([true, 'valid'], [$s['archived'], $s['approval']]);

        // Unrecorded change, then the workspace is cleaned: the change is caught, revisions go, releases stay.
        $article->update(['body' => '<p>Chưa ghi mốc.</p>']);
        $this->app->instance(ContentProjectWorkspaceCleanupRegistry::class, new ContentProjectWorkspaceCleanupRegistry([app(PromptWorkspaceCleaner::class), app(EditorRevisionWorkspaceCleaner::class)]));
        app(ContentProjectAiWorkspaceDestroyer::class)->destroyInTransaction(SeoProject::query()->findOrFail($task->project_id), [(int) $article->id]);
        $this->assertSame(0, SeoArticleRevision::query()->where('article_id', $article->id)->count());
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::UNTRACKED], $this->kinds($article));
        $this->assertStringContainsString('gốc', SeoArticleRelease::query()->where('article_id', $article->id)->where('number', 1)->value('raw_output'));
        $this->assertContains('untracked_change', $this->state($article)['evidence']['reasons']);

        $service->performAction($article->fresh(), $user, ArticleReviewActionType::Reopen);
        $this->assertCount(0, $service->history($article), 'a new cycle starts empty');
        $this->assertNull($article->fresh()->latestReview);
        $this->assertSame('none', $this->state($article)['approval']);
        $new = $this->approve($article, $user);
        $this->assertSame([$new->id], $service->history($article)->pluck('id')->all());
        $this->assertSame($new->id, $article->fresh()->latestReview->id);
        $this->assertSame('valid', $this->state($article)['approval']);
        $article->forceDelete();
        $this->assertSame(2, SeoArticleRelease::query()->where('article_id', $article->id)->count(), 'not even deleting the article takes them');
    }

    /** Two results of the article: one linked to it, one from a step before the article existed, linked to the task only. */
    private function history(SeoProjectTask $task, SeoArticle $article, User $user): void
    {
        $db = DB::connection(self::SEO);
        SeoArticleRevision::query()->create(['article_id' => $article->id, 'title' => 'x', 'content' => 'cũ', 'user_id' => $user->id]);
        foreach ([$article->id, null] as $articleId) {
            $result = PromptResult::query()->create(['prompt_id' => $this->prompt($user), 'user_id' => $user->id, 'site_id' => $article->site_id, 'status' => 'completed', 'output_text' => 'bản gốc'])->id;
            $db->table('seo_prompt_result_links')->insert(['prompt_result_id' => $result, 'article_id' => $articleId, 'project_task_id' => $task->id, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return array{0: int, 1: int, 2: int} revisions, links and results left */
    private function historyLeft(SeoProjectTask $task, SeoArticle $article): array
    {
        $links = DB::connection(self::SEO)->table('seo_prompt_result_links')->where('project_task_id', $task->id)->pluck('prompt_result_id');

        return [SeoArticleRevision::query()->where('article_id', $article->id)->count(), $links->count(), PromptResult::query()->whereIn('id', $links)->where('output_text', 'bản gốc')->count()];
    }

    private function clean(SeoProjectTask $task): void
    {
        $this->app->instance(ContentProjectWorkspaceCleanupRegistry::class, new ContentProjectWorkspaceCleanupRegistry([app(PromptWorkspaceCleaner::class), app(EditorRevisionWorkspaceCleaner::class)]));
        app(ContentProjectAiWorkspaceDestroyer::class)->destroyInTransaction(SeoProject::query()->findOrFail($task->project_id));
    }

    public function test_cleaning_keeps_the_history_of_an_article_whose_milestones_have_a_hole(): void
    {
        // Complete evidence: cleaned as before.
        [, $task, $article, $user] = $this->article();
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->history($task, $article, $user);
        $this->clean($task);
        $this->assertSame([0, 0, 0], $this->historyLeft($task, $article));

        // Recording fails while the project is archived.
        [, $task, $article, $user] = $this->article();
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->history($task, $article, $user);
        $article->update(['body' => '<p>Chưa ghi mốc.</p>']);
        SeoArticleRelease::creating(static fn () => DB::connection(self::SEO)->select('select no_such_column from articles'));
        try {
            $this->clean($task);
        } finally {
            SeoArticleRelease::flushEventListeners();
            SeoArticleRelease::clearBootedModels();
        }
        $this->assertSame([1, 2, 2], $this->historyLeft($task, $article));
        $this->assertSame(1, SeoArticleReleaseEvent::query()->where('article_id', $article->id)->where('type', 'capture_failed')->count());
        // A milestone lost earlier is still lost, even when what the article is now can be recorded.
        $this->clean($task);
        $this->assertSame([1, 2, 2], $this->historyLeft($task, $article));

        // Written before releases existed: the AI original is only in the history.
        [, $task, $article, $user] = $this->article();
        $this->history($task, $article, $user);
        $this->clean($task);
        $this->assertSame([1, 2, 2], $this->historyLeft($task, $article));

        // Recording turned off.
        [, $task, $article, $user] = $this->article();
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->history($task, $article, $user);
        Config::set('seo-content-ai.article_releases.record', false);
        $this->clean($task);
        $this->assertSame([1, 2, 2], $this->historyLeft($task, $article));
    }

    public function test_a_failed_recording_never_stops_the_save_and_is_never_called_complete(): void
    {
        [, , $article, $user] = $this->article();
        $r = $this->recorder();
        $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $article->update(['body' => '<p>Nhân viên sửa.</p>']);
        SeoArticleRelease::creating(static function (): void {
            // A real database error: PostgreSQL would refuse everything after it without a savepoint.
            DB::connection(self::SEO)->select('select no_such_column from articles');
        });
        try {
            $this->assertNull($r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id));
        } finally {
            SeoArticleRelease::flushEventListeners();
            SeoArticleRelease::clearBootedModels();
        }
        $this->assertSame('<p>Nhân viên sửa.</p>', $article->fresh()->body);
        $this->assertSame(1, SeoArticleReleaseEvent::query()->where('article_id', $article->id)->where('type', 'capture_failed')->count());
        $this->assertEqualsCanonicalizing(['content_not_recorded', 'capture_failed'], $this->state($article)['evidence']['reasons']);
        $this->approve($article->fresh(), $user);
        $s = $this->state($article);
        $this->assertSame('valid', $s['approval'], 'a person may still approve');
        $this->assertFalse($s['evidence']['complete'], 'but nothing may approve it on its own');
        // Written again from the start: the old failure is no longer about this text.
        $this->travel(2)->seconds();
        $article->fresh()->update(['body' => '<p>AI viết lại.</p>']);
        $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->assertTrue($this->state($article)['evidence']['complete']);
    }

    public function test_an_unknown_origin_is_said_and_old_articles_are_not_made_up(): void
    {
        [, , $old, $user] = $this->article();
        $this->assertSame(['no_release'], $this->state($old)['evidence']['reasons']);
        $old->update(['review_status' => 'approved']);
        $this->assertSame('unversioned', $this->state($old)['approval'], 'approved before releases existed');
        $this->approve($old, $user);
        $s = $this->state($old);
        $this->assertSame(['valid', false], [$s['approval'], $s['evidence']['complete']]);
        $this->assertContains('ai_original_missing', $s['evidence']['reasons']);

        [, , $article] = $this->article();
        $release = $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, ArticleReleaseRecorder::origin(['provider' => 'claude', 'prompt_sha256' => 'không phải mã băm']));
        $this->assertSame(['model', 'prompt_sha256'], $release->gaps);
        $this->assertSame(['origin_incomplete'], $this->state($article)['evidence']['reasons']);
    }

    public function test_text_kept_by_autosave_belongs_to_the_person_who_had_the_editor_open(): void
    {
        [$site, , $article, $user] = $this->article();
        $r = $this->recorder();
        $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        SeoArticleEditorSession::query()->create(['article_id' => $article->id, 'site_id' => $site, 'user_id' => $user->id, 'client_instance_id' => (string) Str::uuid(), 'status' => 'active', 'acquired_at' => now(), 'heartbeat_at' => now()->addSecond(), 'expires_at' => now()->addMinutes(5)]);
        $article->update(['body' => '<p>Tự lưu.</p>']);
        $release = $r->ensureCurrent($article, 'approve');
        $this->assertSame([SeoArticleRelease::STAFF_EDIT, $user->id, 'editor_session'], [$release->kind, $release->actor_id, $release->provenance['actor_from']]);
        $this->assertSame($release->id, $r->ensureCurrent($article, 'approve')->id);
    }

    public function test_restoring_a_revision_and_turning_recording_off(): void
    {
        [, , $article, $user] = $this->article();
        $r = $this->recorder();
        $r->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $old = SeoArticleRevision::query()->create(['article_id' => $article->id, 'title' => 'Bản cũ', 'content' => '<p>Bản cũ.</p>', 'user_id' => $user->id]);
        app(SeoArticleRevisionService::class)->restoreRevisionToArticle($article->fresh(), $old);
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::RESTORE], $this->kinds($article));

        Config::set('seo-content-ai.article_releases.record', false);
        $article->fresh()->update(['body' => '<p>Tắt.</p>']);
        $this->assertNull($r->record($article, SeoArticleRelease::STAFF_EDIT, $user->id));
        $this->assertNull($r->ensureCurrent($article, 'approve'));
        $this->assertNull(app(ArticleReleaseState::class)->of($article));
        $this->assertTrue($this->sync($article, '<p>Tắt.</p>')['success']);
        $this->assertSame(0, SeoArticleReleaseEvent::query()->where('article_id', $article->id)->count());
        $this->assertCount(2, $this->kinds($article), 'what was recorded stays');

        $this->expectException(LogicException::class);
        SeoArticleRelease::query()->where('article_id', $article->id)->first()->delete();
    }

    public function test_native_audit_and_pictures_are_recorded_and_a_repeat_adds_nothing(): void
    {
        [$site, $task, $article] = $this->article('<p>Mở bài.</p>'."\n".'<h2>Chọn vải</h2>'."\n".'<p>Vải bố dày.</p>'."\n".'<h2>Cách may</h2>'."\n".'<p>May kỹ.</p>'."\n".'<h2>Kết luận</h2>'."\n".'<p>Tóm lại.</p>');
        $article->articleMetas()->updateOrCreate(['meta_key' => 'seo_focus_keyword'], ['meta_value' => 'túi canvas']);
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $svc = app(NativeManagerGenerationService::class);
        $read = $svc->auditRead($site, ['task_id' => $task->id]);
        $send = ['task_id' => $task->id, 'request_id' => 'audit-rel-01', 'document_version' => $read['document_version'], 'sections' => [['index' => 0, 'hash' => $read['sections'][0]['hash'], 'html' => '<p>Túi canvas là lựa chọn quen thuộc.</p>']]] + self::ORIGIN;
        $svc->auditApply($site, $send, 7);
        $this->assertTrue($svc->auditApply($site, $send, 7)['replayed']);
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::AI_AUDIT], $this->kinds($article));
        $audit = ArticleReleaseRecorder::latest($article->id);
        $this->assertSame(['ai', 7, 'claude', ['section:0'], null], [$audit->actor_type, $audit->actor_id, $audit->provenance['provider'], $audit->provenance['parts'], $audit->gaps]);
        // An Agent that is not updated yet still works; its release says what is missing.
        $read = $svc->auditRead($site, ['task_id' => $task->id]);
        $svc->auditApply($site, ['task_id' => $task->id, 'request_id' => 'audit-rel-02', 'mode' => 'suggestion', 'document_version' => $read['document_version'], 'sections' => [['index' => 1, 'hash' => $read['sections'][1]['hash'], 'html' => str_replace('dày', 'dày hơn', $read['sections'][1]['html'])]]], 7);
        $this->assertSame(['provider', 'model', 'prompt_sha256'], ArticleReleaseRecorder::latest($article->id)->gaps);
        $this->assertNoAutomation();
    }

    public function test_a_native_article_is_recorded_as_written_and_a_repeat_of_the_request_adds_nothing(): void
    {
        // The test container does not load the addons: only their bindings are needed here.
        (new \App\Addons\SeoContentAi\SeoContentAiServiceProvider($this->app))->register();
        [$site, $task, $article, $user] = $this->article('');
        SeoArticle::query()->whereKey($article->id)->update(['body' => null]);
        $task->update(['status' => 'pending']);
        // What the item was handed over with; an Agent cannot say it for itself.
        \Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin::query()->create(['project_id' => $task->project_id, 'project_task_id' => $task->id, 'source_type' => 'agent_plan', 'source_fingerprint' => str_repeat('c', 64), 'created_at' => now(),
            'reason_codes' => ['prepare_state:current', 'prepare_basis:bas_0123456789abcdef', 'prepare_ref:ms:'.$site.':4', 'prepare_topic:ms:'.$site.':4:dir:d1|Túi canvas', 'prepare_source:mr:'.$site.':mrs_1|Nghiên cứu thị trường']]);
        $core = DB::connection('mysql');
        WpOption::set(SeoCreateArticleSettingsService::OPTION_KEY, [SeoCreateArticleSettingsService::KEY_PROMPT_HOOK_BINDINGS => ['article.content.generate' => $this->prompt($user)]]);
        $connection = ExternalAgentConnection::query()->create(['user_id' => $user->id, 'account_owner_id' => $user->id, 'name' => 'Lane', 'status' => 'active', 'audience' => 'external', 'site_mode' => 'include', 'site_id' => $site]);
        $body = "## Chọn vải\n\n".trim(str_repeat('Vải bố dày và bền nên hợp làm túi canvas in logo cho doanh nghiệp. ', 160));
        $send = ['task_id' => $task->id, 'request_id' => 'nm-rel-0001', 'prepare' => ['basis_ref' => 'bas_gia'], 'outline' => '## Chọn vải', 'vocabulary' => 'vải bố', 'article_body' => $body,
            'source_prompt' => 'Viết bài về túi canvas.', 'steps' => [['step' => 'outline', 'model' => 'claude-opus', 'prompt_sha256' => str_repeat('b', 64)]]] + self::ORIGIN;
        $svc = app(NativeManagerGenerationService::class);
        $context = new ExternalAgentContext($connection, $site);
        $this->assertSame('saved', $svc->submit($context, $site, $send, $user->id)['status']);
        $this->assertSame('already_saved', $this->app->make(ExternalAgentResultWriteService::class)->writeResult($context, ['request_id' => 'nm-rel-0001', 'result_target' => ['task_id' => $task->id], 'outline' => $send['outline'], 'vocabulary' => $send['vocabulary'], 'article_body' => $body])['status']);
        $release = SeoArticleRelease::query()->where('article_id', $article->id)->sole();
        $this->assertSame([SeoArticleRelease::AI_WRITE, 'native', 'claude', 'claude-opus', self::ORIGIN['prompt_sha256'], null], [$release->kind, $release->provenance['channel'], $release->provenance['provider'], $release->provenance['model'], $release->provenance['prompt_sha256'], $release->gaps]);
        $this->assertSame(str_repeat('b', 64), $release->provenance['steps'][0]['prompt_sha256']);
        $this->assertEquals(['state' => 'current', 'basis_ref' => 'bas_0123456789abcdef', 'refs' => ['ms:'.$site.':4'], 'topic_ref' => 'ms:'.$site.':4:dir:d1', 'sources' => ['mr:'.$site.':mrs_1']], $release->provenance['prepare']);
        $this->assertSame($body, json_decode($release->raw_output, true)['article_body'], 'the answer of the AI, word for word');
        $this->assertSame('Viết bài về túi canvas.', json_decode($release->raw_output, true)['prompt']);
        $this->assertSame(['work' => 'create', 'content_type' => 'post', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'idea' => 'túi canvas'], array_intersect_key($release->provenance['brief'], array_flip(['work', 'content_type', 'keyword', 'title', 'idea'])));
        $this->assertStringContainsString('<h2', $release->body);
        $this->assertTrue($this->state($article)['evidence']['complete']);
        $this->assertNoAutomation();
    }

    /** @return list<array{0: ?string, 1: string, 2: int, 3: ?string}> */
    private function decisions(SeoArticle $article): array
    {
        return SeoArticleReview::query()->where('article_id', $article->id)->orderBy('id')->get()
            ->map(static fn (SeoArticleReview $r): array => [$r->from_status, $r->to_status, $r->reviewer_id, $r->reviewer_role === 'system' ? 'system' : null])->all();
    }

    public function test_a_native_rewrite_ends_the_approval_of_the_old_text_and_a_repeat_keeps_a_new_one(): void
    {
        (new \App\Addons\SeoContentAi\SeoContentAiServiceProvider($this->app))->register();
        [$site, $task, $article, $user] = $this->article();
        $this->approve($article, $user);
        $task->update(['status' => 'pending', 'type' => 'rewrite']);
        WpOption::set(SeoCreateArticleSettingsService::OPTION_KEY, [SeoCreateArticleSettingsService::KEY_PROMPT_HOOK_BINDINGS => ['article.content.generate' => $this->prompt($user)]]);
        $connection = ExternalAgentConnection::query()->create(['user_id' => $user->id, 'account_owner_id' => $user->id, 'name' => 'Lane', 'status' => 'active', 'audience' => 'external', 'site_mode' => 'include', 'site_id' => $site]);
        $body = "## Chọn vải\n\n".trim(str_repeat('Vải bố dày và bền nên hợp làm túi canvas in logo cho doanh nghiệp. ', 160));
        $send = ['request_id' => 'nm-rel-0002', 'result_target' => ['task_id' => $task->id], 'outline' => '## Chọn vải', 'vocabulary' => 'vải bố', 'article_body' => $body];
        $write = fn (): array => app(ExternalAgentResultWriteService::class)->writeResult(new ExternalAgentContext($connection, $site), $send);

        // The approval cannot be ended: then the new text is not there either.
        SeoArticleReview::creating(static function (SeoArticleReview $r): void {
            if ($r->reviewer_role === 'system') {
                throw new LogicException('history is down');
            }
        });
        try {
            $write();
            $this->fail('A text must not arrive without its status.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('history is down', $e->getMessage());
        }
        $this->assertSame([self::BODY, 'approved'], [$article->fresh()->body, $article->fresh()->review_status]);
        SeoArticleReview::flushEventListeners();
        SeoArticleReview::clearBootedModels();

        $write();
        $now = $article->fresh();
        $this->assertStringContainsString('hợp làm túi canvas', (string) $now->body);
        $this->assertSame(['pending_review', null], [$now->review_status, $now->reviewed_at]);
        $this->assertSame([['draft', 'approved', $user->id, null], ['approved', 'pending_review', 0, 'system']], $this->decisions($article));
        $payload = app(ArticleReviewService::class)->toApiPayload($now, $user)['data']['latest_review'];
        $this->assertSame('Hệ thống', $payload['reviewer_name']);
        $this->assertStringContainsString('AI đã viết lại bài', $payload['note']);
        $this->assertSame(1, (int) SeoArticleRelease::query()->findOrFail(SeoArticleReview::query()->where('article_id', $article->id)->max('release_id'))->number, 'the decision that ended was about the old text');

        // A person approves the new text; the same request sent again changes nothing.
        $this->approve($article, $user);
        $this->assertSame('already_saved', $write()['status']);
        $this->assertSame('approved', $article->fresh()->review_status);
        $this->assertSame(ArticleReleaseState::VALID, $this->state($article)['approval']);
        $this->assertNoAutomation();
    }

    public function test_every_way_an_ai_writes_ends_the_approval_and_nothing_else_does(): void
    {
        (new \App\Addons\SeoContentAi\SeoContentAiServiceProvider($this->app))->register();
        [, , $article, $user] = $this->article();
        $new = "## Chọn vải\n\nVải bố dày, may túi rất bền.";
        // The Web run, the article editor and the repair of a section all write through this service.
        $publish = static fn (string $text): array => app(\Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService::class)->publishArticle($article->fresh(), $text);
        $this->approve($article, $user);
        $this->assertTrue($publish($new)['success']);
        $this->assertSame('pending_review', $article->fresh()->review_status);
        // The same text again is no rewrite.
        $this->approve($article, $user);
        $this->assertTrue($publish($new)['success']);
        $this->assertSame('approved', $article->fresh()->review_status);
        app(ArticleReviewService::class)->performAction($article->fresh(), $user, ArticleReviewActionType::Archive);
        $this->assertTrue($publish($new.' Thêm.')['success']);
        $this->assertSame('pending_review', $article->fresh()->review_status, 'completed is approved too');
        // A draft stays a draft and gets no decision nobody made.
        [, , $draft] = $this->article();
        $this->assertTrue(app(\Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService::class)->publishArticle($draft->fresh(), $new)['success']);
        $this->assertSame(['draft', []], [$draft->fresh()->review_status ?: 'draft', $this->decisions($draft)]);
        $this->assertNoAutomation();
    }

    public function test_the_editor_records_a_save_but_not_an_autosave(): void
    {
        (new \App\Addons\SeoContentAi\SeoContentAiServiceProvider($this->app))->register();
        [, , $article, $user] = $this->article();
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $this->actingAs($user);
        app(ArticleEditorSessionService::class)->acquire($article->fresh(), $user, (string) Str::uuid());
        $session = SeoArticleEditorSession::query()->where('article_id', $article->id)->sole();
        $save = function (string $mode, string $html) use ($article, $user, $session): void {
            $now = $article->fresh();
            $bundle = ['html' => $html, 'meta' => ['title' => $now->title, 'slug' => $now->slug], 'article_meta' => ['title' => $now->title, 'slug' => $now->slug], 'save_mode' => $mode, 'expected_document_version' => $now->document_version];
            $request = ArticleEditorActionRequest::create('/x', 'POST', $bundle);
            $request->setContainer($this->app)->setUserResolver(static fn (): User => $user);
            $request->validateResolved();
            $response = app(ArticleEditorSessionController::class)->document($request, $now, (string) $session->id);
            $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        };
        $save('autosave', '<p>Tự lưu lần một, đoạn này đủ dài để trình soạn thảo chấp nhận.</p>');
        $save('autosave', '<p>Tự lưu lần hai, đoạn này đủ dài để trình soạn thảo chấp nhận.</p>');
        $this->assertStringContainsString('lần hai', (string) $article->fresh()->body);
        $this->assertSame([SeoArticleRelease::AI_WRITE], $this->kinds($article));
        $save('explicit', (string) $article->fresh()->body);
        $this->assertSame([SeoArticleRelease::AI_WRITE, SeoArticleRelease::STAFF_EDIT], $this->kinds($article), 'the button records what autosave kept');
        $save('explicit', (string) $article->fresh()->body);
        $this->assertCount(2, $this->kinds($article));
        $this->assertSame(['web_editor', $user->id], [ArticleReleaseRecorder::latest($article->id)->provenance['channel'], ArticleReleaseRecorder::latest($article->id)->actor_id]);
        $this->assertNoAutomation();
    }

    /** Article 12441 on production, 2026-12-26: "Lưu" without typing ended the approval. */
    public function test_the_same_text_as_other_html_keeps_the_approval_and_any_real_change_ends_it(): void
    {
        [, , $article, $user] = $this->article('<p>Mở bài.</p><ul><li>Vải bố</li><li>Vải dù</li></ul>');
        $this->recorder()->record($article, SeoArticleRelease::AI_WRITE, null, self::ORIGIN);
        $review = $this->approve($article, $user);
        $write = static function (string $body) use ($article): void {
            $article->fresh()->update(['body' => $body]);
        };
        $rewritten = '<p>Mở bài.</p><ul><li><p>Vải bố</p></li><li><p>Vải dù</p></li></ul>';
        $write($rewritten);
        $this->recorder()->record($article->fresh(), SeoArticleRelease::STAFF_EDIT, $user->id, ['channel' => 'web_editor']);
        $this->assertSame(['valid', true], [$this->state($article)['approval'], $this->state($article)['evidence']['complete']]);
        $this->assertCount(1, $this->kinds($article), 'no milestone for a rewrite');

        // A release of before this rule holds the rewrite as an edit: it does not end the approval either.
        $first = ArticleReleaseRecorder::latest($article->id);
        SeoArticleRelease::query()->create(['number' => 2, 'kind' => SeoArticleRelease::STAFF_EDIT, 'actor_type' => 'staff', 'actor_id' => $user->id, 'body' => $rewritten, 'body_hash' => str_repeat('b', 64), 'provenance' => null, 'raw_output' => null]
            + collect($first->getAttributes())->only(['article_id', 'site_id', 'project_id', 'task_id', 'rest_hash', 'document_version', 'title'])->all() + ['snapshot' => $first->snapshot]);
        $this->assertSame(['valid', (int) $review->release_id], [$this->state($article)['approval'], $this->state($article)['approved_release_id']]);

        // What a sync sent is known by its meaning too.
        $this->recorder()->synced($article->fresh(), ArticleReleaseRecorder::latest($article->id)->id, '<p>Mở bài.</p><ul><li>Vải bố</li><li>Vải dù</li></ul>');
        $this->assertSame('valid', $this->state($article)['approval']);

        $write(str_replace('Vải dù', 'Vải <strong>dù</strong>', $rewritten));
        $this->assertSame('expired', $this->state($article)['approval']);
        $this->recorder()->record($article->fresh(), SeoArticleRelease::STAFF_EDIT, $user->id, ['channel' => 'web_editor']);
        $write($rewritten);
        $this->recorder()->record($article->fresh(), SeoArticleRelease::STAFF_EDIT, $user->id, ['channel' => 'web_editor']);
        $this->assertSame('expired', $this->state($article)['approval'], 'going back does not bring the approval back');
        $this->assertNoAutomation();
    }

    public function test_an_api_run_reads_its_origin_back_from_its_results(): void
    {
        [, $task, $article, $user] = $this->article();
        $run = SeoProjectRun::query()->create(['project_id' => $task->project_id, 'user_id' => $user->id, 'status' => 'completed']);
        foreach ([['article.outline.generate', 'model-a', 'dàn ý'], ['article.content.generate', 'model-b', '# Bài API']] as $i => [$hook, $model, $text]) {
            $result = PromptResult::query()->create(['prompt_id' => $this->prompt($user), 'user_id' => $user->id, 'site_id' => $task->site_id, 'status' => 'completed', 'output_text' => $text, 'compiled_prompt_hash' => str_repeat((string) $i, 64), 'input_snapshot' => ['hook_key' => $hook]]);
            if ($i === 1) {
                DB::connection($result->getConnectionName())->table('prompt_results')->where('id', $result->id)->update(['input_snapshot' => json_encode(['hook_key' => $hook, 'compiled_prompt' => 'Prompt viết bài'])]);
            }
            PromptResultRoutingAttempt::query()->create(['prompt_result_id' => $result->id, 'sequence' => 1, 'attempted' => true, 'provider' => 'openrouter', 'provider_model' => $model]);
            DB::connection(self::SEO)->table('seo_prompt_result_links')->insert(['prompt_result_id' => $result->id, 'article_id' => $article->id, 'project_run_id' => $run->id, 'project_task_id' => $task->id, 'source' => 'workflow_run', 'created_at' => now(), 'updated_at' => now()]);
        }
        $record = new \ReflectionMethod(SeoProjectWorkflowRunService::class, 'recordRelease');
        $record->invoke((new \ReflectionClass(SeoProjectWorkflowRunService::class))->newInstanceWithoutConstructor(), $article->id, $run, $task);
        $release = SeoArticleRelease::query()->where('article_id', $article->id)->sole();
        $this->assertSame(['api', 'openrouter', 'model-b', str_repeat('1', 64), null], [$release->provenance['channel'], $release->provenance['provider'], $release->provenance['model'], $release->provenance['prompt_sha256'], $release->gaps]);
        $this->assertSame(['dàn ý', '# Bài API'], array_column(json_decode($release->raw_output, true), 'output'));
        $this->assertSame(['Prompt viết bài'], array_column(json_decode($release->raw_output, true), 'prompt'), 'only the step that wrote the article');
    }

    /** C06: recording must never be able to start article.completed → wordpress.article.sync. */
    private function assertNoAutomation(): void
    {
        foreach (['business_events', 'automation_executions'] as $table) {
            if (Schema::connection('mysql')->hasTable($table)) {
                $rows = DB::connection('mysql')->table($table);
                $this->assertSame(0, Schema::connection('mysql')->hasColumn($table, 'event_name') ? $rows->where('event_name', 'like', 'article.completed%')->count() : $rows->count(), $table);
            }
        }
    }
}
