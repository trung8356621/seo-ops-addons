<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use App\Models\Site;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService;

/**
 * Research scope = the Owner's industry/website cluster: every website of the Owner bound to the same Industry
 * Context key. Reads the existing Industry Context binding; never mutates it.
 */
final class MarketResearchClusterResolver
{
    /** @var (callable(int): ?array<string, mixed>)|null */
    private $siteSource = null;

    /**
     * Tests replace the per-site source. Shape: {site_id, owner_id, domain, industry_context_key, industry_name,
     * core_revision_id, step0_ready}.
     */
    public function setSiteSource(?callable $source): void
    {
        $this->siteSource = $source;
    }

    /** @return array{site_id: int, owner_id: int, domain: ?string, industry_context_key: ?string, industry_name: ?string, core_revision_id: ?int, step0_ready: bool}|null */
    public function site(int $siteId): ?array
    {
        if ($siteId <= 0) {
            return null;
        }
        if ($this->siteSource !== null) {
            $row = ($this->siteSource)($siteId);

            return is_array($row) ? $this->normalize($row + ['site_id' => $siteId]) : null;
        }
        $site = Site::query()->find($siteId);
        if (! $site instanceof Site) {
            return null;
        }
        $status = app(IndustryContextNativeService::class)->siteStatus($siteId);

        return $this->normalize([
            'site_id' => $siteId,
            'owner_id' => (int) $site->user_id,
            'domain' => (string) $site->domain,
            'industry_context_key' => $status['industry_context_key'] ?? null,
            'industry_name' => $status['core_name'] ?? null,
            'core_revision_id' => $status['core_revision_id'] ?? null,
            'step0_ready' => (bool) ($status['step0_ready'] ?? false),
            'direction_confirmed_at' => $status['direction_confirmed_at'] ?? null,
        ]);
    }

    /**
     * Cluster that contains $siteId (or bound to $key), restricted to $scopeSiteIds and to the Owner.
     *
     * @param  list<int>  $scopeSiteIds
     * @return array{industry_context_key: string, name: string, owner_id: int, site_ids: list<int>, core_revision_id: ?int, step0_ready: bool, sites: list<array<string, mixed>>}|null
     */
    public function cluster(int $ownerId, array $scopeSiteIds, ?int $siteId = null, ?string $key = null): ?array
    {
        $scope = array_values(array_unique(array_filter(array_map('intval', $scopeSiteIds), static fn (int $id): bool => $id > 0)));
        sort($scope);
        $rows = [];
        foreach ($scope as $id) {
            $row = $this->site($id);
            if ($row !== null && ($ownerId <= 0 || $row['owner_id'] === $ownerId)) {
                $rows[$id] = $row;
            }
        }
        if ($siteId !== null && $siteId > 0) {
            $key = $rows[$siteId]['industry_context_key'] ?? null;
            $ownerId = $ownerId > 0 ? $ownerId : (int) ($rows[$siteId]['owner_id'] ?? 0);
        }
        $key = is_string($key) ? trim($key) : '';
        if ($key === '' || $ownerId <= 0) {
            return null;
        }
        $members = array_values(array_filter($rows, static fn (array $r): bool => $r['industry_context_key'] === $key && $r['owner_id'] === $ownerId));
        if ($members === []) {
            return null;
        }
        $revisions = array_values(array_unique(array_filter(array_map(static fn (array $r): ?int => $r['core_revision_id'], $members))));

        return [
            'industry_context_key' => $key,
            'name' => (string) ($members[0]['industry_name'] ?? $key),
            'owner_id' => $ownerId,
            'site_ids' => array_map(static fn (array $r): int => $r['site_id'], $members),
            'core_revision_id' => count($revisions) === 1 ? $revisions[0] : ($revisions === [] ? null : max($revisions)),
            'step0_ready' => array_filter($members, static fn (array $r): bool => ! $r['step0_ready']) === [],
            'sites' => $members,
        ];
    }

    /** @param array<string, mixed> $row */
    private function normalize(array $row): array
    {
        $key = isset($row['industry_context_key']) ? trim((string) $row['industry_context_key']) : '';

        return [
            'site_id' => (int) $row['site_id'],
            'owner_id' => (int) ($row['owner_id'] ?? 0),
            'domain' => isset($row['domain']) ? (string) $row['domain'] : null,
            'industry_context_key' => $key !== '' ? $key : null,
            'industry_name' => isset($row['industry_name']) ? (string) $row['industry_name'] : null,
            'core_revision_id' => isset($row['core_revision_id']) ? (int) $row['core_revision_id'] : null,
            'step0_ready' => (bool) ($row['step0_ready'] ?? false),
            'direction_confirmed_at' => isset($row['direction_confirmed_at']) && $row['direction_confirmed_at'] !== '' ? (string) $row['direction_confirmed_at'] : null,
        ];
    }
}
