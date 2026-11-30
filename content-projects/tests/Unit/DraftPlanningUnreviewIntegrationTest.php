<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectSeoAuditPlanner;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Tests\TestCase;

/**
 * DB-backed Draft "Hủy duyệt". Default: in-memory SQLite with a minimal task schema;
 * SEO_TEST_USE_MYSQL=true runs against the disposable *_test MySQL DB. Rolled back either way.
 */
final class DraftPlanningUnreviewIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    protected $connectionsToTransact = ['omi_seo_ai'];

    private bool $useMysql = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMysql = filter_var(env('SEO_TEST_USE_MYSQL', false), FILTER_VALIDATE_BOOL);
        if (! $this->useMysql) {
            $this->createSqliteSchema();
        }
        if (! Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'planning_reviewed_at')) {
            $this->fail('planning_reviewed_at column missing.');
        }

        $user = new User;
        $user->forceFill(['id' => 93999, 'role' => User::ROLE_OWNER, 'name' => 'unreview-test', 'email' => 'unreview-test@example.test']);
        $user->exists = true;
        $this->actingAs($user);
    }

    public function test_bulk_unreview_only_affects_selected_reviewed_items_and_keeps_data(): void
    {
        $draft = $this->createDraft();
        $a = $this->createTask($draft, 'a', true);
        $b = $this->createTask($draft, 'b', true);
        $c = $this->createTask($draft, 'c', true);      // reviewed, NOT selected
        $u = $this->createTask($draft, 'u', false);     // unreviewed, selected
        $before = $this->snapshot([$a, $b, $c, $u]);

        self::assertSame(3, $this->reviewedCount($draft));

        $page = new ContentProjectSeoAuditPlanner;
        $page->project = $draft;
        $res = $page->markUnreviewedSelected([$a, $b, $u]);

        self::assertTrue($res['ok']);
        self::assertEqualsCanonicalizing([$a, $b], $res['unreviewed_ids']);

        foreach ([$a, $b] as $id) {
            $t = SeoProjectTask::query()->findOrFail($id);
            self::assertNull($t->planning_reviewed_at);
            self::assertNull($t->planning_reviewed_by);
        }
        $tc = SeoProjectTask::query()->findOrFail($c);
        self::assertNotNull($tc->planning_reviewed_at);
        self::assertSame($before[$c]['planning_reviewed_by'], $tc->planning_reviewed_by);
        self::assertNull(SeoProjectTask::query()->findOrFail($u)->planning_reviewed_at);

        // Brief / keyword / title / everything else untouched.
        $after = $this->snapshot([$a, $b, $c, $u]);
        foreach ($after as $id => $row) {
            unset($row['planning_reviewed_at'], $row['planning_reviewed_by'], $row['updated_at']);
            $orig = $before[$id];
            unset($orig['planning_reviewed_at'], $orig['planning_reviewed_by'], $orig['updated_at']);
            self::assertSame($orig, $row, 'Task '.$id.' data changed');
        }

        // Split eligibility follows the review flag (only $c remains splittable).
        self::assertSame(1, $this->reviewedCount($draft));
    }

    public function test_bulk_unreview_ignores_other_project_and_noop_selection(): void
    {
        $draft = $this->createDraft();
        $other = $this->createDraft();
        $foreign = $this->createTask($other, 'f', true);
        $unrev = $this->createTask($draft, 'n', false);

        $page = new ContentProjectSeoAuditPlanner;
        $page->project = $draft;
        $res = $page->markUnreviewedSelected([$foreign, $unrev]);

        self::assertFalse($res['ok']);
        self::assertSame([], $res['unreviewed_ids']);
        self::assertNotNull(SeoProjectTask::query()->findOrFail($foreign)->planning_reviewed_at);
    }

    public function test_per_row_toggle_reverts_to_unreviewed_and_back(): void
    {
        $draft = $this->createDraft();
        $id = $this->createTask($draft, 'row', true);
        $before = $this->snapshot([$id])[$id];

        $page = new ContentProjectSeoAuditPlanner;
        $page->project = $draft;

        $page->setPlanningReviewed($id, false);
        $t = SeoProjectTask::query()->findOrFail($id);
        self::assertNull($t->planning_reviewed_at);
        self::assertNull($t->planning_reviewed_by);
        self::assertSame($before['keyword'], $t->keyword);
        self::assertSame($before['title'], $t->title);
        self::assertSame($before['description'], $t->description);

        $page->setPlanningReviewed($id, true);
        $t->refresh();
        self::assertNotNull($t->planning_reviewed_at);
        self::assertSame(93999, (int) $t->planning_reviewed_by);
    }

    private function reviewedCount(SeoProject $draft): int
    {
        if ($this->useMysql) {
            return app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SplitDraftContentProjectService::class)
                ->currentReviewedDraftItemCount($draft);
        }

        // Same eligibility rule Split uses: planning_reviewed_at IS NOT NULL.
        return SeoProjectTask::query()
            ->where('project_id', (int) $draft->id)
            ->whereNotNull('planning_reviewed_at')
            ->count();
    }

    private function createSqliteSchema(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_projects')) {
            $schema->create('seo_projects', function (\Illuminate\Database\Schema\Blueprint $t): void {
                $t->id();
                $t->string('name')->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->unsignedBigInteger('site_id')->nullable();
                $t->date('month')->nullable();
                $t->string('status')->nullable();
                $t->string('kind')->nullable();
                $t->integer('total_tasks')->default(0);
                $t->timestamps();
            });
        }
        if (! $schema->hasTable('seo_project_tasks')) {
            $schema->create('seo_project_tasks', function (\Illuminate\Database\Schema\Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('project_id');
                $t->unsignedBigInteger('site_id')->nullable();
                $t->unsignedBigInteger('article_id')->nullable();
                $t->string('type')->nullable();
                $t->text('source_content')->nullable();
                $t->string('keyword')->nullable();
                $t->string('title')->nullable();
                $t->text('description')->nullable();
                $t->string('post_type')->nullable();
                $t->date('target_date')->nullable();
                $t->string('status')->nullable();
                $t->string('rewrite_mode')->nullable();
                $t->timestamp('planning_reviewed_at')->nullable();
                $t->unsignedBigInteger('planning_reviewed_by')->nullable();
                $t->timestamp('archived_at')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
    }

    private function createDraft(): SeoProject
    {
        return SeoProject::query()->create([
            'name' => 'Draft unreview test '.uniqid(),
            'user_id' => 93901,
            'site_id' => 94901,
            'month' => '2026-12-01',
            'status' => SeoProject::STATUS_DRAFT,
            'kind' => SeoProject::KIND_MONTHLY,
            'total_tasks' => 0,
        ]);
    }

    private function createTask(SeoProject $project, string $token, bool $reviewed): int
    {
        $token = 'unrev-'.$token.'-'.uniqid();

        return (int) SeoProjectTask::query()->create([
            'project_id' => (int) $project->id,
            'site_id' => (int) $project->site_id,
            'type' => SeoProjectTask::TYPE_CREATE,
            'source_content' => $token,
            'keyword' => $token,
            'title' => 'Title '.$token,
            'description' => 'Content Brief '.$token,
            'post_type' => SeoProjectTask::POST_TYPE_ARTICLE,
            'target_date' => '2026-12-01',
            'status' => SeoProjectTask::STATUS_PENDING,
            'rewrite_mode' => SeoProjectTask::REWRITE_MODE_KEYWORD,
            'planning_reviewed_at' => $reviewed ? now() : null,
            'planning_reviewed_by' => $reviewed ? 777 : null,
        ])->id;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function snapshot(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = (array) \Illuminate\Support\Facades\DB::connection('omi_seo_ai')
                ->table('seo_project_tasks')->where('id', $id)->first();
        }

        return $out;
    }
}
