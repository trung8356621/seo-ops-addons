<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard;

/**
 * A confirmed Keyword Foundation = verified and not reopened since. A Full Reset of the Topic structure takes the
 * confirmation back (Prepare locks until a Manager verifies again); the survey, its decisions and the strategy stay.
 */
final class FoundationStructureGuardService implements FoundationStructureGuard
{
    private const C = 'omi_seo_ai';

    public function __construct(private readonly GrowthScopeService $scope) {}

    public function isConfirmed(int $siteId): bool
    {
        return SiteFoundationService::ready()
            && DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->whereNotNull('verified_at')->exists();
    }

    public function markStructureReset(int $siteId, ?int $actorId): void
    {
        $db = DB::connection(self::C);
        $db->transaction(function () use ($db, $siteId, $actorId): void {
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            if ($row === null || $row->verified_at === null) {
                return;
            }
            $report = json_decode((string) $row->apply_report, true) ?: [];
            $report['structure_resets'] = array_merge($report['structure_resets'] ?? [], [[
                'at' => now()->toIso8601String(),
                'by' => $actorId,
                'run_ref' => $row->run_ref,
                'previous' => ['state' => (string) $row->state, 'verified_at' => (string) $row->verified_at,
                    'unlocked_at' => $row->unlocked_at !== null ? (string) $row->unlocked_at : null,
                    'unlocked_by' => $row->unlocked_by !== null ? (int) $row->unlocked_by : null],
            ]]);
            $db->table('seo_site_foundations')->where('id', $row->id)->update([
                'state' => 'review', 'verified_at' => null, 'unlocked_at' => null, 'unlocked_by' => null,
                'apply_report' => json_encode($report, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);
        });
        $this->scope->forget($siteId);
    }
}
