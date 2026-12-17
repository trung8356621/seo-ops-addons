<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;

/**
 * Picker catalog for Planning UI. IDs stay internal. Failures are local and logged.
 */
final class PlanningCatalogService
{
    public function __construct(
        private readonly ContentPlanCandidateService $candidates,
        private readonly PlanningCapacityService $capacity,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function catalog(int $ownerId, array $siteIds, string $month): array
    {
        return [
            'sites' => $this->sites($siteIds),
            'writers' => $this->capacity->snapshot($ownerId, $month)['writers'] ?? [],
            'topics' => $this->topics($siteIds),
            'idea_groups' => $this->ideaGroups($ownerId),
        ];
    }

    /** @param list<int> $siteIds @return list<array{id:int,domain:string}> */
    public function sites(array $siteIds): array
    {
        try {
            return Site::query()->whereIn('id', $siteIds)->orderBy('domain')->get(['id', 'domain'])
                ->map(static fn ($s): array => ['id' => (int) $s->id, 'domain' => (string) $s->domain])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('planning.catalog.sites_failed', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Không đọc được danh sách website: '.$e->getMessage());
        }
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function searchKeywords(array $siteIds, int $siteId, string $query, int $limit = 30): array
    {
        $this->assertSite($siteIds, $siteId);
        $query = trim($query);
        try {
            return $this->candidates->newCandidates($siteId, null, max(1, min(50, $limit)));
        } catch (\Throwable $e) {
            Log::warning('planning.catalog.keyword_candidates_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);
        }
        if (! Schema::connection('omi_seo_ai')->hasTable('keywords')) {
            throw new \RuntimeException('Bảng keyword chưa sẵn sàng.');
        }
        $q = DB::connection('omi_seo_ai')->table('keywords')->orderBy('phrase')->limit(max(1, min(50, $limit)));
        if ($query !== '') {
            $q->where('phrase', 'like', '%'.$query.'%');
        }

        return $q->get(['id', 'phrase'])->map(static fn ($r): array => [
            'object_type' => 'keyword',
            'object_id' => (int) $r->id,
            'phrase' => (string) $r->phrase,
            'site_id' => $siteId,
            'source' => 'keyword_dictionary',
        ])->all();
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function searchArticles(array $siteIds, int $siteId, string $query, int $limit = 30): array
    {
        $this->assertSite($siteIds, $siteId);
        try {
            $rows = $this->candidates->rewriteCandidates($siteId, null, 'outside_projects', max(1, min(50, $limit)));
            $query = mb_strtolower(trim($query));
            if ($query === '') {
                return $rows;
            }

            return array_values(array_filter($rows, static fn (array $r): bool => str_contains(mb_strtolower((string) ($r['title'] ?? '')), $query)));
        } catch (\Throwable $e) {
            Log::warning('planning.catalog.article_candidates_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);
        }
        if (! Schema::connection('omi_seo_ai')->hasTable('articles')) {
            throw new \RuntimeException('Bảng bài viết chưa sẵn sàng.');
        }
        $q = DB::connection('omi_seo_ai')->table('articles')->where('site_id', $siteId)->orderByDesc('id')->limit(max(1, min(50, $limit)));
        if (trim($query) !== '') {
            $q->where('title', 'like', '%'.trim($query).'%');
        }

        return $q->get(['id', 'title', 'site_id'])->map(static fn ($r): array => [
            'object_type' => 'article',
            'object_id' => (int) $r->id,
            'title' => (string) $r->title,
            'site_id' => (int) $r->site_id,
            'source' => 'article_table',
        ])->all();
    }

    /** @param list<int> $siteIds @return list<array<string, mixed>> */
    public function topics(array $siteIds, ?int $siteId = null): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_topics')) {
            return [];
        }
        $ids = $siteId ? array_values(array_intersect($siteIds, [$siteId])) : $siteIds;
        try {
            return DB::connection('omi_seo_ai')->table('seo_topics')
                ->whereIn('site_id', $ids)
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'site_id', 'name'])
                ->map(static fn ($r): array => ['id' => (int) $r->id, 'site_id' => (int) $r->site_id, 'name' => (string) ($r->name ?? '')])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('planning.catalog.topics_failed', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Không đọc được Topic: '.$e->getMessage());
        }
    }

    /** @return list<array<string, mixed>> */
    public function ideaGroups(int $ownerId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_content_project_idea_groups')) {
            return [];
        }
        try {
            return DB::connection('omi_seo_ai')->table('seo_content_project_idea_groups')
                ->where('owner_user_id', $ownerId)
                ->orderBy('sort_order')
                ->get(['id', 'name', 'is_system'])
                ->map(static fn ($r): array => ['id' => (int) $r->id, 'name' => (string) $r->name, 'is_system' => (bool) $r->is_system])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('planning.catalog.idea_groups_failed', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Không đọc được nhóm Idea: '.$e->getMessage());
        }
    }

    /** @param list<int> $siteIds */
    private function assertSite(array $siteIds, int $siteId): void
    {
        if (! in_array($siteId, $siteIds, true)) {
            throw new \InvalidArgumentException('Website ngoài phạm vi.');
        }
    }
}
