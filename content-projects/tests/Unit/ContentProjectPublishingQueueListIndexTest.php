<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ListSeoProjects;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishingQueueListIndex;
use ReflectionClass;
use Tests\TestCase;

/**
 * Projects list "Publishing Queue" column vs working-set "Đã biên tập" (in-memory sqlite only).
 * State changes mirror the columns written by ContentProjectPublishingQueueService
 * (acceptHandoff / returnToContentProject / markPublished). Never touches a real database.
 */
final class ContentProjectPublishingQueueListIndexTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $conn = DB::connection('omi_seo_ai');
        if ($conn->getDriverName() !== 'sqlite' || (string) $conn->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires in-memory sqlite for omi_seo_ai.');
        }

        $schema = Schema::connection('omi_seo_ai');
        $schema->dropIfExists('seo_project_tasks');
        $schema->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('status')->default('completed');
            $t->string('type')->default('create');
            $t->unsignedBigInteger('article_id')->nullable();
            $t->timestamp('publishing_queued_at')->nullable();
            $t->string('publish_queue_status')->nullable();
            $t->timestamp('publish_published_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->softDeletes();
        });
        $schema->dropIfExists('wordpress_article_links');
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('observed_post_status')->nullable();
        });
        $schema->dropIfExists('seo_content_project_publish_attempts');
        $schema->create('seo_content_project_publish_attempts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->string('status');
        });
    }

    private function task(int $projectId, ?int $articleId, array $attrs = []): int
    {
        return (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId(array_merge([
            'project_id' => $projectId,
            'article_id' => $articleId,
            'publish_queue_status' => 'none',
        ], $attrs));
    }

    private function handoff(int $taskId): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)
            ->update(['publishing_queued_at' => now(), 'publish_queue_status' => 'none']);
    }

    private function returnToProject(int $taskId): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)
            ->update(['publishing_queued_at' => null, 'publish_queue_status' => 'none']);
    }

    private function markPublished(int $taskId): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $taskId)
            ->update(['publish_queue_status' => 'published', 'publish_published_at' => now()]);
    }

    private function queue(int $projectId): int
    {
        return ContentProjectPublishingQueueListIndex::countsByProject([$projectId])[$projectId];
    }

    private function workingSet(int $projectId): int
    {
        return SeoProjectTask::query()->where('project_id', $projectId)->planned()->inContentProjectWorkingSet()->count();
    }

    public function test_empty_ids_return_empty_map(): void
    {
        self::assertSame([], ContentProjectPublishingQueueListIndex::countsByProject([]));
        self::assertSame([], ContentProjectPublishingQueueListIndex::countsByProject([0, -3]));
    }

    public function test_handoff_moves_item_from_working_set_to_queue_and_return_moves_it_back(): void
    {
        $a = $this->task(1, 101);
        $this->task(1, 102);
        self::assertSame(0, $this->queue(1));
        self::assertSame(2, $this->workingSet(1));

        $this->handoff($a);
        self::assertSame(1, $this->queue(1));
        self::assertSame(1, $this->workingSet(1));

        $this->returnToProject($a);
        self::assertSame(0, $this->queue(1));
        self::assertSame(2, $this->workingSet(1));
    }

    public function test_published_items_move_from_queue_column_to_published_column(): void
    {
        $a = $this->task(1, 101);
        $b = $this->task(1, 102);
        $this->handoff($a);
        $this->handoff($b);
        $this->markPublished($a);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $b)->update(['publish_queue_status' => 'skipped']);

        // Queue = unpublished lifecycle only (skipped/needs attention stays); Published = confirmed.
        self::assertSame(1, $this->queue(1));
        self::assertSame(1, ContentProjectPublishingQueueListIndex::publishedCountsByProject([1])[1]);
        self::assertSame(0, $this->workingSet(1));
    }

    public function test_partially_and_fully_published_projects(): void
    {
        foreach ([101, 102, 103] as $article) {
            $id = $this->task(1, $article);
            $this->handoff($id);
            if ($article === 101) {
                $this->markPublished($id);
            }
        }
        foreach ([201, 202] as $article) {
            $id = $this->task(2, $article);
            $this->handoff($id);
            $this->markPublished($id);
        }
        // Status says published but no publisher success stamp → not confirmed (same as PQ classifier).
        $unconfirmed = $this->task(3, 301);
        $this->handoff($unconfirmed);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $unconfirmed)->update(['publish_queue_status' => 'published']);

        self::assertSame(
            [1 => ['queue' => 2, 'published' => 1], 2 => ['queue' => 0, 'published' => 2], 3 => ['queue' => 1, 'published' => 0]],
            ContentProjectPublishingQueueListIndex::splitCountsByProject([1, 2, 3]),
        );
    }

    public function test_article_on_published_and_unpublished_items_is_counted_once_as_published(): void
    {
        $a = $this->task(1, 101);
        $b = $this->task(1, 101);
        $this->handoff($a);
        $this->handoff($b);
        $this->markPublished($a);

        self::assertSame([1 => ['queue' => 0, 'published' => 1]], ContentProjectPublishingQueueListIndex::splitCountsByProject([1]));
    }

    public function test_legacy_publish_status_without_handoff_is_not_queue_membership(): void
    {
        // Legacy-import rows: publish_queue_status set, never handed to the queue.
        $this->task(1, 101, ['publish_queue_status' => 'published']);
        $this->task(1, 102, ['publish_queue_status' => 'skipped']);

        self::assertSame(0, $this->queue(1));
        self::assertSame(2, $this->workingSet(1));
    }

    public function test_multiple_queue_records_count_one_distinct_article(): void
    {
        $a = $this->task(1, 101);
        $this->handoff($a);
        foreach (['failed', 'retrying', 'published'] as $status) {
            DB::connection('omi_seo_ai')->table('seo_content_project_publish_attempts')->insert(['task_id' => $a, 'status' => $status]);
        }
        // Same article on two queued items of the project counts once.
        $dup = $this->task(1, 101);
        $this->handoff($dup);

        self::assertSame(1, $this->queue(1));
    }

    public function test_archived_cancelled_and_deleted_items_are_excluded(): void
    {
        $this->task(1, 101, ['publishing_queued_at' => now(), 'archived_at' => now()]);
        $this->task(1, 102, ['publishing_queued_at' => now(), 'status' => 'cancelled']);
        $this->task(1, 103, ['publishing_queued_at' => now(), 'deleted_at' => now()]);
        $this->task(1, 104, ['publishing_queued_at' => now()]);

        self::assertSame(1, $this->queue(1));
    }

    public function test_counts_are_disjoint_and_batched_in_one_query(): void
    {
        foreach ([1, 2, 3] as $projectId) {
            for ($i = 1; $i <= 4; $i++) {
                $id = $this->task($projectId, $projectId * 100 + $i);
                if ($i <= $projectId) {
                    $this->handoff($id);
                }
            }
        }

        // One data query for any number of projects (schema introspection of the existing
        // scopes is constant per request, not per project).
        $dataQueries = 0;
        DB::connection('omi_seo_ai')->listen(static function ($query) use (&$dataQueries): void {
            if (str_contains((string) $query->sql, 'from "seo_project_tasks"')) {
                $dataQueries++;
            }
        });
        $counts = ContentProjectPublishingQueueListIndex::countsByProject([1, 2, 3, 99]);
        self::assertSame(1, $dataQueries);
        self::assertSame([1 => 1, 2 => 2, 3 => 3, 99 => 0], $counts);

        foreach ([1, 2, 3] as $projectId) {
            $planned = SeoProjectTask::query()->where('project_id', $projectId)->planned()->count();
            self::assertSame($planned, $this->workingSet($projectId) + $counts[$projectId]);
        }
    }

    public function test_list_wires_sortable_column_after_edited_column(): void
    {
        $resource = (string) file_get_contents((string) (new ReflectionClass(SeoProjectResource::class))->getFileName());
        $list = (string) file_get_contents((string) (new ReflectionClass(ListSeoProjects::class))->getFileName());

        $edited = strpos($resource, "TextColumn::make('ops_reviewed_count')");
        $queue = strpos($resource, "TextColumn::make('ops_publishing_queue_count')");
        $published = strpos($resource, "TextColumn::make('ops_published_count')");
        $status = strpos($resource, "TextColumn::make('status')");
        self::assertNotFalse($edited);
        self::assertNotFalse($queue);
        self::assertNotFalse($published);
        self::assertTrue($edited < $queue && $queue < $published && $published < $status);
        self::assertStringContainsString("'ops_publishing_queue_count',", $list);
        self::assertStringContainsString("'ops_published_count',", $list);
        self::assertStringContainsString('ContentProjectPublishingQueueListIndex::splitCountsByProject($ids)', $list);
        // Click target lists every published article of the project (detail, canonical filter).
        self::assertStringContainsString("'workflow' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedDefinition::FILTER,", $resource);

        // Project detail badge uses the same definition (import must resolve at runtime).
        $readModel = (string) file_get_contents((string) (new ReflectionClass(
            \Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemOperationsReadModel::class,
        ))->getFileName());
        self::assertStringContainsString('use '.ContentProjectPublishingQueueListIndex::class.';', $readModel);
        self::assertStringContainsString('ContentProjectPublishingQueueListIndex::publishedCountsByProject([$projectId])', $readModel);
        // Published filter loads finished queue items too; stats stay working-set only.
        self::assertStringContainsString('$publishedView', $readModel);
        self::assertStringContainsString('static fn ($q) => $q->active(),', $readModel);

        // Editorial columns exclude the articles counted as published.
        $editorial = (string) file_get_contents((string) (new ReflectionClass(
            \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialListIndex::class,
        ))->getFileName());
        self::assertStringContainsString('ContentProjectPublishingQueueListIndex::observedPublishedArticleIds(', $editorial);

        foreach (['vi', 'en'] as $locale) {
            $lang = (string) file_get_contents(dirname(__DIR__, 3)."/seo-content-ai-compat/lang/{$locale}/filament.php");
            self::assertStringContainsString("'ops_publishing_queue' =>", $lang);
            self::assertStringContainsString("'ops_publishing_queue_hint' =>", $lang);
            self::assertStringContainsString("'ops_published_list' =>", $lang);
            self::assertStringContainsString("'ops_published_list_hint' =>", $lang);
        }
    }

    private function observed(int $articleId, ?string $status): void
    {
        DB::connection('omi_seo_ai')->table('wordpress_article_links')->insert([
            'article_id' => $articleId,
            'wp_post_id' => 9000 + $articleId,
            'observed_post_status' => $status,
        ]);
    }

    public function test_project_with_direct_and_queue_publishes_counts_every_published_article_once(): void
    {
        // Published through the Publishing Queue (stamp while queued, not observed yet).
        $viaQueue = $this->task(1, 101);
        $this->handoff($viaQueue);
        $this->markPublished($viaQueue);
        // Published directly (rewrite update in place): never queued, observed published.
        $this->task(1, 102, ['publish_queue_status' => 'published']);
        $this->observed(102, 'publish');
        // Scheduled on WordPress (`future`) is not actually published yet.
        $this->task(1, 103);
        $this->observed(103, 'future');
        // Queue-published then returned to the project: the stamp alone is no evidence, the
        // observed status is.
        $returned = $this->task(1, 104);
        $this->handoff($returned);
        $this->markPublished($returned);
        $this->returnToProject($returned);
        $this->observed(104, 'publish');
        // Not published: legacy leftover status, observed draft.
        $this->task(1, 105, ['publish_queue_status' => 'published']);
        $this->task(1, 106, ['publish_queue_status' => 'published']);
        $this->observed(106, 'draft');
        // Successful queue run, WordPress now shows draft (#88 case): queue history, not pending
        // queue work and not published — in neither column, history untouched.
        $draftInQueue = $this->task(1, 107);
        $this->handoff($draftInQueue);
        $this->markPublished($draftInQueue);
        $this->observed(107, 'draft');
        // In the queue lifecycle.
        $this->handoff($this->task(1, 108));
        // The same direct-published article on a second item counts once.
        $this->task(1, 102);

        self::assertSame([1 => ['queue' => 1, 'published' => 3]], ContentProjectPublishingQueueListIndex::splitCountsByProject([1]));
        self::assertSame(
            [102 => true, 104 => true],
            ContentProjectPublishingQueueListIndex::observedPublishedArticleIds(range(101, 108)),
        );
        self::assertSame('published', DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', $draftInQueue)->value('publish_queue_status'));

        // Disjoint with the editorial working set.
        $workingArticles = SeoProjectTask::query()->where('project_id', 1)->planned()->inContentProjectWorkingSet()
            ->pluck('article_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $editorialArticles = array_diff($workingArticles, array_keys(ContentProjectPublishingQueueListIndex::observedPublishedArticleIds($workingArticles)));
        sort($editorialArticles);
        self::assertSame([103, 105, 106], array_values($editorialArticles));
        // published + queue + editorial + queue history only (#107) = distinct articles.
        self::assertSame(8, 3 + 1 + count($editorialArticles) + 1);
    }

    public function test_statistics_published_rule_and_detail_editorial_filters(): void
    {
        $stat = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedStatistics::class;
        self::assertTrue($stat::isPublished(['observed_post_status' => 'publish']));
        self::assertFalse($stat::isPublished(['observed_post_status' => 'future', 'has_published_revision' => true]));
        self::assertFalse($stat::isPublished(['observed_post_status' => 'draft', 'publish_published_at' => '2026-12-09 03:48:05', 'publishing_queued_at' => '2026-12-01']));
        self::assertTrue($stat::isPublished(['publish_published_at' => '2026-12-09 03:48:05', 'publishing_queued_at' => '2026-12-01']));
        self::assertFalse($stat::isPublished(['publish_queue_status' => 'published']));

        // Detail cards/filters: a published article is never in an editorial bucket.
        $classifier = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOpsStateClassifier::class;
        $edited = ['editorial_status' => 'edited'];
        self::assertTrue($classifier::matchesSummaryFilter($edited, 'edited'));
        self::assertFalse($classifier::matchesSummaryFilter($edited + ['observed_post_status' => 'publish'], 'edited'));
        self::assertTrue($classifier::matchesSummaryFilter($edited + ['observed_post_status' => 'future'], 'edited'));
        self::assertTrue($classifier::matchesSummaryFilter($edited + ['observed_post_status' => 'publish'], 'published'));
        self::assertFalse($classifier::matchesSummaryFilter($edited + ['observed_post_status' => 'future'], 'published'));
    }

    public function test_queue_row_shows_current_wordpress_status_next_to_history(): void
    {
        $model = (new ReflectionClass(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueReadModel::class))->newInstanceWithoutConstructor();
        $detail = new \ReflectionMethod($model, 'retryAwareStatusDetail');
        $published = ['publish_state' => 'published', 'publish_status_detail' => 'Đã xuất bản 09/12/2026 10:48'];

        self::assertSame('Đã xuất bản 09/12/2026 10:48', $detail->invoke($model, $published + ['wp_current_status' => 'publish']));
        self::assertSame('Đã xuất bản 09/12/2026 10:48', $detail->invoke($model, $published + ['wp_current_status' => '']));
        self::assertSame(
            'Đã xuất bản 09/12/2026 10:48 · WordPress hiện tại: Bản nháp (không tính là đã xuất bản)',
            $detail->invoke($model, $published + ['wp_current_status' => 'draft']),
        );
        self::assertStringContainsString('Hẹn giờ, chưa hiển thị', $detail->invoke($model, $published + ['wp_current_status' => 'future']));
    }
}
