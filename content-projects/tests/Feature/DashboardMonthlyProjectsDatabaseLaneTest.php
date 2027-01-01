<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectQueueHealthService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\OperationalLandingDashboardReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Operations\ContentProjectOpsDashboardService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Operations\ContentProjectPublishAnalyticsService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Statistics\UserStatisticsReadModel;
use Omnichannel\Addons\ContentProjects\Tests\Support\AgentRunLane;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/AgentRunLane.php';

/**
 * A monthly project covers several websites and has no site_id of its own: the Dashboard and the screens next to it count its
 * tasks by the website of each task, and never those of another account.
 */
#[Group('pgsql')]
final class DashboardMonthlyProjectsDatabaseLaneTest extends TestCase
{
    use AgentRunLane;

    private const A = 990071;

    private const B = 990072;

    private const OTHER = 990073;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1).');
        }
        parent::setUp();
        $this->lane();
        $this->travelTo('2027-01-15 05:00:00');
        $this->owner = $this->person('Dash Owner');
        $this->websites([self::A => 'dash-a.test', self::B => 'dash-b.test'], $this->owner);
        $this->websites([self::OTHER => 'dash-other.test'], $this->person('Dash Other'));
        $this->actingAs(User::query()->findOrFail($this->owner));
    }

    protected function tearDown(): void
    {
        $this->laneDown();
        parent::tearDown();
    }

    /** @param array<string, mixed> $more */
    private function project(?int $site, string $month = '2027-01-01', array $more = []): int
    {
        return (int) DB::connection('omi_seo_ai')->table('seo_projects')->insertGetId($more + ['user_id' => $this->owner, 'site_id' => $site, 'month' => $month, 'name' => 'project', 'status' => 'pending', 'kind' => 'monthly', 'total_tasks' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $more */
    private function task(int $project, ?int $site, array $more = [], string $review = 'draft'): int
    {
        $db = DB::connection('omi_seo_ai');
        $article = (int) $db->table('articles')->insertGetId(['user_id' => $this->owner, 'site_id' => $site ?? self::A, 'title' => 'Bài', 'slug' => uniqid('bai-'), 'review_status' => $review, 'created_at' => now(), 'updated_at' => now()]);

        return (int) $db->table('seo_project_tasks')->insertGetId($more + ['project_id' => $project, 'site_id' => $site, 'article_id' => $article, 'keyword' => 'k', 'title' => 't', 'source_content' => 'keyword', 'type' => 'create', 'status' => 'completed', 'target_date' => '2027-01-01', 'planning_month' => '2027-01-01', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function dashboard(): array
    {
        return app(OperationalLandingDashboardReadModel::class)->managerPlanner();
    }

    public function test_monthly_projects_without_a_website_of_their_own_are_counted(): void
    {
        $this->assertFalse($this->dashboard()['month_has_projects'], 'nothing yet: the message is right');

        $monthly = $this->project(null);
        $this->task($monthly, self::A);
        $this->task($monthly, self::B);
        $this->task($monthly, self::B, [], 'approved');
        $this->task($monthly, self::A, ['status' => 'pending']);
        $single = $this->project(self::A);
        $this->task($single, self::A);
        $this->task($single, null); // an old task without a website takes the one of its project

        $d = $this->dashboard();
        $this->assertTrue($d['month_has_projects']);
        $this->assertSame([6, 5, 4, 1], [$d['month_progress']['total'], $d['month_progress']['written'], $d['month_progress']['pending_review'], $d['month_progress']['approved']]);
        $this->assertSame([4, 1], [$d['kpis']['needs_review'], $d['kpis']['approved']]);
    }

    public function test_the_queue_and_its_errors_agree_between_the_dashboard_and_the_queue_page(): void
    {
        $monthly = $this->project(null);
        $this->task($monthly, self::A, ['publishing_queued_at' => now(), 'publish_queue_status' => 'failed'], 'approved');
        $this->task($monthly, self::B, ['publishing_queued_at' => now(), 'publish_queue_status' => 'waiting', 'scheduled_publish_at' => now()->addHour()], 'approved');
        $this->task($monthly, self::B, ['status' => 'failed']);

        $d = $this->dashboard();
        $this->assertSame([1, 1], [$d['kpis']['publish_errors'], $d['kpis']['scheduled_today']]);
        $this->assertCount(2, $d['publish_queue']);
        $this->assertCount(2, app(ContentProjectPublishingQueueReadModel::class)->forHub(null)['rows']);
        $this->assertSame(1, app(ContentProjectQueueHealthService::class)->snapshot([self::A])['failed']);
        $this->assertSame(0, app(ContentProjectQueueHealthService::class)->snapshot([self::B])['failed']);
        $this->assertSame(1, app(ContentProjectOpsDashboardService::class)->snapshot([self::B])['ai']['failed']);
        $analytics = app(ContentProjectPublishAnalyticsService::class)->snapshot([self::A, self::B]);
        $this->assertSame(1, $analytics['overall']['total']);
    }

    public function test_another_account_the_draft_pool_and_other_months_stay_out(): void
    {
        $shared = $this->project(null);
        $this->task($shared, self::A);
        $this->task($shared, self::OTHER, ['publishing_queued_at' => now(), 'publish_queue_status' => 'failed']);
        $this->task($shared, self::OTHER);
        $this->task($this->project(null), self::OTHER);
        $this->task($this->project(self::A, '2027-01-01', ['archived_at' => now()]), self::A);
        $this->project(self::A, '2027-01-01', ['status' => SeoProject::STATUS_DRAFT]);

        $d = $this->dashboard();
        $this->assertSame([1, 1, 0], [$d['month_progress']['total'], $d['kpis']['needs_review'], $d['kpis']['publish_errors']]);
        $this->assertSame([], app(ContentProjectPublishingQueueReadModel::class)->forHub(null)['rows']);

        DB::connection('omi_seo_ai')->table('seo_projects')->where('id', $shared)->update(['month' => '2026-12-01']);
        $this->assertFalse($this->dashboard()['month_has_projects'], 'only the draft pool and another account are left in January');
    }

    public function test_reviews_by_person_count_monthly_projects(): void
    {
        $writer = $this->person('Dash Writer', User::ROLE_STAFF, $this->owner);
        app(\App\Core\Permissions\SeoRoleAssignment::class)->assign(User::query()->findOrFail($writer), User::SEO_ROLE_CONTENT_MANAGER);
        $monthly = $this->project(null, '2027-01-01', ['user_id' => $writer]);
        $this->task($monthly, self::B);
        $this->task($monthly, self::OTHER);

        $this->assertSame(1, app(UserStatisticsReadModel::class)->build('2027-01')['kpis']['waiting_review'] ?? null);
    }
}
