<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Tests\TestCase;

/**
 * Edit Article — duyệt lại nhiều lần + lịch sử góp ý append-only + reset khi Archive/Restore.
 * SQLite; actor là Owner không đăng nhập (đường automation/role, không phụ thuộc session).
 */
final class ArticleReviewReapprovalHistoryTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const ARTICLE_ID = 14433;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();

        $this->userA = $this->owner('a');
        $this->userB = $this->owner('b');

        DB::connection(self::C)->table('articles')->insert([
            'id' => self::ARTICLE_ID, 'site_id' => 7, 'user_id' => (int) $this->userA->id,
            'title' => '[TEST] review', 'body' => '<p>Nội dung</p>', 'status' => 'draft',
            'review_status' => 'approved', 'reviewed_at' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('seo_article_revisions')->insert([
            'article_id' => self::ARTICLE_ID, 'content' => '<p>rev</p>', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Góp ý cũ (trước khi deploy) phải còn nguyên.
        DB::connection(self::C)->table('seo_article_reviews')->insert([
            'article_id' => self::ARTICLE_ID, 'action_type' => 'submit_review', 'from_status' => 'draft',
            'to_status' => 'pending_review', 'reviewer_id' => (int) $this->userA->id,
            'note' => 'Góp ý cũ trước deploy', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['seo_article_reviews', 'seo_article_revisions', 'wordpress_article_links', 'seo_project_tasks', 'seo_projects', 'articles'] as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_same_user_can_reapprove_three_times_and_notes_accumulate(): void
    {
        foreach (['Góp ý 1', 'Góp ý 2', 'Góp ý 3'] as $note) {
            $review = $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Approve, $note);
            self::assertTrue($review->exists);
            self::assertSame('approved', $review->from_status, 'approve on an approved article is a re-approval');
        }

        self::assertSame('approved', (string) $this->article()->review_status);
        self::assertSame(
            ['Góp ý 3', 'Góp ý 2', 'Góp ý 1', 'Góp ý cũ trước deploy'],
            $this->service()->history($this->article())->pluck('note')->all(),
        );
    }

    public function test_two_users_approve_same_article_and_both_notes_are_kept(): void
    {
        $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Approve, 'A duyệt');
        $this->service()->performAction($this->article(), $this->userB, ArticleReviewActionType::Approve, 'B duyệt');

        $payload = $this->service()->toApiPayload($this->article(), $this->userA);
        $reviews = $payload['data']['reviews'];

        self::assertSame(['B duyệt', 'A duyệt', 'Góp ý cũ trước deploy'], array_column($reviews, 'note'));
        self::assertSame([(int) $this->userB->id, (int) $this->userA->id], array_slice(array_column($reviews, 'reviewer_id'), 0, 2));
        self::assertSame('Owner b', $reviews[0]['reviewer_name']);
        self::assertNotEmpty($reviews[0]['created_at']);
        self::assertSame('approve', $reviews[0]['action_type']);
        self::assertSame($reviews[0]['id'], $payload['data']['latest_review']['id']);
    }

    public function test_approved_article_offers_reapprove_after_primary_action(): void
    {
        $types = array_column($this->service()->availableActions($this->article(), $this->userA), 'type');

        self::assertSame(['approve', 'request_changes'], array_slice($types, -2));
        self::assertNotSame('approve', $types[0], 'primary quick toggle keeps archive/unapprove semantics');
    }

    public function test_archive_resets_review_history_in_same_transaction_and_keeps_revisions(): void
    {
        $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Approve, 'Trước archive');
        $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Archive);

        $article = $this->article();
        self::assertSame('archived', (string) $article->review_status);
        self::assertNull($article->reviewed_at);

        $rows = SeoArticleReview::query()->where('article_id', self::ARTICLE_ID)->get();
        self::assertSame(['archive'], $rows->pluck('action_type')->all(), 'only the archive event itself remains');
        self::assertSame(1, DB::connection(self::C)->table('seo_article_revisions')->where('article_id', self::ARTICLE_ID)->count());
        self::assertSame('<p>Nội dung</p>', (string) $article->body);
    }

    public function test_restore_from_archive_starts_review_cycle_from_scratch(): void
    {
        $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Archive);
        $review = $this->service()->performAction($this->article(), $this->userA, ArticleReviewActionType::Reopen);

        self::assertFalse($review->exists, 'reopen does not seed the new cycle with a history row');
        $article = $this->article();
        self::assertSame('draft', (string) $article->review_status);
        self::assertNull($article->reviewed_at);
        self::assertSame(0, SeoArticleReview::query()->where('article_id', self::ARTICLE_ID)->count());
        self::assertSame([], $this->service()->toApiPayload($article, $this->userA)['data']['reviews']);

        // Chu kỳ mới: user thường vẫn duyệt lại được từ draft.
        self::assertContains('approve', array_column($this->service()->availableActions($article, $this->userA), 'type'));
    }

    private function service(): ArticleReviewService
    {
        return app(ArticleReviewService::class);
    }

    private function article(): SeoArticle
    {
        return SeoArticle::query()->findOrFail(self::ARTICLE_ID);
    }

    private function owner(string $suffix): User
    {
        return User::query()->create([
            'name' => 'Owner '.$suffix,
            'email' => 'owner-'.$suffix.'@example.test',
            'password' => Hash::make('x'),
            'role' => User::ROLE_OWNER,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('staff');
            $t->string('status')->default('normal');
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });

        $schema = Schema::connection(self::C);
        foreach (['seo_article_reviews', 'seo_article_revisions', 'wordpress_article_links', 'seo_project_tasks', 'seo_projects', 'articles'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
            $t->string('review_status')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_article_revisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->longText('content')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_reviews', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('action_type', 32);
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32);
            $t->unsignedBigInteger('reviewer_id');
            $t->string('reviewer_role', 64)->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }
}
