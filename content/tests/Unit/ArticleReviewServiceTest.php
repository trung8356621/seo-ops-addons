<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Enums\ArticleReviewStatus;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Content\Exceptions\ArticleReviewException;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskEventRecorder;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskLifecycleService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Core\Permissions\AddonPermissionRegistry;
use App\Core\Permissions\SeoRoleAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * Structural + pure-logic tests cho ArticleReviewService (state machine submit_review →
 * approve → archive). Dùng Laravel Tests\TestCase (app boot đầy đủ để facades như Date/Carbon
 * hoạt động khi đọc attribute cast datetime) nhưng KHÔNG dùng RefreshDatabase — SeoArticle
 * model chỉ được new() (không save/query) nên không chạm DB thật.
 */
final class ArticleReviewServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.core_connection', 'sqlite');
        Config::set('permission.testing', true);
        $this->createPermissionSchema();

        $registry = app(AddonPermissionRegistry::class);
        $registry->register('seo', [
            SeoRoleAssignment::ROLE_MANAGER,
            SeoRoleAssignment::ROLE_PLANNER,
            SeoRoleAssignment::ROLE_CONTENT_MANAGER,
        ]);
        $registry->syncToDatabase();
    }

    public function test_it_exposes_the_expected_public_api(): void
    {
        $ref = new ReflectionClass(ArticleReviewService::class);

        self::assertTrue($ref->hasMethod('performAction'));
        self::assertTrue($ref->hasMethod('availableActions'));
        self::assertTrue($ref->hasMethod('resolveStatus'));
        self::assertTrue($ref->hasMethod('history'));
        self::assertTrue($ref->hasMethod('toApiPayload'));
        self::assertTrue($ref->hasMethod('ensureApproved'));
        self::assertTrue($ref->hasMethod('isCanonicallyApproved'));
        self::assertFalse($ref->hasMethod('isReviewedMirrorFor'));
    }

    public function test_transitions_map_matches_the_documented_workflow(): void
    {
        $transitions = (new ReflectionClass(ArticleReviewService::class))->getConstant('TRANSITIONS');

        self::assertIsArray($transitions);
        self::assertSame(
            ['submit_review', 'approve', 'archive', 'reopen', 'unapprove', 'request_changes'],
            array_keys($transitions),
        );

        self::assertSame([ArticleReviewStatus::Draft], $transitions['submit_review']['from']);
        self::assertSame(ArticleReviewStatus::PendingReview, $transitions['submit_review']['to']);
        // Duyệt lại nhiều lần: approve chấp nhận cả trạng thái approved.
        self::assertSame(
            [ArticleReviewStatus::Draft, ArticleReviewStatus::PendingReview, ArticleReviewStatus::Approved],
            $transitions['approve']['from'],
        );
        self::assertSame(ArticleReviewStatus::Approved, $transitions['approve']['to']);
        self::assertSame([ArticleReviewStatus::Approved], $transitions['archive']['from']);
        self::assertSame(ArticleReviewStatus::Archived, $transitions['archive']['to']);
        self::assertSame([ArticleReviewStatus::Archived], $transitions['reopen']['from']);
        // Khôi phục từ Archive: chu kỳ duyệt bắt đầu lại.
        self::assertSame(ArticleReviewStatus::Draft, $transitions['reopen']['to']);
        self::assertSame([ArticleReviewStatus::Approved], $transitions['unapprove']['from']);
        self::assertSame(ArticleReviewStatus::PendingReview, $transitions['unapprove']['to']);
        self::assertSame(ArticleReviewStatus::Draft, $transitions['request_changes']['to']);
    }

    public function test_perform_action_signature_requires_article_user_and_action_type(): void
    {
        $params = (new ReflectionClass(ArticleReviewService::class))
            ->getMethod('performAction')
            ->getParameters();

        self::assertSame('article', $params[0]->getName());
        self::assertSame(SeoArticle::class, $params[0]->getType()?->getName());
        self::assertSame('user', $params[1]->getName());
        self::assertSame('action', $params[2]->getName());
        self::assertSame(ArticleReviewActionType::class, $params[2]->getType()?->getName());
        self::assertTrue($params[3]->allowsNull());
    }

    public function test_article_review_action_type_covers_the_workflow_actions(): void
    {
        self::assertSame(
            ['submit_review', 'approve', 'archive', 'request_changes', 'reopen', 'unapprove'],
            ArticleReviewActionType::values(),
        );

        self::assertNull(ArticleReviewActionType::tryFromString(null));
        self::assertNull(ArticleReviewActionType::tryFromString(''));
        self::assertNull(ArticleReviewActionType::tryFromString('not_a_real_action'));
        self::assertSame(ArticleReviewActionType::Approve, ArticleReviewActionType::tryFromString('approve'));
    }

    public function test_article_review_status_covers_the_workflow_states(): void
    {
        self::assertSame(
            ['draft', 'pending_review', 'approved', 'archived'],
            ArticleReviewStatus::values(),
        );

        self::assertNull(ArticleReviewStatus::tryFromString(null));
        self::assertSame(ArticleReviewStatus::Archived, ArticleReviewStatus::tryFromString('archived'));
    }

    public function test_article_review_exception_maps_codes_to_http_status(): void
    {
        self::assertSame(409, ArticleReviewException::conflict('x')->httpStatus());
        self::assertSame(403, ArticleReviewException::forbidden('x')->httpStatus());
        self::assertSame(422, ArticleReviewException::invalidTransition('x')->httpStatus());

        self::assertSame(ArticleReviewException::CODE_CONFLICT, ArticleReviewException::conflict('x')->errorCode());
        self::assertSame(ArticleReviewException::CODE_FORBIDDEN, ArticleReviewException::forbidden('x')->errorCode());
        self::assertSame(
            ArticleReviewException::CODE_INVALID_TRANSITION,
            ArticleReviewException::invalidTransition('x')->errorCode(),
        );
    }

    /**
     * Regression (prod 02/12/2026): approve nổ 500 vì ArticleWpSyncQueueService (đã chuyển sang
     * addon WordPress) không được import và ArticleReviewException bị thiếu khỏi source.
     */
    public function test_every_class_imported_or_referenced_by_review_service_exists(): void
    {
        $source = (string) file_get_contents((new ReflectionClass(ArticleReviewService::class))->getFileName());

        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+);/m', $source, $imports);
        foreach ($imports[1] as $fqcn) {
            self::assertTrue(
                class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn) || trait_exists($fqcn),
                "Missing class imported by ArticleReviewService: {$fqcn}",
            );
        }

        $namespace = (new ReflectionClass(ArticleReviewService::class))->getNamespaceName();
        $imported = array_map(static fn (string $f): string => substr($f, strrpos($f, '\\') + 1), $imports[1]);
        preg_match_all('/(?:app\(|new\s+)([A-Z][A-Za-z0-9_]+)(?:::class\)|\()/', $source, $refs);
        foreach (array_unique($refs[1]) as $short) {
            if (in_array($short, $imported, true)) {
                continue;
            }
            self::assertTrue(class_exists($namespace.'\\'.$short), "Unresolvable class reference in ArticleReviewService: {$short}");
        }
    }

    public function test_seo_access_control_exposes_review_permission_gates(): void
    {
        self::assertTrue(method_exists(SeoAccessControl::class, 'canSubmitArticleReview'));
        self::assertTrue(method_exists(SeoAccessControl::class, 'canApproveArticleReview'));
        self::assertTrue(method_exists(SeoAccessControl::class, 'canFinalizeArticleReview'));
    }

    /**
     * resolveStatus() không chạm DB: chỉ đọc attribute trong-bộ-nhớ của model chưa save().
     */
    public function test_resolve_status_prefers_the_stored_review_status_column(): void
    {
        $service = $this->makeService();

        $article = new SeoArticle([
            'review_status' => 'approved',
            'content_archived_at' => null,
        ]);

        self::assertSame(ArticleReviewStatus::Approved, $service->resolveStatus($article));
    }

    public function test_resolve_status_ignores_content_archived_at_for_review_workflow(): void
    {
        $service = $this->makeService();

        $article = new SeoArticle([
            'review_status' => null,
            'content_archived_at' => Carbon::now(),
        ]);

        // content_archived_at is CP archive — not ArticleReviewStatus::Archived.
        self::assertSame(ArticleReviewStatus::Draft, $service->resolveStatus($article));
    }

    public function test_resolve_status_defaults_to_draft_when_nothing_is_set(): void
    {
        $service = $this->makeService();

        $article = new SeoArticle([
            'review_status' => null,
            'content_archived_at' => null,
        ]);

        self::assertSame(ArticleReviewStatus::Draft, $service->resolveStatus($article));
    }

    public function test_is_canonically_approved_only_when_review_status_is_approved(): void
    {
        $service = $this->makeService();

        self::assertTrue($service->isCanonicallyApproved(new SeoArticle(['review_status' => 'approved'])));
        self::assertFalse($service->isCanonicallyApproved(new SeoArticle(['review_status' => 'archived'])));
        self::assertFalse($service->isCanonicallyApproved(new SeoArticle(['review_status' => 'pending_review'])));
        self::assertFalse($service->isCanonicallyApproved(new SeoArticle(['review_status' => null])));
    }

    public function test_archived_is_not_canonically_approved_even_with_legacy_content_archived_at(): void
    {
        $service = $this->makeService();

        $article = new SeoArticle([
            'review_status' => 'archived',
            'content_archived_at' => Carbon::now(),
        ]);

        self::assertFalse($service->isCanonicallyApproved($article));
        self::assertSame(ArticleReviewStatus::Archived, $service->resolveStatus($article));
    }

    /**
     * Approved: manager (canFinalize) thấy "archive" (Hoàn tất); planner-only (canApprove,
     * không canFinalize) thấy "unapprove" (Bỏ duyệt) — hai action loại trừ lẫn nhau.
     */
    public function test_available_actions_offers_archive_to_manager_and_unapprove_to_planner_when_approved(): void
    {
        $service = $this->makeService();
        $article = new SeoArticle(['id' => 1, 'review_status' => 'approved']);

        $manager = $this->seoStaffUser(User::SEO_ROLE_MANAGER);
        $this->actingAs($manager);
        self::assertSame(
            ['archive', 'approve', 'request_changes'],
            array_column($service->availableActions($article, $manager), 'type'),
        );

        $planner = $this->seoStaffUser(User::SEO_ROLE_PLANNER);
        $this->actingAs($planner);
        self::assertSame(
            ['unapprove', 'approve', 'request_changes'],
            array_column($service->availableActions($article, $planner), 'type'),
        );

        // User thường (content manager) cũng duyệt lại / bỏ duyệt được — không còn gate planner+.
        $contentManager = $this->seoStaffUser(User::SEO_ROLE_CONTENT_MANAGER);
        $this->actingAs($contentManager);
        self::assertSame(
            ['unapprove', 'approve', 'request_changes'],
            array_column($service->availableActions($article, $contentManager), 'type'),
        );
    }

    public function test_available_actions_lets_content_manager_approve_pending_articles(): void
    {
        $service = $this->makeService();
        $contentManager = $this->seoStaffUser(User::SEO_ROLE_CONTENT_MANAGER);
        $this->actingAs($contentManager);

        self::assertSame(
            ['approve', 'request_changes'],
            array_column($service->availableActions(new SeoArticle(['id' => 3, 'review_status' => 'pending_review']), $contentManager), 'type'),
        );
        // Draft → approve: xem ArticleReviewReapprovalHistoryTest (cần DB cho articleIsInContentProject).
    }

    /**
     * Archived: cả manager lẫn planner đều thấy "reopen" (Đánh dấu chưa hoàn tất); content
     * manager thì không có action nào (chỉ xem badge).
     */
    public function test_available_actions_offers_reopen_when_archived_for_manager_and_planner_only(): void
    {
        $service = $this->makeService();
        $article = new SeoArticle(['id' => 2, 'review_status' => 'archived']);

        $manager = $this->seoStaffUser(User::SEO_ROLE_MANAGER);
        $this->actingAs($manager);
        self::assertSame(
            ['reopen'],
            array_column($service->availableActions($article, $manager), 'type'),
        );

        $planner = $this->seoStaffUser(User::SEO_ROLE_PLANNER);
        $this->actingAs($planner);
        self::assertSame(
            ['reopen'],
            array_column($service->availableActions($article, $planner), 'type'),
        );

        $contentManager = $this->seoStaffUser(User::SEO_ROLE_CONTENT_MANAGER);
        $this->actingAs($contentManager);
        self::assertSame([], $service->availableActions($article, $contentManager));
    }

    private function makeService(): ArticleReviewService
    {
        return new ArticleReviewService(new SeoProjectTaskLifecycleService(new SeoProjectTaskEventRecorder));
    }

    private function seoStaffUser(string $seoRole): User
    {
        static $n = 0;
        $n++;
        $user = User::query()->create([
            'name' => "Reviewer {$n}",
            'email' => "reviewer{$n}@example.com",
            'password' => Hash::make('password'),
            'role' => User::ROLE_STAFF,
            'parent_id' => 10,
            'status' => User::STATUS_NORMAL,
        ]);
        app(SeoRoleAssignment::class)->assign($user, $seoRole);

        return $user->fresh();
    }

    private function createPermissionSchema(): void
    {
        $connection = (string) config('database.core_connection', 'sqlite');

        foreach ([
            'role_has_permissions',
            'model_has_roles',
            'model_has_permissions',
            'roles',
            'permissions',
            'users',
        ] as $table) {
            Schema::connection($connection)->dropIfExists($table);
        }

        Schema::connection($connection)->create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('staff');
            $table->string('status')->default('normal');
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_09_14_021503_create_permission_tables.php',
            '--force' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Auth::logout();

        parent::tearDown();
    }
}
