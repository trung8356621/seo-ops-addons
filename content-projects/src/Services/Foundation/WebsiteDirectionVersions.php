<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Website Direction lifecycle (Prepare decision lifecycle, phase 3).
 *
 *  - Every Owner confirmation that changes a website's direction is a new immutable version; the previous one is
 *    superseded and kept. seo_site_foundations.group_direction* remains the cache of the version in effect.
 *  - New Market Research never changes or invalidates a direction. It opens an impact review: the Owner either
 *    keeps the current direction on the new research (a "kept" provenance link, no new version) or confirms a
 *    changed direction (a new version based on the new snapshot).
 *  - Review state per website: none (no approved research) · current (confirmed on the current snapshot) ·
 *    kept (Owner kept it on the current snapshot) · review_suggested (current snapshot is newer than the research
 *    the direction was last confirmed or kept on).
 */
final class WebsiteDirectionVersions
{
    private const C = 'omi_seo_ai';

    public const REVIEW_STATES = ['none', 'current', 'kept', 'review_suggested'];

    public static function ready(): bool
    {
        try {
            return Schema::connection(self::C)->hasTable('seo_website_direction_versions');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Records an Owner confirmation. Same content as the version in effect: no new version (the confirmation is a
     * "keep" on the given research). Otherwise version N+1, N superseded.
     *
     * @param  list<array<string, mixed>>|null  $criteria
     * @param  list<string>|null  $periodPriorities
     * @param  list<string>  $dependsOnGaps
     * @return array{version: ?int, created: bool}
     */
    public function record(int $siteId, ?string $key, string $direction, ?array $criteria, ?array $periodPriorities, ?string $snapshotRef, array $dependsOnGaps, int $actorId, ?string $note = null): array
    {
        if (! self::ready()) {
            return ['version' => null, 'created' => false];
        }

        return DB::connection(self::C)->transaction(function () use ($siteId, $key, $direction, $criteria, $periodPriorities, $snapshotRef, $dependsOnGaps, $actorId, $note): array {
            $db = DB::connection(self::C);
            $active = $db->table('seo_website_direction_versions')->where('site_id', $siteId)->where('status', 'active')->orderByDesc('version')->lockForUpdate()->first();
            $criteriaJson = $criteria !== null ? json_encode($criteria, JSON_UNESCAPED_UNICODE) : null;
            $prioritiesJson = $periodPriorities !== null && $periodPriorities !== [] ? json_encode(array_values($periodPriorities), JSON_UNESCAPED_UNICODE) : null;
            if ($active !== null && $this->sameContent($active, $direction, $criteriaJson, $prioritiesJson)) {
                return ['version' => (int) $active->version, 'created' => false];
            }
            $version = (int) $db->table('seo_website_direction_versions')->where('site_id', $siteId)->max('version') + 1;
            if ($active !== null) {
                $db->table('seo_website_direction_versions')->where('id', $active->id)->update(['status' => 'superseded', 'superseded_at' => now(), 'updated_at' => now()]);
            }
            $db->table('seo_website_direction_versions')->insert([
                'site_id' => $siteId,
                'industry_context_key' => $key,
                'version' => $version,
                'direction' => $direction,
                'criteria' => $criteriaJson,
                'period_priorities' => $prioritiesJson,
                'status' => 'active',
                'origin' => 'confirmed',
                'based_on_snapshot_ref' => $snapshotRef,
                'depends_on_gaps' => $dependsOnGaps !== [] ? json_encode(array_values($dependsOnGaps), JSON_UNESCAPED_UNICODE) : null,
                'change_note' => $note !== null ? mb_substr($note, 0, 1000) : null,
                'confirmed_by' => $actorId,
                'confirmed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['version' => $version, 'created' => true];
        });
    }

    /**
     * Confirming this content would change nothing: it is the version in effect, word for word and weight for weight.
     *
     * @param  list<array<string, mixed>>|null  $criteria
     * @param  list<string>|null  $periodPriorities
     */
    public function isInEffect(int $siteId, string $direction, ?array $criteria, ?array $periodPriorities): bool
    {
        if (! self::ready()) {
            return false;
        }
        $active = DB::connection(self::C)->table('seo_website_direction_versions')->where('site_id', $siteId)->where('status', 'active')->orderByDesc('version')->first();

        return $active !== null && $this->sameContent($active, $direction, $criteria !== null ? json_encode($criteria, JSON_UNESCAPED_UNICODE) : null,
            $periodPriorities !== null && $periodPriorities !== [] ? json_encode(array_values($periodPriorities), JSON_UNESCAPED_UNICODE) : null);
    }

    private function sameContent(object $active, string $direction, ?string $criteriaJson, ?string $prioritiesJson): bool
    {
        return trim((string) $active->direction) === trim($direction)
            && $this->sameJson($active->criteria, $criteriaJson)
            && ($prioritiesJson === null || $this->sameJson($active->period_priorities, $prioritiesJson));
    }

    /** @return array<string, mixed>|null */
    public function active(int $siteId): ?array
    {
        if (! self::ready()) {
            return null;
        }
        $row = DB::connection(self::C)->table('seo_website_direction_versions')->where('site_id', $siteId)->where('status', 'active')->orderByDesc('version')->first();

        return $row !== null ? $this->present($row) : null;
    }

    /** @return list<array<string, mixed>> newest first */
    public function history(int $siteId): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::connection(self::C)->table('seo_website_direction_versions')->where('site_id', $siteId)->orderByDesc('version')->limit(50)->get()
            ->map(fn ($r): array => $this->present($r))->all();
    }

    /**
     * Impact-review state of a website's direction against the current approved research.
     *
     * @return array{state: string, reviewed_snapshot_ref: ?string, decision: ?string, current_snapshot_ref: ?string, version: ?int, based_on_snapshot_ref: ?string, depends_on_gaps: list<string>, period_priorities: list<string>}
     */
    public function reviewState(int $siteId, ?string $currentSnapshotRef, mixed $currentApprovedAt, mixed $directionConfirmedAt): array
    {
        $active = $this->active($siteId);
        $out = ['state' => 'none', 'reviewed_snapshot_ref' => null, 'decision' => null, 'current_snapshot_ref' => $currentSnapshotRef, 'version' => $active['version'] ?? null, 'based_on_snapshot_ref' => $active['based_on_snapshot_ref'] ?? null, 'depends_on_gaps' => $active['depends_on_gaps'] ?? [], 'period_priorities' => $active['period_priorities'] ?? []];
        if ($currentSnapshotRef === null || $directionConfirmedAt === null || $directionConfirmedAt === '') {
            return $out;
        }
        $link = null;
        try {
            if (Schema::connection(self::C)->hasTable('seo_market_research_links')) {
                $link = DB::connection(self::C)->table('seo_market_research_links')->where('consumer', 'website_direction')->where('site_id', $siteId)->whereNotNull('snapshot_ref')->orderByDesc('id')->first();
            }
        } catch (\Throwable) {
            $link = null;
        }
        if ($link !== null) {
            $out['reviewed_snapshot_ref'] = (string) $link->snapshot_ref;
            $out['decision'] = $link->gate_mode === 'kept' ? 'kept' : 'confirmed';
            $out['state'] = $link->snapshot_ref === $currentSnapshotRef ? ($link->gate_mode === 'kept' ? 'kept' : 'current') : 'review_suggested';

            return $out;
        }
        // No provenance (direction confirmed before Market Research existed): compare timestamps.
        try {
            $out['state'] = $currentApprovedAt !== null && Carbon::parse((string) $directionConfirmedAt)->lessThan(Carbon::parse((string) $currentApprovedAt)) ? 'review_suggested' : 'current';
        } catch (\Throwable) {
            $out['state'] = 'review_suggested';
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(object $r): array
    {
        return [
            'version' => (int) $r->version,
            'status' => $r->status,
            'origin' => $r->origin,
            'direction' => $r->direction,
            'criteria' => $r->criteria !== null ? json_decode((string) $r->criteria, true) : null,
            'period_priorities' => $r->period_priorities !== null ? (json_decode((string) $r->period_priorities, true) ?: []) : [],
            'based_on_snapshot_ref' => $r->based_on_snapshot_ref,
            'depends_on_gaps' => $r->depends_on_gaps !== null ? (json_decode((string) $r->depends_on_gaps, true) ?: []) : [],
            'change_note' => $r->change_note,
            'confirmed_by' => $r->confirmed_by !== null ? (int) $r->confirmed_by : null,
            'confirmed_at' => $r->confirmed_at !== null ? (string) $r->confirmed_at : null,
            'superseded_at' => $r->superseded_at !== null ? (string) $r->superseded_at : null,
        ];
    }

    private function sameJson(mixed $a, ?string $b): bool
    {
        $da = $a !== null ? json_decode((string) $a, true) : null;
        $db = $b !== null ? json_decode($b, true) : null;

        return $da == $db;
    }

    /** Logs and swallows: version history must never block a confirmation that already succeeded. */
    public static function safely(callable $fn, string $what): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('website_direction.versions.'.$what.'_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
