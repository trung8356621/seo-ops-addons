<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;

/**
 * The one authoritative Content Planning Quarantine (Web SEO Audit + Desktop Content Plan).
 *
 * Identity = website + object (article | keyword); independent of Content Project and Plan lifecycles. A
 * quarantined object is left out of candidate statistics/selection only; website SEO statistics are untouched.
 * Nothing here deletes WordPress content: the list links to WordPress administration and the Manager deletes
 * there by hand. Restore is always manual.
 */
final class ContentQuarantineService
{
    /**
     * @param  list<int>  $objectIds
     * @return array{quarantined: int}
     */
    public function quarantine(
        int $siteId,
        string $objectType,
        array $objectIds,
        ?string $reason,
        ?int $actorId,
        string $source = SeoContentQuarantine::SOURCE_CONTENT_PLAN,
        ?int $planId = null,
    ): array {
        $this->assertType($objectType);
        $ids = $this->ids($objectIds);
        if ($siteId <= 0 || $ids === []) {
            return ['quarantined' => 0];
        }
        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 1000) : null;
        $count = 0;
        if ($objectType === SeoContentQuarantine::TYPE_KEYWORD) {
            $acceptance = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAcceptanceService::class);
            if ($source === SeoContentQuarantine::SOURCE_FOUNDATION) {
                // P1 / QĐ-3: an Agent-derived (Foundation) quarantine never touches a keyword the user restored.
                $protected = $acceptance->protectedIds($siteId, $ids);
                $ids = array_values(array_filter($ids, static fn (int $id): bool => ! isset($protected[$id])));
                if ($ids === []) {
                    return ['quarantined' => 0];
                }
            } else {
                $acceptance->unprotect($siteId, $ids); // a new user quarantine replaces the earlier restore decision
            }
        }
        DB::connection('omi_seo_ai')->transaction(function () use ($siteId, $objectType, $ids, $reason, $actorId, $source, $planId, &$count): void {
            foreach ($ids as $id) {
                $row = SeoContentQuarantine::query()
                    ->where('site_id', $siteId)->where('object_type', $objectType)->where('object_id', $id)
                    ->lockForUpdate()->first();
                if ($row instanceof SeoContentQuarantine) {
                    // Already quarantined: keep the original actor/time, refresh the reason when a new one is given.
                    if ($reason !== null && $reason !== $row->reason) {
                        $row->forceFill(['reason' => $reason])->save();
                    }
                } else {
                    SeoContentQuarantine::query()->create([
                        'site_id' => $siteId,
                        'object_type' => $objectType,
                        'object_id' => $id,
                        'reason' => $reason,
                        'source' => $source,
                        'content_plan_id' => $planId,
                        'created_by' => $actorId !== null && $actorId > 0 ? $actorId : null,
                    ]);
                }
                $count++;
            }
        });

        return ['quarantined' => $count];
    }

    /**
     * @param  list<int>  $objectIds
     * @return array{restored: int}
     */
    public function restore(int $siteId, string $objectType, array $objectIds, ?int $actorId = null): array
    {
        $this->assertType($objectType);
        $ids = $this->ids($objectIds);
        if ($siteId <= 0 || $ids === []) {
            return ['restored' => 0];
        }
        $restoredIds = SeoContentQuarantine::query()->where('site_id', $siteId)->where('object_type', $objectType)->whereIn('object_id', $ids)
            ->pluck('object_id')->map(static fn ($v): int => (int) $v)->all();
        $restored = (int) SeoContentQuarantine::query()
            ->where('site_id', $siteId)->where('object_type', $objectType)->whereIn('object_id', $ids)->delete();
        $protected = 0;
        if ($objectType === SeoContentQuarantine::TYPE_KEYWORD && $restoredIds !== []) {
            // P1 / QĐ-3: System Tag "Quarantine Protected" — written only here (a user restore). The accepted marker,
            // if any, is untouched, so a restored keyword never becomes Pending.
            $protected = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAcceptanceService::class)->protect($siteId, $restoredIds, $actorId);
        }

        return ['restored' => $restored, 'protected' => $protected];
    }

    /**
     * @return array<int, true>
     */
    public function idMap(int $siteId, string $objectType): array
    {
        $this->assertType($objectType);
        $ids = SeoContentQuarantine::query()->where('site_id', $siteId)->where('object_type', $objectType)
            ->pluck('object_id')->map(static fn ($v): int => (int) $v)->all();

        return array_fill_keys($ids, true);
    }

    /** Sub-select of quarantined object ids (for whereNotIn in candidate queries). */
    public function idSubquery(int $siteId, string $objectType): \Illuminate\Database\Query\Builder
    {
        return DB::connection('omi_seo_ai')->table('seo_content_quarantines')
            ->select('object_id')->where('site_id', $siteId)->where('object_type', $objectType);
    }

    public function count(int $siteId, string $objectType): int
    {
        return (int) SeoContentQuarantine::query()->where('site_id', $siteId)->where('object_type', $objectType)->count();
    }

    /**
     * Dedicated Quarantine list: identity, reason, website, WordPress admin link (no SEO-OPS editor, no delete).
     *
     * @param  list<int>  $siteIds
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $siteIds, ?string $objectType = null, int $page = 1, int $perPage = 50): array
    {
        $siteIds = $this->ids($siteIds);
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        if ($siteIds === []) {
            return ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage];
        }
        $q = SeoContentQuarantine::query()->whereIn('site_id', $siteIds);
        if ($objectType !== null && $objectType !== '') {
            $this->assertType($objectType);
            $q->where('object_type', $objectType);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $perPage)->get();

        $articleIds = $rows->where('object_type', SeoContentQuarantine::TYPE_ARTICLE)->pluck('object_id')->map(static fn ($v): int => (int) $v)->all();
        $keywordIds = $rows->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->pluck('object_id')->map(static fn ($v): int => (int) $v)->all();
        $articles = $articleIds === [] ? collect() : SeoArticle::query()->with('site')->whereIn('id', $articleIds)->get()->keyBy('id');
        $permalinks = $articleIds === [] ? [] : DB::connection('omi_seo_ai')->table('article_meta')
            ->whereIn('article_id', $articleIds)->where('meta_key', 'wp_permalink')->pluck('meta_value', 'article_id')->all();
        $phrases = $keywordIds === [] ? [] : DB::connection('omi_seo_ai')->table('keywords')->whereIn('id', $keywordIds)->pluck('phrase', 'id')->all();
        $domains = DB::connection(config('database.default'))->table('sites')->whereIn('id', $siteIds)->pluck('domain', 'id')->all();

        $items = [];
        foreach ($rows as $row) {
            $item = [
                'ref' => $row->object_type.':'.$row->object_id,
                'object_type' => (string) $row->object_type,
                'object_id' => (int) $row->object_id,
                'site_ref' => 'site:'.$row->site_id,
                'site_id' => (int) $row->site_id,
                'domain' => (string) ($domains[$row->site_id] ?? ''),
                'reason' => $row->reason,
                'source' => (string) $row->source,
                'created_by' => $row->created_by,
                'created_at' => $row->created_at?->toIso8601String(),
                'title' => null,
                'url' => null,
                'wp_admin_url' => null,
                'exists' => true,
            ];
            if ($row->object_type === SeoContentQuarantine::TYPE_ARTICLE) {
                $article = $articles->get((int) $row->object_id);
                $item['exists'] = $article instanceof SeoArticle;
                $item['title'] = $article?->title;
                $item['url'] = isset($permalinks[$row->object_id]) ? (string) $permalinks[$row->object_id] : null;
                $item['wp_admin_url'] = $article instanceof SeoArticle ? $this->wpAdminUrl($article) : null;
            } else {
                $item['title'] = isset($phrases[$row->object_id]) ? (string) $phrases[$row->object_id] : null;
                $item['exists'] = isset($phrases[$row->object_id]);
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    private function wpAdminUrl(SeoArticle $article): ?string
    {
        $svc = 'Omnichannel\\Addons\\WordPress\\Services\\WordPressArticleContentService';
        if (! class_exists($svc)) {
            return null;
        }
        try {
            return app($svc)->resolveWordPressAdminEditUrl($article);
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, [SeoContentQuarantine::TYPE_ARTICLE, SeoContentQuarantine::TYPE_KEYWORD], true)) {
            throw new \InvalidArgumentException('Unsupported quarantine object type: '.$type);
        }
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
    }
}
