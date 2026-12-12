<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;

/**
 * KF Architecture Revision P1/P2 — per-website Keyword Foundation markers in `keyword_meta` (QĐ-3, QĐ-4a, QĐ-4b).
 *
 * - accepted  (`kf.{site}.accepted` = run_ref): the keyword belongs to a Verified Keyword Audit snapshot. Independent of
 *   Quarantine. Written only by verify() of a snapshot run or by an explicit Pending merge — never backfilled.
 * - protected (`kf.{site}.quarantine_protected` = {at, by}): System Tag "Quarantine Protected", written only when a
 *   user restores the keyword from Quarantine. No Agent/Provider path can write it.
 *
 * Pending = keyword in the website's Audit workload, without the accepted marker, while the website has a baseline
 * (at least one accepted keyword in its inventory). Before the first Verify nothing is Pending.
 *
 * Every lookup is keyed (keyword_id, meta_key) so it uses the existing UNIQUE(keyword_id, meta_key) index; nothing
 * scans keyword_meta by meta_key alone. Statistics sync (volume, GSC, …) never touches these keys.
 */
final class FoundationAcceptanceService
{
    private const C = 'omi_seo_ai';

    private const CHUNK = 500;

    public function acceptedKey(int $siteId): string
    {
        return KeywordMetaKey::siteFoundationAccepted($siteId);
    }

    public function protectedKey(int $siteId): string
    {
        return KeywordMetaKey::siteQuarantineProtected($siteId);
    }

    /** True once a Verified snapshot exists for the website (starts from the website inventory, keyed lookup). */
    public function hasBaseline(int $siteId): bool
    {
        if ($siteId <= 0) {
            return false;
        }
        $key = $this->acceptedKey($siteId);

        return app(FoundationInventoryQuery::class)->baseQuery($siteId, null)
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('keyword_meta as kfa')
                ->whereColumn('kfa.keyword_id', 'keywords.id')->where('kfa.meta_key', $key))
            ->exists();
    }

    /**
     * Restrict a query to keywords that carry (or lack) the accepted marker of the website.
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  T  $query
     * @return T
     */
    public function whereAccepted($query, int $siteId, string $keywordColumn, bool $accepted = true)
    {
        $key = $this->acceptedKey($siteId);
        $sub = static fn ($q) => $q->selectRaw('1')->from('keyword_meta as kfa')
            ->whereColumn('kfa.keyword_id', $keywordColumn)->where('kfa.meta_key', $key);

        return $accepted ? $query->whereExists($sub) : $query->whereNotExists($sub);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    public function acceptedIds(int $siteId, array $ids): array
    {
        return $this->withKey($this->acceptedKey($siteId), $ids);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    public function protectedIds(int $siteId, array $ids): array
    {
        return $this->withKey($this->protectedKey($siteId), $ids);
    }

    /** @param  list<int>  $ids */
    public function markAccepted(int $siteId, array $ids, string $runRef): int
    {
        return $this->write($this->acceptedKey($siteId), $ids, mb_substr($runRef, 0, 60));
    }

    /**
     * Remove the accepted marker this run wrote (Reopen Review un-verifies the run). Markers from other runs stay.
     *
     * @param  list<int>  $ids  keyword ids of the run (keeps the lookup keyed)
     */
    public function unmarkAcceptedRun(int $siteId, array $ids, string $runRef): int
    {
        $n = 0;
        foreach (array_chunk($this->ids($ids), self::CHUNK) as $chunk) {
            $n += DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $chunk)
                ->where('meta_key', $this->acceptedKey($siteId))->where('meta_value', $runRef)->delete();
        }

        return $n;
    }

    /** @param  list<int>  $ids */
    public function protect(int $siteId, array $ids, ?int $actorId): int
    {
        $value = json_encode(['at' => now()->toIso8601String(), 'by' => $actorId !== null && $actorId > 0 ? $actorId : null], JSON_UNESCAPED_SLASHES);

        return $this->write($this->protectedKey($siteId), $ids, (string) $value);
    }

    /** @param  list<int>  $ids */
    public function unprotect(int $siteId, array $ids): int
    {
        $n = 0;
        foreach (array_chunk($this->ids($ids), self::CHUNK) as $chunk) {
            $n += DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $chunk)
                ->where('meta_key', $this->protectedKey($siteId))->delete();
        }

        return $n;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function withKey(string $key, array $ids): array
    {
        $out = [];
        foreach (array_chunk($this->ids($ids), self::CHUNK) as $chunk) {
            foreach (DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $chunk)->where('meta_key', $key)->pluck('keyword_id') as $id) {
                $out[(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * Idempotent per (keyword_id, meta_key): delete + insert in one transaction (portable; no upsert dependency).
     *
     * @param  list<int>  $ids
     */
    private function write(string $key, array $ids, string $value): int
    {
        $ids = $this->ids($ids);
        if ($ids === []) {
            return 0;
        }
        $now = now();
        DB::connection(self::C)->transaction(function () use ($ids, $key, $value, $now): void {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $chunk)->where('meta_key', $key)->delete();
                DB::connection(self::C)->table('keyword_meta')->insert(array_map(static fn (int $id): array => [
                    'keyword_id' => $id, 'meta_key' => $key, 'meta_value' => $value, 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
        });

        return count($ids);
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
    }
}
