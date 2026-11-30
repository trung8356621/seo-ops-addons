<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\Seo\Services\SeoIssueProjectTaskAssignmentService;
use Tests\TestCase;

/**
 * Duplicate assignment guard: archived tasks no longer hold an article; active tasks still block.
 */
final class ArticleAssignedProjectIgnoresArchivedTasksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_project_tasks', 'articles'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection('omi_seo_ai')->table('articles')->insert(['id' => 3089, 'site_id' => 3, 'title' => 'Balo in hình theo yêu cầu']);
    }

    private function task(int $projectId, ?int $articleId, ?string $archivedAt, string $source = 'Balo in hình theo yêu cầu'): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            'project_id' => $projectId,
            'site_id' => 3,
            'article_id' => $articleId,
            'type' => SeoProjectTask::TYPE_REWRITE,
            'status' => $archivedAt !== null ? 'archived' : 'pending',
            'source_content' => $source,
            'archived_at' => $archivedAt,
        ]);
    }

    private function assigned(): ?int
    {
        return app(SeoIssueProjectTaskAssignmentService::class)
            ->articleAssignedContentProjectId(SeoArticle::query()->findOrFail(3089));
    }

    public function test_archived_task_no_longer_holds_the_article(): void
    {
        $this->task(15, 3089, '2026-12-01 00:00:00');
        self::assertNull($this->assigned());
    }

    public function test_archived_source_content_match_no_longer_holds_the_article(): void
    {
        $this->task(15, null, '2026-12-01 00:00:00');
        self::assertNull($this->assigned());
    }

    public function test_active_task_still_blocks_duplicate_assignment(): void
    {
        $this->task(15, 3089, '2026-12-01 00:00:00');
        $this->task(42, 3089, null);
        self::assertSame(42, $this->assigned());
    }

    public function test_active_source_content_match_still_blocks(): void
    {
        $this->task(43, null, null);
        self::assertSame(43, $this->assigned());
    }
}
