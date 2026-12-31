<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGapRefs;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ApplyService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Services\KeywordPersistenceService;
use Omnichannel\Addons\SearchFoundation\Services\KeywordPhraseUpdateService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordQuality\KeywordQualityService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordQuality\KeywordQualityCode;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicManualCreateService;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicNaming;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceLanguageScope;

/**
 * V0.6 WP1 + Unlock Gate — Keyword-first Initialization of one website (D-121..D-124).
 *
 * The Coverage Ledger (seo_foundation_ledger) is the Initialization Plan: the backend hands out the WHOLE keyword
 * inventory in batches and records retrieved → evaluated → proposed → approved/rejected → applied per keyword, so
 * pagination, context windows or restarts can never skip a record. Proposals are only proposals until the Manager
 * decides them; apply reuses existing executors and is idempotent per row. The website is unlocked only by verify().
 */
final class SiteFoundationService
{
    private const C = 'omi_seo_ai';

    /** Reasoning / propose sync batch ceiling (configurable 50/100/200 on Desktop). */
    public const MAX_BATCH = 200;

    /** Inventory snapshot export chunk (independent of reasoning batch). */
    public const MAX_EXPORT_CHUNK = 500;

    public const APPLY_CHUNK = 100;

    private const DONE_STATES = ['evaluated', 'proposed', 'approved', 'rejected', 'applied', 'failed'];

    /** B-KF-14: the Audit workload leaves out keywords the website has quarantined (user decision wins). */
    public const WORKLOAD_POLICY = 'inventory.minus_quarantine.v1';

    /** P2 / QĐ-4a audit scopes — one pipeline, different input. */
    public const AUDIT_FULL = 'full';

    public const AUDIT_PENDING = 'pending';

    /** @var array<string, array<string, mixed>|null> run_ref => audit_scope of snapshot runs (per request) */
    private array $auditScopes = [];

    public const METHODOLOGY_VERSION = FoundationSiteContextService::METHODOLOGY_VERSION;

    /** Skill-mapping policy revision — nullable node + Other/Outside/Unclassified (KF Opt V2). */
    public const CLASSIFICATION_POLICY = 'skillmap.nullable.v2';

    public function __construct(
        private readonly MasterStrategyService $strategies,
        private readonly GrowthScopeService $scope,
        private readonly ContentQuarantineService $quarantine,
        private readonly PlanV2AssessmentService $assessments,
    ) {}

    public static function ready(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_site_foundations') && Schema::connection(self::C)->hasTable('seo_foundation_ledger');
    }

    public static function gateEnabled(): bool
    {
        $override = config('seo-ops.foundation_gate');
        if ($override !== null) {
            return filter_var($override, FILTER_VALIDATE_BOOL);
        }

        return filter_var(env('SEO_OPS_FOUNDATION_GATE', true), FILTER_VALIDATE_BOOL);
    }

    /** Growth Agent unlocked for this website (gate off ⇒ always unlocked). */
    public function isUnlocked(int $siteId): bool
    {
        if (! self::gateEnabled()) {
            return true;
        }
        if (! self::ready()) {
            return false;
        }

        return DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->whereNotNull('unlocked_at')->exists();
    }

    /**
     * @param  bool  $withCoverage  false = readiness only (no ledger coverage / review-queue counts). Used by the
     *                              Planning Prepare gate, which needs the lock, strategy and direction state only.
     * @return array<string, mixed>
     */
    public function status(int $siteId, bool $withCoverage = true): array
    {
        if (! self::ready()) {
            return ['site_ref' => 'site:'.$siteId, 'state' => 'unavailable', 'unlocked' => false, 'reasons' => ['foundation_schema_missing']];
        }
        $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
        $methodology = $row !== null ? ($row->methodology_version ?? null) : null;
        $coverage = $withCoverage && $row && $row->run_ref ? $this->coverage($siteId, (string) $row->run_ref) : null;
        // Owner queue size: open proposals of the run (FoundationReviewModel::isOwnerPending), the same set the review
        // queue lists (queue_only) and Verify waits for. An aggregate count, so screens need not page the queue.
        $open = $coverage !== null ? $this->openProposalCounts((string) $row->run_ref) : null;
        $ownerPending = $open['owner'] ?? null;
        $active = $this->strategies->active($siteId);
        $draft = $this->strategies->draft($siteId);
        $unlocked = self::gateEnabled() ? ($row && $row->unlocked_at !== null) : true;
        $requiresReinit = false;
        $reasons = [];
        // Legacy = named prior methodology still attached. Empty methodology is incomplete metadata (not RC legacy) —
        // keep run_ref + coverage visible so prepare failures never paint a false 0/0 ledger.
        $legacyExecution = false;
        if ($row && $row->run_ref) {
            $method = $methodology !== null ? trim((string) $methodology) : '';
            if ($method !== '' && $method !== self::METHODOLOGY_VERSION) {
                $reasons[] = 'methodology_outdated';
                $requiresReinit = true;
                $legacyExecution = true;
            }
        }
        if ($draft !== null && $this->isLegacyStrategyRevision($draft)) {
            $draft = $draft + [
                'legacy' => true,
                'methodology_current' => false,
                'legacy_reason' => 'pre_twostage_or_rc_draft',
            ];
        }
        if ($active !== null && $this->isLegacyStrategyRevision($active) && ! $this->isTwostageOrientationActive($row, $active)) {
            // Keep active body for history display; mark provenance so UI does not treat RC drafts as Step 1 current.
            $active = $active + [
                'legacy' => true,
                'methodology_current' => $this->isTwostageOrientationActive($row, $active),
            ];
        }
        $initState = $row ? trim((string) ($row->strategy_init_state ?? '')) : '';
        $confirmedVersion = $row && $row->strategy_confirmed_version !== null ? (int) $row->strategy_confirmed_version : null;
        $auditVersion = $row && isset($row->audit_strategy_version) && $row->audit_strategy_version !== null ? (int) $row->audit_strategy_version : null;
        $orientationConfirmed = $initState === 'confirmed' && $confirmedVersion !== null && $confirmedVersion > 0;
        if ($row && $auditVersion !== null && $confirmedVersion !== null && $auditVersion !== $confirmedVersion) {
            $reasons[] = 'strategy_revision_mismatch';
        }
        if (! $unlocked) {
            if (! $orientationConfirmed) {
                $reasons[] = 'strategy_orientation_required';
            }
            $hasCurrentRun = $row && $row->run_ref && ! $legacyExecution;
            if (! $hasCurrentRun) {
                if ($orientationConfirmed) {
                    $reasons[] = 'keyword_audit_not_started';
                } else {
                    $reasons[] = 'not_started';
                }
            } elseif ($coverage !== null) {
                if ($coverage['pending'] > 0) {
                    $reasons[] = 'survey_incomplete';
                }
                if ($ownerPending > 0) {
                    $reasons[] = 'decisions_pending';
                }
                if ($coverage['by_state']['approved'] > 0 || $this->unappliedApprovedCaseStudyCount($siteId, (string) $row->run_ref) > 0) {
                    $reasons[] = 'apply_pending';
                }
                if ($coverage['by_state']['failed'] > 0 || $coverage['by_state']['stale'] > 0) {
                    $reasons[] = 'apply_failed_or_stale';
                }
            }
            if ($active === null || (($active['legacy'] ?? false) === true && ! $orientationConfirmed)) {
                $reasons[] = 'strategy_not_approved';
            }
        }
        $orientationDraft = $row && $row->orientation_draft ? (json_decode((string) $row->orientation_draft, true) ?: null) : null;
        $growthOpportunities = $row && isset($row->growth_opportunities) && $row->growth_opportunities
            ? (json_decode((string) $row->growth_opportunities, true) ?: null)
            : null;
        $industry = $this->industryStatus($siteId);
        $industryReadyForStrategy = (bool) ($industry['step0_ready'] ?? $industry['can_start_strategy'] ?? false);
        $clusterDirectionReady = (bool) ($industry['cluster_direction_ready'] ?? false);
        if (! $industryReadyForStrategy && ! $orientationConfirmed) {
            $reasons[] = 'industry_context_required';
        } elseif (! $clusterDirectionReady && ! $orientationConfirmed) {
            if (! ($industry['website_direction_confirmed'] ?? false)) {
                $reasons[] = 'website_direction_required';
            }
            $reasons[] = 'cluster_website_direction_required';
        }

        // Legacy runs stay attached for history but are not current Step 2 execution.
        $currentRunRef = $legacyExecution ? null : ($row->run_ref ?? null);
        $currentCoverage = $legacyExecution ? null : $coverage;
        $legacyRun = null;
        if ($legacyExecution && $row && $row->run_ref) {
            $legacyRun = [
                'run_ref' => (string) $row->run_ref,
                'methodology_version' => $methodology,
                'state' => (string) $row->state,
                'coverage' => $coverage,
                'note' => 'Legacy Foundation run kept for history — not current two-stage execution.',
            ];
        }

        return [
            'site_ref' => 'site:'.$siteId,
            // Surface historical DB state, but lifecycle / current_* isolate legacy execution.
            'state' => $row ? (string) $row->state : 'not_started',
            'lifecycle' => $this->lifecyclePhase($row, $unlocked, $orientationConfirmed, $currentCoverage, $active, $industryReadyForStrategy, $legacyExecution),
            // Growth permission (depends on SEO_OPS_FOUNDATION_GATE) — not a statement that the work was verified.
            'unlocked' => $unlocked,
            'gate' => self::gateEnabled(),
            'unlocked_at' => $row->unlocked_at ?? null,
            'verified_at' => $row->verified_at ?? null,
            // The prompt version the current run is surveyed with (null = not recorded: a run older than this field).
            'survey_prompt' => $legacyExecution ? null : self::promptVersion($row->survey_prompt ?? null),
            // Business completion and the Master Strategy expansion condition, independent of the gate.
            'keyword_foundation_verified' => $this->keywordFoundationVerified($row),
            'strategy_expansion' => $this->strategyExpansionState($siteId, $row),
            'run_ref' => $currentRunRef,
            'coverage' => $currentCoverage,
            // Cần Owner quyết định: int for the current run (0 = none), 0 without a current run, null = not computed
            // (status without coverage). Independent of the gate; auto-approved proposals are never counted.
            'owner_pending' => $legacyExecution || ! ($row && $row->run_ref) ? 0 : $ownerPending,
            // Sent back to the Agent by the semantic check. Never part of the Owner queue.
            'agent_pending' => $legacyExecution || ! ($row && $row->run_ref) ? 0 : ($open['agent'] ?? null),
            'legacy_execution' => $legacyExecution,
            'legacy_run' => $legacyRun,
            'strategy' => [
                'active_version' => $active['version'] ?? null,
                'draft_version' => $draft['version'] ?? null,
                'draft_legacy' => (bool) ($draft['legacy'] ?? false),
                // false: the draft only differs in technical notes, so nothing waits for the Manager.
                'draft_has_changes' => $draft === null ? null : $this->strategies->draftHasChanges($siteId, $draft, $active),
                'active_legacy' => (bool) ($active['legacy'] ?? false),
                // Accumulated topic registry: approved topics are kept; new research only proposes additions.
                'topics_summary' => $this->topicsSummary($active, $orientationDraft),
            ],
            'industry_init' => $industry,
            'strategy_init' => [
                'state' => $initState !== '' ? $initState : 'not_started',
                'confirmed_version' => $confirmedVersion,
                'confirmed_at' => $row->strategy_confirmed_at ?? null,
                'audit_strategy_version' => $auditVersion,
                'draft' => $orientationDraft,
                'idea_warnings' => MasterStrategyService::ideaWarnings((array) ($orientationDraft['directions'] ?? [])),
                'proposed_additions' => $this->proposedAdditionsView($orientationDraft, $active),
                'can_start_orientations' => (bool) ($industry['can_start_strategy'] ?? false),
                'cluster_direction_ready' => $clusterDirectionReady,
                'website_direction_confirmed' => (bool) ($industry['website_direction_confirmed'] ?? false),
                'direction_status' => $industry['direction_status'] ?? 'pending',
                'criteria_status' => $industry['criteria_status'] ?? 'pending',
                'cluster_direction_pending_sites' => $industry['cluster_direction_pending_sites'] ?? [],
                'blocked_reason' => (bool) ($industry['can_start_strategy'] ?? false) ? null : (($industry['reasons'][0] ?? null) ?: ($industryReadyForStrategy ? 'cluster_website_direction_required' : 'industry_context_required')),
                'skill_catalog' => $industry['skill_catalog'] ?? null,
                // Legacy attached run must not block starting a new audit after orientation confirm.
                'can_start_keyword_audit' => $orientationConfirmed && ($auditVersion === null || $auditVersion === $confirmedVersion),
            ],
            'growth_opportunities' => $growthOpportunities,
            'apply_report' => $row && $row->apply_report ? json_decode((string) $row->apply_report, true) : null,
            'methodology_version' => $methodology,
            'current_methodology' => self::METHODOLOGY_VERSION,
            'requires_reinit' => $requiresReinit,
            'reasons' => array_values(array_unique($reasons)),
            'coverage_included' => $withCoverage,
        ];
    }

    /**
     * Inventory structure for the strategy draft (whole website, no keyword lists): totals, Topics with sizes,
     * Keyword Groups count, quality summary, existing quarantine.
     *
     * @return array<string, mixed>
     */
    public function overview(int $siteId, int $topicLimit = 300, ?array $languageVariants = null): array
    {
        $db = DB::connection(self::C);
        $inventory = app(FoundationInventoryQuery::class);
        $inventoryIds = $inventory->baseQuery($siteId, $languageVariants)->select('keywords.id')->toBase();
        $topics = $db->table('seo_topics as t')->leftJoin('seo_topic_keywords as tk', static fn ($j) => $j->on('tk.topic_id', '=', 't.id')->on('tk.site_id', '=', 't.site_id'))
            ->where('t.site_id', $siteId)->groupBy('t.id', 't.name')->selectRaw('t.id, t.name, COUNT(tk.keyword_id) as n')
            ->orderByDesc('n')->orderBy('t.id')->limit(max(1, min(1000, $topicLimit)))->get();
        $topicTotal = (int) $db->table('seo_topics')->where('site_id', $siteId)->count();
        $groupTotal = Schema::connection(self::C)->hasTable('seo_keyword_groups') ? (int) $db->table('seo_keyword_groups')->where('site_id', $siteId)->count() : null;
        $inTopic = (int) $db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $inventoryIds)->count();
        $quality = null;
        try {
            $quality = app(KeywordQualityService::class)->summary($siteId);
        } catch (\Throwable) {
            $quality = null;
        }

