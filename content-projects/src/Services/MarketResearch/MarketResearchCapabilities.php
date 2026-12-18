<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;

/**
 * Capability status bookkeeping. "Registered" or "declared" never means available: an agent capability becomes
 * usable only when the agent's probe (market-research.capability-probe.v1) reports a real successful test call.
 * Server capabilities (gsc, google_drive, imported_research) are checked by the backend and cannot be overridden.
 */
final class MarketResearchCapabilities
{
    /** Probe results older than this do not count. */
    public const PROBE_MAX_AGE_HOURS = 24;

    /**
     * @param  array<string, array<string, mixed>>  $statuses
     * @param  array<string, mixed>  $drive
     * @return array{statuses: array<string, array<string, mixed>>, verified: list<string>, declared: list<string>, missing: list<string>, available: list<string>, drive: array<string, mixed>, required: list<string>}
     */
    public static function summarize(array $statuses, array $drive = []): array
    {
        $verified = [];
        $declared = [];
        foreach ($statuses as $cap => $st) {
            if (($st['status'] ?? null) === 'verified') {
                $verified[] = $cap;
            } elseif (($st['status'] ?? null) === 'declared') {
                $declared[] = $cap;
            }
        }
        $missing = array_values(array_diff(MarketResearchContract::capabilityKeys(), $verified));

        return [
            'statuses' => $statuses,
            'verified' => $verified,
            'declared' => $declared,
            'missing' => $missing,
            // Kept for compact consumers (v1 field name): only verified capabilities are "available".
            'available' => $verified,
            'drive' => $drive,
            'required' => [],
        ];
    }

    /**
     * Applies an agent probe. Server-verified capabilities are left untouched.
     *
     * @param  array<string, mixed>  $capabilities  summarize() shape
     * @param  mixed  $probe  list of {capability, status, checked_at, tool_id?, evidence?, limitations?}
     * @return array{capabilities: array<string, mixed>, issues: list<array<string, string>>}
     */
    public static function applyProbe(array $capabilities, mixed $probe): array
    {
        $statuses = (array) ($capabilities['statuses'] ?? []);
        $issues = [];
        if ($probe !== null && ! is_array($probe)) {
            return ['capabilities' => $capabilities, 'issues' => [['path' => 'capability_probe', 'code' => 'probe_invalid', 'message' => 'capability_probe must be a list.']]];
        }
        foreach (array_values((array) $probe) as $i => $p) {
            $path = 'capability_probe['.$i.']';
            if (! is_array($p)) {
                $issues[] = ['path' => $path, 'code' => 'probe_invalid', 'message' => 'Probe entry must be an object.'];
                continue;
            }
            $cap = (string) ($p['capability'] ?? '');
            $def = MarketResearchContract::CAPABILITIES[$cap] ?? null;
            if ($def === null) {
                $issues[] = ['path' => $path.'.capability', 'code' => 'capability_invalid', 'message' => 'Unknown capability '.$cap.'.'];
                continue;
            }
            if ($def['verified_by'] === 'server') {
                $issues[] = ['path' => $path.'.capability', 'code' => 'capability_server_verified', 'message' => $cap.' is verified by the server; probe ignored.'];
                continue;
            }
            $status = (string) ($p['status'] ?? '');
            if (! in_array($status, MarketResearchContract::PROBE_STATUSES, true)) {
                $issues[] = ['path' => $path.'.status', 'code' => 'probe_status_invalid', 'message' => 'status must be one of '.implode(', ', MarketResearchContract::PROBE_STATUSES).'.'];
                continue;
            }
            $checked = null;
            try {
                $checked = isset($p['checked_at']) ? Carbon::parse((string) $p['checked_at']) : null;
            } catch (\Throwable) {
            }
            if ($status === 'verified') {
                if ($checked === null || $checked->lt(now()->subHours(self::PROBE_MAX_AGE_HOURS)) || $checked->gt(now()->addMinutes(10))) {
                    $issues[] = ['path' => $path.'.checked_at', 'code' => 'probe_stale', 'message' => 'A verified probe needs checked_at within the last '.self::PROBE_MAX_AGE_HOURS.' hours.'];
                    $status = 'untested';
                } elseif (trim((string) ($p['evidence'] ?? '')) === '') {
                    $issues[] = ['path' => $path.'.evidence', 'code' => 'probe_evidence_required', 'message' => 'A verified probe must describe the test call result.'];
                    $status = 'untested';
                }
            }
            $statuses[$cap] = [
                'status' => $status,
                'verified_by' => $status === 'verified' ? 'agent_probe' : null,
                'checked_at' => $checked?->toIso8601String(),
                'tool_id' => isset($p['tool_id']) ? mb_substr((string) $p['tool_id'], 0, 120) : null,
                'evidence' => isset($p['evidence']) ? mb_substr((string) $p['evidence'], 0, 500) : null,
                'limitations' => array_values(array_map(static fn ($l): string => mb_substr((string) $l, 0, 200), array_slice((array) ($p['limitations'] ?? []), 0, 10))),
            ];
        }

        return ['capabilities' => self::summarize($statuses, (array) ($capabilities['drive'] ?? [])), 'issues' => $issues];
    }

    /** @param  array<string, mixed>  $capabilities */
    public static function markImported(array $capabilities, int $datasets): array
    {
        $statuses = (array) ($capabilities['statuses'] ?? []);
        $statuses['imported_research'] = ['status' => $datasets > 0 ? 'verified' : 'unavailable', 'verified_by' => 'server', 'checked_at' => now()->toIso8601String(), 'detail' => $datasets.' dataset(s) attached'];

        return self::summarize($statuses, (array) ($capabilities['drive'] ?? []));
    }
}
