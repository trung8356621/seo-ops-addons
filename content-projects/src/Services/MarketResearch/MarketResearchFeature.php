<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * How Market Research (Step 1.5) participates in the Prepare/Planning gate.
 *
 *  - enforce : required. A website without a current approved snapshot blocks Planning.
 *  - advisory: readiness is evaluated and shown on every gate read but does not block (rollout mode). Never a PASS:
 *              the step reports ready=false until a snapshot exists.
 *  - off     : not evaluated (emergency switch). Reported as "disabled", never as PASS.
 *
 * SEO_MARKET_RESEARCH_GATE overrides. Default advisory so deploying the module does not stop in-flight plans;
 * switch to enforce once the Owner has approved research for the clusters (see docs deployment plan).
 */
final class MarketResearchFeature
{
    public const MODES = ['off', 'advisory', 'enforce'];

    public static function gateMode(): string
    {
        $mode = strtolower(trim((string) (config('seo-content-ai.market_research.gate') ?? env('SEO_MARKET_RESEARCH_GATE', 'advisory'))));

        return in_array($mode, self::MODES, true) ? $mode : 'advisory';
    }

    /** Snapshot age (days) after which readiness reports "expired". 0 disables expiry. */
    public static function maxAgeDays(): int
    {
        return max(0, (int) (config('seo-content-ai.market_research.max_age_days') ?? env('SEO_MARKET_RESEARCH_MAX_AGE_DAYS', 180)));
    }

    /**
     * When true, approve must name the draft version the Owner saw (draft_hash). Off by default so the deployed
     * Desktop (no draft_hash) keeps working; switch on after the Desktop with single approval is rolled out.
     */
    public static function requireDraftHash(): bool
    {
        return filter_var(config('seo-content-ai.market_research.require_draft_hash') ?? env('SEO_MARKET_RESEARCH_REQUIRE_DRAFT_HASH', false), FILTER_VALIDATE_BOOL);
    }

    public static function leaseMinutes(): int
    {
        return max(5, (int) (config('seo-content-ai.market_research.lease_minutes') ?? 90));
    }

    /** Drive folder (relative to the Owner's selected root). */
    public static function driveRoot(): string
    {
        return trim((string) (config('seo-content-ai.market_research.drive_root') ?? 'SEO-OPS/Market Research'), '/');
    }
}
