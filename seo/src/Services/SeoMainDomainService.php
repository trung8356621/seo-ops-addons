<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services;

use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Models\Site;
use App\Models\SiteMeta;
use Illuminate\Support\Collection;

final class SeoMainDomainService
{
    public const META_KEY = 'seo_is_main';

    public function isMain(Site $site): bool
    {
        $primaryId = $this->primarySiteIdForOwner((int) $site->user_id);

        return $primaryId !== null && $primaryId === (int) $site->getKey();
    }

    public function setAsMain(Site|int $site): void
    {
        $site = $site instanceof Site ? $site : Site::query()->findOrFail((int) $site);

        $ownerId = (int) $site->user_id;

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            abort_unless($ownerId === SeoAccessControl::accountSiteOwnerId(), 403);
        }

        $this->clearPrimaryForOwner($ownerId);

        $site->metas()->updateOrCreate(
            ['meta_key' => self::META_KEY],
            ['meta_value' => '1'],
        );

        SeoAccessControl::setGlobalSiteId((int) $site->getKey());
    }

    /**
     * Mỗi user (manager) chỉ giữ một miền chính — dọn dữ liệu cũ trùng.
     */
    public function deduplicatePrimarySitesForVisibleOwners(): void
    {
        $query = Site::query()->select('user_id')->distinct();

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        foreach ($query->pluck('user_id') as $ownerId) {
            if ($ownerId !== null && (int) $ownerId > 0) {
                $this->ensureSinglePrimaryForOwner((int) $ownerId);
            }
        }
    }

    public function resolveMainSite(): ?Site
    {
        $globalId = SeoAccessControl::globalSiteId();
        if ($globalId !== null && $globalId > 0) {
            $site = Site::query()->find($globalId);
            if ($site instanceof Site) {
                return $site;
            }
        }

        $userId = SeoAccessControl::shouldScopeToAccountOwner()
            ? SeoAccessControl::accountSiteOwnerId()
            : (int) auth()->id();

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $primaryId = $this->primarySiteIdForOwner($userId);
            if ($primaryId !== null) {
                return Site::query()->find($primaryId);
            }

            return Site::query()->where('user_id', $userId)->orderBy('id')->first();
        }

        $primaryId = $this->primarySiteIdForOwner($userId);
        if ($primaryId !== null) {
            return Site::query()->find($primaryId);
        }

        return Site::query()->orderBy('id')->first();
    }

    public function resolveMainSiteId(): ?int
    {
        $site = $this->resolveMainSite();

        return $site !== null ? (int) $site->id : null;
    }

    public function resolveMainSiteLabel(): string
    {
        $site = $this->resolveMainSite();
        if ($site === null) {
            return 'Chưa có miền chính';
        }

        return trim((string) $site->domain) ?: ('Site #'.$site->id);
    }

    public function primarySiteIdForOwner(int $ownerId): ?int
    {
        if ($ownerId <= 0) {
            return null;
        }

        $this->ensureSinglePrimaryForOwner($ownerId);

        $siteIds = Site::query()->where('user_id', $ownerId)->pluck('id');
        if ($siteIds->isEmpty()) {
            return null;
        }

        $primarySiteId = SiteMeta::query()
            ->where('meta_key', self::META_KEY)
            ->where('meta_value', '1')
            ->whereIn('site_id', $siteIds)
            ->orderBy('site_id')
            ->value('site_id');

        return $primarySiteId !== null ? (int) $primarySiteId : null;
    }

    /**
     * Agent / Native Manager Primary Domain context from existing Domain List Main (seo_is_main).
     * Never invents a Main. Never reveals a Main Domain outside $allowedSiteIds.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array{
     *   status: 'configured'|'not_configured'|'out_of_scope'|'unavailable',
     *   source: string,
     *   primary_site_id: ?int,
     *   primary_domain: ?string,
     *   current_site_id: ?int,
     *   current_site_is_primary: ?bool,
     *   sites: list<array{site_id: int, site_ref: string, domain: ?string, role: 'main'|'supporting', status: ?string, is_primary_domain: bool}>
     * }
     */
    public function scopedEcosystem(int $accountOwnerId, array $allowedSiteIds, ?int $currentSiteId = null): array
    {
        $allowed = array_values(array_unique(array_filter(array_map('intval', $allowedSiteIds), static fn (int $id): bool => $id > 0)));
        $empty = [
            'status' => 'unavailable',
            'source' => self::META_KEY,
            'primary_site_id' => null,
            'primary_domain' => null,
            'current_site_id' => $currentSiteId !== null && $currentSiteId > 0 ? $currentSiteId : null,
            'current_site_is_primary' => null,
            'sites' => [],
        ];
        if ($accountOwnerId <= 0) {
            return $empty;
        }

        $primaryId = $this->primarySiteIdForOwner($accountOwnerId);
        if ($primaryId === null) {
            return array_merge($empty, [
                'status' => 'not_configured',
                'sites' => $this->scopedSiteRoles($accountOwnerId, $allowed, null),
            ]);
        }

        $inScope = in_array($primaryId, $allowed, true);
        $primaryDomain = null;
        if ($inScope) {
            $primarySite = Site::query()->find($primaryId);
            $primaryDomain = $primarySite instanceof Site ? (string) $primarySite->domain : null;
        }

        $currentIsPrimary = null;
        if ($currentSiteId !== null && $currentSiteId > 0 && in_array($currentSiteId, $allowed, true)) {
            $currentIsPrimary = $currentSiteId === $primaryId;
        }

        return [
            'status' => $inScope ? 'configured' : 'out_of_scope',
            'source' => self::META_KEY,
            'primary_site_id' => $inScope ? $primaryId : null,
            'primary_domain' => $inScope ? ($primaryDomain !== '' ? $primaryDomain : null) : null,
            'current_site_id' => $currentSiteId !== null && $currentSiteId > 0 ? $currentSiteId : null,
            'current_site_is_primary' => $currentIsPrimary,
            'sites' => $this->scopedSiteRoles($accountOwnerId, $allowed, $inScope ? $primaryId : null),
            'note' => $inScope
                ? 'Primary Domain is strategic context from Domain List Main; Industry Group is separate shared industry knowledge.'
                : 'Primary Domain is configured for this account but outside the current Agent authorized site scope.',
        ];
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @return list<array{site_id: int, site_ref: string, domain: ?string, role: 'main'|'supporting', status: ?string, is_primary_domain: bool}>
     */
    private function scopedSiteRoles(int $accountOwnerId, array $allowedSiteIds, ?int $primaryId): array
    {
        if ($allowedSiteIds === []) {
            return [];
        }
        $rows = Site::query()
            ->where('user_id', $accountOwnerId)
            ->whereIn('id', $allowedSiteIds)
            ->orderBy('id')
            ->get(['id', 'domain', 'status']);
        $out = [];
        foreach ($rows as $site) {
            $id = (int) $site->id;
            $isMain = $primaryId !== null && $id === $primaryId;
            $out[] = [
                'site_id' => $id,
                'site_ref' => 'site:'.$id,
                'domain' => $site->domain !== null && $site->domain !== '' ? (string) $site->domain : null,
                'role' => $isMain ? 'main' : 'supporting',
                'status' => $site->status !== null ? (string) $site->status : null,
                'is_primary_domain' => $isMain,
            ];
        }

        return $out;
    }

    private function clearPrimaryForOwner(int $ownerId): void
    {
        $siteIds = Site::query()->where('user_id', $ownerId)->pluck('id');
        if ($siteIds->isEmpty()) {
            return;
        }

        SiteMeta::query()
            ->whereIn('site_id', $siteIds)
            ->where('meta_key', self::META_KEY)
            ->delete();
    }

    private function ensureSinglePrimaryForOwner(int $ownerId): void
    {
        $siteIds = Site::query()->where('user_id', $ownerId)->pluck('id');
        if ($siteIds->isEmpty()) {
            return;
        }

        /** @var Collection<int, int> $primarySiteIds */
        $primarySiteIds = SiteMeta::query()
            ->where('meta_key', self::META_KEY)
            ->where('meta_value', '1')
            ->whereIn('site_id', $siteIds)
            ->orderBy('site_id')
            ->pluck('site_id')
            ->map(static fn ($id): int => (int) $id);

        if ($primarySiteIds->count() <= 1) {
            return;
        }

        $keepId = $primarySiteIds->first();
        $removeIds = $primarySiteIds->slice(1)->values();

        SiteMeta::query()
            ->where('meta_key', self::META_KEY)
            ->whereIn('site_id', $removeIds)
            ->delete();
    }
}