        return [
            'site_ref' => 'site:'.$siteId,
            'methodology_version' => self::METHODOLOGY_VERSION,
            'site_context' => app(FoundationSiteContextService::class)->compose($siteId),
            'inventory_total' => $inventory->count($siteId, $languageVariants),
            'inventory_roles' => $inventory->roleBreakdown($siteId, $languageVariants),
            'keywords_in_topic' => $inTopic,
            'topics_total' => $topicTotal,
            'topics' => $topics->map(static fn ($t) => ['ref' => 'topic:'.(int) $t->id, 'name' => (string) $t->name, 'keywords' => (int) $t->n])->all(),
            'topics_listed' => $topics->count(),
            'keyword_groups_total' => $groupTotal,
            'quality' => $quality ? ['scanned' => $quality['scanned'] ?? null, 'unique_tagged' => $quality['unique_tagged'] ?? null,
                'tags' => array_map(static fn ($t) => ['code' => $t['code'], 'label' => $t['label'], 'count' => $t['count']], $quality['tags'] ?? [])] : null,
            'quarantine' => $this->scope->stats($siteId),
        ];
    }

    /** Survey prompts that map Keywords to Canonical Tags: a new run of them needs a ready Tag index (B2). */
    public const TAG_SURVEY_PROMPTS = ['kf-survey.v5', 'kf-survey.v5.1', 'kf-survey.v5.2', 'kf-survey.v6'];

    /** kf-survey.v6 Group Audit: how a per-Keyword record was produced (Desktop Group Expander). */
    public const MAPPING_SOURCES = ['group', 'exception', 'single'];

    /** Provenance of a Topic proposal derived by the system from the Keyword's Canonical Tags (not by the Agent). */
    public const TOPIC_SOURCE_CANONICAL_TAG = 'canonical_tag';

    /**
     * Starts (or resumes) the survey run. restart=true opens a new run (Foundation Review of a ready website keeps
     * the website unlocked; its new decisions still need approval). `surveyPrompt` = the prompt the new run would use.
     *
     * @return array<string, mixed>
     */
    public function start(int $siteId, int $actorId, bool $restart = false, string $scope = self::AUDIT_FULL, ?string $surveyPrompt = null): array
    {
        $this->assertReady();
        $scope = $scope === self::AUDIT_PENDING ? self::AUDIT_PENDING : self::AUDIT_FULL;
        DB::connection(self::C)->transaction(function () use ($siteId, $actorId, $restart, $scope, $surveyPrompt): void {
            $db = DB::connection(self::C);
            $db->table('seo_site_foundations')->insertOrIgnore(['site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now()]);
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            $method = $row->methodology_version !== null ? trim((string) $row->methodology_version) : '';
            // Named outdated methodology (RC1/RC2) → new run only on restart. Empty methodology is metadata gap:
            // resume same run_ref (backfill) so Continue after prepare failure never orphans ledger progress.
            $legacyNamed = $row->run_ref && $method !== '' && $method !== self::METHODOLOGY_VERSION;
            if ($scope === self::AUDIT_PENDING) {
                // QĐ-4a: Pending Audit = only keywords that arrived after the Verified baseline; never a reset.
                if ((string) $row->state !== 'ready' || $row->verified_at === null) {
                    throw new \RuntimeException('PENDING_AUDIT_REQUIRES_VERIFIED_BASELINE: hoàn tất và Verify Keyword Audit hiện tại trước.', 409);
                }
                if (! $this->acceptance()->hasBaseline($siteId)) {
                    throw new \RuntimeException('PENDING_AUDIT_REQUIRES_VERIFIED_BASELINE: chưa có mốc Verify Inventory chính thức.', 409);
                }
            }
            if ($row->run_ref && ! $restart && ! $legacyNamed && $scope !== self::AUDIT_PENDING) {
                $this->assertAuditStrategyAligned($row);
                if ($method === '') {
                    $db->table('seo_site_foundations')->where('id', $row->id)->update([
                        'methodology_version' => self::METHODOLOGY_VERSION,
                        'updated_at' => now(),
                    ]);
                }

                return; // resume: same run_ref + ledger (idempotent)
            }
            // B2: a NEW Keyword Survey run of the Canonical Tag pipeline (kf-survey.v5 / v5.1) needs complete Generate Tags
            // and no pending Tag Review. Checked before the current run is replaced; resuming a run is never gated here.
            if (in_array((string) $surveyPrompt, self::TAG_SURVEY_PROMPTS, true)) {
                $tags = app(RangeTagService::class)->statusForSite($siteId);
                if (! ($tags['ready'] ?? false)) {
                    throw new \RuntimeException('KF_TAGS_NOT_READY: '.match ($tags['next_step'] ?? null) {
                        'migrate' => 'Canonical Tags chưa được migrate trên server.',
                        'skill_catalog' => 'Website chưa có Skill Catalog active để Generate Tags.',
                        'review_tags' => 'Còn '.(int) ($tags['review_required'] ?? 0).' Tag cần xử lý trong Tag Review.',
                        default => 'Chạy Generate Tags cho các Topic chưa có Tag trước.',
                    }, 409);
                }
            }
            $confirmedVersion = $row->strategy_confirmed_version !== null ? (int) $row->strategy_confirmed_version : 0;
            if (trim((string) ($row->strategy_init_state ?? '')) !== 'confirmed' || $confirmedVersion <= 0) {
                throw new \RuntimeException('STRATEGY_ORIENTATION_REQUIRED: Xác nhận định hướng Step 1 trước khi chạy Keyword Audit.', 423);
            }
            if ($this->strategies->active($siteId) === null) {
                throw new \RuntimeException('STRATEGY_ORIENTATION_REQUIRED: Master Strategy sau Step 1 chưa hiệu lực.', 423);
            }
            $inventory = app(FoundationInventoryQuery::class);
            $breakdown = $inventory->roleBreakdown($siteId, null);
            $newRunRef = 'fnd_'.Str::lower((string) Str::ulid());
            $snapshot = $this->writeSnapshot($siteId, $newRunRef, $scope);
            $db->table('seo_site_foundations')->where('id', $row->id)->update([
                'run_ref' => $newRunRef,
                'state' => $row->unlocked_at ? 'ready' : 'surveying',
                'inventory_total' => $snapshot['snapshot_total'],
                'methodology_version' => self::METHODOLOGY_VERSION,
                'inventory_breakdown' => json_encode($breakdown + ['audit_scope' => $snapshot], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'audit_strategy_version' => $confirmedVersion,
                'started_by' => $actorId,
                'apply_report' => null,
                'updated_at' => now(),
            ] + (property_exists($row, 'survey_prompt') ? ['survey_prompt' => self::promptVersion($surveyPrompt)] : []));
        });

        return $this->status($siteId);
    }

    /** A survey prompt version as stored on the run ("kf-survey.v5.2"), or null when nothing usable was sent. */
    private static function promptVersion(mixed $version): ?string
    {
        $v = is_string($version) ? trim($version) : '';

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/', $v) === 1 ? $v : null;
    }

    /**
     * One run is surveyed by one prompt version, on whichever machine it continues. A run started before the version
     * was recorded takes the version of the first batch sent; from then on it is fixed like any other.
     *
     * @return string|null the version of the run (null = not recorded and the client did not say)
     */
    private function assertSurveyPrompt(int $siteId, mixed $sent): ?string
    {
        $sent = self::promptVersion($sent);

        return DB::connection(self::C)->transaction(function () use ($siteId, $sent): ?string {
            $db = DB::connection(self::C);
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            if ($row === null || ! property_exists($row, 'survey_prompt')) {
                return $sent;
            }
            $pinned = self::promptVersion($row->survey_prompt);
            if ($pinned === null) {
                if ($sent !== null) {
                    $db->table('seo_site_foundations')->where('id', $row->id)->update(['survey_prompt' => $sent, 'updated_at' => now()]);
                }

                return $sent;
            }
            if ($sent !== $pinned) {
                throw new \RuntimeException('KF_PROMPT_MISMATCH: lượt khảo sát này dùng prompt '.$pinned.', '.($sent === null
                    ? 'nhưng ứng dụng không gửi phiên bản prompt. Hãy cập nhật Desktop rồi tiếp tục.'
                    : 'không nhận kết quả của '.$sent.'. Tiếp tục bằng '.$pinned.' hoặc bắt đầu lượt mới.'), 409);
            }

            return $pinned;
        });
    }

    /**
     * Next batch of keywords not yet evaluated in this run (Topic → Keyword Group → phrase order). Keywords handed
     * out earlier but never evaluated (interrupted provider) are handed out again; stale rows are re-surveyed.
     *
     * @return array<string, mixed>
     */
    public function batch(int $siteId, string $runRef, int $size = self::MAX_BATCH, ?array $languageVariants = null): array
    {
        $this->assertRun($siteId, $runRef);
        $size = max(1, min(self::MAX_BATCH, $size));
        $db = DB::connection(self::C);
        $inventory = app(FoundationInventoryQuery::class);
        $done = $db->table('seo_foundation_ledger')->select('keyword_id')->where('run_ref', $runRef)->whereIn('state', self::DONE_STATES);
        $q = $this->workloadQuery($siteId, $runRef, $languageVariants)
            ->leftJoin('seo_topic_keywords as ftk', static fn ($j) => $j->on('ftk.keyword_id', '=', 'keywords.id')->where('ftk.site_id', '=', $siteId))
            ->leftJoin('seo_topics as ft', 'ft.id', '=', 'ftk.topic_id')
            ->leftJoin('seo_keyword_group_keywords as fgk', static fn ($j) => $j->on('fgk.keyword_id', '=', 'keywords.id')->where('fgk.site_id', '=', $siteId))
            ->leftJoin('seo_keyword_groups as fg', 'fg.id', '=', 'fgk.group_id')
            ->whereNotIn('keywords.id', $done)
            ->orderByRaw('CASE WHEN ftk.topic_id IS NULL THEN 1 ELSE 0 END')->orderBy('ftk.topic_id')->orderBy('fgk.group_id')->orderBy('keywords.phrase')->orderBy('keywords.id')
            ->limit($size);
        $rows = $q->get(['keywords.id', 'keywords.phrase', 'keywords.type', 'keywords.source', 'ftk.topic_id', 'ft.name as topic_name', 'fgk.group_id', 'fg.name as group_name']);
        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $batchNo = (int) $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->max('batch_no') + 1;
        $now = now();
        foreach ($rows as $r) {
            $db->table('seo_foundation_ledger')->upsert([[
                'run_ref' => $runRef, 'site_id' => $siteId, 'keyword_id' => (int) $r->id, 'phrase_hash' => $this->hash((string) $r->phrase),
                'batch_no' => $batchNo, 'state' => 'retrieved', 'created_at' => $now, 'updated_at' => $now,
            ]], ['run_ref', 'keyword_id'], ['phrase_hash', 'batch_no', 'state', 'updated_at']);
        }
        $items = $this->hydrateInventoryRows($siteId, $rows, $languageVariants);
        $coverage = $this->coverage($siteId, $runRef, $languageVariants);

        return ['site_ref' => 'site:'.$siteId, 'run_ref' => $runRef, 'batch_no' => $rows->isEmpty() ? null : $batchNo, 'items' => $items, 'coverage' => $coverage,
            'done' => $rows->isEmpty() && $coverage['pending'] === 0];
    }

    /**
     * Read-only inventory snapshot page (Focus ∪ Anchor). Does not mutate the Coverage Ledger.
     * Cursor = last keyword id from the previous page; short SELECT with LIMIT — no unbounded dump.
     *
     * @return array<string, mixed>
     */
    public function inventoryExport(int $siteId, string $runRef, int $limit = self::MAX_EXPORT_CHUNK, ?int $afterId = null, ?array $languageVariants = null): array
    {
        $this->assertRun($siteId, $runRef);
        $limit = max(1, min(self::MAX_EXPORT_CHUNK, $limit));
        $inventory = app(FoundationInventoryQuery::class);
        $total = $this->workloadQuery($siteId, $runRef, $languageVariants)->count();
        $q = $this->workloadQuery($siteId, $runRef, $languageVariants)
            ->leftJoin('seo_topic_keywords as ftk', static fn ($j) => $j->on('ftk.keyword_id', '=', 'keywords.id')->where('ftk.site_id', '=', $siteId))
            ->leftJoin('seo_topics as ft', 'ft.id', '=', 'ftk.topic_id')
            ->leftJoin('seo_keyword_group_keywords as fgk', static fn ($j) => $j->on('fgk.keyword_id', '=', 'keywords.id')->where('fgk.site_id', '=', $siteId))
            ->leftJoin('seo_keyword_groups as fg', 'fg.id', '=', 'fgk.group_id')
            ->when($afterId !== null && $afterId > 0, static fn ($qq) => $qq->where('keywords.id', '>', $afterId))
            ->orderBy('keywords.id')
            ->limit($limit);
        $rows = $q->get(['keywords.id', 'keywords.phrase', 'keywords.type', 'keywords.source', 'ftk.topic_id', 'ft.name as topic_name', 'fgk.group_id', 'fg.name as group_name']);
        $items = $this->hydrateInventoryRows($siteId, $rows, $languageVariants);
        $lastId = $rows->isEmpty() ? $afterId : (int) $rows->last()->id;
        $done = $rows->isEmpty() || $rows->count() < $limit;

        return [
            'site_ref' => 'site:'.$siteId,
            'run_ref' => $runRef,
            'inventory_total' => $total,
            'inventory_all' => $inventory->count($siteId, $languageVariants),
            'workload_policy' => self::WORKLOAD_POLICY,
            'items' => $items,
            'count' => count($items),
            'after_id' => $afterId,
            'next_after_id' => $done ? null : $lastId,
            'done' => $done,
            'export_chunk' => $limit,
            'classification_policy' => self::CLASSIFICATION_POLICY,
            'methodology_version' => self::METHODOLOGY_VERSION,
        ];
    }

    /**
     * Mark keyword ids as retrieved for this run (idempotent). Used after local snapshot reasoning so
     * propose/sync does not need a second full hydration round-trip.
     *
     * @param  list<int|string>  $keywordIds
     * @return array<string, mixed>
     */
    public function retrieve(int $siteId, string $runRef, array $keywordIds, ?int $batchNo = null): array
    {
        $this->assertRun($siteId, $runRef);
        $ids = [];
        foreach (array_slice($keywordIds, 0, self::MAX_BATCH) as $raw) {
            if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                $ids[] = (int) $raw;
            } elseif (is_string($raw) && preg_match('/^keyword:([1-9]\d*)$/', $raw, $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn ($v) => $v > 0)));
        if ($ids === []) {
            return ['run_ref' => $runRef, 'retrieved' => 0, 'batch_no' => null, 'coverage' => $this->coverage($siteId, $runRef)];
        }
        $inventory = app(FoundationInventoryQuery::class);
        $allowed = array_fill_keys($this->workloadQuery($siteId, $runRef, null)->whereIn('keywords.id', $ids)->pluck('keywords.id')->map(static fn ($v): int => (int) $v)->all(), true);
        $db = DB::connection(self::C);
        $phrases = $db->table('keywords')->whereIn('id', $ids)->pluck('phrase', 'id');
        $batchNo = $batchNo ?? ((int) $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->max('batch_no') + 1);
        $now = now();
        $n = 0;
        foreach ($ids as $kid) {
            if (! isset($allowed[$kid])) {
                continue;
            }
            $existing = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('keyword_id', $kid)->first();
            if ($existing && in_array((string) $existing->state, self::DONE_STATES, true)) {
                continue; // never downgrade evaluated/proposed/…
            }
            $db->table('seo_foundation_ledger')->upsert([[
                'run_ref' => $runRef,
                'site_id' => $siteId,
                'keyword_id' => $kid,
                'phrase_hash' => $this->hash((string) ($phrases[$kid] ?? '')),
                'batch_no' => $batchNo,
                'state' => 'retrieved',
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['run_ref', 'keyword_id'], ['phrase_hash', 'batch_no', 'state', 'updated_at']);
            $n++;
        }

        return ['run_ref' => $runRef, 'retrieved' => $n, 'batch_no' => $batchNo, 'coverage' => $this->coverage($siteId, $runRef)];
    }

    /**
     * Records the Agent's evaluation of retrieved keywords. A keyword that was not handed out in this run is refused
     * (records the Agent did not read cannot be placed). Re-proposing an undecided row replaces its proposal.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $meta  {provider?, skill?}
     * @return array<string, mixed>
     */
    public function propose(int $siteId, string $runRef, array $items, array $meta = []): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        // Answers to the semantic check are not a survey: they do not depend on the survey prompt.
        $survey = array_filter($items, static fn ($it): bool => is_array($it) && ! array_key_exists('semantic_review', $it)) !== [];
        $surveyPrompt = $survey ? $this->assertSurveyPrompt($siteId, $meta['survey_prompt'] ?? null) : null;
        $results = [];
        $topicIds = [];
        $topicFromTags = 0;
        $autoRetrieve = ($meta['auto_retrieve'] ?? false) === true;
        foreach ($items as $it) {
            if (is_array($it) && preg_match('/^topic:([1-9]\d*)$/', (string) ($it['topic_ref'] ?? ''), $m) === 1) {
                $topicIds[] = (int) $m[1];
            }
        }
        $validTopics = $topicIds === [] ? [] : array_fill_keys($db->table('seo_topics')->where('site_id', $siteId)->whereIn('id', array_unique($topicIds))->pluck('id')->map(static fn ($v): int => (int) $v)->all(), true);
        $directionKeys = $this->directionKeys($siteId);
        [$catalogTopicNode, $catalogNodes] = $this->catalogMaps($siteId, $items);
        $catalogTopicRejected = 0;
        $skillNodeRejected = 0;
        $itemKids = [];
        foreach (array_slice($items, 0, self::MAX_BATCH) as $it) {
            if (is_array($it) && preg_match('/^keyword:([1-9]\d*)$/', (string) ($it['ref'] ?? ''), $mm) === 1) {
                $itemKids[] = (int) $mm[1];
            }
        }
        $protected = $this->acceptance()->protectedIds($siteId, $itemKids);
        $focusForCaseStudy = $this->focusTargets($siteId, $itemKids);
        $semanticErrorFlags = $this->semanticErrorQualityFlags($siteId, $itemKids);
        $lockedTopics = $this->lockedTopicKeywords($siteId, $itemKids);
        $priorDecisions = $this->priorOwnerDecisions($siteId, $runRef, $itemKids);
        $semanticRows = $this->semanticRows($siteId, $itemKids, $focusForCaseStudy, $semanticErrorFlags);
        $checker = null;
        $semanticCounts = ['agent' => 0, 'corrected' => 0, 'parked' => 0];
        $priorParked = $this->priorParked($siteId, $runRef, $itemKids);
        $topicsKey = null;
        $inherited = 0;
        if ($autoRetrieve) {
            $need = [];
            foreach (array_slice($items, 0, self::MAX_BATCH) as $it) {
                if (! is_array($it)) {
                    continue;
                }
                if (preg_match('/^keyword:([1-9]\d*)$/', (string) ($it['ref'] ?? ''), $m) === 1) {
                    $need[] = (int) $m[1];
                }
            }
            if ($need !== []) {
                $this->retrieve($siteId, $runRef, $need, isset($meta['batch_no']) && is_numeric($meta['batch_no']) ? (int) $meta['batch_no'] : null);
            }
        }
        $autoApproved = 0;
        $caseStudyAutoApproved = 0;
        foreach (array_slice($items, 0, self::MAX_BATCH) as $it) {
            $ref = is_array($it) ? (string) ($it['ref'] ?? '') : '';
            if (preg_match('/^keyword:([1-9]\d*)$/', $ref, $m) !== 1) {
                $results[] = ['ref' => $ref, 'state' => 'rejected', 'reason' => 'invalid_ref'];

                continue;
            }
            $kid = (int) $m[1];
            $row = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('keyword_id', $kid)->first();
            if (! $row || (string) $row->state === 'queued') { // queued = in the snapshot but never handed out
                $results[] = ['ref' => $ref, 'state' => 'rejected', 'reason' => 'not_retrieved_in_run'];

                continue;
            }
            if (in_array($row->state, ['approved', 'rejected', 'applied'], true)) {
                $results[] = ['ref' => $ref, 'state' => 'unchanged', 'reason' => 'already_decided'];

                continue;
            }
            $oldProposal = json_decode((string) $row->proposal, true) ?: [];
            $review = self::semanticReviewOf($it, (string) $row->state, $oldProposal);
            if ($review === null && array_key_exists('semantic_review', $it)) {
                // Never read as a new proposal: it could replace a question that now belongs to the Owner.
                $results[] = ['ref' => $ref, 'state' => 'unchanged', 'reason' => FoundationReviewModel::isAwaitingAgent((string) $row->state, $oldProposal) ? 'semantic_review_basis_required' : 'not_awaiting_agent'];

                continue;
            }
            if ($review !== null) {
                // The Agent only answers the open question; everything else it proposed before stays as it was.
                $it += array_filter(['relevance' => $oldProposal['relevance'] ?? null, 'directions' => $oldProposal['directions'] ?? null, 'semantic_tags' => $oldProposal['semantic_tags'] ?? null,
                    'quality_tags' => $oldProposal['quality_tags'] ?? null, 'tag_ids' => $oldProposal['range_tag_ids'] ?? null, 'group_ref' => $oldProposal['group_ref'] ?? null,
                    'mapping_source' => $oldProposal['mapping_source'] ?? null], static fn ($v): bool => $v !== null);
            }
            $decision = ($it['decision'] ?? 'keep') === 'quarantine' ? 'quarantine' : 'keep';
            $blocked = null;
            if ($decision === 'quarantine' && isset($protected[$kid])) {
                // P1 / QĐ-3: the user restored this keyword; the Agent cannot quarantine it again.
                $decision = 'keep';
                $blocked = 'user_protected';
            }
            $topicRef = null;
            if (preg_match('/^topic:([1-9]\d*)$/', (string) ($it['topic_ref'] ?? ''), $t) === 1) {
                $topicRef = isset($validTopics[(int) $t[1]]) ? 'topic:'.(int) $t[1] : null;
            }
            $qualityTags = array_values(array_unique(array_filter(array_map('strval', (array) ($it['quality_tags'] ?? [])), static fn ($c) => KeywordQualityCode::isKnown($c))));
            $semantic = array_values(array_slice(array_unique(array_filter(array_map(static fn ($t) => mb_substr(trim((string) $t), 0, 60), (array) ($it['semantic_tags'] ?? [])))), 0, 8));
            $dirs = array_values(array_unique(array_filter(array_map('strval', (array) ($it['directions'] ?? [])), static fn ($d) => $directionKeys === null || isset($directionKeys[$d]))));
            $skillMapping = $review !== null ? ($oldProposal['skill_mapping'] ?? null) : $this->normalizeSkillMapping(is_array($it) ? $it : [], $catalogTopicNode, $catalogTopicRejected, $catalogNodes, $skillNodeRejected);
            $opportunity = $this->normalizeOpportunity(is_array($it) ? $it : []);
            $rawDoubtReason = ! empty($it['doubt']) ? mb_substr((string) ($it['doubt_reason'] ?? 'unclear_meaning'), 0, 40) : null;
            $isMultipleNodesDoubt = in_array($rawDoubtReason, ['multiple_nodes', 'multiple_skill_nodes'], true);
            $caseStudy = $decision === 'keep' ? $this->caseStudyProposal(
                $focusForCaseStudy[$kid][0] ?? [],
                (string) ($it['phrase'] ?? $db->table('keywords')->where('id', $kid)->value('phrase') ?? ''),
                $it['group_ref'] ?? null
            ) : null;
            if ($decision === 'keep' && $rawDoubtReason === 'brand_unconfirmed') {
                $caseStudy ??= [
                    'candidate_type' => 'brand_unconfirmed',
                    'confidence' => 'medium',
                    'signals' => ['brand_unconfirmed'],
                    'reason' => 'Chuyển từ nghi vấn brand_unconfirmed sang Case Study theo quy tắc Owner.',
                    'evidence' => array_filter([
                        'source' => 'doubt.brand_unconfirmed',
                        'group_ref' => is_string($it['group_ref'] ?? null) ? $it['group_ref'] : null,
                    ]),
                ];
                $doubtPayload = null;
            } elseif ($caseStudy !== null && in_array('named_entity', $caseStudy['signals'] ?? [], true) && $rawDoubtReason !== null && ! $isMultipleNodesDoubt) {
                $doubtPayload = null;
            } else {
                $doubtPayload = $rawDoubtReason !== null ? ['reason' => $rawDoubtReason] : null;
            }
            $confidence = $this->normalizeProposalConfidence(is_array($it) ? ($it['confidence'] ?? null) : null);
            $prior = $priorDecisions[$kid] ?? null;
            if ($prior !== null && ($prior['phrase_hash'] !== (string) $row->phrase_hash)) {
                $prior = null; // the phrase changed since: the earlier decision was about another text
            }
            $oldCaseStudy = is_array($oldProposal['case_study'] ?? null) ? $oldProposal['case_study'] : null;
            // A Case Study the Owner confirmed or removed in an earlier run stays decided in the new run.
            if ($oldCaseStudy === null && ($prior['proposal']['case_study']['decision_source'] ?? null) === 'owner') {
                $oldCaseStudy = $prior['proposal']['case_study'];
                if ($doubtPayload !== null && in_array('doubt.case_study', array_column($prior['history'], 'action'), true)) {
                    $doubtPayload = null; // this very doubt was settled as a Case Study
                }
            }
            $preserveExistingCaseStudy = $oldCaseStudy !== null
                && (($oldCaseStudy['review_state'] ?? null) === 'rejected' || ($oldCaseStudy['decision_source'] ?? null) === 'owner');
            // A doubt the Owner already settled (keep / assign) for the same reason is not asked again.
            $settled = $doubtPayload !== null && $decision === 'keep' && ($prior['proposal']['doubt']['reason'] ?? null) === $doubtPayload['reason']
                && in_array($prior['proposal']['doubt']['resolution']['action'] ?? null, ['keep', 'assign'], true) ? $prior['proposal']['doubt']['resolution'] : null;
            if ($settled !== null) {
                $doubtPayload += ['original' => ['state' => 'evaluated', 'decision' => 'keep', 'range_tag_ids' => null], 'resolution' => $settled + ['inherited_from' => $prior['source']]];
            }
            $caseStudyPayload = null;
            if ($decision === 'keep') {
                if ($preserveExistingCaseStudy) {
                    $caseStudyPayload = $oldCaseStudy;
                } elseif ($caseStudy !== null) {
                    $caseStudyPayload = $caseStudy + [
                        'review_state' => 'approved',
                        'decision_source' => 'auto',
                        'decided_at' => now()->toIso8601String(),
                    ];
                    $caseStudyAutoApproved++;
                }
            }
            $proposal = array_filter([
                'decision' => $decision,
                'reason' => mb_substr(trim((string) ($it['reason'] ?? '')), 0, 600) ?: null,
                'topic_ref' => $decision === 'keep' ? $topicRef : null,
                'new_topic' => $decision === 'keep' && isset($it['new_topic']) ? mb_substr(trim((string) $it['new_topic']), 0, 160) ?: null : null,
                'semantic_tags' => $decision === 'keep' && $semantic !== [] ? $semantic : null,
                'quality_tags' => $qualityTags !== [] ? $qualityTags : null,
                'directions' => $decision === 'keep' && $dirs !== [] ? $dirs : null,
                'relevance' => in_array($it['relevance'] ?? null, ['core', 'support', 'peripheral', 'off_strategy', 'support_expertise', 'support_traffic', 'peripheral_valuable', 'junk'], true) ? $it['relevance'] : null,
                'confidence' => $confidence,
                'provider' => isset($meta['provider']) ? mb_substr((string) $meta['provider'], 0, 60) : null,
                'skill' => isset($meta['skill']) ? mb_substr((string) $meta['skill'], 0, 120) : null,
                'survey_prompt' => $review !== null ? ($oldProposal['survey_prompt'] ?? null) : $surveyPrompt,
                'catalog_revision' => isset($meta['catalog_revision']) && is_numeric($meta['catalog_revision']) ? (int) $meta['catalog_revision'] : null,
                'strategy_version' => isset($meta['strategy_version']) && is_numeric($meta['strategy_version']) ? (int) $meta['strategy_version'] : null,
                'classification_policy' => isset($meta['classification_policy']) ? mb_substr((string) $meta['classification_policy'], 0, 80) : self::CLASSIFICATION_POLICY,
                'idempotency_key' => isset($meta['idempotency_key']) ? mb_substr((string) $meta['idempotency_key'], 0, 120) : null,
                'skill_mapping' => $skillMapping,
                'opportunity' => $opportunity,
                'quarantine_blocked' => $blocked,
                // P4 (kf-survey.v5): Canonical Tag ids are stored as proposed; the Keyword ↔ Tag relation is written only
                // at Apply by the backend, inside the website's Industry/owner scope. Nghi vấn carries no mapping.
                'range_tag_ids' => $decision === 'keep' && $doubtPayload === null && is_array($it['tag_ids'] ?? null)
                    ? (array_values(array_slice(array_unique(array_filter(array_map('intval', $it['tag_ids']), static fn (int $v): bool => $v > 0)), 0, 3)) ?: null) : null,
                'doubt' => $doubtPayload,
                // kf-survey.v6: provenance of the expanded per-Keyword record (trace only, never a decision input).
                'group_ref' => is_string($it['group_ref'] ?? null) && preg_match('/^cg:\d{1,6}$/', $it['group_ref']) === 1 ? $it['group_ref'] : null,
                'mapping_source' => in_array($it['mapping_source'] ?? null, self::MAPPING_SOURCES, true) ? $it['mapping_source'] : null,
                'exception_reason' => isset($it['exception_reason']) && is_string($it['exception_reason']) ? mb_substr($it['exception_reason'], 0, 40) : null,
                'case_study' => $caseStudyPayload,
                'semantic_review' => $review,
            ], static fn ($v) => $v !== null);
            if ($topicRef !== null && $decision === 'keep') {
                $current = $db->table('seo_topic_keywords')->where('site_id', $siteId)->where('keyword_id', $kid)->value('topic_id');
                if ((int) $current === (int) substr($topicRef, 6)) {
                    unset($proposal['topic_ref']); // already there: not a change
                } elseif ($current) {
                    $proposal['topic_from'] = 'topic:'.(int) $current;
                }
            }
            if ($review === null && $decision === 'keep' && ! isset($proposal['topic_ref']) && ! isset($proposal['doubt']) && ! empty($proposal['range_tag_ids'])
                && ! $db->table('seo_topic_keywords')->where('site_id', $siteId)->where('keyword_id', $kid)->exists()) {
                // Survey Stability: a Keyword without a Website Topic whose Canonical Tags point to exactly ONE Website
                // Topic gets a system Topic proposal (same rule as K19 Semantic Scan). Manager reviews it; never forced.
                $derived = $this->topicFromCanonicalTags($siteId, (array) $proposal['range_tag_ids']);
                if ($derived !== null) {
                    $proposal['topic_ref'] = 'topic:'.$derived['topic_id'];
                    $proposal['topic_source'] = self::TOPIC_SOURCE_CANONICAL_TAG;
                    $proposal['topic_tag_ids'] = $derived['tag_ids'];
                    $proposal['reason'] ??= 'Canonical Tag '.implode(', ', array_map(static fn ($t) => '#'.$t, $derived['tag_ids'])).' → Website Topic';
                    $topicFromTags++;
                }
            }
            if ($settled !== null) {
                $proposal['decision_source'] = 'inherited';
                if (($settled['action'] ?? null) === 'assign' && ($settled['tag_ids'] ?? []) !== []) {
                    $proposal['range_tag_ids'] = $settled['tag_ids']; // checked again against the website scope at Apply
                }
            }
            $hasDoubt = isset($proposal['doubt']) && $settled === null;
            $hasNormalProposal = $decision === 'quarantine' || isset($proposal['topic_ref']);
            $isLegacyNewTopicOnly = ! $hasNormalProposal && isset($proposal['new_topic']);
            $semanticFlagsForKw = $semanticErrorFlags[$kid] ?? [];
            $semanticAgreedQuarantine = $decision === 'quarantine' && ! $hasDoubt && $semanticFlagsForKw !== [];
            $rowHistory = (json_decode((string) $row->result, true) ?: [])['decision_history'] ?? [];
            $check = null;
            $agentDoubt = $hasDoubt && in_array($proposal['doubt']['reason'], FoundationAutoAllowPolicy::AGENT_DOUBTS, true);
            if (($hasNormalProposal && ! $hasDoubt) || $agentDoubt) {
                $checker ??= app(FoundationSemanticEvidence::class)->forRun($siteId, $runRef);
                $check = $checker->check($semanticRows[$kid]['phrase'] ?? '', $decision, $proposal, $semanticRows[$kid] ?? []);
            }
            ['outcome' => $outcome, 'code' => $why] = $hasNormalProposal || $agentDoubt ? FoundationAutoAllowPolicy::outcome($decision, $proposal, [
                'semantic_flags' => $semanticFlagsForKw,
                'live_target' => $semanticRows[$kid]['live_target'] ?? false,
                'locked_topic' => isset($lockedTopics[$kid]),
                'reopened' => self::wasReopened($rowHistory),
                'semantic' => $check,
            ]) : ['outcome' => null, 'code' => null];
            // The same question about the same Keyword, page and Topics was parked before: asking again brings nothing new.
            if ($outcome === 'agent' && ($known = $priorParked[$kid] ?? null) !== null && $known['question'] === self::question($row->phrase_hash, $proposal, $semanticRows[$kid] ?? [], $check, $topicsKey ??= $this->topicsKey($siteId))) {
                [$outcome, $why] = ['parked', $known['code']];
                $proposal['semantic_review'] = $known['review'];
            }
            $autoApprove = $outcome === 'auto';
            $inheritedState = $hasNormalProposal && ! $hasDoubt && ! self::wasReopened($rowHistory) ? FoundationAutoAllowPolicy::inheritedState($decision, $proposal, $prior) : null;
            $decidedAt = null;
            if ($inheritedState !== null) {
                $autoApprove = false;
                $state = $inheritedState;
                $proposal['decision_source'] = 'inherited';
                $proposal['inherited_from'] = $prior['source'];
                $decidedAt = now();
                $inherited++;
            } elseif ($autoApprove) {
                $state = 'approved';
                $proposal['decision_source'] = 'auto';
                if ($semanticAgreedQuarantine) {
                    $proposal['reason'] = self::semanticAgreedQuarantineReason($semanticFlagsForKw, $proposal['reason'] ?? null);
                }
                $decidedAt = now();
                $autoApproved++;
            } elseif ($outcome === 'corrected') {
                [$decision, $proposal, $state] = self::applyCorrection($decision, $proposal, $check);
                $decidedAt = $state === 'approved' ? now() : null;
                $semanticCounts['corrected']++;
            } elseif ($outcome === 'parked') {
                // What the Agent was asked is on the row it answers; for a repeated question it is this proposal itself.
                [$decision, $proposal] = self::park($decision, $proposal, (string) $why, $review !== null ? ($oldProposal['question'] ?? null) : $known['question']);
                $state = 'evaluated';
                $semanticCounts['parked']++;
            } elseif ($hasNormalProposal || $isLegacyNewTopicOnly) {
                $semanticCounts['agent'] += $outcome === 'agent' ? 1 : 0;
                $state = $agentDoubt ? 'evaluated' : 'proposed';
            } elseif ($agentDoubt) {
                $semanticCounts['agent'] += $outcome === 'agent' ? 1 : 0;
                $state = 'evaluated';
            } else {
                $state = 'evaluated';
            }
            if ($check !== null) {
                $proposal['semantic_check'] = self::semanticRecord($check, (string) $outcome, $outcome === 'agent' && ($agentDoubt || $check['verdict'] !== 'agent') ? $why : null);
                if ($outcome === 'agent') {
                    $proposal['question'] = self::question($row->phrase_hash, $proposal, $semanticRows[$kid] ?? [], $check, $topicsKey ??= $this->topicsKey($siteId));
                }
            }
            $db->table('seo_foundation_ledger')->where('id', $row->id)->update([
                'state' => $state, 'decision' => $decision,
                'proposal' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'evaluated_at' => now(), 'decided_by' => null, 'decided_at' => $decidedAt, 'error' => null, 'updated_at' => now(),
            ]);
            $results[] = array_filter([
                'ref' => $ref,
                'state' => $state,
                'decision_source' => $inheritedState !== null ? 'inherited' : ($autoApprove ? 'auto' : null),
                'semantic' => $inheritedState === null && in_array($outcome, ['agent', 'corrected', 'parked'], true) ? $outcome : null,
                'note' => $blocked,
            ]);
        }
        $db->table('seo_site_foundations')->where('site_id', $siteId)->where('state', 'surveying')
            ->update(['state' => $this->coverage($siteId, $runRef)['pending'] === 0 ? 'review' : 'surveying', 'updated_at' => now()]);

        return ['run_ref' => $runRef, 'results' => $results, 'counts' => array_count_values(array_column($results, 'state')) + ['topic_from_tags' => $topicFromTags, 'catalog_topic_rejected' => $catalogTopicRejected, 'skill_node_rejected' => $skillNodeRejected, 'auto_approved' => $autoApproved, 'agent_review' => $semanticCounts['agent'], 'corrected' => $semanticCounts['corrected'], 'parked' => $semanticCounts['parked'], 'inherited' => $inherited, 'case_study_auto_approved' => $caseStudyAutoApproved], 'coverage' => $this->coverage($siteId, $runRef)];
    }

    /**
     * Facts of one Keyword for the semantic check: its text, current Topic and the page it is the SEO target of.
     *
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $focus
     * @param  array<int, list<string>>  $flags
     * @return array<int, array{phrase: string, topic_id: ?int, live_target: bool, title: ?string, url: ?string, flags: list<string>}>
     */
    private function semanticRows(int $siteId, array $ids, array $focus, array $flags): array
    {
        $db = DB::connection(self::C);
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $urls = $this->keywordMetaMap($chunk, KeywordMetaKey::siteTargetUrl($siteId));
            $topics = $db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)->pluck('topic_id', 'keyword_id')->all();
            foreach ($db->table('keywords')->whereIn('id', $chunk)->pluck('phrase', 'id') as $id => $phrase) {
                $id = (int) $id;
                $out[$id] = ['phrase' => (string) $phrase, 'topic_id' => isset($topics[$id]) ? (int) $topics[$id] : null, 'live_target' => ($focus[$id] ?? []) !== [] || isset($urls[$id]),
                    'title' => $focus[$id][0]['title'] ?? null, 'url' => $urls[$id] ?? null, 'flags' => $flags[$id] ?? []];
            }
        }

        return $out;
    }

    /**
     * The Agent looked again at a proposal the semantic check sent back (only such a row, once). Without a written
     * reason it is no review.
     *
     * @param  array<string, mixed>  $old
     * @return array{basis: string, at: string, codes: list<string>}|null
     */
    private static function semanticReviewOf(array $it, string $state, array $old): ?array
    {
        $basis = is_array($it['semantic_review'] ?? null) ? trim((string) ($it['semantic_review']['basis'] ?? '')) : '';
        if (mb_strlen($basis) < 10 || ! FoundationReviewModel::isAwaitingAgent($state, $old)) {
            return null;
        }

        return ['basis' => mb_substr($basis, 0, 600), 'at' => now()->toIso8601String(), 'codes' => array_values((array) ($old['semantic_check']['codes'] ?? []))];
    }

    /**
     * What is stored of a check. The Keyword itself is never changed; the reading used for the check is kept beside it.
     *
     * @param  array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private static function semanticRecord(array $check, string $outcome, ?string $code = null): array
    {
        return array_filter(['version' => $check['version'], 'verdict' => in_array($outcome, ['agent', 'owner', 'parked'], true) ? $outcome : $check['verdict'], 'codes' => array_values(array_unique([...$check['codes'], ...($code !== null ? [$code] : [])])),
            'analysis_text' => $check['repairs'] !== [] ? $check['text'] : null, 'repairs' => $check['repairs'] ?: null, 'evidence' => $check['evidence']], static fn ($v): bool => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $check
     * @return array{0: string, 1: array<string, mixed>, 2: string} decision, proposal, state
     */
    private static function applyCorrection(string $decision, array $p, array $check): array
    {
        $c = $check['correction'];
        $p['corrected_from'] = array_filter(['decision' => $decision, 'topic_ref' => $p['topic_ref'] ?? null, 'reason' => $p['reason'] ?? null], static fn ($v): bool => $v !== null);
        $p['decision'] = $c['decision'];
        $p['reason'] = 'Lỗi chữ, đọc là “'.$c['canonical_phrase'].'”'.(isset($c['canonical_ref']) ? ', cùng nghĩa với '.$c['canonical_ref'] : '').'. Giữ nguyên Keyword gốc.';
        $p['canonical_phrase'] = $c['canonical_phrase'];
        $p['decision_source'] = 'auto';
        unset($p['topic_ref'], $p['canonical_ref']);
        $p += array_filter(['topic_ref' => $c['topic_ref'] ?? null, 'canonical_ref' => $c['canonical_ref'] ?? null], static fn ($v): bool => $v !== null);

        return [$c['decision'], $p, isset($p['topic_ref']) ? 'approved' : 'evaluated'];
    }

    /**
     * Nothing changes for the Keyword: the Topic it has stays, no Tag or Skill Mapping is written from this reading, and
     * it is not offered again in this run. What was proposed stays readable.
     *
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: array<string, mixed>} decision, proposal
     */
    private static function park(string $decision, array $p, string $code, ?string $question): array
    {
        $p['parked'] = array_filter(['code' => $code, 'basis' => $p['semantic_review']['basis'] ?? null, 'question' => $question, 'at' => now()->toIso8601String(),
            'proposed' => array_filter(['decision' => $decision, 'topic_ref' => $p['topic_ref'] ?? null, 'confidence' => $p['confidence'] ?? null], static fn ($v): bool => $v !== null)], static fn ($v): bool => $v !== null);
        $p['decision'] = 'keep';
        $p['reason'] = mb_substr('Tạm chưa sử dụng: '.FoundationAutoAllowPolicy::PARKED[$code].(isset($p['semantic_review']['basis']) ? ' '.$p['semantic_review']['basis'] : ''), 0, 600);
        unset($p['topic_ref'], $p['topic_from'], $p['topic_source'], $p['topic_tag_ids'], $p['range_tag_ids'], $p['semantic_tags'], $p['doubt'], $p['question']);

        return ['keep', $p];
    }

    /** Identity of a question to the Agent: another phrase, page, Topic list or finding makes it a new one. */
    private static function question(string $phraseHash, array $p, array $fact, array $check, string $topicsKey): string
    {
        return substr(hash('sha256', json_encode([$phraseHash, $fact['title'] ?? null, $fact['url'] ?? null, $fact['topic_id'] ?? null, $topicsKey, $check['version']])), 0, 24);
    }

    private function topicsKey(int $siteId): string
    {
        return hash('sha256', json_encode(DB::connection(self::C)->table('seo_topics')->where('site_id', $siteId)->orderBy('id')->pluck('name', 'id')->all()));
    }

    /**
     * Keywords parked by the latest earlier run that decided them.
     *
     * @param  list<int>  $ids
     * @return array<int, array{question: string, code: string, review: array<string, mixed>}>
     */
    private function priorParked(int $siteId, string $runRef, array $ids): array
    {
        $out = $seen = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', '!=', $runRef)->whereIn('keyword_id', $chunk)
                ->whereIn('state', ['evaluated', 'approved', 'rejected', 'applied'])->orderByDesc('id')->get(['keyword_id', 'state', 'proposal']) as $r) {
                $kid = (int) $r->keyword_id;
                if (isset($seen[$kid])) {
                    continue;
                }
                $seen[$kid] = true;
                $p = json_decode((string) $r->proposal, true) ?: [];
                if (FoundationReviewModel::isParked((string) $r->state, $p) && is_string($p['parked']['question'] ?? null) && is_array($p['semantic_review'] ?? null)) {
                    $out[$kid] = ['question' => $p['parked']['question'], 'code' => (string) $p['parked']['code'], 'review' => $p['semantic_review']];
                }
            }
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $history  the last entry is a reopen (nothing was decided since) */
    private static function wasReopened(array $history): bool
    {
        $last = $history === [] ? null : end($history);

        return is_array($last) && (isset($last['reopened_at']) || ($last['action'] ?? null) === 'doubt.reopen');
    }

    /**
     * Keywords whose current Website Topic was locked or set by hand (Owner decision, not a recluster result).
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function lockedTopicKeywords(int $siteId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)
                ->where(static fn ($q) => $q->where('is_locked', true)->orWhere('source', 'manual'))->pluck('keyword_id') as $id) {
                $out[(int) $id] = true;
            }
        }

        return $out;
    }

    /**
     * Latest decision the Owner made per Keyword in earlier runs of this website (the ledger keeps every run).
     *
     * @param  list<int>  $ids
     * @return array<int, array{state: string, decision: ?string, phrase_hash: string, proposal: array<string, mixed>, history: list<array<string, mixed>>, source: array<string, mixed>}>
     */
    private function priorOwnerDecisions(int $siteId, string $runRef, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', '!=', $runRef)
                ->whereIn('keyword_id', $chunk)->whereIn('state', ['evaluated', 'approved', 'rejected', 'applied'])->orderByDesc('id')
                ->get(['id', 'run_ref', 'keyword_id', 'phrase_hash', 'state', 'decision', 'proposal', 'result', 'decided_by', 'decided_at']) as $r) {
                $kid = (int) $r->keyword_id;
                if (isset($out[$kid])) {
                    continue;
                }
                $p = json_decode((string) $r->proposal, true) ?: [];
                if (! in_array($p['decision_source'] ?? null, ['owner', 'inherited'], true) && ($p['case_study']['decision_source'] ?? null) !== 'owner'
                    && ! is_array($p['doubt']['resolution'] ?? null)) {
                    continue;
                }
                $out[$kid] = [
                    'state' => (string) $r->state, 'decision' => $r->decision !== null ? (string) $r->decision : null, 'phrase_hash' => (string) $r->phrase_hash,
                    'proposal' => $p, 'history' => array_values(array_filter((array) ((json_decode((string) $r->result, true) ?: [])['decision_history'] ?? []), 'is_array')),
                    'source' => $p['inherited_from'] ?? ['run_ref' => (string) $r->run_ref, 'ledger_id' => (int) $r->id,
                        'decided_by' => $r->decided_by !== null ? (int) $r->decided_by : null, 'decided_at' => $r->decided_at ? (string) $r->decided_at : null],
                ];
            }
        }

        return $out;
    }

    /**
     * Evaluates proposals still waiting for the Owner with the current Auto Allow policy. Proposals stored before the
     * policy existed are otherwise never evaluated again. Preview by default; with $apply the allowed rows become
     * approved (decision_source auto / inherited, history kept). Never applies anything to Keywords or Topics: that
     * stays the Owner's Apply, and each automatic approval can still be rejected in Manager Review.
     *
     * @return array<string, mixed>
     */
    public function autoAllow(int $siteId, string $runRef, bool $apply, ?int $actorId = null): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $run = function () use ($db, $siteId, $runRef, $apply, $actorId): array {
            $q = $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $runRef)->whereIn('state', ['evaluated', 'proposed'])->orderBy('id');
            $rows = ($apply ? $q->lockForUpdate() : $q)->get(['id', 'keyword_id', 'phrase_hash', 'state', 'decision', 'proposal', 'result'])
                ->map(static fn ($r) => ['row' => $r, 'p' => json_decode((string) $r->proposal, true) ?: []])
                ->filter(static fn (array $x): bool => FoundationReviewModel::isOpenProposal((string) $x['row']->state, $x['row']->decision, $x['p']))->values();
            $ids = $rows->map(static fn (array $x): int => (int) $x['row']->keyword_id)->all();
            $flags = $focus = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $flags += $this->semanticErrorQualityFlags($siteId, $chunk);
                $focus += $this->focusTargets($siteId, $chunk);
            }
            $locked = $this->lockedTopicKeywords($siteId, $ids);
            $prior = $this->priorOwnerDecisions($siteId, $runRef, $ids);
            $facts = $this->semanticRows($siteId, $ids, $focus, $flags);
            $topicsKey = null;
            $checker = $ids === [] ? null : app(FoundationSemanticEvidence::class)->forRun($siteId, $runRef);
            $out = ['total' => $rows->count(), 'auto_allowed' => 0, 'corrected' => 0, 'inherited_approved' => 0, 'inherited_rejected' => 0, 'agent_review' => 0, 'exceptions' => 0,
                'by_reason' => [], 'agent_by_reason' => [], 'parked' => 0, 'parked_by_reason' => [], 'exception_items' => [], 'agent_items' => [], 'corrected_items' => []];
            // Topic assignments first: a damaged copy of a sound Keyword then follows the Topic that Keyword gets.
            $rows = $rows->sortBy(static fn (array $x): int => $x['row']->decision === 'quarantine' ? 1 : 0)->values();
            $now = now();
            foreach ($rows as $x) {
                $r = $x['row'];
                $p = $x['p'];
                $kid = (int) $r->keyword_id;
                $decision = (string) ($r->decision ?? 'keep');
                $result = json_decode((string) $r->result, true) ?: [];
                $history = array_values(array_filter((array) ($result['decision_history'] ?? []), 'is_array'));
                $reopened = self::wasReopened($history);
                $fact = $facts[$kid] ?? ['phrase' => '', 'live_target' => false];
                $check = $checker->check($fact['phrase'], $decision, $p, $fact);
                ['outcome' => $outcome, 'code' => $why] = FoundationAutoAllowPolicy::outcome($decision, $p, ['semantic_flags' => $flags[$kid] ?? [], 'live_target' => $fact['live_target'],
                    'locked_topic' => isset($locked[$kid]), 'reopened' => $reopened, 'semantic' => $check]);
                $old = $prior[$kid] ?? null;
                $state = $old !== null && $old['phrase_hash'] === (string) $r->phrase_hash && ! $reopened && $why !== 'doubt'
                    ? FoundationAutoAllowPolicy::inheritedState($decision, $p, $old) : null;
                if ($state === null && $outcome === 'owner') {
                    $out['exceptions']++;
                    $out['by_reason'][$why] = ($out['by_reason'][$why] ?? 0) + 1;
                    $out['exception_items'][] = ['ledger_id' => (int) $r->id, 'ref' => 'keyword:'.$kid, 'reason' => $why];
                    if ($apply && FoundationReviewModel::isAwaitingAgent((string) $r->state, $p)) { // became a conflict while it waited
                        $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['proposal' => json_encode(['semantic_check' => self::semanticRecord($check, 'owner')] + $p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $now]);
                    }

                    continue;
                }
                $record = self::semanticRecord($check, $outcome, $outcome === 'agent' && ($check['verdict'] !== 'agent' || $why === 'unclear_meaning') ? $why : null);
                if ($state === null && $outcome === 'parked') {
                    // Reviewed under an earlier policy and left to the Owner only because the Agent was not sure.
                    $out['parked']++;
                    $out['parked_by_reason'][$why] = ($out['parked_by_reason'][$why] ?? 0) + 1;
                    if ($apply) {
                        $p['semantic_check'] = $record;
                        $result['decision_history'] = [...$history, ['action' => 'park', 'from_state' => (string) $r->state, 'to_state' => 'evaluated', 'decision_source' => 'auto', 'policy' => FoundationAutoAllowPolicy::VERSION, 'requested_by' => $actorId, 'at' => $now->toIso8601String()]];
                        [$decision, $p] = self::park($decision, $p, (string) $why, $p['question'] ?? null);
                        $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => 'evaluated', 'decision' => $decision, 'updated_at' => $now,
                            'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    }

                    continue;
                }
                if ($state === null && $outcome === 'agent') {
                    $out['agent_review']++;
                    $out['agent_by_reason'][$why] = ($out['agent_by_reason'][$why] ?? 0) + 1;
                    $out['agent_items'][] = $this->agentPacket($r, $p, $decision, $fact, $check, $record) + array_filter(['topic_locked' => isset($locked[$kid]) ? true : null, 'owner_history' => self::ownerHistory($old)], static fn ($v): bool => $v !== null);
                    if ($apply && ($p['semantic_check'] ?? null) !== $record) {
                        $question = self::question((string) $r->phrase_hash, $p, $fact, $check, $topicsKey ??= $this->topicsKey($siteId));
                        $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['proposal' => json_encode(['semantic_check' => $record, 'question' => $question] + $p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $now]);
                    }

                    continue;
                }
                $source = $state !== null ? 'inherited' : 'auto';
                $corrected = $state === null && $outcome === 'corrected';
                $out[$corrected ? 'corrected' : ($state === null ? 'auto_allowed' : 'inherited_'.$state)]++;
                if ($state === null && $decision === 'keep') {
                    $checker->settle($fact['phrase'], 'keyword:'.$kid, (int) substr((string) ($p['topic_ref'] ?? ''), 6));
                }
                if ($corrected) {
                    $out['corrected_items'][] = ['ledger_id' => (int) $r->id, 'ref' => 'keyword:'.$kid, 'phrase' => $fact['phrase'], 'from' => $decision] + $check['correction'];
                }
                if (! $apply) {
                    continue;
                }
                $p['semantic_check'] = $record;
                if ($corrected) {
                    [$decision, $p, $state] = self::applyCorrection($decision, $p, $check);
                }
                $p['decision_source'] = $source;
                if ($source === 'inherited') {
                    $p['inherited_from'] = $old['source'];
                }
                $result['decision_history'] = [...$history, ['action' => $corrected ? 'semantic_correct' : 'auto_allow', 'from_state' => (string) $r->state, 'to_state' => $state ?? 'approved',
                    'decision_source' => $source, 'policy' => FoundationAutoAllowPolicy::VERSION, 'requested_by' => $actorId, 'at' => $now->toIso8601String()]];
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update([
                    'state' => $state ?? 'approved', 'decision' => $decision, 'decided_by' => null, 'decided_at' => $now, 'updated_at' => $now,
                    'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }

            return $out;
        };
        $out = $apply ? $db->transaction($run) : $run();
        app(FoundationReviewModel::class)->forget();
        if ($out['agent_items'] !== []) {
            $out['topics'] = $db->table('seo_topics')->where('site_id', $siteId)->orderBy('id')->get(['id', 'name'])
                ->map(static fn (object $t): array => ['ref' => 'topic:'.(int) $t->id, 'name' => (string) $t->name])->all();
        }
        $labels = array_intersect_key(FoundationAutoAllowPolicy::EXCEPTIONS, $out['by_reason']) + array_intersect_key(FoundationSemanticCheck::LABELS, $out['agent_by_reason']) + array_intersect_key(FoundationAutoAllowPolicy::PARKED, $out['parked_by_reason']);

        return ['run_ref' => $runRef, 'policy' => FoundationAutoAllowPolicy::VERSION, 'applied' => $apply] + $out + ['reason_labels' => $labels];
    }

    /**
     * Everything the Agent needs to settle one open question, so it does not have to look anything up again.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $fact
     * @param  array<string, mixed>  $check
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function agentPacket(object $r, array $p, string $decision, array $fact, array $check, array $record): array
    {
        return array_filter([
            'ledger_id' => (int) $r->id,
            'ref' => 'keyword:'.(int) $r->keyword_id,
            'waiting' => FoundationReviewModel::isAwaitingAgent((string) $r->state, $p), // recorded: an Agent answer is accepted
            'phrase' => $fact['phrase'],
            'analysis_text' => $record['analysis_text'] ?? null,
            'decision' => $decision,
            'topic_ref' => $p['topic_ref'] ?? null,
            'reason' => $p['reason'] ?? null,
            'confidence' => $p['confidence'] ?? null,
            'codes' => $record['codes'],
            'page_title' => $fact['title'] ?? null,
            'page_url' => $fact['url'] ?? null,
            'live_target' => $fact['live_target'],
            'current_topic_ref' => ($fact['topic_id'] ?? null) !== null ? 'topic:'.$fact['topic_id'] : null,
            'candidate_topic_refs' => array_map(static fn (int $id): string => 'topic:'.$id, $check['candidates']),
            'skill_node_id' => $p['skill_mapping']['skill_node_id'] ?? null,
        ], static fn ($v): bool => $v !== null);
    }

    /** What the Owner decided about this Keyword before, in one line for the Agent. */
    private static function ownerHistory(?array $prior): ?array
    {
        return $prior === null ? null : array_filter(['state' => $prior['state'], 'decision' => $prior['decision'], 'topic_ref' => $prior['proposal']['topic_ref'] ?? null,
            'reason' => $prior['proposal']['reason'] ?? null], static fn ($v): bool => $v !== null);
    }

    private function normalizeProposalConfidence(mixed $raw): ?float
    {
        if ($raw === null || is_bool($raw) || is_array($raw) || is_object($raw)) {
            return null;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || ! is_numeric($trimmed)) {
                return null;
            }
            $val = (float) $trimmed;
        } elseif (is_int($raw) || is_float($raw)) {
            $val = (float) $raw;
        } else {
            return null;
        }
        if (! is_finite($val) || $val < 0.0 || $val > 100.0) {
            return null;
        }

        return $val > 1.0 ? round($val / 100.0, 4) : round($val, 4);
    }

    /**
     * The active Skill Catalog as two lookups: Catalog Topic id → Skill Node id, and the set of Skill Node ids. Read
     * only when a record names a node or a Catalog Topic. null = catalog unavailable ⇒ nothing named can be confirmed.
     *
     * @param  array<int, mixed>  $items
     * @return array{0: array<string, string>|null, 1: array<string, true>|null}
     */
    private function catalogMaps(int $siteId, array $items): array
    {
        $needed = false;
        foreach ($items as $it) {
            $sm = is_array($it) && is_array($it['skill_mapping'] ?? null) ? $it['skill_mapping'] : $it;
            foreach (['catalog_topic_id', 'skill_node_id', 'primary_node_id'] as $key) {
                if (is_array($sm) && isset($sm[$key]) && $sm[$key] !== '') {
                    $needed = true;

                    break 2;
                }
            }
        }
        if (! $needed) {
            return [[], []];
        }
        try {
            $scope = app(RangeTagService::class)->scopeForSite($siteId);
            $catalog = app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']);
        } catch (Throwable $e) {
            report($e);

            return [null, null];
        }
        if (! is_array($catalog)) {
            return [null, null];
        }
        $map = [];
        $nodes = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            if (is_array($n) && isset($n['id'])) {
                $nodes[(string) $n['id']] = true;
            }
            foreach ((array) (is_array($n) ? ($n['topics'] ?? []) : []) as $t) {
                if (is_array($t) && isset($t['id'], $n['id'])) {
                    $map[(string) $t['id']] = (string) $n['id'];
                }
            }
        }

        return [$map, $nodes];
    }

    /**
     * The single Website Topic of this site that the given Canonical Tags point to, or null when it is not clear:
     * only ACTIVE tags count (a tag waiting in Tag Review decides nothing), catalog-only tags neither help nor block,
     * two or more Website Topics = ambiguous (stays Other). Same relation as K19 Semantic Scan; deterministic, no AI.
     *
     * @param  array<int, int|string>  $tagIds
     * @return array{topic_id: int, tag_ids: list<int>}|null
     */
    private function topicFromCanonicalTags(int $siteId, array $tagIds): ?array
    {
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds), static fn (int $v): bool => $v > 0)));
        if ($tagIds === [] || ! RangeTagService::ready()) {
            return null;
        }
        $db = DB::connection(self::C);
        $active = $db->table('seo_range_tags')->whereIn('id', $tagIds)->where('state', RangeTagService::STATE_ACTIVE)->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        if ($active === []) {
            return null;
        }
        $byTopic = [];
        foreach ($db->table('seo_range_tag_topics')->whereIn('tag_id', $active)->where('topic_kind', 'website')->where('site_id', $siteId)->get(['tag_id', 'topic_id']) as $r) {
            if ((int) $r->topic_id > 0) {
                $byTopic[(int) $r->topic_id][] = (int) $r->tag_id;
            }
        }
        if (count($byTopic) !== 1) {
            return null;
        }
        $topicId = (int) array_key_first($byTopic);
        if (! $db->table('seo_topics')->where('site_id', $siteId)->where('id', $topicId)->exists()) {
            return null;
        }
        $tags = array_values(array_unique($byTopic[$topicId]));
        sort($tags);

        return ['topic_id' => $topicId, 'tag_ids' => $tags];
    }

    /**
     * Review list (Initialization Plan) with category filter: quarantine | topic | new_topic | all
     * (+ legacy tags | directions | keep for RC1 history display — deprecated for unlock decisions).
     *
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    public function review(int $siteId, string $runRef, array $filter = []): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $perPage = max(1, min(200, (int) ($filter['per_page'] ?? 50)));
        $page = max(1, (int) ($filter['page'] ?? 1));
        $q = $db->table('seo_foundation_ledger as l')->join('keywords as k', 'k.id', '=', 'l.keyword_id')->where('l.run_ref', $runRef)
            ->where('l.site_id', $siteId)->where('l.state', '!=', 'queued');
        // KF V5.2 Manager Review: categories from structured fields (FoundationReviewModel), never a JSON substring.
        $model = app(FoundationReviewModel::class);
        $ids = $model->filterIds($siteId, $runRef, $filter);
        if ($ids !== null) {
            $q->whereIn('l.id', $ids === [] ? [-1] : $ids);
        }
        if (in_array($filter['state'] ?? null, ['retrieved', 'evaluated', 'proposed', 'approved', 'rejected', 'applied', 'stale', 'failed'], true)) {
            $q->where('l.state', $filter['state']);
        }
        if (($s = trim((string) ($filter['search'] ?? ''))) !== '') {
            \App\Support\Database\AccentInsensitiveLike::where($q, 'k.phrase', '%'.strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']).'%', escape: '!');
        }
        $total = (clone $q)->count();
        $rows = $q->orderBy('l.batch_no')->orderBy('l.id')->forPage($page, $perPage)->get(['l.id', 'l.keyword_id', 'k.phrase', 'l.state', 'l.decision', 'l.proposal', 'l.result', 'l.error', 'l.batch_no']);
        $topicNames = [];
        $ids = [];
        $keywordIds = [];
        foreach ($rows as $r) {
            $keywordIds[] = (int) $r->keyword_id;
            $p = json_decode((string) $r->proposal, true) ?: [];
            foreach (['topic_ref', 'topic_from'] as $f) {
                if (isset($p[$f])) {
                    $ids[] = (int) substr((string) $p[$f], 6);
                }
            }
        }
        if ($ids !== []) {
            $topicNames = $db->table('seo_topics')->where('site_id', $siteId)->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
        }
        $currentTopics = [];
        if ($keywordIds !== []) {
            foreach ($db->table('seo_topic_keywords as tk')->leftJoin('seo_topics as t', 't.id', '=', 'tk.topic_id')->where('tk.site_id', $siteId)->whereIn('tk.keyword_id', array_unique($keywordIds))->get(['tk.keyword_id', 'tk.topic_id', 't.name']) as $tr) {
                $currentTopics[(int) $tr->keyword_id] = ['ref' => 'topic:'.(int) $tr->topic_id, 'name' => (string) $tr->name];
            }
        }
        $roles = app(FoundationInventoryQuery::class)->rolesForKeywordIds($siteId, $keywordIds, null);
        $focus = $this->focusTargets($siteId, $keywordIds);
        $urls = $this->keywordMetaMap($keywordIds, KeywordMetaKey::siteTargetUrl($siteId));
        $items = [];
        foreach ($rows as $r) {
            $kid = (int) $r->keyword_id;
            $p = json_decode((string) $r->proposal, true) ?: [];
            foreach (['topic_ref' => 'topic_name', 'topic_from' => 'topic_from_name'] as $f => $n) {
                if (isset($p[$f])) {
                    $p[$n] = $topicNames[(int) substr((string) $p[$f], 6)] ?? null;
                }
            }
            $ft = $focus[$kid][0] ?? null;
            $items[] = [
                'ledger_id' => (int) $r->id,
                'keyword_id' => $kid,
                'ref' => 'keyword:'.$kid,
                'phrase' => (string) $r->phrase,
                'state' => (string) $r->state,
                'decision' => $r->decision,
                'proposal' => $p,
                'result' => $r->result ? json_decode((string) $r->result, true) : null,
                'error' => $r->error,
                'batch_no' => $r->batch_no !== null ? (int) $r->batch_no : null,
                'roles' => $roles[$kid] ?? [],
                'seo_target_title' => $ft['title'] ?? null,
                'seo_target_url' => $urls[$kid] ?? null,
                'page_type' => $ft['page_type'] ?? null,
                'wp_post_type' => $ft['wp_post_type'] ?? null,
                'article_type' => $ft['wp_post_type'] ?? ($ft['page_type'] ?? null),
                'topic' => $currentTopics[$kid] ?? null,
            ];
        }
        $summary = $model->summary($siteId, $runRef);
        $queues = $model->queues($siteId, $runRef);
        $enriched = $model->enrichItems($siteId, $items);
        $nextCase = null;
        $cat = (string) ($filter['category'] ?? '');
        foreach ($model->rows($siteId, $runRef) as $mr) {
            if ($cat !== '' && $cat !== 'all' && ! in_array($cat, $mr['cats'], true)) {
                continue;
            }
            if (FoundationReviewModel::isOwnerPending($mr['state'], $mr['decision'], $mr['p'])) {
                $nextCase = ['ledger_id' => $mr['id'], 'keyword_id' => $mr['keyword_id'], 'ref' => 'keyword:'.$mr['keyword_id']];
                break;
            }
        }

        return [
            'run_ref' => $runRef,
            'items' => $enriched,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'summary' => $summary,
            'queues' => $queues,
            'next_case' => $nextCase,
            'doubt_open' => $model->doubtOpenCount($siteId, $runRef),
            'decidable' => FoundationReviewModel::DECIDABLE,
            'coverage' => $this->coverage($siteId, $runRef),
        ];
    }

    /**
     * Manager decision on selected rows (ledger ids or refs) or a whole category. Only valid proposals (FoundationReviewModel::DECIDABLE) change;
     * decided/applied rows are untouched.
     *
     * @param  array<string, mixed>  $input  {ledger_id?, ledger_ids?, refs?, category?, approve: bool}
     * @return array<string, mixed>
     */
    public function decide(int $siteId, string $runRef, array $input, int $actorId): array
    {
        $this->assertRun($siteId, $runRef);
        $approve = ($input['approve'] ?? true) !== false;
        if (isset($input['ledger_id']) && ! isset($input['ledger_ids'])) {
            $input['ledger_ids'] = [(int) $input['ledger_id']];
        }
        if (($input['category'] ?? null) === 'case_study') {
            return $this->decideCaseStudies($siteId, $runRef, $input, $approve, $actorId);
        }
        // P0 Review Safety: only valid proposals (Cách ly / Chuyển Topic) of this site + run + tab; Giữ nguyên
        // (evaluated), Nghi vấn and legacy categories are never changed by approve/reject.
        $model = app(FoundationReviewModel::class);
        $scope = $model->decideScope($siteId, $runRef, $input, $approve);
        $changed = 0;
        $skipped = $scope['skipped'];
        if ($scope['ids'] !== []) {
            $db = DB::connection(self::C);
            $now = now();
            $at = $now->toIso8601String();
            $targetState = $approve ? 'approved' : 'rejected';
            $allowedFrom = $approve ? ['proposed', 'rejected'] : ['proposed', 'approved'];
            $db->transaction(function () use ($db, $siteId, $runRef, $scope, $targetState, $allowedFrom, $approve, $actorId, $now, $at, &$changed, &$skipped): void {
                $rows = $db->table('seo_foundation_ledger')
                    ->where('run_ref', $runRef)->where('site_id', $siteId)->whereIn('id', $scope['ids'])
                    ->lockForUpdate()->get(['id', 'state', 'proposal', 'result']);
                foreach ($rows as $row) {
                    if (! in_array((string) $row->state, $allowedFrom, true)) {
                        $skipped++;
                        continue;
                    }
                    $p = json_decode((string) $row->proposal, true) ?: [];
                    $p['decision_source'] = 'owner';
                    if (isset($p['semantic_check'])) {
                        $p['semantic_check']['verdict'] = 'owner_decided'; // reopened later: back to the Owner, not to the Agent
                    }
                    $res = $row->result ? (json_decode((string) $row->result, true) ?: []) : [];
                    $res['decision_history'] = array_merge($res['decision_history'] ?? [], [[
                        'action' => $approve ? 'approve' : 'reject',
                        'from_state' => (string) $row->state,
                        'to_state' => $targetState,
                        'decision_source' => 'owner',
                        'by' => $actorId,
                        'at' => $at,
                    ]]);
                    $db->table('seo_foundation_ledger')->where('id', $row->id)->update([
                        'state' => $targetState,
                        'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'result' => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'decided_by' => $actorId,
                        'decided_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $changed++;
                }
            });
        }
        $model->forget();

        return ['run_ref' => $runRef, 'changed' => $changed, 'skipped' => $skipped, 'category' => $scope['category'], 'coverage' => $this->coverage($siteId, $runRef)];
    }

    /** Edits one Cách ly/Nghi vấn Keyword in place and invalidates only its old Audit result. */
    public function editReviewKeyword(int $siteId, string $runRef, int $ledgerId, string $phrase): array
    {
        $this->assertRun($siteId, $runRef);
        $phrase = Keyword::preparePhraseForStorage($phrase);
        if ($phrase === '') {
            throw new InvalidArgumentException('KEYWORD_PHRASE_REQUIRED: Keyword phrase is required.');
        }
        $db = DB::connection(self::C);
        $row = $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $runRef)->where('id', $ledgerId)->first();
        if ($row === null) {
            throw new InvalidArgumentException('REVIEW_KEYWORD_NOT_FOUND: Keyword is outside this Survey run.');
        }
        $proposal = json_decode((string) $row->proposal, true) ?: [];
        if ((string) ($row->decision ?? '') !== 'quarantine' && ! is_array($proposal['doubt'] ?? null)) {
            throw new InvalidArgumentException('REVIEW_KEYWORD_EDIT_SCOPE: Only Cách ly or Nghi vấn can be edited here.');
        }
        $keyword = Keyword::query()->whereKey((int) $row->keyword_id)->first();
        if (! $keyword instanceof Keyword) {
            throw new InvalidArgumentException('REVIEW_KEYWORD_NOT_FOUND: Keyword no longer exists.');
        }
        $duplicate = app(KeywordPersistenceService::class)->findByPhrase($phrase);
        if ($duplicate instanceof Keyword && (int) $duplicate->id !== (int) $keyword->id) {
            throw new InvalidArgumentException('KEYWORD_PHRASE_DUPLICATE: Another Keyword already has this phrase.');
        }
        $previous = (string) $keyword->phrase;
        if ($previous === $phrase) {
            return ['ledger_id' => $ledgerId, 'keyword_id' => (int) $keyword->id, 'phrase' => $phrase, 'changed' => false, 'state' => (string) $row->state];
        }
        $keyword->forceFill(['phrase' => $phrase])->saveQuietly();
        app(KeywordPhraseUpdateService::class)->propagate($keyword->fresh(), $previous);
        $db->table('seo_foundation_ledger')->where('id', $ledgerId)->update([
            'phrase_hash' => $this->hash($phrase), 'state' => 'stale', 'proposal' => null, 'decision' => null,
            'result' => null, 'error' => 'phrase_changed_since_survey', 'decided_by' => null, 'decided_at' => null, 'updated_at' => now(),
        ]);
        app(FoundationReviewModel::class)->forget();

        return ['ledger_id' => $ledgerId, 'keyword_id' => (int) $keyword->id, 'phrase' => $phrase, 'changed' => true, 'state' => 'stale', 'needs_resurvey' => true];
    }

    /** Reuses the Web Quality Tag classifier and scans Case Study candidates without a Provider call. */
    public function scanTags(int $siteId, string $runRef): array
    {
        $this->assertRun($siteId, $runRef);
        $quality = app(KeywordQualityService::class);
        $quality->scanSite($siteId, false);

        $db = DB::connection(self::C);
        $rows = $db->table('seo_foundation_ledger as l')->join('keywords as k', 'k.id', '=', 'l.keyword_id')
            ->where('l.site_id', $siteId)->where('l.run_ref', $runRef)
            ->whereIn('l.state', ['retrieved', 'evaluated', 'proposed', 'approved', 'rejected'])
            ->get(['l.id', 'l.keyword_id', 'l.decision', 'l.proposal', 'k.phrase']);
        $focus = $this->focusTargets($siteId, $rows->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all());
        $counts = ['scanned' => $rows->count(), 'matched' => 0, 'proposed' => 0, 'auto_approved' => 0, 'preserved' => 0];
        foreach ($rows as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            if (($row->decision ?? 'keep') === 'quarantine') {
                continue;
            }
            $target = $focus[(int) $row->keyword_id][0] ?? [];
            $candidate = $this->caseStudyProposal($target, (string) $row->phrase, $p['group_ref'] ?? null);
            if ($candidate === null) {
                continue;
            }
            $counts['matched']++;
            $old = is_array($p['case_study'] ?? null) ? $p['case_study'] : null;
            if ($old !== null && in_array($old['review_state'] ?? null, ['approved', 'rejected'], true)) {
                $counts['preserved']++;
                continue;
            }
            $p['case_study'] = $candidate + [
                'review_state' => 'approved',
                'decision_source' => 'auto',
                'decided_at' => now()->toIso8601String(),
            ];
            $db->table('seo_foundation_ledger')->where('id', $row->id)->update(['proposal' => json_encode($p, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $counts['auto_approved']++;
        }
        app(FoundationReviewModel::class)->forget();
        $qp = $quality->scanProgress($siteId);

        return ['quality' => ['status' => $qp['status'], 'processed' => $qp['processed'], 'total' => $qp['total']], 'case_study' => $counts];
    }

    /** Case Study review changes only its System Tag proposal (or removes an applied CASE_STUDY tag), never Survey/Canonical Tag mapping. */
    private function decideCaseStudies(int $siteId, string $runRef, array $input, bool $approve, int $actorId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($input['ledger_ids'] ?? [])), static fn (int $v): bool => $v > 0)));
        $db = DB::connection(self::C);
        $changed = 0;
        $now = now();
        $at = $now->toIso8601String();
        $removedApplied = false;
        $db->transaction(function () use ($db, $siteId, $runRef, $ids, $approve, $actorId, $now, $at, &$changed, &$removedApplied): void {
            $q = $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $runRef);
            if ($ids !== []) {
                $q->whereIn('id', array_slice($ids, 0, 5000));
            }
            foreach ($q->lockForUpdate()->get(['id', 'keyword_id', 'proposal', 'result']) as $row) {
                $p = json_decode((string) $row->proposal, true) ?: [];
                if (! is_array($p['case_study'] ?? null)) {
                    continue;
                }
                $current = (string) ($p['case_study']['review_state'] ?? 'proposed');
                if (! in_array($current, $approve ? ['proposed', 'rejected'] : ['proposed', 'approved'], true)) {
                    continue;
                }
                $targetState = $approve ? 'approved' : 'rejected';
                $p['case_study']['review_state'] = $targetState;
                $p['case_study']['decision_source'] = 'owner';
                $p['case_study']['decided_by'] = $actorId;
                $p['case_study']['decided_at'] = $at;
                $res = $row->result ? (json_decode((string) $row->result, true) ?: []) : [];
                if (! $approve && ($res['case_study'] ?? null) === 'applied') {
                    $this->removeAppliedCaseStudyTag($siteId, (int) $row->keyword_id, $actorId, $now);
                    $res['case_study'] = 'removed';
                    $removedApplied = true;
                }
                $res['decision_history'] = array_merge($res['decision_history'] ?? [], [[
                    'action' => $approve ? 'case_study.approve' : 'case_study.remove',
                    'from_state' => $current,
                    'to_state' => $targetState,
                    'decision_source' => 'owner',
                    'by' => $actorId,
                    'at' => $at,
                ]]);
                $db->table('seo_foundation_ledger')->where('id', $row->id)->update([
                    'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'result' => json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => $now,
                ]);
                $changed++;
            }
        });
        if ($removedApplied) {
            $this->scope->forget($siteId);
        }
        app(FoundationReviewModel::class)->forget();

        return ['run_ref' => $runRef, 'changed' => $changed, 'skipped' => max(0, count($ids) - $changed), 'category' => 'case_study', 'coverage' => $this->coverage($siteId, $runRef)];
    }

    /** Removes official CASE_STUDY system tag from seo_object_assessments via supersede so Keyword returns to normal flow. */
    private function removeAppliedCaseStudyTag(int $siteId, int $keywordId, int $actorId, \Illuminate\Support\Carbon $now): void
    {
        if (! PlanV2AssessmentService::ready()) {
            return;
        }
        $db = DB::connection(self::C);
        $active = $db->table('seo_object_assessments')
            ->where('site_id', $siteId)
            ->where('object_type', 'keyword')
            ->where('object_id', $keywordId)
            ->where('field', 'system_tags')
            ->whereNull('superseded_at')
            ->lockForUpdate()
            ->get(['id', 'value', 'data_language', 'source', 'plan_ref', 'group_key']);
        foreach ($active as $row) {
            $tags = json_decode((string) $row->value, true);
            if (! is_array($tags) || ! in_array('CASE_STUDY', $tags, true)) {
                continue;
            }
            $db->table('seo_object_assessments')->where('id', $row->id)->update(['superseded_at' => $now, 'updated_at' => $now]);
            $remaining = array_values(array_filter($tags, static fn ($t): bool => $t !== 'CASE_STUDY'));
            if ($remaining !== []) {
                $db->table('seo_object_assessments')->insert([
                    'site_id' => $siteId,
                    'object_type' => 'keyword',
                    'object_id' => $keywordId,
                    'field' => 'system_tags',
                    'value' => json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'data_language' => $row->data_language,
                    'source' => PlanV2AssessmentService::SOURCE_MANUAL,
                    'plan_ref' => $row->plan_ref,
                    'group_key' => $row->group_key,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * Applies approved rows (up to APPLY_CHUNK per call; the caller repeats while `remaining` > 0), then verifies.
     * Idempotent: applied rows are skipped; each row re-checks keyword existence + phrase snapshot (drift ⇒ stale).
     *
     * @return array<string, mixed>
     */
    public function apply(int $siteId, string $runRef, int $actorId): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $db->table('seo_site_foundations')->where('site_id', $siteId)->where('state', '!=', 'ready')->update(['state' => 'applying', 'updated_at' => now()]);
        $rows = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('state', 'approved')->orderBy('id')->limit(self::APPLY_CHUNK)->get();
        $phrases = $db->table('keywords')->whereIn('id', $rows->pluck('keyword_id')->all())->pluck('phrase', 'id')->all();
        $prov = ['plan_ref' => 'foundation:'.$runRef, 'group_key' => 'foundation', 'actor_id' => $actorId, 'data_language' => null];
        $counts = ['applied' => 0, 'stale' => 0, 'failed' => 0, 'tags_applied' => 0];
        $topicMoves = [];
        $liveRows = [];
        foreach ($rows as $r) {
            $kid = (int) $r->keyword_id;
            if (! isset($phrases[$kid]) || $this->hash((string) $phrases[$kid]) !== (string) $r->phrase_hash) {
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => 'stale', 'error' => isset($phrases[$kid]) ? 'phrase_changed_since_survey' : 'keyword_deleted', 'updated_at' => now()]);
                $counts['stale']++;

                continue;
            }
            $liveRows[] = $r;
        }
        $this->materializeNewTopicApprovals($siteId, $liveRows, $db);
        $protected = $this->acceptance()->protectedIds($siteId, array_map(static fn ($r): int => (int) $r->keyword_id, $liveRows));
        foreach ($liveRows as $r) {
            $kid = (int) $r->keyword_id;
            $ref = 'keyword:'.$kid;
            $p = json_decode((string) $db->table('seo_foundation_ledger')->where('id', $r->id)->value('proposal'), true) ?: [];
            try {
                $result = json_decode((string) ($r->result ?? ''), true) ?: [];
                if (($p['topic_source'] ?? null) === self::TOPIC_SOURCE_CANONICAL_TAG && isset($p['topic_ref'])
                    && $db->table('seo_topic_keywords')->where('site_id', $siteId)->where('keyword_id', $kid)->exists()) {
                    unset($p['topic_ref']); // a Topic given meanwhile (user, Semantic Scan) is never overwritten by a system proposal
                    $result['topic'] = ['state' => 'unchanged', 'reason' => 'keyword_has_topic'];
                }
                if (($p['decision'] ?? 'keep') === 'quarantine' && isset($protected[$kid])) {
                    $p['decision'] = 'keep'; // P1: restored by the user after the proposal — the user decision wins
                    $result['quarantine'] = 'blocked_user_protected';
                }
                if (($p['decision'] ?? 'keep') === 'quarantine') {
                    $this->quarantine->quarantine($siteId, SeoContentQuarantine::TYPE_KEYWORD, [$kid], $p['reason'] ?? 'Foundation: không phù hợp chiến lược', $actorId, SeoContentQuarantine::SOURCE_FOUNDATION);
                    $result['quarantine'] = 'applied';
                    $result['decision'] = $this->assessments->record($siteId, $ref, ['decision' => ['action' => 'keyword.quarantine', 'reason' => $p['reason'] ?? null, 'approved_at' => now()->toIso8601String()]], $prov);
                    if (! empty($p['quality_tags'])) {
                        $svc = app(KeywordQualityService::class);
                        $codes = array_values(array_unique(array_merge($svc->codesFor($siteId, $kid), $p['quality_tags'])));
                        $svc->syncManual($siteId, $kid, $codes);
                        $result['quality_tags'] = $codes;
                        $this->assessments->record($siteId, $ref, ['quality_tags' => $codes], $prov);
                    }
                } elseif (isset($p['topic_ref']) && ($p['decision'] ?? 'keep') === 'keep') {
                    $topicMoves[] = $r;
                } else {
                    $fields = array_filter([
                        'strategy_directions' => $p['directions'] ?? null,
                        'relevance' => $p['relevance'] ?? null,
                        'decision' => array_filter(['action' => 'keyword.keep', 'reason' => $p['reason'] ?? null, 'new_topic' => $p['new_topic'] ?? null, 'approved_at' => now()->toIso8601String()]),
                        'system_tags' => (($p['case_study']['review_state'] ?? null) === 'approved') ? ['CASE_STUDY'] : null,
                    ], static fn ($v) => $v !== null);
                    if ($fields !== []) {
                        $result['enrichment'] = $this->assessments->record($siteId, $ref, $fields, $prov);
                    }
                }
                $result = $result + $this->applyProposalTags($siteId, $kid, $ref, $p, $prov);
                if (! empty($p['range_tag_ids']) && ($p['decision'] ?? 'keep') === 'keep' && RangeTagService::ready()) {
                    try {
                        $result['range_tags'] = app(RangeTagService::class)->mapKeyword($siteId, $kid, (array) $p['range_tag_ids'], RangeTagService::SOURCE_AUDIT, $runRef);
                    } catch (\RuntimeException $e) {
                        $result['range_tags'] = ['mapped' => 0, 'error' => mb_substr($e->getMessage(), 0, 160)]; // keep/topic decisions still apply
                    }
                }
                if (! empty($result['semantic_tags_applied']) || ! empty($result['quality_tags'])) {
                    $counts['tags_applied']++;
                }
                $pendingTopic = isset($p['topic_ref']) && ($p['decision'] ?? 'keep') === 'keep';
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update([
                    'state' => $pendingTopic ? 'approved' : 'applied',
                    'result' => json_encode($result, JSON_UNESCAPED_UNICODE),
                    'applied_at' => $pendingTopic ? null : now(),
                    'error' => null,
                    'updated_at' => now(),
                ]);
                if (! $pendingTopic) {
                    $counts['applied']++;
                }
            } catch (\Throwable $e) {
                report($e);
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
                $counts['failed']++;
            }
        }
        $counts['tags_applied'] += $this->applyEvaluatedTagRows($siteId, $runRef, $prov, $db);
        // Topic membership through the Plan V2 executor (locks, DNA rebuild, enrichment) in one call.
        if ($topicMoves !== []) {
            $items = array_map(static function ($r): array {
                $p = json_decode((string) $r->proposal, true) ?: [];

                return ['ref' => 'keyword:'.(int) $r->keyword_id, 'reason' => $p['reason'] ?? null, 'proposed' => ['topic_ref' => $p['topic_ref']]];
            }, $topicMoves);
            try {
                $res = app(PlanV2ApplyService::class)->apply($siteId, null, ['action' => 'keyword.assign_topic', 'plan_ref' => $prov['plan_ref'], 'group_key' => 'foundation.topic', 'items' => $items], $actorId);
            } catch (\Throwable $e) {
                report($e);
                $res = ['body' => ['error' => ['message' => 'topic_apply_failed: '.mb_substr($e->getMessage(), 0, 200)]]];
            }
            $byRef = [];
            foreach (($res['body']['results'] ?? []) as $x) {
                $byRef[(string) $x['ref']] = $x;
            }
            foreach ($topicMoves as $r) {
                $x = $byRef['keyword:'.(int) $r->keyword_id] ?? ['state' => 'failed', 'reason' => $res['body']['error']['message'] ?? 'no_result'];
                $ok = in_array($x['state'], ['applied', 'unchanged'], true);
                $prev = json_decode((string) $db->table('seo_foundation_ledger')->where('id', $r->id)->value('result'), true) ?: [];
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => $ok ? 'applied' : 'failed', 'result' => json_encode($prev + ['topic' => $x], JSON_UNESCAPED_UNICODE),
                    'applied_at' => $ok ? now() : null, 'error' => $ok ? null : mb_substr((string) ($x['reason'] ?? 'topic_move_failed'), 0, 500), 'updated_at' => now()]);
                $counts[$ok ? 'applied' : 'failed']++;
            }
        }
        $this->scope->forget($siteId);
        $remaining = (int) $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('state', 'approved')->count();
        if ($remaining === 0) {
            $counts['case_study_tags'] = $this->applyApprovedCaseStudies($siteId, $runRef, $prov);
            $counts['range_tags_mapped'] = $this->applyEvaluatedRangeTags($siteId, $runRef);
            // KF V6 / K18: the Audit's Skill Mapping (Node + nullable Catalog Topic) becomes official here, independent of Tags.
            $counts['skill_mapping'] = app(FoundationSkillMappingService::class)->apply($siteId, $runRef, $actorId);
            // The completed run is the authority for its Keywords: workflow mappings it no longer supports are withdrawn
            // (manual Skill Mapping and non-audit Tag relations kept).
            $counts['mappings_withdrawn'] = app(FoundationSkillMappingService::class)->withdrawStale($siteId, $runRef, true);
        }
        $verify = $remaining === 0 ? $this->verify($siteId, $runRef, $actorId) : null;

        return ['run_ref' => $runRef, 'counts' => $counts, 'remaining' => $remaining, 'verification' => $verify, 'status' => $this->status($siteId)];
    }

    /** Applies only reviewed System Tags; it never changes Product, SEO Target, Topic, Skill or Canonical mappings. */
    private function applyApprovedCaseStudies(int $siteId, string $runRef, array $provenance): int
    {
        $db = DB::connection(self::C);
        $applied = 0;
        foreach ($db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $runRef)->get(['keyword_id', 'proposal', 'result']) as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            if (($p['case_study']['review_state'] ?? null) !== 'approved') {
                continue;
            }
            $result = json_decode((string) $row->result, true) ?: [];
            if (($result['case_study'] ?? null) === 'applied') {
                continue;
            }
            $this->assessments->record($siteId, 'keyword:'.(int) $row->keyword_id, ['system_tags' => ['CASE_STUDY']], $provenance);
            $result['case_study'] = 'applied';
            $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('keyword_id', $row->keyword_id)
                ->update(['result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $applied++;
        }

        return $applied;
    }

    /**
     * Expanded Case Study candidate discovery (UNION: wp_post_type=product OR Named Entity).
     * Manager approval is required before exclusion.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>|null
     */
    private function caseStudyProposal(array $target, string $phrase, mixed $groupRef): ?array
    {
        return app(FoundationCaseStudyDetector::class)->detect(
            $phrase,
            $target,
            $groupRef !== null ? (string) $groupRef : null
        );
    }

    /**
     * Returns a website to "waiting for Manager review" after decisions that must not count as the owner's
     * (e.g. acceptance testing), keeping the whole survey (proposals are reused, no provider call).
     *
     * - Ledger: rejected / approved rows → proposed; an applied quarantine row whose quarantine no longer exists →
     *   proposed, and the side effects written by that apply are withdrawn (its Foundation assessments superseded,
     *   the quality tags / suppressions created by the apply removed). Applied rows whose effect is still live
     *   stay applied (the Manager restores them from Quarantine). Every previous decision is kept in
     *   `result.decision_history`.
     * - Website: state review, unlock cleared (growth locked again by the gate); history in `apply_report`.
     * - Master Strategy (optional): every active/superseded revision approved before the reopen becomes
     *   `withdrawn` (kept, with provenance), and the latest body is offered again as a new unapproved draft.
     *
     * @return array<string, mixed>
     */
    public function reopenReview(int $siteId, string $note, ?int $actorId = null, bool $withdrawStrategy = true): array
    {
        $db = DB::connection(self::C);
        $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->first();
        if ($row === null || ! $row->run_ref) {
            throw new InvalidArgumentException('Website has no Foundation survey to reopen.');
        }
        $runRef = (string) $row->run_ref;
        $now = now();
        $at = $now->toIso8601String();
        $out = ['site_ref' => 'site:'.$siteId, 'run_ref' => $runRef, 'ledger' => ['reopened' => 0, 'kept_applied' => 0], 'withdrawn_assessments' => 0, 'removed_quality_tags' => 0, 'removed_suppressions' => 0, 'strategy' => null];

        $db->transaction(function () use ($db, $siteId, $runRef, $row, $note, $actorId, $now, $at, $withdrawStrategy, &$out): void {
            $live = array_fill_keys($db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)
                ->pluck('object_id')->map(static fn ($v): int => (int) $v)->all(), true);
            $rows = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)
                ->whereIn('state', ['approved', 'rejected', 'applied'])->lockForUpdate()->get();
            foreach ($rows as $r) {
                $kid = (int) $r->keyword_id;
                $result = json_decode((string) $r->result, true) ?: [];
                if ($r->state === 'applied' && ($r->decision !== 'quarantine' || isset($live[$kid]))) {
                    $out['ledger']['kept_applied']++;

                    continue;
                }
                $p = json_decode((string) $r->proposal, true) ?: [];
                $entry = ['state' => (string) $r->state, 'decision' => $r->decision, 'decision_source' => $p['decision_source'] ?? null,
                    'decided_by' => $r->decided_by !== null ? (int) $r->decided_by : null,
                    'decided_at' => $r->decided_at ? (string) $r->decided_at : null, 'applied_at' => $r->applied_at ? (string) $r->applied_at : null,
                    'reopened_at' => $at, 'reopened_by' => $actorId, 'note' => mb_substr($note, 0, 300)];
                if ($r->state === 'applied') {
                    $entry['apply_result'] = array_diff_key($result, ['decision_history' => true]);
                    $out['withdrawn_assessments'] += $db->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')->where('object_id', $kid)
                        ->where('plan_ref', 'foundation:'.$runRef)->whereNull('superseded_at')->update(['superseded_at' => $now, 'updated_at' => $now]);
                    if (! empty($result['quality_tags']) && $r->applied_at && Schema::connection(self::C)->hasTable('seo_keyword_quality_tags')) {
                        // syncManual wrote these rows at apply time: remove only rows created by that apply.
                        $since = \Illuminate\Support\Carbon::parse((string) $r->applied_at)->subSeconds(60);
                        $out['removed_quality_tags'] += $db->table('seo_keyword_quality_tags')->where('site_id', $siteId)->where('keyword_id', $kid)->where('created_at', '>=', $since)->delete();
                        if (Schema::connection(self::C)->hasTable('seo_keyword_quality_suppressions')) {
                            $out['removed_suppressions'] += $db->table('seo_keyword_quality_suppressions')->where('site_id', $siteId)->where('keyword_id', $kid)->where('created_at', '>=', $since)->delete();
                        }
                    }
                }
                $result['decision_history'] = array_merge($result['decision_history'] ?? [], [$entry]);
                unset($result['quarantine'], $result['decision'], $result['quality_tags'], $result['enrichment'], $result['topic'], $p['decision_source']);
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => 'proposed', 'decided_by' => null, 'decided_at' => null, 'applied_at' => null,
                    'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'error' => null, 'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'updated_at' => $now]);
                $out['ledger']['reopened']++;
            }

            if ($withdrawStrategy) {
                $approved = $db->table('seo_master_strategies')->where('site_id', $siteId)->whereIn('status', ['active', 'superseded'])->orderBy('version')->lockForUpdate()->get();
                $draft = $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'draft')->exists();
                $latest = $approved->last();
                foreach ($approved as $s) {
                    $prov = json_decode((string) $s->provenance, true) ?: [];
                    $prov['withdrawn'] = ['at' => $at, 'by' => $actorId, 'previous_status' => (string) $s->status, 'note' => mb_substr($note, 0, 300)];
                    $db->table('seo_master_strategies')->where('id', $s->id)->update(['status' => 'withdrawn', 'provenance' => json_encode($prov, JSON_UNESCAPED_UNICODE), 'updated_at' => $now]);
                }
                $newVersion = null;
                if ($latest !== null && ! $draft) {
                    $newVersion = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
                    $db->table('seo_master_strategies')->insert([
                        'site_id' => $siteId, 'version' => $newVersion, 'status' => 'draft', 'body' => $latest->body, 'new_article_ratio' => $latest->new_article_ratio,
                        'provenance' => json_encode(['source' => 'reopen_review', 'copied_from_version' => (int) $latest->version, 'run_ref' => $runRef, 'note' => mb_substr($note, 0, 300)], JSON_UNESCAPED_UNICODE),
                        'change_note' => mb_substr('Bản nháp chờ Manager duyệt (mở lại từ v'.(int) $latest->version.' chưa được Owner xác nhận)', 0, 500),
                        'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $out['strategy'] = ['withdrawn' => $approved->pluck('version')->map(static fn ($v): int => (int) $v)->all(), 'draft_version' => $newVersion];
            }

            $report = json_decode((string) $row->apply_report, true) ?: [];
            $report['reopen_history'] = array_merge($report['reopen_history'] ?? [], [[
                'at' => $at, 'by' => $actorId, 'note' => mb_substr($note, 0, 300),
                'previous' => ['state' => (string) $row->state, 'unlocked_at' => $row->unlocked_at ? (string) $row->unlocked_at : null, 'unlocked_by' => $row->unlocked_by !== null ? (int) $row->unlocked_by : null,
                    'verified_at' => $row->verified_at ? (string) $row->verified_at : null, 'checks' => $report['checks'] ?? null],
                'ledger' => $out['ledger'], 'strategy' => $out['strategy'],
            ]]);
            $db->table('seo_site_foundations')->where('id', $row->id)->update(['state' => 'review', 'unlocked_at' => null, 'unlocked_by' => null, 'verified_at' => null,
                'apply_report' => json_encode($report, JSON_UNESCAPED_UNICODE), 'updated_at' => $now]);
        });
        $this->scope->forget($siteId);
        // Manager decisions withdrawn ⇒ the mappings this run wrote on them are withdrawn too (manual mappings kept).
        $out['mappings_withdrawn'] = app(FoundationSkillMappingService::class)->withdrawStale($siteId, $runRef);
        $out['accepted_unmarked'] = $this->acceptance()->unmarkAcceptedRun($siteId,
            $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all(), $runRef);

        return $out + ['coverage' => $this->coverage($siteId, $runRef), 'status' => $this->status($siteId)];
    }

    /** Re-queues failed rows for apply (approved again) and stale rows for re-survey. @return array<string, mixed> */
    public function retry(int $siteId, string $runRef): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $failed = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('state', 'failed')->update(['state' => 'approved', 'error' => null, 'updated_at' => now()]);
        $stale = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('state', 'stale')->update(['state' => 'retrieved', 'proposal' => null, 'decision' => null, 'updated_at' => now()]);

        return ['failed_requeued' => $failed, 'stale_resurvey' => $stale, 'status' => $this->status($siteId)];
    }

    /**
     * Unlock verification (D-124): coverage complete, nothing approved-but-unapplied / failed / stale, active Master
     * Strategy, every applied quarantine present in Quarantine and the growth scope recounted. Only here is `ready`
     * and `unlocked_at` written; a failed check leaves the website locked with the reasons.
     *
     * @return array<string, mixed>
     */
    public function verify(int $siteId, string $runRef, int $actorId): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $cov = $this->coverage($siteId, $runRef);
        $open = $this->openProposalCounts($runRef);
        $checks = [
            'survey_complete' => $cov['pending'] === 0,
            'decisions_made' => $open['owner'] === 0,
            'agent_review_complete' => $open['agent'] === 0,
            'apply_complete' => $cov['by_state']['approved'] === 0
                && $cov['by_state']['failed'] === 0
                && $cov['by_state']['stale'] === 0
                && $this->unappliedApprovedCaseStudyCount($siteId, $runRef) === 0,
            'strategy_active' => $this->strategies->active($siteId) !== null,
        ];
        $quarantined = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('state', 'applied')->where('decision', 'quarantine')->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all();
        $missing = [];
        foreach (array_chunk($quarantined, 1000) as $chunk) {
            $present = $db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', 'keyword')->whereIn('object_id', $chunk)->pluck('object_id')->map(static fn ($v): int => (int) $v)->all();
            $missing = array_merge($missing, array_values(array_diff($chunk, $present)));
        }
        $this->scope->forget($siteId);
        $excluded = array_fill_keys($this->scope->excludedKeywordIds($siteId), true);
        $notExcluded = array_values(array_filter($quarantined, static fn ($id) => ! isset($excluded[$id])));
        $checks['quarantine_recorded'] = $missing === [];
        $checks['clean_scope_verified'] = $notExcluded === [];
        // KF V6: every decided Skill Mapping of the run is the official value; every official Catalog Topic is in its Node.
        $skillMapping = app(FoundationSkillMappingService::class)->verify($siteId, $runRef);
        $checks['skill_mapping_recorded'] = $skillMapping['ok'];
        $stats = $this->scope->stats($siteId);
        $ok = ! in_array(false, $checks, true);
        $report = ['checked_at' => now()->toIso8601String(), 'checks' => $checks, 'missing_quarantine' => array_slice($missing, 0, 50), 'skill_mapping' => $skillMapping, 'scope' => $stats];
        if ($ok) {
            $report['accepted_marked'] = $this->markVerifiedSnapshot($siteId, $runRef);
        }
        DB::connection(self::C)->transaction(function () use ($db, $siteId, $ok, $report, $actorId): void {
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            $db->table('seo_site_foundations')->where('id', $row->id)->update([
                'state' => $ok ? 'ready' : ($row->unlocked_at ? 'ready' : 'review'),
                'verified_at' => $ok ? now() : $row->verified_at,
                'unlocked_at' => $ok ? ($row->unlocked_at ?? now()) : $row->unlocked_at,
                'unlocked_by' => $ok ? ($row->unlocked_by ?? $actorId) : $row->unlocked_by,
                'apply_report' => json_encode($report, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        });

        return ['ok' => $ok] + $report;
    }

    /** @return array<string, mixed> */
    public function coverage(int $siteId, string $runRef, ?array $languageVariants = null): array
    {
        $db = DB::connection(self::C);
        $inventory = app(FoundationInventoryQuery::class);
        $total = $this->workloadQuery($siteId, $runRef, $languageVariants)->count();
        $all = $inventory->count($siteId, $languageVariants);
        $byState = array_fill_keys(['queued', 'retrieved', 'evaluated', 'proposed', 'approved', 'rejected', 'applied', 'stale', 'failed'], 0);
        $inv = $this->workloadQuery($siteId, $runRef, $languageVariants)->select('keywords.id')->toBase();
        foreach ($db->table('seo_foundation_ledger')->where('run_ref', $runRef)->whereIn('keyword_id', $inv)->selectRaw('state, COUNT(*) as n')->groupBy('state')->get() as $r) {
            $byState[(string) $r->state] = (int) $r->n;
        }
        $done = 0;
        foreach (self::DONE_STATES as $s) {
            $done += $byState[$s];
        }
        $retrievedTotal = $done + $byState['retrieved'] + $byState['stale'];

        return [
            'inventory_total' => $total,
            'inventory_all' => $all,
            'quarantined_excluded' => max(0, $all - $total),
            'inventory_roles' => $inventory->roleBreakdown($siteId, $languageVariants),
            'retrieved' => $retrievedTotal,
            'evaluated' => $done,
            'proposed' => $byState['proposed'] + $byState['approved'] + $byState['rejected'] + $byState['applied'] + $byState['failed'],
            'approved' => $byState['approved'] + $byState['applied'] + $byState['failed'],
            'applied' => $byState['applied'],
            'pending' => max(0, $total - $done),
            'by_state' => $byState,
            'audit_sets' => $this->auditSets($siteId, $runRef, $total),
            'percent' => $total > 0 ? round($done * 100 / $total, 1) : 100.0,
        ];
    }

    /** @return array<string, mixed> */
    public function topicProposals(int $siteId, string $runRef): array
    {
        $this->assertRun($siteId, $runRef);
        $db = DB::connection(self::C);
        $groups = [];
        $rows = $db->table('seo_foundation_ledger as l')
            ->join('keywords as k', 'k.id', '=', 'l.keyword_id')
            ->where('l.run_ref', $runRef)
            ->where('l.decision', 'keep')
            ->whereIn('l.state', ['proposed', 'approved', 'rejected', 'applied', 'evaluated'])
            ->whereNotNull('l.proposal')
            ->when($this->separatesPending($siteId, $runRef), fn ($q) => $this->acceptance()->whereAccepted($q, $siteId, 'l.keyword_id'))
            ->get(['l.id', 'l.keyword_id', 'k.phrase', 'l.proposal', 'l.state']);
        foreach ($rows as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            $name = TopicNaming::canonicalName((string) ($p['new_topic'] ?? ''));
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            $groups[$key] ??= [
                'group_key' => $key,
                'name' => $name,
                'new_topic' => $name,
                'ledger_ids' => [],
                'keywords' => [],
                'pending' => 0,
                'skill_node_id' => null,
                'direction_id' => null,
                'direction_name' => null,
                'knowledge_gap' => null,
                'article_ideas' => [],
                'evidence' => null,
                'existing_content_note' => null,
            ];
            $opp = is_array($p['opportunity'] ?? null) ? $p['opportunity'] : null;
            $sm = is_array($p['skill_mapping'] ?? null) ? $p['skill_mapping'] : null;
            if ($groups[$key]['skill_node_id'] === null) {
                $groups[$key]['skill_node_id'] = $opp['skill_node_id'] ?? ($sm['skill_node_id'] ?? null);
            }
            if ($groups[$key]['direction_id'] === null && is_array($opp)) {
                $groups[$key]['direction_id'] = $opp['direction_id'] ?? null;
                $groups[$key]['direction_name'] = $opp['direction_name'] ?? null;
            }
            if ($groups[$key]['knowledge_gap'] === null && is_array($opp) && ! empty($opp['gap'])) {
                $groups[$key]['knowledge_gap'] = (string) $opp['gap'];
            }
            if (is_array($opp) && ! empty($opp['idea'])) {
                $groups[$key]['article_ideas'][] = (string) $opp['idea'];
            }
            if ($groups[$key]['evidence'] === null && is_array($opp) && ! empty($opp['evidence_note'])) {
                $groups[$key]['evidence'] = (string) $opp['evidence_note'];
            }
            $groups[$key]['keywords'][] = [
                'ledger_id' => (int) $row->id,
                'ref' => 'keyword:'.(int) $row->keyword_id,
                'phrase' => (string) $row->phrase,
                'state' => (string) $row->state,
            ];
            if (in_array((string) $row->state, ['proposed', 'evaluated'], true)) {
                $groups[$key]['ledger_ids'][] = (int) $row->id;
                $groups[$key]['pending']++;
            }
        }
        foreach ($groups as &$g) {
            $g['article_ideas'] = array_values(array_unique(array_slice($g['article_ideas'], 0, 8)));
        }
        unset($g);

        return ['run_ref' => $runRef, 'groups' => array_values($groups)];
    }

    /** @return array<string, mixed> */
    public function synthesize(int $siteId, string $runRef): array
    {
        $this->assertRun($siteId, $runRef);
        $inventory = app(FoundationInventoryQuery::class);
        $db = DB::connection(self::C);
        $quarantine = (int) $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('decision', 'quarantine')->whereIn('state', ['proposed', 'approved', 'applied', 'evaluated'])->count();
        $opportunities = $this->collectGrowthOpportunities($siteId, $runRef);
        $report = [
            'methodology_version' => self::METHODOLOGY_VERSION,
            'generated_at' => now()->toIso8601String(),
            'topic_proposal_groups' => $this->topicProposals($siteId, $runRef)['groups'],
            'quarantine' => ['proposed_or_pending' => $quarantine],
            'inventory_roles' => $inventory->roleBreakdown($siteId, null),
            'site_context' => app(FoundationSiteContextService::class)->compose($siteId),
            'actionable_pending' => $this->openProposalCounts($runRef)['owner'],
            'growth_opportunities' => $opportunities,
            'audit_strategy_version' => $db->table('seo_site_foundations')->where('site_id', $siteId)->value('audit_strategy_version'),
        ];
        $db->table('seo_site_foundations')->where('site_id', $siteId)->update([
            'synthesis_report' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'growth_opportunities' => json_encode($opportunities, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);

        return $report;
    }

    /** @return list<array<string, mixed>> */
    private function collectGrowthOpportunities(int $siteId, string $runRef): array
    {
        $byTopic = [];
        $q = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->whereNotNull('proposal');
        if ($this->separatesPending($siteId, $runRef)) {
            $this->acceptance()->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id'); // QĐ-4a: Pending stays out until merged
        }
        foreach ($q->get(['proposal', 'keyword_id']) as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            // B-KF-11: propose() stores the normalized opportunity under 'opportunity'; legacy keys stay readable.
            $ops = $p['content_opportunities'] ?? ($p['growth_opportunity'] ?? ($p['opportunity'] ?? null));
            if ($ops === null || $ops === '') {
                continue;
            }
            // A single normalized opportunity is an associative array: wrap it, never iterate its fields.
            $list = is_array($ops) ? (array_is_list($ops) ? $ops : [$ops]) : [$ops];
            foreach ($list as $op) {
                if (is_string($op)) {
                    $op = ['idea' => $op];
                }
                if (! is_array($op)) {
                    continue;
                }
                $idea = mb_substr(trim((string) ($op['idea'] ?? $op['title'] ?? '')), 0, 240);
                if ($idea === '') {
                    continue;
                }
                $topicKey = mb_strtolower(trim((string) ($op['topic'] ?? $op['topic_name'] ?? $p['new_topic'] ?? 'general')));
                $byTopic[$topicKey]['topic'] = (string) ($op['topic'] ?? $op['topic_name'] ?? $p['new_topic'] ?? 'Chung');
                $byTopic[$topicKey]['ideas'][$idea] = [
                    'idea' => $idea,
                    'direction_hint' => isset($op['direction']) ? (string) $op['direction']
                        : (isset($op['direction_name']) ? (string) $op['direction_name']
                            : (isset($op['direction_id']) ? (string) $op['direction_id'] : null)),
                    'keyword_ref' => 'keyword:'.(int) $row->keyword_id,
                ];
            }
        }
        $out = [];
        foreach ($byTopic as $group) {
            $out[] = [
                'topic' => $group['topic'],
                'ideas' => array_values(array_slice($group['ideas'], 0, 20)),
            ];
        }

        return array_slice($out, 0, 50);
    }

    public static function languageVariants(?string $dataLanguage): ?array
    {
        $lang = strtolower(trim((string) $dataLanguage));

        return $lang === '' || $lang === 'all' ? null : KeywordWorkspaceLanguageScope::variantsForCode($lang);
    }

    /** @return array{owner: int, agent: int} open proposals of the run, by who has to act */
    public function openProposalCounts(string $runRef): array
    {
        $n = ['owner' => 0, 'agent' => 0];
        $rows = DB::connection(self::C)->table('seo_foundation_ledger')
            ->where('run_ref', $runRef)
            ->whereNotNull('proposal')
            ->where(static function ($q): void {
                $q->where('state', 'proposed')
                    ->orWhere(static function ($dq): void {
                        $dq->whereIn('state', ['evaluated', 'proposed', 'approved', 'rejected'])
                            ->where('proposal', 'like', '%"doubt"%');
                    });
            })
            ->get(['state', 'proposal', 'decision']);
        foreach ($rows as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            if (FoundationReviewModel::isOpenProposal((string) $row->state, $row->decision !== null ? (string) $row->decision : null, $p)) {
                $n[FoundationReviewModel::isAwaitingAgent((string) $row->state, $p) ? 'agent' : 'owner']++;
            }
        }

        return $n;
    }

    private function unappliedApprovedCaseStudyCount(int $siteId, string $runRef): int
    {
        $n = 0;
        foreach (DB::connection(self::C)->table('seo_foundation_ledger')
            ->where('site_id', $siteId)
            ->where('run_ref', $runRef)
            ->where('proposal', 'like', '%"case_study"%')
            ->get(['proposal', 'result']) as $row) {
            $p = json_decode((string) $row->proposal, true) ?: [];
            if (($p['case_study']['review_state'] ?? null) !== 'approved') {
                continue;
            }
            $res = $row->result ? (json_decode((string) $row->result, true) ?: []) : [];
            if (($res['case_study'] ?? null) !== 'applied') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Topic/article opportunity attached to a proposal (Manager reviews; no auto Article create).
     *
     * @param  array<string, mixed>  $it
     * @return array<string, mixed>|null
     */
    private function normalizeOpportunity(array $it): ?array
    {
        $raw = is_array($it['opportunity'] ?? null)
            ? $it['opportunity']
            : (is_array($it['article_opportunity'] ?? null) ? $it['article_opportunity'] : null);
        if ($raw === null && is_array($it['content_opportunities'] ?? null) && isset($it['content_opportunities'][0]) && is_array($it['content_opportunities'][0])) {
            $raw = $it['content_opportunities'][0];
        }
        if (! is_array($raw)) {
            return null;
        }
        $out = array_filter([
            'topic' => ($t = mb_substr(trim((string) ($raw['topic'] ?? $raw['topic_name'] ?? '')), 0, 160)) !== '' ? $t : null,
            'skill_node_id' => ($n = mb_substr(trim((string) ($raw['skill_node_id'] ?? '')), 0, 80)) !== '' ? $n : null,
            'direction_id' => ($d = mb_substr(trim((string) ($raw['direction_id'] ?? $raw['direction'] ?? '')), 0, 80)) !== '' ? $d : null,
            'direction_name' => ($dn = mb_substr(trim((string) ($raw['direction_name'] ?? '')), 0, 120)) !== '' ? $dn : null,
            'idea' => ($i = mb_substr(trim((string) ($raw['idea'] ?? '')), 0, 240)) !== '' ? $i : null,
            'gap' => ($g = mb_substr(trim((string) ($raw['gap'] ?? $raw['knowledge_gap'] ?? '')), 0, 300)) !== '' ? $g : null,
            'evidence_note' => ($e = mb_substr(trim((string) ($raw['evidence_note'] ?? $raw['evidence'] ?? '')), 0, 300)) !== '' ? $e : null,
            'cannibalization_risk' => ! empty($raw['cannibalization_risk']) ? true : null,
        ], static fn ($v) => $v !== null);

        return $out !== [] ? $out : null;
    }

    /**
     * WP5 reverse-mapping fields stored inside ledger proposal JSON.
     * A Skill Node the active catalog does not hold is never recorded as the Keyword's node: the Keyword becomes
     * unclassified and keeps the id it was given in `rejected_skill_node_id` (counted, never moved to a near node).
     *
     * @param  array<string, mixed>  $it
     * @param  array<string, string>|null  $catalogTopicNode  Catalog Topic → Skill Node of the active catalog (null = unavailable)
     * @param  array<string, true>|null  $catalogNodes  Skill Node ids of the active catalog (null = unavailable)
     * @return array<string, mixed>|null
     */
    private function normalizeSkillMapping(array $it, ?array $catalogTopicNode, int &$catalogTopicRejected, ?array $catalogNodes, int &$skillNodeRejected): ?array
    {
        $raw = is_array($it['skill_mapping'] ?? null) ? $it['skill_mapping'] : $it;
        $zone = strtolower(trim((string) ($raw['industry_zone'] ?? $raw['zone'] ?? '')));
        // other = industry-related but catalog uncovered (≠ quarantine). outside = out of industry (signal only).
        $allowedZones = ['core', 'discovery', 'breakout', 'other', 'outside', 'unclassified'];
        if (! in_array($zone, $allowedZones, true)) {
            $zone = isset($raw['industry_zone']) || isset($raw['zone']) || isset($raw['skill_node_id']) || isset($raw['primary_node_id'])
                ? 'unclassified'
                : '';
        }
        $primary = trim((string) ($raw['skill_node_id'] ?? $raw['primary_node_id'] ?? ''));
        $primary = $primary !== '' ? mb_substr($primary, 0, 80) : null;
        // Never invent a nearest node: null is valid for other / outside / unclassified.
        if (in_array($zone, ['other', 'outside', 'unclassified'], true)) {
            $primary = null;
        }
        $rejectedNode = null;
        if ($primary !== null && ! isset($catalogNodes[$primary])) {
            $rejectedNode = $primary;
            $primary = null;
            $skillNodeRejected++;
        }
        $secondary = [];
        if ($primary !== null) {
            foreach (array_slice((array) ($raw['secondary_node_ids'] ?? $raw['skill_node_ids_secondary'] ?? []), 0, 8) as $nid) {
                $s = mb_substr(trim((string) $nid), 0, 80);
                if ($s !== '' && $s !== $primary && isset($catalogNodes[$s])) {
                    $secondary[] = $s;
                }
            }
        }
        $fit = strtolower(trim((string) ($raw['strategy_fit'] ?? '')));
        if (! in_array($fit, ['aligned', 'partial', 'off', 'unknown'], true)) {
            $fit = $zone !== '' ? 'unknown' : '';
        }
        $evidenceStatus = strtolower(trim((string) ($raw['evidence_status'] ?? '')));
        if (! in_array($evidenceStatus, ['sufficient', 'insufficient', 'unavailable'], true)) {
            $evidenceStatus = $zone !== '' ? 'unavailable' : '';
        }
        if ($zone === '' && $primary === null && $fit === '') {
            return null;
        }
        $evidence = is_array($raw['evidence'] ?? null) ? $raw['evidence'] : [];
        $classification = match ($zone) {
            'core', 'discovery', 'breakout' => $primary !== null ? 'matched' : 'unclassified',
            'other' => 'other',
            'outside' => 'outside',
            'unclassified' => 'unclassified',
            default => 'unclassified',
        };
        if ($evidenceStatus === 'insufficient' && $classification === 'matched') {
            $classification = 'unclassified';
        }
        // B-KF-13: Other is only the residual of the Range distribution, never an implicit Expansion
        // Opportunity. Expansion is set only when the Agent says so explicitly.
        $expansion = ! empty($raw['expansion_candidate']) || ! empty($raw['candidate_expansion']);
        // kf-survey.v6: Catalog Topic is an independent, nullable mapping. Kept only when it belongs to the record's own
        // Skill Node in the catalog; otherwise dropped (counted) — never moved to another Node, never inferred.
        $catalogTopic = null;
        $ct = isset($raw['catalog_topic_id']) && is_scalar($raw['catalog_topic_id']) ? trim((string) $raw['catalog_topic_id']) : '';
        if ($ct !== '') {
            if ($primary !== null && $classification === 'matched' && $catalogTopicNode !== null && ($catalogTopicNode[$ct] ?? null) === $primary) {
                $catalogTopic = mb_substr($ct, 0, 120);
            } else {
                $catalogTopicRejected++;
            }
        }

        return array_filter([
            'industry_zone' => $zone !== '' ? $zone : null,
            'classification' => $classification,
            'skill_node_id' => $primary,
            'rejected_skill_node_id' => $rejectedNode,
            'catalog_topic_id' => $catalogTopic,
            'secondary_node_ids' => $secondary !== [] ? array_values(array_unique($secondary)) : null,
            'topic_idea_ref' => ($r = trim((string) ($raw['topic_idea_ref'] ?? ''))) !== '' ? mb_substr($r, 0, 120) : null,
            'strategy_fit' => $fit !== '' ? $fit : null,
            'mapping_confidence' => isset($raw['mapping_confidence']) && is_numeric($raw['mapping_confidence'])
                ? max(0, min(1, (float) $raw['mapping_confidence']))
                : (isset($raw['confidence']) && is_numeric($raw['confidence']) ? max(0, min(1, (float) $raw['confidence'])) : null),
            'evidence_status' => $evidenceStatus !== '' ? $evidenceStatus : null,
            'expansion_candidate' => $expansion ? true : null,
            'evidence' => $evidence !== [] ? [
                'keyword_ref' => isset($evidence['keyword_ref']) ? mb_substr((string) $evidence['keyword_ref'], 0, 40) : null,
                'article_ref' => isset($evidence['article_ref']) ? mb_substr((string) $evidence['article_ref'], 0, 40) : null,
                'topic_ref' => isset($evidence['topic_ref']) ? mb_substr((string) $evidence['topic_ref'], 0, 40) : null,
                'seo_target_ref' => isset($evidence['seo_target_ref']) ? mb_substr((string) $evidence['seo_target_ref'], 0, 40) : null,
                'note' => isset($evidence['note']) ? mb_substr(trim((string) $evidence['note']), 0, 300) : null,
            ] : null,
        ], static fn ($v) => $v !== null);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @param  list<string>|null  $languageVariants
     * @return list<array<string, mixed>>
     */
    private function hydrateInventoryRows(int $siteId, $rows, ?array $languageVariants): array
    {
        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        if ($ids === []) {
            return [];
        }
        $inventory = app(FoundationInventoryQuery::class);
        $quality = $this->qualityCodes($siteId, $ids);
        $focusTargets = $this->focusTargets($siteId, $ids);
        $roles = $inventory->rolesForKeywordIds($siteId, $ids, $languageVariants);
        $targetUrls = $this->keywordMetaMap($ids, KeywordMetaKey::siteTargetUrl($siteId));
        $linkPolicy = $this->keywordMetaMap($ids, KeywordMetaKey::siteLinkPolicySource($siteId));
        $anchorCounts = $this->anchorUsageCounts($siteId, $ids);
        $protected = $this->acceptance()->protectedIds($siteId, $ids);
        $accepted = $this->acceptance()->hasBaseline($siteId) ? $this->acceptance()->acceptedIds($siteId, $ids) : null;
        $items = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $items[] = array_filter([
                'ref' => 'keyword:'.$id,
                'phrase' => (string) $r->phrase,
                'type' => $r->type !== null ? (string) $r->type : null,
                'source' => $r->source !== null ? (string) $r->source : null,
                'roles' => $roles[$id] ?? [],
                'topic' => $r->topic_id ? ['ref' => 'topic:'.(int) $r->topic_id, 'name' => (string) $r->topic_name] : null,
                'keyword_group' => $r->group_id ? ['ref' => 'keyword_group:'.(int) $r->group_id, 'name' => (string) $r->group_name] : null,
                'quality_codes' => $quality[$id] ?? null,
                'focus_targets' => $focusTargets[$id] ?? null,
                'focus_article' => isset($focusTargets[$id][0]) ? $focusTargets[$id][0] : null,
                'target_url' => $targetUrls[$id] ?? null,
                'anchor_usage' => isset($anchorCounts[$id]) ? ['count' => $anchorCounts[$id]] : null,
                'link_policy_source' => $linkPolicy[$id] ?? null,
                'user_protected' => isset($protected[$id]) ? true : null,
                'pending' => $accepted !== null && ! isset($accepted[$id]) ? true : null,
            ], static fn ($v) => $v !== null && $v !== []);
        }

        return $items;
    }

    /** @return array<string, true>|null direction ids of the active or draft strategy (null = none yet, accept any key) */
    private function directionKeys(int $siteId): ?array
    {
        $s = $this->strategies->draft($siteId) ?? $this->strategies->active($siteId);
        if ($s === null || $s['body']['directions'] === []) {
            return null;
        }

        return array_fill_keys(array_column($s['body']['directions'], 'id'), true);
    }

    /** @param list<int> $ids @return array<int, list<string>> */
    private function qualityCodes(int $siteId, array $ids): array
    {
        if ($ids === [] || ! Schema::connection(self::C)->hasTable('seo_keyword_quality_tags')) {
            return [];
        }
        $out = [];
        foreach (DB::connection(self::C)->table('seo_keyword_quality_tags')->where('site_id', $siteId)->whereIn('keyword_id', $ids)->get(['keyword_id', 'code']) as $r) {
            $out[(int) $r->keyword_id][] = (string) $r->code;
        }

        return $out;
    }

    /**
     * Semantic Engine error quality flags per keyword (from seo_keyword_quality_tags and keyword_meta.quality_flags).
     * Only known KeywordQualityCode error codes are included; informational/unknown flags are ignored.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    public function semanticErrorQualityFlags(int $siteId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->qualityCodes($siteId, $ids) as $kid => $codes) {
            foreach ($codes as $c) {
                if (KeywordQualityCode::isKnown($c)) {
                    $out[$kid][] = $c;
                }
            }
        }
        foreach (DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $ids)->where('meta_key', KeywordMetaKey::QualityFlags->value)->get(['keyword_id', 'meta_value']) as $row) {
            $decoded = json_decode((string) $row->meta_value, true);
            if (! is_array($decoded)) {
                continue;
            }
            $kid = (int) $row->keyword_id;
            foreach ($decoded as $flag) {
                $code = (string) $flag;
                if (KeywordQualityCode::isKnown($code)) {
                    $out[$kid][] = $code;
                }
            }
        }
        foreach ($out as $kid => $codes) {
            $out[$kid] = array_values(array_unique($codes));
        }

        return $out;
    }

    /** @param list<string> $codes */
    public static function semanticAgreedQuarantineReason(array $codes, ?string $existingReason): string
    {
        $prefix = 'Semantic Engine ('.implode(', ', $codes).') và Keyword Audit đồng thuận đề xuất Cách ly';
        $base = trim((string) $existingReason);
        $full = $base !== '' ? $prefix.': '.$base : $prefix.'.';

        return mb_substr($full, 0, 600);
    }

    /** @param list<int> $ids @return array<int, list<array<string, mixed>>> */
    private function focusTargets(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection(self::C);
        $map = $db->table('keyword_meta')->whereIn('keyword_id', $ids)->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->pluck('meta_value', 'keyword_id')->all();
        $aids = array_values(array_unique(array_filter(array_map('intval', $map))));
        $articles = $aids === [] ? collect() : $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->whereIn('id', $aids)->get(['id', 'title', 'status'])->keyBy('id');
        $metaRows = $aids === [] ? collect() : $db->table('article_meta')->whereIn('article_id', $aids)->whereIn('meta_key', ['content_type', 'wp_is_term', 'wp_post_type'])->get(['article_id', 'meta_key', 'meta_value']);
        $meta = [];
        foreach ($metaRows as $m) {
            $meta[(int) $m->article_id][(string) $m->meta_key] = (string) $m->meta_value;
        }
        $out = [];
        foreach ($map as $kid => $aid) {
            $a = $articles[(int) $aid] ?? null;
            if (! $a) {
                continue;
            }
            $aid = (int) $aid;
            $am = $meta[$aid] ?? [];
            $pageType = $am['content_type'] ?? $am['wp_post_type'] ?? null;
            if (($am['wp_is_term'] ?? '') === '1' && ($am['wp_post_type'] ?? '') === 'product_cat') {
                $pageType = 'product_cat';
            }
            $out[(int) $kid][] = array_filter([
                'ref' => 'article:'.$aid,
                'title' => (string) $a->title,
                'status' => (string) $a->status,
                'page_type' => $pageType,
                'wp_post_type' => $am['wp_post_type'] ?? null,
            ], static fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, string> */
    private function keywordMetaMap(array $ids, string $metaKey): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $ids)->where('meta_key', $metaKey)->get(['keyword_id', 'meta_value']) as $r) {
            $v = trim((string) $r->meta_value);
            if ($v !== '') {
                $out[(int) $r->keyword_id] = $v;
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, int> */
    private function anchorUsageCounts(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection(self::C)->table('seo_link_maps as m')
            ->join('articles as a', 'a.id', '=', 'm.source_article_id')
            ->where('a.site_id', $siteId)
            ->whereNotNull('m.source_article_id')
            ->whereIn('m.keyword_id', $ids)
            ->selectRaw('m.keyword_id, COUNT(*) as n')
            ->groupBy('m.keyword_id')
            ->get() as $r) {
            $out[(int) $r->keyword_id] = (int) $r->n;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $p @param  array<string, mixed>  $prov @return array<string, mixed> */
    private function applyProposalTags(int $siteId, int $kid, string $ref, array $p, array $prov): array
    {
        if (($p['decision'] ?? 'keep') === 'quarantine') {
            return [];
        }
        $result = [];
        if (! empty($p['semantic_tags']) || ! empty($p['directions']) || isset($p['relevance'])) {
            $fields = array_filter([
                'semantic_tags' => $p['semantic_tags'] ?? null,
                'strategy_directions' => $p['directions'] ?? null,
                'relevance' => $p['relevance'] ?? null,
            ], static fn ($v) => $v !== null);
            if ($fields !== []) {
                $this->assessments->record($siteId, $ref, $fields, $prov);
                if (! empty($p['semantic_tags'])) {
                    $result['semantic_tags_applied'] = true;
                }
            }
        }
        if (! empty($p['quality_tags'])) {
            $svc = app(KeywordQualityService::class);
            $codes = array_values(array_unique(array_merge($svc->codesFor($siteId, $kid), $p['quality_tags'])));
            $svc->syncManual($siteId, $kid, $codes);
            $result['quality_tags'] = $codes;
            $this->assessments->record($siteId, $ref, ['quality_tags' => $codes], $prov);
        }

        return $result;
    }

    private function applyEvaluatedTagRows(int $siteId, string $runRef, array $prov, \Illuminate\Database\Connection $db): int
    {
        $applied = 0;
        $rows = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('decision', 'keep')->where('state', 'evaluated')->whereNotNull('proposal')->get();
        foreach ($rows as $r) {
            $p = json_decode((string) $r->proposal, true) ?: [];
            if (empty($p['semantic_tags']) && empty($p['quality_tags'])) {
                continue;
            }
            $result = json_decode((string) ($r->result ?? ''), true) ?: [];
            if (! empty($result['semantic_tags_applied']) && empty($p['quality_tags'])) {
                continue;
            }
            if (! empty($result['quality_tags']) && empty($p['semantic_tags'])) {
                continue;
            }
            if (! empty($result['semantic_tags_applied']) && ! empty($result['quality_tags'])) {
                continue;
            }
            $kid = (int) $r->keyword_id;
            $merged = $result + $this->applyProposalTags($siteId, $kid, 'keyword:'.$kid, $p, $prov);
            if ($merged === $result) {
                continue;
            }
            $db->table('seo_foundation_ledger')->where('id', $r->id)->update([
                'result' => json_encode($merged, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
            $applied++;
        }

        return $applied;
    }

    /** @param  list<object>  $rows */
    private function materializeNewTopicApprovals(int $siteId, array $rows, \Illuminate\Database\Connection $db): void
    {
        $groups = [];
        foreach ($rows as $r) {
            $p = json_decode((string) $r->proposal, true) ?: [];
            if (($p['decision'] ?? 'keep') !== 'keep' || empty($p['new_topic']) || isset($p['topic_ref'])) {
                continue;
            }
            $name = TopicNaming::canonicalName((string) $p['new_topic']);
            if ($name === '') {
                continue;
            }
            $groups[mb_strtolower($name)] ??= ['name' => $name, 'rows' => []];
            $groups[mb_strtolower($name)]['rows'][] = $r;
        }
        if ($groups === []) {
            return;
        }
        $creator = app(TopicManualCreateService::class);
        foreach ($groups as $group) {
            $created = $creator->create($siteId, $group['name']);
            if (($created['ok'] ?? false) !== true || empty($created['topic_id'])) {
                continue;
            }
            $topicRef = 'topic:'.(int) $created['topic_id'];
            foreach ($group['rows'] as $r) {
                $p = json_decode((string) $r->proposal, true) ?: [];
                $p['topic_ref'] = $topicRef;
                $encoded = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update([
                    'proposal' => $encoded,
                    'updated_at' => now(),
                ]);
                $r->proposal = $encoded;
            }
        }
    }

    private function hash(string $phrase): string
    {
        return self::phraseHash($phrase);
    }

    /** The wording an answer on the ledger is about: a keyword that was reworded since has no answer yet. */
    public static function phraseHash(string $phrase): string
    {
        return hash('sha256', mb_strtolower(trim($phrase)));
    }

    /**
     * Step 1 — save orientation draft (Manager edits / Agent proposals). Does not unlock Growth or start Keyword Audit.
     *
     * @param  array<string, mixed>  $draft  {directions: list<{name,goal,objective?,audience?,content_scope?,reason?,content_ideas?,selected?}>}
     * @return array<string, mixed>
     */
    public function saveOrientationDraft(int $siteId, array $draft, int $actorId): array
    {
        $this->assertReady();
        $this->assertIndustryReady($siteId);
        $dirs = $this->normalizeOrientationDirections($draft['directions'] ?? []);
        if ($dirs === []) {
            throw new InvalidArgumentException('ORIENTATION_EMPTY: Cần ít nhất một Direction trong bản nháp định hướng.');
        }
        $nodeIds = $this->normalizeNodeIdList($draft['skill_node_ids'] ?? null);
        if ($nodeIds === []) {
            foreach ($dirs as $d) {
                foreach ($d['skill_node_ids'] ?? [] as $nid) {
                    $nodeIds[] = (string) $nid;
                }
            }
            $nodeIds = array_values(array_unique($nodeIds));
        }
        [$dirs, $rejectedGaps] = $this->validateGapRefs($siteId, $dirs);
        $payload = [
            'directions' => $dirs,
            'gap_refs_rejected' => $rejectedGaps,
            'skill_node_ids' => $nodeIds,
            'skill_node_reasons' => $this->normalizeNodeReasons($draft['skill_node_reasons'] ?? null),
            'updated_at' => now()->toIso8601String(),
            'updated_by' => $actorId,
            'provenance' => is_array($draft['provenance'] ?? null) ? $draft['provenance'] : null,
        ];
        DB::connection(self::C)->transaction(function () use ($siteId, $payload): void {
            $db = DB::connection(self::C);
            $db->table('seo_site_foundations')->insertOrIgnore(['site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now()]);
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            if ($this->strategyRegistryConfirmed($siteId, $row)) {
                // Confirmed topic registry: a new draft is a proposal of additions. The confirmed registry, lifecycle
                // state, Keyword Audit gate and the confirmed orientation snapshot stay exactly as they are.
                $current = $row->orientation_draft ? (json_decode((string) $row->orientation_draft, true) ?: []) : [];
                $current['proposed_additions'] = $payload;
                $db->table('seo_site_foundations')->where('site_id', $siteId)->update([
                    'orientation_draft' => json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ]);

                return;
            }
            $db->table('seo_site_foundations')->where('site_id', $siteId)->update([
                'strategy_init_state' => 'awaiting_confirm',
                'orientation_draft' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ]);
        });

        return $this->status($siteId);
    }

    /**
     * Keeps only depends_on_gaps that name a missing-evidence finding of the cluster's CURRENT approved Market
     * Research snapshot; the others are dropped and reported (topic name + ref). When Market Research cannot be read,
     * the references are left as they are (format-checked only) instead of being dropped blindly.
     *
     * @param  list<array<string, mixed>>  $dirs
     * @return array{0: list<array<string, mixed>>, 1: list<array{topic: string, ref: string, reason: string}>}
     */
    private function validateGapRefs(int $siteId, array $dirs): array
    {
        if (! array_filter($dirs, static fn (array $d): bool => ($d['depends_on_gaps'] ?? []) !== [])) {
            return [$dirs, []];
        }
        $valid = app(MarketResearchGapRefs::class)->forSite($siteId);
        if ($valid === null) {
            return [$dirs, []];
        }
        $rejected = [];
        foreach ($dirs as $i => $d) {
            $keep = [];
            foreach ((array) ($d['depends_on_gaps'] ?? []) as $ref) {
                if (in_array($ref, $valid, true)) {
                    $keep[] = $ref;
                } else {
                    $rejected[] = ['topic' => (string) ($d['name'] ?? ''), 'ref' => (string) $ref, 'reason' => $valid === [] ? 'no_approved_research' : 'not_a_gap_of_current_snapshot'];
                }
            }
            $dirs[$i]['depends_on_gaps'] = $keep;
        }

        return [$dirs, array_slice($rejected, 0, 50)];
    }

    /**
     * Owner dismisses the pending proposed additions of a confirmed topic registry. Only the proposal is removed (a
     * short dismissal record is kept); the registry, its topic ids, Keyword Foundation runs and Planning references
     * are untouched. Nothing to dismiss is a no-op.
     *
     * @return array<string, mixed>
     */
    public function dismissProposedAdditions(int $siteId, int $actorId, ?string $note = null): array
    {
        $this->assertReady();
        DB::connection(self::C)->transaction(function () use ($siteId, $actorId, $note): void {
            $db = DB::connection(self::C);
            $row = $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
            $draft = $row && $row->orientation_draft ? (json_decode((string) $row->orientation_draft, true) ?: []) : [];
            if (! is_array($draft['proposed_additions'] ?? null)) {
                return;
            }
            $proposal = $draft['proposed_additions'];
            unset($draft['proposed_additions']);
            $log = array_values(array_filter((array) ($draft['dismissed_additions'] ?? []), 'is_array'));
            $log[] = [
                'dismissed_at' => now()->toIso8601String(),
                'dismissed_by' => $actorId,
                'note' => $note !== null ? mb_substr(trim($note), 0, 500) : null,
                'proposed_at' => $proposal['updated_at'] ?? null,
                'topics' => array_values(array_map(static fn ($d): string => (string) ($d['name'] ?? ''), array_filter((array) ($proposal['directions'] ?? []), 'is_array'))),
            ];
            $draft['dismissed_additions'] = array_slice($log, -10);
            $db->table('seo_site_foundations')->where('site_id', $siteId)->update([
                'orientation_draft' => json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ]);
        });

        return $this->status($siteId);
    }

    /** Step 1 already confirmed and its Master Strategy active: the topic registry only grows from here. */
    /**
     * Strategy expansion gate (Prepare V2, Owner rule 2026-12-21, confirmed after the FlaUI audit): once the initial
     * topic registry is confirmed, new topics may only be added after this website's Keyword Foundation is applied
     * and verified. This is a business condition, independent of SEO_OPS_FOUNDATION_GATE: the gate only decides the
     * Growth permission (`isUnlocked()` is true whenever it is off), while `verified_at` is written by a successful
     * verify() only and cleared by reopen. Updating, pausing or resuming existing topics is not an expansion.
     */
    public function assertStrategyExpansionAllowed(int $siteId): void
    {
        $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
        if ($this->strategyRegistryConfirmed($siteId, $row) && ! $this->keywordFoundationVerified($row)) {
            throw new InvalidArgumentException('STRATEGY_EXPANSION_LOCKED: Chưa thể mở rộng chủ đề: Kho từ khóa chưa áp dụng và xác minh. Chủ đề đã duyệt giữ nguyên.');
        }
    }

    /** Keyword Foundation applied and verified (business completion), whatever the gate setting. */
    private function keywordFoundationVerified(?object $row): bool
    {
        return $row !== null && ($row->verified_at ?? null) !== null;
    }

    /**
     * The three states the Owner reads apart: Growth permission (gate), business completion (verified) and the
     * strategy expansion condition (initial strategy confirmed AND verified).
     *
     * @return array{allowed: bool, registry_confirmed: bool, keyword_foundation_verified: bool, reasons: list<string>}
     */
    private function strategyExpansionState(int $siteId, ?object $row): array
    {
        $confirmed = $this->strategyRegistryConfirmed($siteId, $row);
        $verified = $this->keywordFoundationVerified($row);
        $reasons = [];
        if (! $confirmed) {
            $reasons[] = 'initial_strategy_not_confirmed';
        }
        if (! $verified) {
            $reasons[] = 'keyword_foundation_not_verified';
        }

        return ['allowed' => $confirmed && $verified, 'registry_confirmed' => $confirmed, 'keyword_foundation_verified' => $verified, 'reasons' => $reasons];
    }

    /** True when a strategy revision would add topics that the active registry does not have. */
    public function strategyAddsTopics(int $siteId, int $version): bool
    {
        $active = $this->strategies->active($siteId);
        $target = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('version', $version)->first();
        if ($active === null || $target === null) {
            return false;
        }
        $body = json_decode((string) ($target->body ?? ''), true);
        $ids = [];
        foreach ((array) ($active['body']['directions'] ?? []) as $d) {
            if (is_array($d) && isset($d['id'])) {
                $ids[(string) $d['id']] = true;
            }
        }
        foreach ((array) (is_array($body) ? ($body['directions'] ?? []) : []) as $d) {
            if (is_array($d) && ! isset($ids[(string) ($d['id'] ?? '')])) {
                return true;
            }
        }

        return false;
    }

    private function strategyRegistryConfirmed(int $siteId, ?object $row): bool
    {
        return $row !== null
            && trim((string) ($row->strategy_init_state ?? '')) === 'confirmed'
            && (int) ($row->strategy_confirmed_version ?? 0) > 0
            && $this->strategies->active($siteId) !== null;
    }

    /**
     * Counts of the accumulated topic registry (active Master Strategy) plus pending proposed additions.
     *
     * @param  array<string, mixed>|null  $active
     * @param  array<string, mixed>|null  $orientationDraft
     * @return array{total: int, active: int, paused: int, by_origin: array<string, int>, proposed_pending: int}
     */
    private function topicsSummary(?array $active, ?array $orientationDraft): array
    {
        $dirs = array_values(array_filter((array) ($active['body']['directions'] ?? []), 'is_array'));
        $byOrigin = [];
        foreach ($dirs as $d) {
            $o = (string) ($d['origin'] ?? 'generated');
            $byOrigin[$o] = ($byOrigin[$o] ?? 0) + 1;
        }
        $view = $this->proposedAdditionsView($orientationDraft, $active);

        return [
            'total' => count($dirs),
            'active' => count(array_filter($dirs, static fn (array $d): bool => ($d['status'] ?? 'active') === 'active')),
            'paused' => count(array_filter($dirs, static fn (array $d): bool => ($d['status'] ?? 'active') === 'paused')),
            'by_origin' => $byOrigin,
            'proposed_pending' => count($view['new'] ?? []),
        ];
    }

    /**
     * Pending proposed additions of a confirmed registry, split against the registry: only "new" topics would be
     * added on confirm; "already_in_registry" ones are shown so the Owner sees nothing is replaced.
     *
     * @param  array<string, mixed>|null  $orientationDraft
     * @param  array<string, mixed>|null  $active
     * @return array<string, mixed>|null
     */
    private function proposedAdditionsView(?array $orientationDraft, ?array $active): ?array
    {
        $proposal = is_array($orientationDraft['proposed_additions'] ?? null) ? $orientationDraft['proposed_additions'] : null;
        if ($proposal === null) {
            return null;
        }
        $dirs = array_values(array_filter((array) ($proposal['directions'] ?? []), static fn ($d): bool => is_array($d) && trim((string) ($d['name'] ?? '')) !== ''));
        $split = $this->splitAgainstRegistry($dirs, array_values(array_filter((array) ($active['body']['directions'] ?? []), 'is_array')));

        return [
            'new' => array_values($split['new']),
            'idea_warnings' => MasterStrategyService::ideaWarnings($split['new']),
            'already_in_registry' => $split['existing'],
            'gap_refs_rejected' => array_values((array) ($proposal['gap_refs_rejected'] ?? [])),
            'updated_at' => $proposal['updated_at'] ?? null,
            'provenance' => $proposal['provenance'] ?? null,
        ];
    }

    /**
     * Topic preservation: splits orientation directions into those already in the active registry (same dir_ id or
     * same normalized name; the registry entry is kept unchanged) and genuinely new ones.
     *
     * @param  list<array<string, mixed>>  $dirs  normalized orientation directions
     * @param  list<array<string, mixed>>  $registry  active Master Strategy directions
     * @return array{new: list<array<string, mixed>>, existing: list<array{id: string, name: string, matched_by: string}>}
     */
    private function splitAgainstRegistry(array $dirs, array $registry): array
    {
        $byId = [];
        $byName = [];
        foreach ($registry as $d) {
            if (is_array($d) && isset($d['id'])) {
                $byId[(string) $d['id']] = $d;
                $byName[MasterStrategyService::nameKey((string) ($d['name'] ?? ''))] = $d;
            }
        }
        $new = [];
        $existing = [];
        foreach ($dirs as $d) {
            $id = is_string($d['id'] ?? null) ? $d['id'] : '';
            $hit = ($id !== '' ? ($byId[$id] ?? null) : null);
            $by = 'id';
            if ($hit === null) {
                $hit = $byName[MasterStrategyService::nameKey((string) $d['name'])] ?? null;
                $by = 'name';
            }
            if ($hit !== null) {
                $existing[] = ['id' => (string) $hit['id'], 'name' => (string) $hit['name'], 'matched_by' => $by];

                continue;
            }
            $new[] = $d;
        }

        return ['new' => $new, 'existing' => $existing];
    }

    /** @return array<string, mixed> Master Strategy direction input from a normalized orientation direction. */
    private function orientationToDirection(array $d, string $origin): array
    {
        return [
            'name' => $d['name'],
            'goal' => $d['goal'],
            'objective' => $d['objective'] ?? '',
            'audience' => $d['audience'] ?? '',
            'content_scope' => $d['content_scope'] ?? '',
            'reason' => $d['reason'] ?? '',
            'focus' => $d['focus'] ?? '',
            'limits' => $d['limits'] ?? '',
            'keywords_hint' => $d['keywords_hint'] ?? [],
            'content_ideas' => $d['content_ideas'] ?? [],
            'skill_node_ids' => $d['skill_node_ids'] ?? [],
            'supports_product' => array_key_exists('supports_product', $d) && is_bool($d['supports_product']) ? $d['supports_product'] : null,
            'depends_on_gaps' => is_array($d['depends_on_gaps'] ?? null) ? $d['depends_on_gaps'] : [],
            'status' => 'active',
            'origin' => $origin,
        ];
    }

    /**
     * Confirm on an already confirmed registry: adds only new topics in one new active revision. Existing topics keep
     * id, status, content and created_in; nothing is paused or replaced. The Keyword Audit run, the confirmed version
     * the audit is pinned to and the lifecycle state are untouched. Confirming nothing new changes nothing.
     *
     * @param  list<array<string, mixed>>  $dirs  selected, normalized orientation directions
     * @return array<string, mixed>
     */
    private function confirmAdditions(int $siteId, int $actorId, object $row, array $raw, array $dirs): array
    {
        $active = $this->strategies->active($siteId);
        $split = $this->splitAgainstRegistry($dirs, (array) ($active['body']['directions'] ?? []));
        foreach ($split['new'] as $d) {
            if (count($d['content_ideas'] ?? []) < 1) {
                throw new InvalidArgumentException('ORIENTATION_IDEAS_REQUIRED: Mỗi chủ đề mới cần ít nhất một ví dụ bài viết.');
            }
        }
        $added = [];
        if ($split['new'] !== []) {
            $result = $this->strategies->addDirections(
                $siteId,
                array_map(fn (array $d): array => $this->orientationToDirection($d, 'generated'), $split['new']),
                $this->normalizeNodeIdList($raw['skill_node_ids'] ?? null),
                $actorId,
                ['source' => 'strategy_orientation_additions', 'actor_id' => $actorId],
            );
            $added = $result['added'];
            $active = $result['strategy'];
        }
        $draft = $row->orientation_draft ? (json_decode((string) $row->orientation_draft, true) ?: []) : [];
        unset($draft['proposed_additions']);
        if ($added !== []) {
            $ids = [];
            foreach ($added as $a) {
                $ids[MasterStrategyService::nameKey($a['name'])] = $a['id'];
            }
            foreach ($split['new'] as $d) {
                $draft['directions'][] = ['id' => $ids[MasterStrategyService::nameKey($d['name'])] ?? null] + $d;
            }
            $draft['additions'] = array_slice(array_merge((array) ($draft['additions'] ?? []), [[
                'strategy_version' => (int) $active['version'],
                'ids' => array_column($added, 'id'),
                'at' => now()->toIso8601String(),
                'by' => $actorId,
            ]]), -50);
        }
        DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
            'orientation_draft' => json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);

        return $this->status($siteId) + [
            'strategy' => ['active' => $active],
            'legacy_run_ref' => null,
            'topics' => ['added' => $added, 'already_in_registry' => $split['existing'], 'mode' => 'additions'],
        ];
    }

    /**
     * Step 1 confirm — persist selected Directions into Master Strategy (activate) and open Keyword Audit gate.
     * Does NOT set unlocked_at (Growth still locked until Step 2 verify).
     *
     * @return array<string, mixed>
     */
    public function confirmOrientations(int $siteId, int $actorId, ?array $draftOverride = null): array
    {
        $this->assertReady();
        $this->assertIndustryReady($siteId);
        $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
        $raw = $draftOverride ?? ($row && $row->orientation_draft ? (json_decode((string) $row->orientation_draft, true) ?: []) : []);
        $registryConfirmed = $this->strategyRegistryConfirmed($siteId, $row);
        if ($registryConfirmed && $draftOverride === null && is_array($raw['proposed_additions'] ?? null)) {
            $raw = $raw['proposed_additions'];
        }
        $dirs = array_values(array_filter(
            $this->normalizeOrientationDirections($raw['directions'] ?? []),
            static fn (array $d): bool => ($d['selected'] ?? true) !== false,
        ));
        if ($dirs === []) {
            throw new InvalidArgumentException('ORIENTATION_EMPTY: Chọn ít nhất một Direction trước khi xác nhận.');
        }
        // Gap references are re-checked at confirmation: research approved since the proposal may have closed a gap.
        [$dirs] = $this->validateGapRefs($siteId, $dirs);
        if ($registryConfirmed) {
            $this->assertStrategyExpansionAllowed($siteId);

            return $this->confirmAdditions($siteId, $actorId, $row, $raw, $dirs);
        }
        // First confirmation. Topics already in an active (e.g. pre-two-stage) strategy are kept with their id and
        // status; only new topics are added. Nothing is paused or re-created.
        $existingActive = $this->strategies->active($siteId);
        $registry = array_values(array_filter((array) ($existingActive['body']['directions'] ?? []), static fn ($d): bool => is_array($d) && isset($d['id'])));
        $split = $this->splitAgainstRegistry($dirs, $registry);
        foreach ($split['new'] as $d) {
            if (count($d['content_ideas'] ?? []) < 1) {
                throw new InvalidArgumentException('ORIENTATION_IDEAS_REQUIRED: Mỗi chủ đề mới cần ít nhất một ví dụ bài viết.');
            }
        }
        if ($split['new'] !== [] && count($registry) + count($split['new']) > MasterStrategyService::MAX_DIRECTIONS) {
            throw new InvalidArgumentException('STRATEGY_TOPIC_LIMIT: Master Strategy giữ tối đa '.MasterStrategyService::MAX_DIRECTIONS.' chủ đề; không thêm để tránh cắt bớt chủ đề đã duyệt.');
        }
        $siteContext = [];
        try {
            $siteContext = app(FoundationSiteContextService::class)->compose($siteId);
        } catch (\Throwable) {
            $siteContext = [];
        }
        $company = (string) ($siteContext['company'] ?? ($siteContext['identity']['company_short_identity'] ?? ''));
        $short = (string) ($siteContext['short_description'] ?? ($siteContext['identity']['short_description'] ?? ''));
        $official = trim($company.($short !== '' ? '. '.$short : ''));
        $existing = $this->strategies->active($siteId) ?: $this->strategies->draft($siteId);
        $existingBody = is_array($existing['body'] ?? null) ? $existing['body'] : [];
        $profile = $official !== '' ? $official : (string) ($existingBody['business_profile'] ?? '');
        if ($profile === '') {
            $profile = 'Official Site Configuration (Step 1 orientation confirm).';
        }
        $industryPayload = is_array($siteContext['industry_context'] ?? null) ? $siteContext['industry_context'] : [];
        $body = [
            'business_profile' => $profile,
            'industry' => (string) ($siteContext['industry'] ?? ($siteContext['identity']['industry_context_key'] ?? ($existingBody['industry'] ?? ''))),
            'industry_context_key' => (string) ($siteContext['identity']['industry_context_key'] ?? ($industryPayload['industry_context_key'] ?? '')),
            'industry_core_revision_id' => $industryPayload['core_revision_id'] ?? null,
            'products_services' => (string) ($siteContext['products_services'] ?? ($existingBody['products_services'] ?? '')),
            'audiences' => (string) ($existingBody['audiences'] ?? ''),
            'goals' => (string) ($existingBody['goals'] ?? 'Định hướng phát triển đã xác nhận trước Keyword Audit (two-stage).'),
            'focus' => '',
            'content_scope' => '',
            'restrictions' => '',
            'foundation_summary' => '',
            'core_topics' => [],
            'support_topics' => [],
            // Existing registry entries first, unchanged (id, status, created_in); then the new topics.
            'directions' => array_merge($registry, array_map(fn (array $d): array => $this->orientationToDirection($d, 'initialization'), $split['new'])),
            'skill_node_ids' => (static function () use ($raw, $dirs): array {
                $fromDraft = [];
                if (is_array($raw['skill_node_ids'] ?? null)) {
                    foreach ($raw['skill_node_ids'] as $id) {
                        $s = mb_substr(trim((string) $id), 0, 80);
                        if ($s !== '') {
                            $fromDraft[] = $s;
                        }
                    }
                }
                if ($fromDraft !== []) {
                    return array_values(array_unique($fromDraft));
                }
                $union = [];
                foreach ($dirs as $d) {
                    foreach ($d['skill_node_ids'] ?? [] as $nid) {
                        $union[] = (string) $nid;
                    }
                }

                return array_values(array_unique($union));
            })(),
            'skill_node_reasons' => $this->normalizeNodeReasons($raw['skill_node_reasons'] ?? null),
        ];
        $confirmedWebsiteStrategy = is_array($industryPayload['confirmed_website_strategy'] ?? null)
            ? $industryPayload['confirmed_website_strategy']
            : null;
        $clusterRefs = array_values(array_map(static fn (array $item): array => [
            'site_id' => (int) ($item['site_id'] ?? 0),
            'domain' => $item['domain'] ?? null,
            'confirmed_at' => $item['confirmed_at'] ?? null,
        ], array_filter((array) ($industryPayload['cluster_website_directions'] ?? []), 'is_array')));
        $websiteStrategySnapshot = $confirmedWebsiteStrategy !== null ? [
            'direction' => $confirmedWebsiteStrategy['direction'] ?? null,
            'criteria' => $confirmedWebsiteStrategy['criteria'] ?? null,
            'confirmed_at' => $confirmedWebsiteStrategy['confirmed_at'] ?? null,
            'cluster_sites' => $clusterRefs,
        ] : null;
        $saved = $this->strategies->saveDraft($siteId, [
            'body' => $body,
            'change_note' => 'Step 1 — xác nhận định hướng phát triển (two-stage)',
            'provenance' => [
                'source' => 'strategy_orientation_confirm',
                'actor_id' => $actorId,
                'industry_context_key' => $body['industry_context_key'] !== '' ? $body['industry_context_key'] : null,
                'industry_core_revision_id' => $body['industry_core_revision_id'],
                'website_strategy_snapshot' => $websiteStrategySnapshot,
                'catalog_revision' => (static function () use ($body, $siteId): ?int {
                    $key = (string) ($body['industry_context_key'] ?? '');
                    if ($key === '') {
                        return null;
                    }
                    try {
                        $st = app(IndustryContextNativeService::class)->siteStatus($siteId);
                        $catalog = is_array($st['skill_catalog']['active'] ?? null) ? $st['skill_catalog']['active'] : null;
                        if ($catalog !== null && isset($catalog['catalog_revision'])) {
                            return (int) $catalog['catalog_revision'];
                        }
                    } catch (\Throwable) {
                        return null;
                    }

                    return null;
                })(),
            ],
        ], $actorId);
        $active = $this->strategies->activate($siteId, (int) $saved['version'], $actorId);
        $prevRun = $row && $row->run_ref ? (string) $row->run_ref : null;
        $prevMethod = $row && isset($row->methodology_version) ? (string) $row->methodology_version : null;
        $prevReport = $row && $row->apply_report ? (json_decode((string) $row->apply_report, true) ?: []) : [];
        if ($prevRun) {
            $history = is_array($prevReport['legacy_runs'] ?? null) ? $prevReport['legacy_runs'] : [];
            $history[] = [
                'run_ref' => $prevRun,
                'methodology_version' => $prevMethod,
                'archived_at' => now()->toIso8601String(),
                'reason' => 'pre_strategy_orientation_confirm',
            ];
            $prevReport['legacy_runs'] = array_slice($history, -10);
        }
        // Detach prior Keyword Audit run (keep ledger rows). Owner must start Step 2 under confirmed strategy.
        DB::connection(self::C)->table('seo_site_foundations')->insertOrIgnore([
            'site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
            'strategy_init_state' => 'confirmed',
            'strategy_confirmed_version' => (int) $active['version'],
            'strategy_confirmed_at' => now(),
            'orientation_draft' => json_encode([
                'directions' => $dirs,
                'confirmed_version' => (int) $active['version'],
                'confirmed_at' => now()->toIso8601String(),
                'legacy_run_ref' => $prevRun,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'methodology_version' => self::METHODOLOGY_VERSION,
            'run_ref' => null,
            'audit_strategy_version' => null,
            'state' => $row && $row->unlocked_at ? 'ready' : 'not_started',
            'inventory_total' => 0,
            'apply_report' => $prevReport !== []
                ? json_encode($prevReport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : ($row->apply_report ?? null),
            'updated_at' => now(),
        ]);

        return $this->status($siteId) + ['strategy' => ['active' => $active], 'legacy_run_ref' => $prevRun];
    }

    /**
     * B-KF-14 — Audit workload of a run = Foundation inventory (Focus ∪ Anchor) minus keywords quarantined on this
     * website, except keywords this run already holds in its ledger (a keyword this run quarantined stays counted as
     * evaluated, so Coverage of a run in progress does not shift). Quarantined keywords are never handed to the
     * Provider again; the inventory read model itself ({@see FoundationInventoryQuery}) is unchanged.
     *
     * @param  list<string>|null  $languageVariants
     * @return \Illuminate\Database\Eloquent\Builder<\Omnichannel\Addons\SearchFoundation\Models\Keyword>
     */
    private function workloadQuery(int $siteId, string $runRef, ?array $languageVariants): \Illuminate\Database\Eloquent\Builder
    {
        $quarantined = $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_KEYWORD);
        if ($this->auditScope($siteId, $runRef) !== null) {
            // P2 snapshot run: the workload is the snapshot written at start(); a keyword that arrives later waits for
            // the next run. Queued keywords quarantined since the snapshot leave the workload (B-KF-14 rule).
            $snap = DB::connection(self::C)->table('seo_foundation_ledger')->select('keyword_id')->where('run_ref', $runRef)
                ->where(static fn ($q) => $q->where('state', '!=', 'queued')->orWhereNotIn('keyword_id', $quarantined));
            $q = \Omnichannel\Addons\SearchFoundation\Models\Keyword::on(self::C)->whereIn('keywords.id', $snap);
            if ($languageVariants !== null) {
                $q->whereIn('keywords.id', app(FoundationInventoryQuery::class)->baseQuery($siteId, $languageVariants)->select('keywords.id')->toBase());
            }

            return $q;
        }
        $inRun = DB::connection(self::C)->table('seo_foundation_ledger')->select('keyword_id')->where('run_ref', $runRef);

        return app(FoundationInventoryQuery::class)->baseQuery($siteId, $languageVariants)
            ->where(static fn ($q) => $q->whereNotIn('keywords.id', $quarantined)->orWhereIn('keywords.id', $inRun));
    }

    /**
     * P4 / QĐ-5 — Semantic Grouping of the whole run workload before batching (Semantic Engine, no Provider).
     *
     * @return array<string, mixed>
     */
    public function semanticGroups(int $siteId, string $runRef, ?string $language = null, ?string $policy = null): array
    {
        $this->assertRun($siteId, $runRef);
        $keywords = $this->workloadQuery($siteId, $runRef, null)->orderBy('keywords.id')->get(['keywords.id', 'keywords.phrase'])
            ->map(static fn ($k): array => ['id' => (int) $k->id, 'phrase' => (string) $k->phrase])->all();
        if ($policy === FoundationCandidateGroups::POLICY) {
            // kf-survey.v6 (new runs only): Candidate Groups for the Group Audit. v1 below stays the V5.2 contract.
            $tags = RangeTagService::ready() ? app(RangeTagService::class)->tagIndexForSite($siteId) : [];
            $catalogTopics = [];
            $scope = app(RangeTagService::class)->scopeForSite($siteId);
            $catalog = app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']);
            foreach ((array) ($catalog['nodes'] ?? []) as $n) {
                foreach ((array) (is_array($n) ? ($n['topics'] ?? []) : []) as $t) {
                    if (is_array($t) && isset($t['id'], $n['id']) && (string) ($t['status'] ?? 'active') === 'active') {
                        $catalogTopics[] = ['id' => (string) $t['id'], 'name' => (string) ($t['name'] ?? $t['id']), 'description' => (string) ($t['description'] ?? ''), 'node_id' => (string) $n['id']];
                    }
                }
            }

            return ['run_ref' => $runRef, 'catalog_revision' => $catalog['catalog_revision'] ?? null]
                + app(FoundationSemanticGroupingService::class)->candidateGroups($siteId, $runRef, $keywords, $language, $tags, $catalogTopics);
        }

        return ['run_ref' => $runRef] + app(FoundationSemanticGroupingService::class)->group($siteId, $runRef, $keywords, $language);
    }

    /**
     * P4: Canonical Tag mapping of every surveyed `keep` row, written by the backend at Apply (K18) once all approved
     * rows are done. The Tag decision is independent of the Topic review: a Topic proposal still waiting (proposed) or
     * rejected — Agent or system (Canonical Tag → Website Topic) — never holds back the Keyword's valid Tags. Nghi vấn
     * rows carry no Tag ids; unmerged Pending rows wait for Merge (QĐ-4a). Idempotent (mapKeyword skips existing).
     */
    private function applyEvaluatedRangeTags(int $siteId, string $runRef): int
    {
        if (! RangeTagService::ready()) {
            return 0;
        }
        $q = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)
            ->whereIn('state', ['evaluated', 'proposed', 'rejected', 'applied'])
            ->where('decision', 'keep')->where('proposal', 'like', '%range_tag_ids%');
        if ($this->separatesPending($siteId, $runRef)) {
            $this->acceptance()->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id');
        }
        $tags = app(RangeTagService::class);
        $mapped = 0;
        foreach ($q->orderBy('id')->get(['keyword_id', 'proposal']) as $r) {
            $ids = (array) ((json_decode((string) $r->proposal, true) ?: [])['range_tag_ids'] ?? []);
            if ($ids === []) {
                continue;
            }
            try {
                $mapped += $tags->mapKeyword($siteId, (int) $r->keyword_id, $ids, RangeTagService::SOURCE_AUDIT, $runRef)['mapped'];
            } catch (\RuntimeException $e) {
                report($e);

                return $mapped; // scope missing: nothing more can map in this website
            }
        }

        return $mapped;
    }

    private function acceptance(): FoundationAcceptanceService
    {
        return app(FoundationAcceptanceService::class);
    }

    /**
     * Audit scope of a snapshot run (P2) or null for runs started before snapshots existed (e.g. the frozen V4.1 run).
     *
     * @return array<string, mixed>|null
     */
    private function auditScope(int $siteId, string $runRef): ?array
    {
        $k = $siteId.':'.$runRef;
        if (! array_key_exists($k, $this->auditScopes)) {
            $raw = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->where('run_ref', $runRef)->value('inventory_breakdown');
            $scope = $raw ? ((json_decode((string) $raw, true) ?: [])['audit_scope'] ?? null) : null;
            $this->auditScopes[$k] = is_array($scope) && ($scope['snapshot'] ?? false) === true ? $scope : null;
        }

        return $this->auditScopes[$k];
    }

    /** Pending rows of this run stay out of official results until merged (a baseline existed when the run started). */
    public function separatesPending(int $siteId, string $runRef): bool
    {
        $scope = $this->auditScope($siteId, $runRef);

        return $scope !== null && ($scope['baseline'] ?? false) === true;
    }

    /**
     * P2 — stable snapshot at start(): one `queued` ledger row per workload keyword (idempotent by UNIQUE(run_ref,
     * keyword_id)). Pending Audit snapshots only keywords without the accepted marker.
     *
     * @return array<string, mixed>
     */
    private function writeSnapshot(int $siteId, string $runRef, string $scope): array
    {
        $db = DB::connection(self::C);
        $baseline = $this->acceptance()->hasBaseline($siteId);
        $q = app(FoundationInventoryQuery::class)->baseQuery($siteId, null)
            ->whereNotIn('keywords.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_KEYWORD));
        if ($scope === self::AUDIT_PENDING) {
            // Keywords surveyed against topics that changed since are asked again; the rest of the inventory is not.
            $affected = [];
            foreach ((clone $q)->toBase()->pluck('keywords.phrase', 'keywords.id')->map(static fn ($p): string => (string) $p)->chunk(2000) as $phrases) {
                foreach (app(\Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStrategyReader::class)->read($siteId, $phrases->all()) as $id => $fact) {
                    if ($fact['state'] === \Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStrategyReader::RECHECK) {
                        $affected[] = $id;
                    }
                }
            }
            $q->where(fn ($w) => $this->acceptance()->whereAccepted($w, $siteId, 'keywords.id', false)->orWhereIn('keywords.id', $affected));
        }
        $rows = $q->orderBy('keywords.id')->get(['keywords.id', 'keywords.phrase']);
        if ($scope === self::AUDIT_PENDING && $rows->isEmpty()) {
            throw new \RuntimeException('NO_PENDING_KEYWORDS: không có Keyword mới sau mốc Verify hoặc cần đánh giá lại theo chiến lược mới.', 409);
        }
        $now = now();
        foreach ($rows->chunk(500) as $chunk) {
            $db->table('seo_foundation_ledger')->insertOrIgnore($chunk->map(fn ($r): array => [
                'run_ref' => $runRef, 'site_id' => $siteId, 'keyword_id' => (int) $r->id, 'phrase_hash' => $this->hash((string) $r->phrase),
                'batch_no' => null, 'state' => 'queued', 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }
        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $pending = 0;
        if ($baseline) {
            $acc = $this->acceptance()->acceptedIds($siteId, $ids);
            $pending = count(array_filter($ids, static fn (int $id): bool => ! isset($acc[$id])));
        }

        return ['snapshot' => true, 'mode' => $scope, 'baseline' => $baseline, 'snapshot_total' => count($ids), 'pending' => $pending,
            'snapshot_at' => $now->toIso8601String(), 'policy' => self::WORKLOAD_POLICY];
    }

    /** @return array<string, mixed>|null */
    private function auditSets(int $siteId, string $runRef, int $total): ?array
    {
        $scope = $this->auditScope($siteId, $runRef);
        if ($scope === null) {
            return null;
        }
        $pending = 0;
        if (($scope['baseline'] ?? false) === true) {
            $q = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)
                ->whereIn('keyword_id', $this->workloadQuery($siteId, $runRef, null)->select('keywords.id')->toBase());
            $pending = (int) $this->acceptance()->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id', false)->count();
        }

        return ['mode' => (string) ($scope['mode'] ?? self::AUDIT_FULL), 'official' => max(0, $total - $pending), 'pending' => $pending,
            'snapshot_at' => $scope['snapshot_at'] ?? null];
    }

    /**
     * On a passing verify of a snapshot run: every keyword of the snapshot gets the accepted marker (Quarantine or
     * not). Rows that were Pending when the run started are left to mergePending(). Pre-snapshot runs mark nothing
     * (QĐ-8: the V4.1 run is never mixed in; no backfill).
     */
    private function markVerifiedSnapshot(int $siteId, string $runRef): int
    {
        $scope = $this->auditScope($siteId, $runRef);
        if ($scope === null || ($scope['mode'] ?? self::AUDIT_FULL) === self::AUDIT_PENDING) {
            return 0;
        }
        $ids = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all();
        if (($scope['baseline'] ?? false) === true) {
            $acc = $this->acceptance()->acceptedIds($siteId, $ids);
            $ids = array_values(array_filter($ids, static fn (int $id): bool => isset($acc[$id])));
        }

        return $this->acceptance()->markAccepted($siteId, $ids, $runRef);
    }

    /**
     * P2 / QĐ-4a — user-approved Merge of Pending keywords of the current run. Only rows with a final decision
     * (applied / rejected / evaluated) merge; undecided rows wait. Idempotent.
     *
     * @return array<string, mixed>
     */
    public function mergePending(int $siteId, string $runRef, int $actorId): array
    {
        $this->assertRun($siteId, $runRef);
        if (! $this->separatesPending($siteId, $runRef)) {
            return ['run_ref' => $runRef, 'merged' => 0, 'waiting' => 0, 'note' => 'Run has no Pending set (no Verified baseline when it started).'];
        }
        $db = DB::connection(self::C);
        $q = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)
            ->whereIn('keyword_id', $this->workloadQuery($siteId, $runRef, null)->select('keywords.id')->toBase());
        $rows = $this->acceptance()->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id', false)->get(['keyword_id', 'state']);
        $ready = [];
        $waiting = 0;
        foreach ($rows as $r) {
            if (in_array((string) $r->state, ['applied', 'rejected', 'evaluated'], true)) {
                $ready[] = (int) $r->keyword_id;
            } else {
                $waiting++;
            }
        }
        $merged = $this->acceptance()->markAccepted($siteId, $ready, $runRef);
        // KF V6: merged Keywords get their official Skill Mapping now (they were held out at Apply as Pending).
        $skillMapping = $ready !== [] ? app(FoundationSkillMappingService::class)->apply($siteId, $runRef, $actorId, $ready) : null;
        $report = json_decode((string) $db->table('seo_site_foundations')->where('site_id', $siteId)->value('apply_report'), true) ?: [];
        $report['pending_merges'] = array_slice(array_merge($report['pending_merges'] ?? [], [['at' => now()->toIso8601String(), 'by' => $actorId, 'run_ref' => $runRef, 'merged' => $merged, 'waiting' => $waiting]]), -20);
        $db->table('seo_site_foundations')->where('site_id', $siteId)->update(['apply_report' => json_encode($report, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        return ['run_ref' => $runRef, 'merged' => $merged, 'waiting' => $waiting, 'skill_mapping' => $skillMapping, 'coverage' => $this->coverage($siteId, $runRef)];
    }

    private function assertReady(): void
    {
        if (! self::ready()) {
            throw new \RuntimeException('FOUNDATION_UNAVAILABLE: foundation tables are not migrated.', 409);
        }
    }

    /** Public guard for read models: the run must be the current run of the website. */
    public function assertCurrentRun(int $siteId, string $runRef): string
    {
        $this->assertRun($siteId, $runRef);

        return $runRef;
    }

    private function assertRun(int $siteId, string $runRef): void
    {
        $this->assertReady();
        $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
        if (! $row || $runRef === '' || (string) $row->run_ref !== $runRef) {
            throw new \RuntimeException('FOUNDATION_RUN_MISMATCH: this run is not the current Initialization run of the website.', 409);
        }
        $this->assertAuditStrategyAligned($row);
    }

    private function assertAuditStrategyAligned(object $row): void
    {
        $audit = isset($row->audit_strategy_version) && $row->audit_strategy_version !== null ? (int) $row->audit_strategy_version : null;
        $confirmed = isset($row->strategy_confirmed_version) && $row->strategy_confirmed_version !== null ? (int) $row->strategy_confirmed_version : null;
        if ($audit !== null && $confirmed !== null && $audit !== $confirmed) {
            throw new \RuntimeException('STRATEGY_REVISION_MISMATCH: Direction/Strategy đã đổi sau khi Keyword Audit bắt đầu. Chạy lại Step 2 theo revision đã xác nhận.', 409);
        }
    }

    /**
     * @param  object|null  $row
     * @param  array<string, mixed>|null  $coverage
     * @param  array<string, mixed>|null  $active
     */
    private function lifecyclePhase(?object $row, bool $unlocked, bool $orientationConfirmed, ?array $coverage, ?array $active, bool $industryReady = false, bool $legacyExecution = false): string
    {
        if ($unlocked) {
            return 'growth_ready';
        }
        if (! $industryReady && ! $orientationConfirmed) {
            return 'awaiting_industry';
        }
        if (! $row) {
            return $industryReady ? 'industry_confirmed' : 'not_started';
        }
        $init = trim((string) ($row->strategy_init_state ?? ''));
        if (($init === '' || $init === 'not_started') && $industryReady) {
            return 'industry_confirmed';
        }
        if ($init === '' || $init === 'not_started') {
            return 'not_started';
        }
        if ($init === 'awaiting_confirm') {
            return 'awaiting_orientation_confirm';
        }
        // Legacy Foundation run must not look like an in-progress current audit.
        if ($legacyExecution) {
            return $orientationConfirmed ? 'orientation_confirmed' : ($industryReady ? 'industry_confirmed' : 'not_started');
        }
        if ($orientationConfirmed && ! $row->run_ref) {
            return 'orientation_confirmed';
        }
        if ($row->run_ref && $coverage && ($coverage['pending'] ?? 1) > 0) {
            return 'keyword_audit';
        }
        if ($row->run_ref && (string) $row->state === 'applying') {
            return 'applying';
        }
        if ($row->run_ref) {
            return 'keyword_review';
        }

        return $active ? 'orientation_confirmed' : 'not_started';
    }

    /**
     * @param  array<string, mixed>  $revision
     */
    private function isLegacyStrategyRevision(array $revision): bool
    {
        $prov = is_array($revision['provenance'] ?? null) ? $revision['provenance'] : [];
        $source = (string) ($prov['source'] ?? '');
        if (in_array($source, ['agent_initialization', 'agent_post_survey_rc2', 'reopen_review'], true)) {
            return true;
        }

        return ($revision['legacy'] ?? false) === true;
    }

    /**
     * Active strategy created by two-stage orientation confirm is current even if an older draft exists.
     *
     * @param  array<string, mixed>  $active
     */
    private function isTwostageOrientationActive(?object $row, array $active): bool
    {
        if (! $row) {
            return false;
        }
        $init = trim((string) ($row->strategy_init_state ?? ''));
        $confirmedVersion = $row->strategy_confirmed_version !== null ? (int) $row->strategy_confirmed_version : null;
        if ($init !== 'confirmed' || $confirmedVersion === null || $confirmedVersion <= 0) {
            return false;
        }
        $prov = is_array($active['provenance'] ?? null) ? $active['provenance'] : [];

        return ((int) ($active['version'] ?? 0) === $confirmedVersion)
            || (($prov['source'] ?? '') === 'strategy_orientation_confirm');
    }

    /** @return array<string, mixed> */
    private function industryStatus(int $siteId): array
    {
        try {
            return app(IndustryContextNativeService::class)->siteStatus($siteId);
        } catch (Throwable) {
            return [
                'state' => 'unavailable',
                'ready' => false,
                'can_start_strategy' => false,
                'reasons' => ['industry_status_unavailable'],
            ];
        }
    }

    private function assertIndustryReady(int $siteId): void
    {
        app(IndustryContextNativeService::class)->assertReadyForStrategy($siteId);
    }

    /**
     * @param  mixed  $raw
     * @return list<array<string, mixed>>
     */
    private function normalizeOrientationDirections(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $d) {
            if (! is_array($d)) {
                continue;
            }
            $name = mb_substr(trim((string) ($d['name'] ?? '')), 0, 120);
            if ($name === '' || isset($seen[mb_strtolower($name)])) {
                continue;
            }
            $seen[mb_strtolower($name)] = true;
            $ideas = array_values(array_slice(array_filter(array_map(
                static fn ($x) => mb_substr(trim((string) $x), 0, 240),
                is_array($d['content_ideas'] ?? null) ? $d['content_ideas'] : [],
            )), 0, 10));
            $out[] = [
                'id' => isset($d['id']) && is_string($d['id']) ? $d['id'] : null,
                'name' => $name,
                'goal' => mb_substr(trim((string) ($d['goal'] ?? '')), 0, 1500),
                'objective' => mb_substr(trim((string) ($d['objective'] ?? '')), 0, 40),
                'audience' => mb_substr(trim((string) ($d['audience'] ?? '')), 0, 1500),
                'content_scope' => mb_substr(trim((string) ($d['content_scope'] ?? '')), 0, 1500),
                'reason' => mb_substr(trim((string) ($d['reason'] ?? '')), 0, 1500),
                'focus' => mb_substr(trim((string) ($d['focus'] ?? '')), 0, 1500),
                'limits' => mb_substr(trim((string) ($d['limits'] ?? '')), 0, 1500),
                'content_ideas' => $ideas,
                // Planning finds the articles of a direction through these.
                'keywords_hint' => array_values(array_unique(array_slice(array_filter(array_map(
                    static fn ($x): string => is_scalar($x) ? mb_substr(trim((string) $x), 0, 120) : '',
                    is_array($d['keywords_hint'] ?? null) ? $d['keywords_hint'] : [],
                )), 0, 20))),
                'skill_node_ids' => $this->normalizeNodeIdList($d['skill_node_ids'] ?? null),
                'supports_product' => array_key_exists('supports_product', $d) && is_bool($d['supports_product']) ? $d['supports_product'] : null,
                // Market Research evidence-gap ids (section/key) this topic directly relies on; validated in MasterStrategyService.
                'depends_on_gaps' => array_values(array_slice(array_filter(array_map(static fn ($x): string => trim((string) $x), is_array($d['depends_on_gaps'] ?? null) ? $d['depends_on_gaps'] : []), static fn (string $x): bool => $x !== ''), 0, 10)),
                'selected' => ($d['selected'] ?? true) !== false,
            ];
        }

        return array_slice($out, 0, 20);
    }

    /** @return list<string> */
    private function normalizeNodeIdList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 40) as $id) {
            $s = mb_substr(trim((string) $id), 0, 80);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<array{node_id: string, reason: string}>
     */
    private function normalizeNodeReasons(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 40) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $nid = mb_substr(trim((string) ($row['node_id'] ?? '')), 0, 80);
            $why = mb_substr(trim((string) ($row['reason'] ?? '')), 0, 500);
            if ($nid === '' || $why === '') {
                continue;
            }
            $out[] = ['node_id' => $nid, 'reason' => $why];
        }

        return $out;
    }
}
