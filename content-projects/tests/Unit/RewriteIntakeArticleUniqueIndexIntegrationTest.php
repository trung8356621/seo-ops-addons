<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteIntakePersister;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectArticleOwnerSyncService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskUniqueWriter;
use Omnichannel\Addons\Seo\Services\SeoIssueProjectTaskAssignmentService;
use Tests\TestCase;

/**
 * Rewrite intake persistence against the REAL unique indexes of seo_project_tasks
 * (UNIQUE(article_id) incl. archived tasks + UNIQUE(project_id, source_key)), with real INSERTs
 * through SeoIssueProjectTaskAssignmentService → SeoProjectTaskUniqueWriter (no dry-run).
 */
final class RewriteIntakeArticleUniqueIndexIntegrationTest extends TestCase
{
    private const DRAFT = 81;

    private const OLD_PROJECT = 15;

    private const SITE = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_projects', 'seo_project_tasks', 'seo_project_task_events', 'seo_content_project_item_origins', 'articles', 'article_meta', 'seo_article_profiles', 'seo_content_archive_items'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->date('month')->nullable();
            $t->unsignedInteger('max_tasks')->nullable();
            $t->unsignedInteger('task_count')->nullable();
            $t->unsignedInteger('total_tasks')->default(0);
            $t->unsignedInteger('completed_tasks')->default(0);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type', 32)->nullable();
            $t->string('post_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('status_before_archive', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->string('source_key', 191)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->text('description')->nullable();
            $t->text('secondary_description')->nullable();
            $t->string('rewrite_mode', 32)->nullable();
            $t->text('rewrite_notes')->nullable();
            $t->string('loai_san_pham', 500)->nullable();
            $t->date('target_date')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            // Same constraints as production (2026_06_08_100200 + source_key migration).
            $t->unique('article_id', 'seo_project_tasks_article_id_unique');
            $t->unique(['project_id', 'source_key'], 'seo_project_tasks_project_id_source_key_unique');
        });
        $seo->create('seo_project_task_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('run_id')->nullable();
            $t->string('event', 64);
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32)->nullable();
            $t->text('payload')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $seo->create('seo_content_project_item_origins', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('planner_run_id')->nullable();
            $t->unsignedBigInteger('project_task_id');
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->longText('body')->nullable();
            $t->string('language', 16)->nullable();
            $t->unsignedBigInteger('seo_project_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_article_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->decimal('seo_score', 5, 2)->nullable();
            $t->timestamps();
        });
        $seo->create('seo_content_archive_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id')->nullable();
        });

        $core = Schema::connection(config('database.core_connection'));
        $core->dropIfExists('users');
        $core->create('users', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection(config('database.core_connection'))->table('users')->insert(['id' => 1, 'name' => 'writer', 'is_system' => false]);

        DB::connection('omi_seo_ai')->table('seo_projects')->insert([
            ['id' => self::OLD_PROJECT, 'user_id' => 1, 'site_id' => self::SITE, 'name' => 'project 7/2026', 'status' => 'active', 'month' => '2026-07-01', 'archived_at' => '2026-08-07 00:00:00'],
            ['id' => self::DRAFT, 'user_id' => 1, 'site_id' => null, 'name' => 'Planning Draft', 'status' => 'draft', 'month' => '2026-12-01', 'archived_at' => null],
        ]);
        foreach ([3089, 3114, 3196] as $id) {
            DB::connection('omi_seo_ai')->table('articles')->insert([
                'id' => $id, 'site_id' => self::SITE, 'user_id' => 10, 'title' => 'Bài '.$id, 'slug' => 'bai-'.$id, 'body' => '<p>x</p>', 'language' => 'vi',
            ]);
            DB::connection('omi_seo_ai')->table('article_meta')->insert(['article_id' => $id, 'meta_key' => 'seo_focus_keyword', 'meta_value' => 'focus '.$id]);
        }
    }

    public function test_archived_holder_is_released_and_new_draft_created_atomically(): void
    {
        $archived = $this->task(self::OLD_PROJECT, 3089, archived: true);

        $out = $this->persist(3089);

        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $out['status'], (string) $out['error']);
        $new = SeoProjectTask::query()->findOrFail((int) $out['task_id']);
        self::assertSame(3089, (int) $new->article_id);
        self::assertSame(self::DRAFT, (int) $new->project_id);
        self::assertSame('Brief 3089', $new->secondary_description);
        self::assertSame(10, (int) DB::connection('omi_seo_ai')->table('articles')->where('id', 3089)->value('user_id'), 'Rewrite keeps the article owner (writer = executor only).');

        $old = DB::connection('omi_seo_ai')->table('seo_project_tasks')->find($archived);
        self::assertNull($old->article_id, 'Archived holder released.');
        self::assertNotNull($old->archived_at, 'Archived history kept.');
        self::assertSame('archived', $old->status);
        $event = DB::connection('omi_seo_ai')->table('seo_project_task_events')->where('task_id', $archived)->first();
        self::assertNotNull($event);
        $payload = json_decode((string) $event->payload, true);
        self::assertSame(SeoProjectTaskUniqueWriter::RELEASE_REASON, $payload['reason']);
        self::assertSame(3089, $payload['article_id']);
        self::assertSame((int) $new->id, $payload['replaced_by_task_id']);
    }

    public function test_cancelled_and_deleted_holders_release_the_article_for_a_new_task(): void
    {
        $first = $this->persist(3089);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $first['status'], (string) $first['error']);
        SeoProjectTask::query()->whereKey($first['task_id'])->update(['status' => SeoProjectTask::STATUS_CANCELLED]);

        // Same project, same article: neither the article index nor the source_key index stops the new task.
        $second = $this->persist(3089);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $second['status'], (string) $second['error']);
        self::assertNotSame($first['task_id'], $second['task_id']);
        self::assertSame(3089, (int) SeoProjectTask::query()->findOrFail((int) $second['task_id'])->article_id);
        $old = DB::connection('omi_seo_ai')->table('seo_project_tasks')->find($first['task_id']);
        self::assertSame([null, 'cancelled'], [$old->article_id, $old->status], 'released, history kept');

        SeoProjectTask::query()->findOrFail((int) $second['task_id'])->delete();
        $third = $this->persist(3089);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $third['status'], (string) $third['error']);
        self::assertSame(1, SeoProjectTask::withTrashed()->where('article_id', 3089)->count());
    }

    public function test_one_keyword_makes_one_new_article_task_whatever_the_path(): void
    {
        $writer = app(SeoProjectTaskUniqueWriter::class);
        $create = static fn (int $project, string $keyword, int $site = self::SITE): SeoProjectTask => $writer->createOrReturnExisting([
            'project_id' => $project, 'site_id' => $site, 'type' => SeoProjectTask::TYPE_CREATE, 'keyword' => $keyword, 'source_content' => $keyword, 'status' => 'pending',
        ]);
        $task = $create(self::DRAFT, 'Balo Quà Tặng');
        try {
            $create(self::OLD_PROJECT, '  balo quà  tặng ');
            self::fail('the same keyword made a second task');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('keyword', $e->errors());
        }
        self::assertGreaterThan(0, (int) $create(self::OLD_PROJECT, 'balo quà tặng', self::SITE + 1)->id, 'another website may write it');

        $task->update(['status' => SeoProjectTask::STATUS_CANCELLED]);
        self::assertGreaterThan((int) $task->id, (int) $create(self::DRAFT, 'balo quà tặng')->id, 'cancelled: the keyword is free again');
    }

    /** A new way to create tasks has to go through the keyword check, or be listed here with its reason. */
    public function test_every_direct_task_creation_is_known(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (glob($root.'/*/src', GLOB_ONLYDIR) ?: [] as $src) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && preg_match('/SeoProjectTask::query\(\)->create\(|new SeoProjectTask;|table\(\'seo_project_tasks\'\)->insert/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = $file->getBasename('.php');
                }
            }
        }
        sort($found);
        self::assertSame([
            'AddContentProjectItemsHandler', // checked with the keyword guard
            'CloneDraftCreateIdeaService', // clones without a website: checked when the website is set
            'IdeaCandidateDraftPlannerService', // checked with the keyword guard
            'ImportLegacyContentArchiveService', // imports finished work of the past
            'NewContentSuggestionPlannerService', // checked with the keyword guard
            'SeoProjectTaskSyncService', // checked with the keyword guard
            'SeoProjectTaskUniqueWriter', // the check itself
        ], $found);
    }

    public function test_active_holder_still_blocks_and_is_a_legitimate_skip(): void
    {
        $active = $this->task(self::OLD_PROJECT + 1, 3114, archived: false);

        $out = $this->persist(3114);

        self::assertSame(SeoAuditRewriteBriefState::ITEM_SKIPPED, $out['status']);
        self::assertStringContainsString('task #'.$active, (string) $out['error']);
        self::assertSame(1, SeoProjectTask::query()->where('article_id', 3114)->count());
    }

    public function test_writer_race_with_active_holder_is_a_duplicate_not_a_silent_success(): void
    {
        $this->task(self::OLD_PROJECT + 1, 3114, archived: false);

        $this->expectException(ValidationException::class);
        app(SeoProjectTaskUniqueWriter::class)->createOrReturnExisting([
            'project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 3114,
            'type' => SeoProjectTask::TYPE_REWRITE, 'source_content' => 'Bài 3114', 'status' => 'pending',
        ]);
    }

    public function test_insert_failure_rolls_back_the_release(): void
    {
        $archived = $this->task(self::OLD_PROJECT, 3089, archived: true);
        // Force the INSERT (after the release) to fail with an unrelated constraint: primary-key collision.
        $unrelated = $this->task(self::OLD_PROJECT + 2, 3114, archived: false);

        try {
            DB::connection('omi_seo_ai')->transaction(static function () use ($unrelated): void {
                app(SeoProjectTaskUniqueWriter::class)->createOrReturnExisting([
                    'id' => $unrelated,
                    'project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 3089, 'source_key' => 'other-key',
                    'type' => SeoProjectTask::TYPE_REWRITE, 'source_content' => 'Bài 3089', 'status' => 'pending',
                ]);
            });
            self::fail('Primary-key collision must surface.');
        } catch (QueryException $e) {
            self::assertNull(SeoProjectTaskUniqueWriter::violatedUniqueConstraint($e), 'Not a known unique key → rethrown, never a duplicate.');
        }

        self::assertSame(3089, (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $archived)->value('article_id'), 'Release rolled back with the failed INSERT.');
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_project_task_events')->count());
    }

    public function test_unexpected_persistence_failure_is_failed_with_candidate_and_replay_is_idempotent(): void
    {
        $calls = 0;
        $persister = new SeoAuditRewriteIntakePersister(
            assigner: static function () use (&$calls): array {
                $calls++;

                return ['added' => 0, 'duplicate' => 1, 'overflow' => 0, 'domain_mismatch' => 0, 'already_in_project' => 0];
            },
            originWriter: static function (): void {},
        );
        try {
            $persister->persist(58, $this->item(3196), $this->candidate(3196), 2);
            self::fail('Unexplained duplicate must be a persistence failure.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('article:3196', $e->getMessage());
        }
        self::assertSame(0, SeoProjectTask::query()->count());

        // Replay with the real chain creates exactly one task; a second replay is a legitimate skip.
        $first = $this->persist(3196);
        $second = $this->persist(3196);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $first['status'], (string) $first['error']);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_SKIPPED, $second['status']);
        self::assertStringContainsString('task #'.$first['task_id'], (string) $second['error']);
        self::assertSame(1, SeoProjectTask::query()->where('article_id', 3196)->count());
    }

    public function test_constraint_is_read_from_driver_error_not_from_sql_text(): void
    {
        $sql = 'insert into `seo_project_tasks` (`project_id`, `article_id`, `source_key`) values (?, ?, ?)';
        $mysqlArticle = new QueryException('omi_seo_ai', $sql, [81, 3089, 'k'], $this->pdo('23000', 1062, "Duplicate entry '3089' for key 'seo_project_tasks.seo_project_tasks_article_id_unique'"));
        $mysqlSource = new QueryException('omi_seo_ai', $sql, [81, 3089, 'k'], $this->pdo('23000', 1062, "Duplicate entry '81-k' for key 'seo_project_tasks_project_id_source_key_unique'"));
        $other = new QueryException('omi_seo_ai', $sql, [81, 3089, 'k'], $this->pdo('23000', 1452, 'Cannot add or update a child row: a foreign key constraint fails'));

        self::assertSame(SeoProjectTaskUniqueWriter::CONSTRAINT_ARTICLE_ID, SeoProjectTaskUniqueWriter::violatedUniqueConstraint($mysqlArticle));
        self::assertSame(SeoProjectTaskUniqueWriter::CONSTRAINT_SOURCE_KEY, SeoProjectTaskUniqueWriter::violatedUniqueConstraint($mysqlSource));
        self::assertNull(SeoProjectTaskUniqueWriter::violatedUniqueConstraint($other));
    }

    private function pdo(string $state, int $code, string $message): \PDOException
    {
        $e = new \PDOException('SQLSTATE['.$state.']: Integrity constraint violation: '.$code.' '.$message);
        $e->errorInfo = [$state, $code, $message];

        return $e;
    }

    private function task(int $projectId, int $articleId, bool $archived): int
    {
        if (! DB::connection('omi_seo_ai')->table('seo_projects')->where('id', $projectId)->exists()) {
            DB::connection('omi_seo_ai')->table('seo_projects')->insert(['id' => $projectId, 'user_id' => 1, 'site_id' => self::SITE, 'name' => 'P'.$projectId, 'status' => 'active', 'month' => '2026-11-01']);
        }

        return (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId([
            'project_id' => $projectId,
            'site_id' => self::SITE,
            'article_id' => $articleId,
            'type' => SeoProjectTask::TYPE_REWRITE,
            'status' => $archived ? 'archived' : 'pending',
            'status_before_archive' => $archived ? 'pending' : null,
            'source_content' => 'Bài '.$articleId,
            'source_key' => 'old-'.$articleId,
            'rewrite_mode' => 'content',
            'archived_at' => $archived ? '2026-12-01 03:00:00' : null,
        ]);
    }

    /**
     * @return array{status: string, task_id: int|null, error: string|null, stage: string|null}
     */
    private function persist(int $articleId): array
    {
        $persister = new SeoAuditRewriteIntakePersister(
            assignment: app(SeoIssueProjectTaskAssignmentService::class),
            originWriter: static function (): void {},
        );

        return $persister->persist(58, $this->item($articleId), $this->candidate($articleId), 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(int $articleId): array
    {
        return ['article_id' => $articleId, 'project_id' => self::DRAFT, 'site_id' => self::SITE, 'mode' => 'intake', 'note' => 'Rewrite: audit'];
    }

    /**
     * @return array<string, string>
     */
    private function candidate(int $articleId): array
    {
        return ['keyword' => 'kw '.$articleId, 'title' => 'Title '.$articleId, 'description' => 'Brief '.$articleId];
    }

    public function test_owner_sync_skips_rewrite_but_keeps_create_and_improve(): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            ['project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 3089, 'type' => 'rewrite', 'status' => 'pending', 'source_key' => 'r'],
            ['project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 3114, 'type' => 'Viết lại (Sửa bài lỗi)', 'status' => 'pending', 'source_key' => 'l'],
            ['project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 3196, 'type' => 'improve', 'status' => 'pending', 'source_key' => 'i'],
        ]);
        DB::connection('omi_seo_ai')->table('seo_projects')->where('id', self::DRAFT)->update(['site_id' => self::SITE]);
        $project = SeoProject::query()->findOrFail(self::DRAFT);
        $sync = app(SeoProjectArticleOwnerSyncService::class);

        self::assertSame([3196], $sync->linkedArticleIds($project));
        self::assertSame(1, $sync->syncProjectArticles($project));
        self::assertFalse($sync->assignWriterToArticle($project, 3089));
        self::assertFalse($sync->assignWriterToArticle($project, 3114));
        $owners = DB::connection('omi_seo_ai')->table('articles')->pluck('user_id', 'id')->map(static fn ($v) => (int) $v)->all();
        self::assertSame([3089 => 10, 3114 => 10, 3196 => 1], $owners);

        // Create keeps the sync: a generated article bound to a create task gets the writer.
        DB::connection('omi_seo_ai')->table('articles')->insert(['id' => 4000, 'site_id' => self::SITE, 'user_id' => 10, 'title' => 'New']);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert(['project_id' => self::DRAFT, 'site_id' => self::SITE, 'article_id' => 4000, 'type' => 'create', 'status' => 'completed', 'source_key' => 'c']);
        self::assertTrue($sync->assignWriterToArticle($project, 4000));
        self::assertSame(1, (int) DB::connection('omi_seo_ai')->table('articles')->where('id', 4000)->value('user_id'));
    }

    public function test_project_model_is_draft(): void
    {
        self::assertTrue(SeoProject::query()->findOrFail(self::DRAFT)->isDraftPlanning());
    }
}
