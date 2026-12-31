<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use App\IndustryContext\IndustryAuxiliarySchema;
use App\IndustryContext\IndustryContextExpiry;
use App\IndustryContext\IndustryContextProfileManager;
use App\IndustryContext\IndustryContextSchema;
use App\Models\IndustryContextProfile;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextGenerationService;
use Omnichannel\Addons\Seo\Services\SeoMainDomainService;
use RuntimeException;
use Throwable;

/**
 * Native Manager Step 0 — Industry Context overview, Auto Group proposals, bind/confirm, generate persistence.
 * SSOT remains IndustryContextProfile* in core; this service does not fork schema/engine.
 */
final class IndustryContextNativeService
{
    public const C = 'omi_seo_ai';

    /** @var list<string> */
    public const DIRECTION_CRITERIA_IDS = ['core', 'geo', 'traffic', 'engagement', 'expansion'];

    public function __construct(
        private readonly IndustryContextProfileManager $manager,
        private readonly FoundationSiteContextService $siteContext,
        private readonly SeoMainDomainService $mainDomain,
    ) {}

    public static function proposalsReady(): bool
    {
        return Schema::connection(self::C)->hasTable('seo_industry_group_proposals');
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function overview(array $siteIds, ?int $accountOwnerId = null): array
    {
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        $accountOwnerId = $accountOwnerId !== null && $accountOwnerId > 0
            ? $accountOwnerId
            : $this->accountOwnerIdForSites($siteIds);
        // Tenant isolation: never list another owner's Industry catalog (even same industry key).
        $profiles = $accountOwnerId > 0
            ? IndustryContextProfile::query()->forAccountOwner($accountOwnerId)->logicalRepresentatives()->orderBy('name')->get()
            : IndustryContextProfile::query()->whereRaw('1 = 0')->get();
        $bindings = $this->bindingsForSites($siteIds);
        $byKey = [];
        foreach ($bindings as $siteId => $key) {
            if ($key === '') {
                continue;
            }
            $byKey[$key][] = $siteId;
        }

        $industries = [];
        foreach ($profiles as $core) {
            $key = (string) $core->key;
            $activeCore = $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $accountOwnerId) ?? $core;
            $types = [];
            foreach ([IndustryContextProfile::TYPE_CORE, IndustryContextProfile::TYPE_DISCOVERY, IndustryContextProfile::TYPE_BREAKOUT, IndustryContextProfile::TYPE_MATCH] as $type) {
                $active = $this->manager->active($key, $type, $accountOwnerId);
                $types[$type] = [
                    'has_active' => $active !== null,
                    'revision_id' => $active?->getKey(),
                    'updated_at' => $active?->updated_at?->toIso8601String(),
                    'expires_at' => $active?->expires_at?->toIso8601String(),
                    'expiry_status' => IndustryContextExpiry::status($active?->expires_at),
                    'stale' => $active !== null ? $this->manager->isStale($active) : false,
                ];
            }
            $siteList = [];
            foreach ($byKey[$key] ?? [] as $sid) {
                $siteList[] = $this->siteRow($sid, $key);
            }
            $industries[] = [
                'key' => $key,
                'name' => (string) $activeCore->name,
                'core_revision_id' => (int) $activeCore->getKey(),
                'is_active' => (bool) $activeCore->is_active,
                'updated_at' => $activeCore->updated_at?->toIso8601String(),
                'expires_at' => $activeCore->expires_at?->toIso8601String(),
                'expiry_status' => IndustryContextExpiry::status($activeCore->expires_at),
                'types' => $types,
                'sites' => $siteList,
            ];
        }

        $unbound = [];
        $boundUnconfirmed = [];
        $boundMissingCore = [];
        $step0Ready = [];
        foreach ($siteIds as $sid) {
            $row = $this->siteRow($sid, ($bindings[$sid] ?? '') !== '' ? $bindings[$sid] : null);
            $state = (string) (($row['step0']['state'] ?? ''));
            if (($bindings[$sid] ?? '') === '') {
                $unbound[] = $row;
            } elseif (($row['step0']['step0_ready'] ?? false) === true) {
                $step0Ready[] = $row;
            } elseif ($state === 'bound_missing_core') {
                $boundMissingCore[] = $row;
            } else {
                $boundUnconfirmed[] = $row;
            }
        }

        $primaryDomain = $this->mainDomain->scopedEcosystem($accountOwnerId, $siteIds, null);

        return [
            'industries' => $industries,
            'unbound_sites' => $unbound,
            'bound_unconfirmed_sites' => $boundUnconfirmed,
            'bound_missing_core_sites' => $boundMissingCore,
            'step0_ready_sites' => $step0Ready,
            'effective_site_ids' => $siteIds,
            'site_count' => count($siteIds),
            'unbound_count' => count($unbound),
            'bound_count' => count($siteIds) - count($unbound),
            'bound_unconfirmed_count' => count($boundUnconfirmed),
            'bound_missing_core_count' => count($boundMissingCore),
            'step0_ready_count' => count($step0Ready),
            // Connection exclude/include only narrows account-owner sites; it never widens to other user_id.
            'account_owner_id' => $accountOwnerId > 0 ? $accountOwnerId : null,
            'primary_domain' => $primaryDomain,
            'scope_note' => 'effective = account-owner sites ∩ connection rule; Industry catalog is tenant-scoped by account_owner_id; Primary Domain uses Domain List Main (seo_is_main) within effective scope only',
        ];
    }

    /**
     * Compact site facts for Agent Auto Group (no keyword survey).
     *
     * @param  list<int>  $siteIds
     * @return array{items: list<array<string, mixed>>}
     */
    public function siteSummaries(array $siteIds): array
    {
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        $ownerId = $this->accountOwnerIdForSites($siteIds);
        $primaryDomain = $this->mainDomain->scopedEcosystem($ownerId, $siteIds, null);
        $roleBySite = [];
        foreach ($primaryDomain['sites'] ?? [] as $row) {
            if (is_array($row) && isset($row['site_id'])) {
                $roleBySite[(int) $row['site_id']] = $row;
            }
        }

        $items = [];
        foreach ($siteIds as $siteId) {
            $site = Site::query()->find($siteId);
            $compositionErrors = [];
            $ctx = [];
            try {
                $ctx = $this->siteContext->compose($siteId, $siteIds);
                foreach ((array) ($ctx['composition_errors'] ?? []) as $err) {
                    if (is_array($err)) {
                        $compositionErrors[] = $err;
                    }
                }
            } catch (Throwable $e) {
                $compositionErrors[] = ['component' => 'official_site_context', 'message' => $e->getMessage()];
                $ctx = [];
            }
            $existing = $this->bindingKey($siteId);
            $step0 = $this->siteStatus($siteId);
            $composeFailed = $compositionErrors !== [];
            $topicsAvail = is_array($ctx['topics'] ?? null) ? ($ctx['topics']['availability'] ?? null) : null;
            $catsAvail = is_array($ctx['verified_product_cats'] ?? null) ? ($ctx['verified_product_cats']['availability'] ?? null) : null;
            $pagesAvail = is_array($ctx['important_pages'] ?? null) ? ($ctx['important_pages']['availability'] ?? null) : null;
            $linksAvail = is_array($ctx['domain_link_list'] ?? null) ? ($ctx['domain_link_list']['availability'] ?? null) : null;
            $role = $roleBySite[$siteId] ?? null;
            $alignment = ['band' => 'unsurveyed', 'available' => false];
            $industryKey = $existing !== '' ? $existing : (string) ($ctx['identity']['industry_context_key'] ?? '');
            if ($industryKey !== '' && $ownerId > 0 && IndustrySkillCatalogService::ready()) {
                try {
                    $metrics = app(IndustryAlignmentMetricsService::class)->forSite($siteId, $industryKey, $ownerId);
                    $alignment = app(IndustryAlignmentMetricsService::class)->alignmentBand(
                        is_array($metrics['industry_alignment'] ?? null) ? $metrics['industry_alignment'] : []
                    );
                    $alignment['catalog_revision'] = $metrics['catalog_revision'] ?? null;
                    $alignment['strategy_version'] = $metrics['strategy_version'] ?? null;
                } catch (Throwable) {
                    $alignment = ['band' => 'unsurveyed', 'available' => false];
                }
            }
            $items[] = [
                'site_id' => $siteId,
                'site_ref' => 'site:'.$siteId,
                // Always prefer live Site row so Auto Group still works when compose fails.
                'domain' => $site?->domain ?? ($ctx['identity']['domain'] ?? null),
                'status' => $site?->status,
                'company' => $ctx['company'] ?? null,
                'short_description' => $ctx['short_description'] ?? null,
                'website_type' => $ctx['website_type'] ?? null,
                'website_type_label' => $ctx['website_type_label'] ?? null,
                'primary_language' => $ctx['primary_language'] ?? null,
                'is_primary_domain' => is_array($role) ? (bool) ($role['is_primary_domain'] ?? false) : null,
                'ecosystem_role' => is_array($role) ? ($role['role'] ?? null) : null,
                'industry_context_key' => $existing !== '' ? $existing : ($ctx['identity']['industry_context_key'] ?? null),
                // Stale meta key without active Core is invalid — Auto Group must still regroup these sites.
                'binding_valid' => in_array(($step0['state'] ?? ''), ['confirmed', 'bound_unconfirmed', 'incomplete_branches'], true),
                'binding_issue' => ($step0['state'] ?? '') === 'bound_missing_core'
                    ? 'bound_missing_core'
                    : (($step0['ready'] ?? false) ? null : ($step0['state'] ?? null)),
                // null = unavailable/failure — never coerce composition failure into literal 0.
                'important_pages_total' => $composeFailed || $pagesAvail === 'unavailable' ? null : ($ctx['important_pages']['total'] ?? null),
                'domain_link_list_total' => $composeFailed || $linksAvail === 'unavailable' ? null : ($ctx['domain_link_list']['total'] ?? null),
                'verified_product_cat_total' => $composeFailed || $catsAvail === 'unavailable' ? null : ($ctx['verified_product_cats']['total'] ?? null),
                'topics_total' => $composeFailed || $topicsAvail === 'unavailable' ? null : ($ctx['topics']['total'] ?? null),
                'context_available' => (bool) ($ctx['available'] ?? false),
                'composition_status' => $composeFailed ? 'error' : ((bool) ($ctx['available'] ?? false) ? 'ok' : 'partial'),
                'composition_errors' => $compositionErrors,
                'step0' => $step0,
                'alignment' => $alignment,
            ];
        }

        return [
            'items' => $items,
            'primary_domain' => $primaryDomain,
            'account_owner_id' => $ownerId > 0 ? $ownerId : null,
        ];
    }

    /** @return array<string, mixed> */
    public function siteStatus(int $siteId): array
    {
        $key = $this->bindingKey($siteId);
        $ownerId = $this->accountOwnerIdForSite($siteId);
        $active = ($key !== '' && $ownerId > 0) ? $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $ownerId) : null;
        $completeness = ($key !== '' && $ownerId > 0)
            ? $this->industryCompleteness($key, $ownerId)
            : [
                'core' => false,
                'discovery' => false,
                'breakout' => false,
                'match' => false,
                'complete' => false,
                'missing' => ['core', 'discovery', 'breakout', 'match'],
            ];
        $row = Schema::connection(self::C)->hasTable('seo_site_foundations')
            ? DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first()
            : null;
        $state = $row ? trim((string) ($row->industry_init_state ?? '')) : '';
        $confirmed = $state === 'confirmed'
            && $active !== null
            && $key !== ''
            && (string) ($row->industry_context_key ?? '') === $key
            && (int) ($row->industry_core_revision_id ?? 0) === (int) $active->getKey();

        // knowledge_complete = 4 branches active. site_confirmed = Manager confirm site binding.
        // catalog_ready = semantic Catalog active. step0_ready = all three (Strategy gate).
        // Legacy `ready` = knowledge + site_confirmed only (does NOT require Catalog — Catalog generate must not depend on it).
        $knowledgeComplete = (bool) ($completeness['complete'] ?? false);
        $catalogReady = $this->semanticCatalogReady($key, $ownerId);
        $ready = $confirmed && $knowledgeComplete;
        $step0Ready = $ready && $catalogReady;
        $clusterDir = $key !== ''
            ? $this->clusterDirectionStatus($key, $ownerId, $siteId)
            : [
                'cluster_ready' => false,
                'total_sites' => 0,
                'confirmed_count' => 0,
                'pending_sites' => [],
                'sites_by_id' => [],
            ];
        $siteDir = $clusterDir['sites_by_id'][$siteId] ?? [
            'direction_status' => 'pending',
            'criteria_status' => 'pending',
            'direction_confirmed' => false,
            'criteria_confirmed' => false,
            'confirmed' => false,
            'direction_confirmed_at' => null,
        ];
        $clusterDirectionReady = (bool) ($clusterDir['cluster_ready'] ?? false);
        $canStartStrategy = $step0Ready && $clusterDirectionReady;

        return [
            'state' => $ready
                ? 'confirmed'
                : ($key !== '' && $active !== null
                    ? ($confirmed ? 'incomplete_branches' : 'bound_unconfirmed')
                    : ($key !== '' ? 'bound_missing_core' : 'not_started')),
            'ready' => $ready,
            'knowledge_complete' => $knowledgeComplete,
            'site_confirmed' => $confirmed,
            'catalog_ready' => $catalogReady,
            'step0_ready' => $step0Ready,
            'direction_status' => $siteDir['direction_status'],
            'criteria_status' => $siteDir['criteria_status'],
            'direction_confirmed' => $siteDir['direction_confirmed'],
            'criteria_confirmed' => $siteDir['criteria_confirmed'],
            'website_direction_confirmed' => $siteDir['confirmed'],
            'direction_confirmed_at' => $siteDir['direction_confirmed_at'],
            'cluster_direction_ready' => $clusterDirectionReady,
            'cluster_direction_total_sites' => (int) ($clusterDir['total_sites'] ?? 0),
            'cluster_direction_confirmed_count' => (int) ($clusterDir['confirmed_count'] ?? 0),
            'cluster_direction_pending_sites' => $clusterDir['pending_sites'] ?? [],
            'can_generate_catalog' => $knowledgeComplete && $key !== '' && $ownerId > 0,
            'can_confirm_site' => $knowledgeComplete && $catalogReady && $key !== '' && ! $confirmed,
            'industry_context_key' => $key !== '' ? $key : null,
            'core_revision_id' => $active?->getKey(),
            'core_name' => $active?->name,
            'confirmed_at' => $row->industry_confirmed_at ?? null,
            'completeness' => $completeness,
            'skill_catalog' => ($key !== '' && $ownerId > 0)
                ? app(IndustrySkillCatalogService::class)->workspaceSummary($key, $ownerId, $knowledgeComplete)
                : ['available' => false, 'semantic_ready' => false, 'can_generate' => false],
            'can_start_strategy' => $canStartStrategy,
            // Ladder: knowledge → generate catalog → catalog ready → confirm site → step0/strategy.
            // Generate Catalog MUST NOT require site_confirmed or step0_ready (would be circular).
            'generate_catalog_reasons' => $knowledgeComplete && $key !== '' && $ownerId > 0 ? [] : array_values(array_filter([
                $key === '' ? 'industry_binding_required' : null,
                $ownerId <= 0 ? 'industry_owner_required' : null,
                ! $knowledgeComplete && ! ($completeness['core'] ?? false) ? 'industry_core_inactive' : null,
                ! $knowledgeComplete && ! ($completeness['discovery'] ?? false) ? 'industry_discovery_required' : null,
                ! $knowledgeComplete && ! ($completeness['breakout'] ?? false) ? 'industry_breakout_required' : null,
                ! $knowledgeComplete && ! ($completeness['match'] ?? false) ? 'industry_match_required' : null,
            ])),
            'confirm_site_reasons' => ($knowledgeComplete && $catalogReady && $key !== '' && ! $confirmed) ? [] : array_values(array_filter([
                $key === '' ? 'industry_binding_required' : null,
                ! $knowledgeComplete ? 'industry_incomplete' : null,
                $knowledgeComplete && ! $catalogReady ? 'skill_catalog_semantic_required' : null,
                $confirmed ? 'industry_already_confirmed' : null,
            ])),
            'reasons' => $canStartStrategy ? [] : array_values(array_filter([
                $key === '' ? 'industry_binding_required' : null,
                $key !== '' && $active === null ? 'industry_core_inactive' : null,
                $key !== '' && $active !== null && ! $knowledgeComplete && ! ($completeness['discovery'] ?? false) ? 'industry_discovery_required' : null,
                $key !== '' && $active !== null && ! $knowledgeComplete && ! ($completeness['breakout'] ?? false) ? 'industry_breakout_required' : null,
                $key !== '' && $active !== null && ! $knowledgeComplete && ! ($completeness['match'] ?? false) ? 'industry_match_required' : null,
                $knowledgeComplete && ! $catalogReady ? 'skill_catalog_semantic_required' : null,
                $knowledgeComplete && $catalogReady && ! $confirmed ? 'industry_manager_confirm_required' : null,
                $step0Ready && ! $siteDir['confirmed'] ? 'website_direction_required' : null,
                $step0Ready && ! $clusterDirectionReady ? 'cluster_website_direction_required' : null,
            ])),
        ];
    }

    private function semanticCatalogReady(string $key, int $ownerId): bool
    {
        if ($key === '' || $ownerId <= 0) {
            return false;
        }
        try {
            app(IndustrySkillCatalogService::class)->assertSemanticReady($key, $ownerId);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function assertReadyForStrategy(int $siteId): void
    {
        $status = $this->siteStatus($siteId);
        if (! ($status['step0_ready'] ?? false)) {
            $reasons = is_array($status['reasons'] ?? null) ? implode(', ', $status['reasons']) : '';
            throw new RuntimeException(
                'INDUSTRY_STEP_ZERO_REQUIRED: Hoàn tất Step 0 (4 nhánh + Skill Map ngành đã xác nhận + xác nhận website)'
                .($reasons !== '' ? " — {$reasons}" : '')
                .' trước khi Generate/Xác nhận định hướng.',
                423,
            );
        }
        if (! ($status['cluster_direction_ready'] ?? false)) {
            $pending = array_map(
                static fn (array $p): string => trim((string) ($p['domain'] ?? '')) !== ''
                    ? (string) $p['domain']
                    : ('site:'.(int) ($p['site_id'] ?? 0)),
                (array) ($status['cluster_direction_pending_sites'] ?? []),
            );
            $pendingLabel = implode(', ', array_filter($pending));
            throw new RuntimeException(
                'WEBSITE_DIRECTION_CLUSTER_REQUIRED: Toàn bộ website trong cụm phải xác nhận Website Direction (định hướng tổng thể + 5 tiêu chí) trước khi sinh/xác nhận Master Strategy.'
                .($pendingLabel !== '' ? " Chưa xác nhận: {$pendingLabel}." : ''),
                423,
            );
        }
    }

    /**
     * Report-first Industry overview: counts and statuses only (no revision bodies, no Official Site Context
     * composition, no Alignment metrics), so the Desktop overview opens without the heavy workspace read.
     * Key defaults to the first Industry bound to an authorized site.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function summary(string $key, int $ownerId, array $allowedSiteIds): array
    {
        $allowed = array_values(array_unique(array_filter(array_map('intval', $allowedSiteIds), static fn (int $id): bool => $id > 0)));
        $ownerId = $ownerId > 0 ? $ownerId : $this->accountOwnerIdForSites($allowed);
        $bindings = $this->bindingsForSites($allowed);
        $keys = array_values(array_unique(array_filter($bindings, static fn (string $k): bool => $k !== '')));
        $key = trim($key) !== '' ? trim($key) : ($keys[0] ?? '');
        $industries = [];
        foreach ($keys as $k) {
            $c = $ownerId > 0 ? $this->manager->active($k, IndustryContextProfile::TYPE_CORE, $ownerId) : null;
            $industries[] = ['key' => $k, 'name' => $c?->name ?? $k];
        }
        if ($key === '') {
            return ['available' => false, 'reason' => 'no_industry', 'industries' => $industries];
        }
        $this->assertCanAccessIndustryKey($key, $ownerId, $allowed);
        $core = $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $ownerId);
        $branches = [];
        foreach ([IndustryContextProfile::TYPE_CORE, IndustryContextProfile::TYPE_DISCOVERY, IndustryContextProfile::TYPE_BREAKOUT, IndustryContextProfile::TYPE_MATCH] as $type) {
            $active = $this->manager->active($key, $type, $ownerId);
            $branches[$type] = [
                'active_id' => $active?->getKey(),
                'updated_at' => $active?->updated_at?->toIso8601String(),
                'expiry_status' => IndustryContextExpiry::status($active?->expires_at),
                'stale' => $active !== null && $type !== IndustryContextProfile::TYPE_CORE ? $this->manager->isStale($active) : false,
                'stats' => $active !== null ? $this->branchStats($type, (array) $active->context_json) : null,
            ];
        }
        $completeness = $this->industryCompleteness($key, $ownerId);
        $catalogService = app(IndustrySkillCatalogService::class);
        $catalogFlags = $catalogService->workspaceSummary($key, $ownerId, (bool) ($completeness['complete'] ?? false));
        $active = $catalogFlags['active'] ?? null;
        $nodes = [];
        $topicTotal = 0;
        $ideaTotal = 0;
        foreach ((array) ($active['nodes'] ?? []) as $node) {
            if (! is_array($node)) {
                continue;
            }
            $topics = array_values(array_filter((array) ($node['topics'] ?? []), 'is_array'));
            $ideas = array_sum(array_map(static fn (array $t): int => count((array) ($t['ideas'] ?? [])), $topics));
            $topicTotal += count($topics);
            $ideaTotal += $ideas;
            $nodes[] = ['id' => (string) ($node['id'] ?? ''), 'name' => (string) ($node['name'] ?? ''), 'topic_count' => count($topics), 'idea_count' => $ideas];
        }
        $siteIds = array_values(array_filter($allowed, static fn (int $sid): bool => ($bindings[$sid] ?? '') === $key));
        $clusterDir = $this->clusterDirectionStatus($key, $ownerId);
        $currentSnapshot = $this->currentResearchSnapshot($ownerId, $key);
        $hasDirection = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction');
        $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $rows = $hasDirection
            ? DB::connection(self::C)->table('seo_site_foundations')->whereIn('site_id', $siteIds)->get()->keyBy('site_id') : collect();
        $sites = [];
        foreach ($siteIds as $sid) {
            $site = Site::query()->find($sid);
            $row = $rows->get($sid);
            $dirState = $clusterDir['sites_by_id'][$sid] ?? $this->siteDirectionState($row, $hasCriteria);
            $sites[] = [
                'site_id' => $sid,
                'domain' => $site?->domain,
                'is_primary_domain' => $site instanceof Site ? $this->mainDomain->isMain($site) : false,
                'step0_ready' => (bool) ($this->siteStatus($sid)['step0_ready'] ?? false),
                'direction_status' => $dirState['direction_status'],
                'criteria_status' => $dirState['criteria_status'],
                'direction_confirmed' => $dirState['direction_confirmed'],
                'criteria_confirmed' => $dirState['criteria_confirmed'],
                'direction_draft' => $row?->group_direction_draft,
                'direction' => $dirState['direction_confirmed'] ? $row?->group_direction : null,
                'direction_confirmed_at' => $dirState['direction_confirmed'] ? $row?->group_direction_confirmed_at : null,
                'criteria_draft' => $hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria_draft) : null,
                'criteria' => $hasCriteria && $dirState['criteria_confirmed'] ? $this->decodeDirectionCriteria($row?->group_direction_criteria) : null,
                // Version in effect and the impact review against the current approved research (never an invalidation).
                'direction_lifecycle' => $this->directionLifecycle($sid, $currentSnapshot, $dirState['direction_confirmed'] ? $row?->group_direction_confirmed_at : null),
            ];
        }
        usort($sites, static fn (array $a, array $b): int => ((int) $b['is_primary_domain'] <=> (int) $a['is_primary_domain']) ?: ($a['site_id'] <=> $b['site_id']));

        return [
            'available' => $core !== null,
            'key' => $key,
            'name' => $core?->name ?? $key,
            'industries' => $industries,
            'completeness' => $completeness,
            'branches' => $branches,
            'skill_catalog' => [
                'status' => $catalogFlags['status'] ?? null,
                'semantic_ready' => (bool) ($catalogFlags['semantic_ready'] ?? false),
                'has_draft' => ($catalogFlags['draft'] ?? null) !== null,
                'catalog_revision' => $active['catalog_revision'] ?? null,
                'activated_at' => $active['activated_at'] ?? null,
                'node_count' => count($nodes),
                'topic_count' => $topicTotal,
                'idea_count' => $ideaTotal,
                'nodes' => $nodes,
            ],
            'cluster_direction' => [
                'ready' => (bool) ($clusterDir['cluster_ready'] ?? false),
                'total_sites' => (int) ($clusterDir['total_sites'] ?? 0),
                'confirmed_count' => (int) ($clusterDir['confirmed_count'] ?? 0),
                'pending_site_ids' => array_values(array_map(static fn (array $p): int => (int) $p['site_id'], (array) ($clusterDir['pending_sites'] ?? []))),
                'pending_domains' => array_values(array_filter(array_map(static fn (array $p): string => (string) ($p['domain'] ?? ''), (array) ($clusterDir['pending_sites'] ?? [])))),
                'pending_sites' => $clusterDir['pending_sites'] ?? [],
            ],
            'sites' => $sites,
        ];
    }

    /** @param  array<string, mixed>  $ctx @return array<string, int> */
    private function branchStats(string $type, array $ctx): array
    {
        $n = static fn ($v): int => is_array($v) ? count($v) : 0;
        return match ($type) {
            IndustryContextProfile::TYPE_CORE => [
                'audiences' => $n($ctx['audiences'] ?? null),
                'product_families' => $n($ctx['offerings']['product_families'] ?? null),
                'customer_needs' => array_sum(array_map($n, array_values((array) ($ctx['customer_needs'] ?? [])))),
                'content_territories' => $n($ctx['content_universe']['content_territories'] ?? null),
                'authority_topics' => $n($ctx['content_universe']['authority_topics'] ?? null),
            ],
            IndustryContextProfile::TYPE_MATCH => [
                'aliases' => $n($ctx['aliases'] ?? null),
                'ambiguities' => $n($ctx['ambiguities'] ?? null),
                'taxonomy' => $n($ctx['taxonomy'] ?? null),
            ],
            default => ['items' => $n($ctx['items'] ?? null)],
        };
    }

    /** Group-wide input for one Provider turn; authorized sites only. */
    public function directionContext(string $key, int $ownerId, array $allowedSiteIds): array
    {
        $ws = $this->getWorkspace($key, $ownerId, $allowedSiteIds);
        if (! (($ws['skill_catalog']['semantic_ready'] ?? false) === true)) {
            throw new RuntimeException('SKILL_CATALOG_REQUIRED: Xác nhận Skill Catalog trước khi Generate định hướng nhóm.', 423);
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($ws['membership_site_ids'] ?? [])), static fn (int $id): bool => in_array($id, $allowedSiteIds, true)));
        $summaries = $this->siteSummaries($ids);
        $currentSnapshot = $this->currentResearchSnapshot($ownerId > 0 ? $ownerId : $this->accountOwnerIdForSites($ids), $key);
        $hasDirection = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction');
        $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $rows = $hasDirection
            ? DB::connection(self::C)->table('seo_site_foundations')->whereIn('site_id', $ids)->get()->keyBy('site_id') : collect();
        $sites = [];
        foreach ((array) ($summaries['items'] ?? []) as $site) {
            $sid = (int) ($site['site_id'] ?? 0); $row = $rows->get($sid);
            $sites[] = $site + [
                'official_site_context' => $this->siteContext->compose($sid, $ids),
                'direction_draft' => $row?->group_direction_draft,
                'direction' => $row?->group_direction,
                'direction_confirmed_at' => $row?->group_direction_confirmed_at,
                'criteria_draft' => $hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria_draft) : null,
                'criteria' => $hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria) : null,
                'direction_lifecycle' => $this->directionLifecycle($sid, $currentSnapshot, $row?->group_direction_confirmed_at),
            ];
        }
        return ['industry_key' => $key, 'industry_context' => $this->payloadForSite($ids[0] ?? 0),
            'skill_catalog' => $ws['skill_catalog']['active'] ?? null, 'primary_domain' => $summaries['primary_domain'] ?? null, 'sites' => $sites,
            // Prepare Step 1.5 feeds Website Direction: the cluster's approved immutable snapshot (compact).
            'market_research' => app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class)
                ->compactForCluster($ownerId > 0 ? $ownerId : $this->accountOwnerIdForSites($ids), $key, $ids[0] ?? null),
            'market_research_rules' => \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract::consumerRules(),
            // Durable positioning (direction + criteria) is kept unless the Owner confirms a change; current-period
            // priorities come from the research. New research proposes, it never replaces a confirmed direction.
            'direction_rules' => [
                'A confirmed direction is the website\'s durable positioning. Propose a change only when the research gives a clear reason; otherwise keep it and say so.',
                'period_priorities: 1-5 short priorities for the current research period, drawn only from analytical findings.',
                'Keep four things apart. Opportunity: any reasonable SEO topic of the industry, usable without asking the Owner. Verified capability: only what official_site_context states. Business direction: what the Owner confirmed. Site scope: which part of the opportunities this website covers.',
                'Never write a certificate, capacity, price, MOQ or lead time that official_site_context does not state. An unverified capability does not remove the topic: write about the topic, not about the business offering it.',
                'depends_on_gaps: ids from market_research.evidence_gaps.items the direction directly relies on (normally none).',
            ],
            'market_research_gate' => \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchFeature::gateMode()];
    }

    public function saveDirectionDrafts(string $key, array $items, int $actorId, int $ownerId, array $allowedSiteIds): array
    {
        $ctx = $this->directionContext($key, $ownerId, $allowedSiteIds);
        $members = array_flip(array_map(static fn ($s): int => (int) $s['site_id'], $ctx['sites']));
        $submitted = array_values(array_unique(array_map(static fn ($item): int => (int) ($item['site_id'] ?? 0), $items)));
        sort($submitted); $expected = array_map('intval', array_keys($members)); sort($expected);
        if ($submitted !== $expected) throw new InvalidArgumentException('GROUP_DIRECTION_COVERAGE_REQUIRED: Cần đúng một câu cho toàn bộ website trong nhóm.');
        $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria_draft');
        $saved = [];
        foreach ($items as $item) {
            $sid = (int) ($item['site_id'] ?? 0); $sentence = mb_substr(trim((string) ($item['direction'] ?? '')), 0, 1000);
            if (! isset($members[$sid]) || $sentence === '') throw new InvalidArgumentException('GROUP_DIRECTION_INVALID: Mỗi website trong nhóm cần đúng một câu định hướng.');
            $criteria = array_key_exists('criteria', $item) && $item['criteria'] !== null
                ? $this->validateDirectionCriteria($item['criteria'])
                : null;
            $update = ['group_direction_draft' => $sentence, 'updated_at' => now()];
            if ($hasCriteria && $criteria !== null) {
                $update['group_direction_criteria_draft'] = json_encode($criteria, JSON_UNESCAPED_UNICODE);
            }
            DB::connection(self::C)->table('seo_site_foundations')->updateOrInsert(['site_id' => $sid], $update);
            $saved[] = ['site_id' => $sid, 'direction' => $sentence, 'criteria' => $criteria];
        }
        return ['industry_key' => $key, 'drafts' => $saved, 'actor_id' => $actorId];
    }

    public function confirmDirections(string $key, array $items, int $actorId, int $ownerId, array $allowedSiteIds): array
    {
        // Drafts are always saved (editing stays open). Confirmation is the Owner's explicit decision; in enforce mode
        // it needs approved Market Research (expired research is a warning, not a block — Owner decision O3).
        $saved = $this->saveDirectionDrafts($key, $items, $actorId, $ownerId, $allowedSiteIds);
        $research = $this->marketResearchDirectionGate($ownerId, array_map(static fn (array $d): int => (int) $d['site_id'], $saved['drafts']));
        if (($research['allowed'] ?? true) !== true) {
            throw new \RuntimeException('MARKET_RESEARCH_REQUIRED: Cần Market Research (Step 1.5) đã duyệt cho cụm trước khi xác nhận Định hướng website. Bản nháp đã được lưu. Chi tiết: '.json_encode($research['blocked'], JSON_UNESCAPED_UNICODE), 423);
        }
        $raw = [];
        foreach ($items as $item) {
            $raw[(int) ($item['site_id'] ?? 0)] = is_array($item) ? $item : [];
        }
        $gapIds = $this->snapshotGapIds($research['snapshot_ref'] ?? null);
        $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $versions = app(WebsiteDirectionVersions::class);
        $out = [];
        foreach ($saved['drafts'] as $item) {
            $sid = (int) $item['site_id'];
            $priorities = array_values(array_filter(array_map(static fn ($p): string => mb_substr(trim((string) $p), 0, 300), array_filter((array) ($raw[$sid]['period_priorities'] ?? []), 'is_scalar')), static fn (string $p): bool => $p !== ''));
            $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $sid)->first();
            $criteria = $item['criteria'] ?? ($hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria) : null);
            // The whole cluster is confirmed at once. A website whose direction and weights stay as they are keeps its
            // confirmation date, person and version; confirming it on newer research counts as keeping it.
            if (($row?->group_direction_confirmed_at ?? null) !== null && trim((string) $row->group_direction) === $item['direction']
                && (! $hasCriteria || $this->decodeDirectionCriteria($row->group_direction_criteria) == $criteria)
                && WebsiteDirectionVersions::safely(fn () => $versions->isInEffect($sid, $item['direction'], $criteria, array_slice($priorities, 0, 10)), 'compare') === true) {
                $active = WebsiteDirectionVersions::safely(fn () => $versions->active($sid), 'read');
                $this->keepOnResearch($sid, $research['snapshot_ref'] ?? null, $actorId);
                $out[] = $item + ['version' => $active['version'] ?? null, 'version_created' => false, 'unchanged' => true, 'depends_on_gaps' => $active['depends_on_gaps'] ?? [], 'period_priorities' => $active['period_priorities'] ?? []];

                continue;
            }
            $update = [
                'group_direction' => $item['direction'],
                'group_direction_confirmed_at' => now(),
                'group_direction_confirmed_by' => $actorId,
                'updated_at' => now(),
            ];
            if ($hasCriteria && $item['criteria'] !== null) {
                $update['group_direction_criteria'] = json_encode($item['criteria'], JSON_UNESCAPED_UNICODE);
            }
            DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $sid)->update($update);
            $this->recordMarketResearchLink($sid, $research['snapshot_ref'] ?? null, $actorId);
            // Only gaps of the snapshot the direction is confirmed on can be named; anything else is dropped.
            $depends = array_values(array_intersect(array_map('strval', array_filter((array) ($raw[$sid]['depends_on_gaps'] ?? []), 'is_scalar')), $gapIds));
            $version = WebsiteDirectionVersions::safely(fn () => $versions->record($sid, $key, (string) $item['direction'], $criteria, array_slice($priorities, 0, 10), $research['snapshot_ref'] ?? null, $depends, $actorId, isset($raw[$sid]['change_note']) ? (string) $raw[$sid]['change_note'] : null), 'record');
            $out[] = $item + ['version' => $version['version'] ?? null, 'version_created' => (bool) ($version['created'] ?? false), 'unchanged' => false, 'depends_on_gaps' => $depends, 'period_priorities' => $priorities];
        }

        return ['industry_key' => $key, 'confirmed' => $out, 'market_research' => $research];
    }

    /**
     * Impact review outcome "keep": the Owner keeps the direction in effect on the current approved research.
     * No new version; a provenance link (gate_mode kept) ends the review suggestion for these websites.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function keepDirections(string $key, array $siteIds, int $actorId, int $ownerId, array $allowedSiteIds): array
    {
        $ctx = $this->directionContext($key, $ownerId, $allowedSiteIds);
        $bySite = [];
        foreach ($ctx['sites'] as $s) {
            $bySite[(int) $s['site_id']] = $s;
        }
        $snapshotRef = $ctx['market_research']['snapshot_ref'] ?? null;
        if ($snapshotRef === null) {
            throw new InvalidArgumentException('MARKET_RESEARCH_REQUIRED: Chưa có Market Research đã duyệt để xem lại định hướng.');
        }
        $snapshot = DB::connection(self::C)->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->first();
        $kept = [];
        foreach (array_values(array_unique(array_map('intval', $siteIds))) as $sid) {
            $site = $bySite[$sid] ?? null;
            if ($site === null || trim((string) ($site['direction'] ?? '')) === '' || ($site['direction_confirmed_at'] ?? null) === null) {
                throw new InvalidArgumentException('GROUP_DIRECTION_INVALID: Website '.$sid.' chưa có định hướng đã xác nhận để giữ.');
            }
            try {
                if (Schema::connection(self::C)->hasTable('seo_market_research_links')) {
                    DB::connection(self::C)->table('seo_market_research_links')->insert([
                        'consumer' => 'website_direction', 'site_id' => $sid, 'consumer_ref' => 'site:'.$sid, 'snapshot_id' => $snapshot?->id, 'snapshot_ref' => $snapshotRef,
                        'gate_mode' => 'kept', 'actor_id' => $actorId, 'created_at' => now(),
                    ]);
                }
            } catch (\Throwable $e) {
                throw new RuntimeException('DIRECTION_KEEP_FAILED: '.$e->getMessage());
            }
            $kept[] = ['site_id' => $sid, 'snapshot_ref' => $snapshotRef, 'version' => app(WebsiteDirectionVersions::class)->active($sid)['version'] ?? null];
        }
        WebsiteDirectionVersions::safely(fn () => app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchNoticeService::class)->afterDirectionDecision($ownerId > 0 ? $ownerId : $this->accountOwnerIdForSites($siteIds), $key), 'notices');

        return ['industry_key' => $key, 'kept' => $kept];
    }

    /** @return list<array<string, mixed>> versions of one website's direction, newest first */
    public function directionHistory(string $key, int $siteId, int $ownerId, array $allowedSiteIds): array
    {
        if (! in_array($siteId, array_map('intval', $allowedSiteIds), true)) {
            throw new InvalidArgumentException('GROUP_DIRECTION_INVALID: Website ngoài phạm vi.');
        }

        return app(WebsiteDirectionVersions::class)->history($siteId);
    }

    /** @return list<string> */
    private function snapshotGapIds(?string $snapshotRef): array
    {
        if ($snapshotRef === null) {
            return [];
        }
        try {
            $snap = DB::connection(self::C)->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->first();

            return $snap !== null ? app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService::class)->snapshotGapIds($snap) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** Current approved Market Research snapshot of a cluster (null when none or unreadable). */
    private function currentResearchSnapshot(int $ownerId, string $key): ?object
    {
        try {
            return $ownerId > 0 && $key !== '' && \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService::ready()
                ? app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService::class)->currentSnapshotRow($ownerId, $key)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function directionLifecycle(int $siteId, ?object $snapshot, mixed $confirmedAt): array
    {
        try {
            $versions = app(WebsiteDirectionVersions::class);

            return ['active' => $versions->active($siteId)] + ['review' => $versions->reviewState($siteId, $snapshot?->ref, $snapshot?->approved_at, $confirmedAt)];
        } catch (\Throwable) {
            return ['active' => null, 'review' => ['state' => 'none']];
        }
    }

    /** @param list<int> $siteIds */
    private function marketResearchDirectionGate(int $ownerId, array $siteIds): array
    {
        try {
            return app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class)->directionGate($ownerId, $siteIds);
        } catch (\Throwable $e) {
            $mode = \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchFeature::gateMode();

            return ['mode' => $mode, 'allowed' => $mode !== 'enforce', 'blocked' => $mode === 'enforce' ? array_fill_keys($siteIds, ['market_research_unavailable']) : [], 'warnings' => [], 'snapshot_ref' => null];
        }
    }

    /** Settles the review of an unchanged direction on the current research. The same research is never linked twice. */
    private function keepOnResearch(int $siteId, ?string $snapshotRef, int $actorId): void
    {
        try {
            if ($snapshotRef === null || ! Schema::connection(self::C)->hasTable('seo_market_research_links')) {
                return;
            }
            $links = DB::connection(self::C)->table('seo_market_research_links');
            $last = (clone $links)->where('consumer', 'website_direction')->where('site_id', $siteId)->whereNotNull('snapshot_ref')->orderByDesc('id')->value('snapshot_ref');
            if ($last === $snapshotRef) {
                return;
            }
            $links->insert([
                'consumer' => 'website_direction', 'site_id' => $siteId, 'consumer_ref' => 'site:'.$siteId,
                'snapshot_id' => DB::connection(self::C)->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->value('id'), 'snapshot_ref' => $snapshotRef,
                'gate_mode' => 'kept', 'actor_id' => $actorId, 'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Provenance only; never blocks the confirmation.
        }
    }

    private function recordMarketResearchLink(int $siteId, ?string $snapshotRef, int $actorId): void
    {
        try {
            $snapshot = $snapshotRef !== null ? DB::connection(self::C)->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->first() : null;
            app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService::class)->recordLink('website_direction', $siteId, 'site:'.$siteId, $snapshot, $actorId);
        } catch (\Throwable) {
            // Provenance only; never blocks the confirmation.
        }
    }

    /** @return list<array{id: string, direction: string, weight: int}>|null */
    private function decodeDirectionCriteria(mixed $raw): ?array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || count($decoded) !== count(self::DIRECTION_CRITERIA_IDS)) {
            return null;
        }
        $byId = [];
        foreach ($decoded as $row) {
            if (! is_array($row)) {
                return null;
            }
            $id = (string) ($row['id'] ?? '');
            if (! in_array($id, self::DIRECTION_CRITERIA_IDS, true) || isset($byId[$id])) {
                return null;
            }
            $byId[$id] = [
                'id' => $id,
                'direction' => trim((string) ($row['direction'] ?? '')),
                'weight' => (int) ($row['weight'] ?? 0),
            ];
        }
        if (count($byId) !== count(self::DIRECTION_CRITERIA_IDS)) {
            return null;
        }
        $ordered = [];
        foreach (self::DIRECTION_CRITERIA_IDS as $id) {
            $ordered[] = $byId[$id];
        }

        return $ordered;
    }

    /** @return list<array{id: string, direction: string, weight: int}> */
    private function validateDirectionCriteria(mixed $criteria): array
    {
        if (! is_array($criteria) || count($criteria) !== count(self::DIRECTION_CRITERIA_IDS)) {
            throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: Mỗi website cần đủ 5 tiêu chí chiến lược.');
        }
        $byId = [];
        $sum = 0;
        foreach ($criteria as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: Định dạng tiêu chí không hợp lệ.');
            }
            $id = trim((string) ($row['id'] ?? ''));
            if (! in_array($id, self::DIRECTION_CRITERIA_IDS, true) || isset($byId[$id])) {
                throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: ID tiêu chí không hợp lệ hoặc bị trùng.');
            }
            $direction = mb_substr(trim((string) ($row['direction'] ?? '')), 0, 1000);
            if ($direction === '') {
                throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: Mỗi tiêu chí cần có một câu định hướng.');
            }
            $rawWeight = $row['weight'] ?? null;
            if (! is_int($rawWeight) && ! (is_string($rawWeight) && preg_match('/^\d+$/', trim($rawWeight)) === 1)) {
                throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: Tỷ trọng tiêu chí phải là số nguyên từ 0 đến 100.');
            }
            $weight = (int) $rawWeight;
            if ($weight < 0 || $weight > 100) {
                throw new InvalidArgumentException('WEBSITE_STRATEGY_CRITERIA_INVALID: Tỷ trọng tiêu chí phải nằm trong khoảng 0–100%.');
            }
            $sum += $weight;
            $byId[$id] = ['id' => $id, 'direction' => $direction, 'weight' => $weight];
        }
        if ($sum !== 100) {
            throw new InvalidArgumentException('WEBSITE_STRATEGY_WEIGHT_SUM_INVALID: Tổng tỷ trọng 5 tiêu chí của mỗi website phải bằng 100%.');
        }
        $ordered = [];
        foreach (self::DIRECTION_CRITERIA_IDS as $id) {
            $ordered[] = $byId[$id];
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function saveGroupProposal(array $proposal, int $actorId): array
    {
        $this->assertProposalsReady();
        $normalized = $this->normalizeProposal($proposal);
        $id = DB::connection(self::C)->table('seo_industry_group_proposals')->insertGetId([
            'actor_id' => $actorId,
            'status' => 'draft',
            'proposal_json' => json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'confirmed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['proposal_id' => (int) $id, 'status' => 'draft', 'proposal' => $normalized, 'bound' => false];
    }

    /** @return array<string, mixed>|null */
    public function latestGroupProposal(?int $actorId = null): ?array
    {
        if (! self::proposalsReady()) {
            return null;
        }
        $q = DB::connection(self::C)->table('seo_industry_group_proposals')->orderByDesc('id');
        if ($actorId !== null && $actorId > 0) {
            $q->where('actor_id', $actorId);
        } else {
            return null;
        }
        $row = $q->first();
        if (! $row) {
            return null;
        }

        return [
            'proposal_id' => (int) $row->id,
            'status' => (string) $row->status,
            'actor_id' => (int) $row->actor_id,
            'proposal' => json_decode((string) $row->proposal_json, true) ?: [],
            'confirmed_at' => $row->confirmed_at,
            'created_at' => $row->created_at,
        ];
    }

    /**
     * Manager confirm Auto Group. Applies bindings for reuse groups only. Never auto-confirms Step 0.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function confirmGroupProposal(int $proposalId, int $actorId, array $allowedSiteIds): array
    {
        $this->assertProposalsReady();
        $row = DB::connection(self::C)->table('seo_industry_group_proposals')->where('id', $proposalId)->first();
        if (! $row) {
            throw new InvalidArgumentException('INDUSTRY_GROUP_NOT_FOUND: Auto Group proposal not found.');
        }
        if ((int) $row->actor_id !== $actorId) {
            throw new RuntimeException('INDUSTRY_GROUP_FORBIDDEN: Proposal belongs to another Manager.', 403);
        }
        if ((string) $row->status === 'confirmed') {
            throw new InvalidArgumentException('INDUSTRY_GROUP_ALREADY_CONFIRMED: Proposal already confirmed.');
        }
        $proposal = $this->normalizeProposal(json_decode((string) $row->proposal_json, true) ?: []);
        $allowed = array_fill_keys(array_map('intval', $allowedSiteIds), true);
        $ownerId = $this->accountOwnerIdForSites($allowedSiteIds);
        $bound = [];
        $pendingCreate = [];

        foreach ($proposal['groups'] as $group) {
            $siteIds = array_values(array_filter(
                array_map('intval', $group['site_ids'] ?? []),
                static fn (int $id): bool => isset($allowed[$id]),
            ));
            $action = (string) ($group['key_action'] ?? 'reuse');
            $key = (string) ($group['key'] ?? '');
            $ownedActive = ($key !== '' && $ownerId > 0)
                ? $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $ownerId)
                : null;
            if ($action === 'reuse' || ($action === 'create' && $ownedActive !== null)) {
                if ($key === '') {
                    throw new InvalidArgumentException('INDUSTRY_GROUP_KEY_REQUIRED: Reuse group needs industry key.');
                }
                if ($ownedActive === null) {
                    throw new InvalidArgumentException("INDUSTRY_CORE_MISSING: No active Core for key [{$key}] in this account.");
                }
                foreach ($siteIds as $siteId) {
                    $this->bindSite($siteId, $key);
                    $bound[] = ['site_id' => $siteId, 'key' => $key];
                }
            } else {
                $pendingCreate[] = [
                    'name' => (string) ($group['name'] ?? ''),
                    'key' => $key !== '' ? $key : Str::slug((string) ($group['name'] ?? '')),
                    'site_ids' => $siteIds,
                    'scope_notes' => (string) ($group['scope_notes'] ?? ''),
                ];
            }
        }

        DB::connection(self::C)->table('seo_industry_group_proposals')->where('id', $proposalId)->update([
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'proposal_json' => json_encode($proposal + [
                'apply' => ['bound' => $bound, 'pending_create' => $pendingCreate, 'actor_id' => $actorId],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => now(),
        ]);

        return [
            'proposal_id' => $proposalId,
            'status' => 'confirmed',
            'bound' => $bound,
            'pending_create' => $pendingCreate,
            'step0_auto_confirmed' => false,
        ];
    }

    public function bindSite(int $siteId, string $key): void
    {
        $key = trim($key);
        if ($key === '' || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $key)) {
            throw new InvalidArgumentException('INDUSTRY_KEY_INVALID: Industry key must be kebab-case.');
        }
        $site = Site::query()->find($siteId);
        if (! $site instanceof Site) {
            throw new InvalidArgumentException('SITE_NOT_FOUND: Website not found.');
        }
        $site->metas()->updateOrCreate(
            ['meta_key' => 'seo_industry_context_key'],
            ['meta_value' => $key],
        );
        if (Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            DB::connection(self::C)->table('seo_site_foundations')->insertOrIgnore([
                'site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Binding alone does not complete Step 0.
            DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
                'industry_context_key' => $key,
                'industry_init_state' => 'awaiting_confirm',
                'industry_core_revision_id' => null,
                'industry_confirmed_at' => null,
                'updated_at' => now(),
            ]);
        }
    }

    /** Manager confirms Step 0 for a site after reviewing active Industry Context. */
    public function confirmSite(int $siteId, int $actorId): array
    {
        $key = $this->bindingKey($siteId);
        if ($key === '') {
            throw new InvalidArgumentException('INDUSTRY_BINDING_REQUIRED: Bind website to an Industry Context first.');
        }
        $ownerId = $this->accountOwnerIdForSite($siteId);
        $active = $ownerId > 0 ? $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $ownerId) : null;
        if ($active === null) {
            throw new InvalidArgumentException("INDUSTRY_CORE_INACTIVE: Activate a Core revision for [{$key}] before confirming Step 0.");
        }
        $completeness = $this->industryCompleteness($key, $ownerId);
        if (! ($completeness['complete'] ?? false)) {
            $missing = implode(', ', (array) ($completeness['missing'] ?? []));
            throw new InvalidArgumentException(
                "INDUSTRY_INCOMPLETE: Activate Core, Discovery, Breakout and Match before confirming Step 0. Missing: {$missing}."
            );
        }
        // Confirm site is after semantic Catalog — does not require step0_ready (that includes this confirm).
        app(IndustrySkillCatalogService::class)->assertSemanticReady($key, $ownerId);
        if (! Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            throw new RuntimeException('FOUNDATION_UNAVAILABLE: foundation tables are not migrated.', 409);
        }
        DB::connection(self::C)->table('seo_site_foundations')->insertOrIgnore([
            'site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->update([
            'industry_init_state' => 'confirmed',
            'industry_context_key' => $key,
            'industry_core_revision_id' => (int) $active->getKey(),
            'industry_confirmed_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->siteStatus($siteId) + ['actor_id' => $actorId];
    }

    /**
     * Complete Industry Setup for all authorized member websites of one Industry.
     * Idempotent per site; reuses confirmSite() readiness (4 branches + semantic Catalog).
     * Does not confirm sites outside binding+authorized scope.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function confirmIndustrySetup(string $industryKey, int $actorId, array $allowedSiteIds): array
    {
        $industryKey = trim($industryKey);
        if ($industryKey === '') {
            throw new InvalidArgumentException('INDUSTRY_KEY_REQUIRED: industry_context_key is required.');
        }
        $allowedSiteIds = array_values(array_unique(array_filter(array_map('intval', $allowedSiteIds), static fn (int $id): bool => $id > 0)));
        $ownerId = $this->accountOwnerIdForSites($allowedSiteIds);
        $this->assertCanAccessIndustryKey($industryKey, $ownerId, $allowedSiteIds);

        $completeness = $this->industryCompleteness($industryKey, $ownerId);
        if (! ($completeness['complete'] ?? false)) {
            $missing = implode(', ', (array) ($completeness['missing'] ?? []));
            throw new InvalidArgumentException(
                "INDUSTRY_INCOMPLETE: Activate Core, Discovery, Breakout and Match before completing Industry Setup. Missing: {$missing}."
            );
        }
        app(IndustrySkillCatalogService::class)->assertSemanticReady($industryKey, $ownerId);

        $memberSiteIds = [];
        foreach ($allowedSiteIds as $siteId) {
            if ($this->bindingKey($siteId) === $industryKey) {
                $memberSiteIds[] = $siteId;
            }
        }
        if ($memberSiteIds === []) {
            throw new InvalidArgumentException(
                "INDUSTRY_MEMBERSHIP_EMPTY: No authorized websites are bound to [{$industryKey}] in current scope."
            );
        }

        $confirmed = [];
        $already = [];
        $skipped = [];
        $failed = [];
        foreach ($allowedSiteIds as $siteId) {
            if ($this->bindingKey($siteId) !== $industryKey) {
                $skipped[] = $this->confirmOutcomeRow($siteId, 'skipped', 'not_member');
                continue;
            }
            $status = $this->siteStatus($siteId);
            if (($status['site_confirmed'] ?? false) === true && ($status['step0_ready'] ?? false) === true) {
                $already[] = $this->confirmOutcomeRow($siteId, 'already_ready', null, $status);
                continue;
            }
            try {
                // Idempotent: re-pin core revision when previously confirmed without catalog/step0.
                $next = $this->confirmSite($siteId, $actorId);
                $confirmed[] = $this->confirmOutcomeRow($siteId, 'confirmed', null, $next);
            } catch (Throwable $e) {
                $failed[] = $this->confirmOutcomeRow($siteId, 'failed', $e->getMessage(), $status);
            }
        }

        $readyCount = 0;
        $sites = [];
        foreach ($memberSiteIds as $siteId) {
            $status = $this->siteStatus($siteId);
            $ok = ($status['step0_ready'] ?? false) === true;
            if ($ok) {
                $readyCount++;
            }
            $sites[] = $this->confirmOutcomeRow($siteId, $ok ? 'step0_ready' : 'not_ready', $ok ? null : implode(',', (array) ($status['reasons'] ?? [])), $status);
        }

        return [
            'industry_context_key' => $industryKey,
            'account_owner_id' => $ownerId,
            'membership_site_ids' => $memberSiteIds,
            'membership_count' => count($memberSiteIds),
            'confirmed' => $confirmed,
            'already_ready' => $already,
            'skipped' => $skipped,
            'failed' => $failed,
            'sites' => $sites,
            'confirmed_count' => count($confirmed),
            'already_ready_count' => count($already),
            'failed_count' => count($failed),
            'step0_ready_count' => $readyCount,
            'group_complete' => $readyCount === count($memberSiteIds) && count($failed) === 0,
            'actor_id' => $actorId,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $status
     * @return array<string, mixed>
     */
    private function confirmOutcomeRow(int $siteId, string $outcome, ?string $reason = null, ?array $status = null): array
    {
        $site = Site::query()->find($siteId);

        return array_filter([
            'site_id' => $siteId,
            'domain' => $site?->domain,
            'outcome' => $outcome,
            'reason' => $reason,
            'step0_ready' => $status['step0_ready'] ?? null,
            'site_confirmed' => $status['site_confirmed'] ?? null,
            'status' => $status,
        ], static fn ($v) => $v !== null);
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function getWorkspace(string $key, ?int $accountOwnerId = null, array $allowedSiteIds = []): array
    {
        $key = trim($key);
        $accountOwnerId = $accountOwnerId !== null && $accountOwnerId > 0
            ? $accountOwnerId
            : $this->accountOwnerIdForSites($allowedSiteIds);
        $this->assertCanAccessIndustryKey($key, $accountOwnerId, $allowedSiteIds);
        $pending = $this->authorizedPendingCreate($key, $accountOwnerId, $allowedSiteIds);
        $core = $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $accountOwnerId)
            ?? IndustryContextProfile::query()
                ->where('key', $key)
                ->where('type', IndustryContextProfile::TYPE_CORE)
                ->where('account_owner_id', $accountOwnerId)
                ->orderByDesc('id')
                ->first();
        if ($core === null) {
            // Confirmed Auto Group pending_create: allow Workspace bootstrap before first Profile persist.
            if ($pending === null) {
                throw new InvalidArgumentException("INDUSTRY_NOT_FOUND: Industry Context [{$key}] not found.");
            }

            return $this->emptyWorkspaceScaffold($key, $pending, $accountOwnerId, $allowedSiteIds);
        }
        $branches = [];
        foreach ([IndustryContextProfile::TYPE_CORE, IndustryContextProfile::TYPE_DISCOVERY, IndustryContextProfile::TYPE_BREAKOUT, IndustryContextProfile::TYPE_MATCH] as $type) {
            $revs = $this->manager->revisions($key, $type, $accountOwnerId);
            $active = $this->manager->active($key, $type, $accountOwnerId);
            $latest = $revs->first();
            $branches[$type] = [
                'active_id' => $active?->getKey(),
                'status' => $this->branchLifecycleStatus($type, $active, $latest),
                'source_core_id' => $type === IndustryContextProfile::TYPE_CORE
                    ? null
                    : ($active?->source_core_id ?? $latest?->source_core_id),
                'revisions' => $revs->map(function (IndustryContextProfile $p) use ($type): array {
                    return [
                        'id' => (int) $p->getKey(),
                        'is_active' => (bool) $p->is_active,
                        'updated_at' => $p->updated_at?->toIso8601String(),
                        'expires_at' => $p->expires_at?->toIso8601String(),
                        'expiry_status' => IndustryContextExpiry::status($p->expires_at),
                        'stale' => $type === IndustryContextProfile::TYPE_CORE ? false : $this->manager->isStale($p),
                        'source_core_id' => $p->source_core_id !== null ? (int) $p->source_core_id : null,
                        'source_core_hash' => $p->source_core_hash,
                        'context' => $p->context_json,
                    ];
                })->all(),
            ];
        }

        $activeContext = static function (string $type) use ($branches): ?array {
            foreach ($branches[$type]['revisions'] as $rev) {
                if ($rev['is_active']) {
                    return is_array($rev['context']) ? $rev['context'] : null;
                }
            }

            return null;
        };
        $completeness = $this->industryCompleteness($key, $accountOwnerId);
        $matchPresentation = $this->matchResearchPresentation($key, $accountOwnerId, $branches[IndustryContextProfile::TYPE_MATCH] ?? []);
        $boundSiteIds = [];
        foreach ($allowedSiteIds as $siteId) {
            if ($this->bindingKey((int) $siteId) === $key) {
                $boundSiteIds[] = (int) $siteId;
            }
        }
        $seedSites = $boundSiteIds !== [] ? $boundSiteIds : (($pending['site_ids'] ?? []) ?: $allowedSiteIds);

        $catalog = app(IndustrySkillCatalogService::class)->workspaceSummary(
            $key,
            (int) $accountOwnerId,
            (bool) ($completeness['complete'] ?? false),
        );

        return [
            'key' => $key,
            'name' => (string) ($core->name ?: ($pending['name'] ?? $key)),
            'exists' => true,
            'pending_create' => false,
            'account_owner_id' => $accountOwnerId,
            'completeness' => $completeness,
            'ready_for_step0_confirm' => (bool) ($completeness['complete'] ?? false),
            'skill_catalog' => $catalog,
            'core_groups' => IndustryContextSchema::TOP_LEVEL_KEYS,
            'match_research' => $matchPresentation,
            'membership_site_ids' => array_values(array_unique(array_map('intval', (array) ($pending['site_ids'] ?? $boundSiteIds)))),
            'generation_seed' => $this->prepareGenerationSeed(
                $key,
                (string) ($core->name ?: ($pending['name'] ?? $key)),
                array_map('intval', (array) $seedSites),
                $accountOwnerId,
            ),
            'branches' => $branches,
            // Read-only facts about names and overlapping topics; nothing to approve.
            'taxonomy_check' => IndustryTaxonomyRelations::check($activeContext(IndustryContextProfile::TYPE_MATCH), $activeContext(IndustryContextProfile::TYPE_DISCOVERY), $activeContext(IndustryContextProfile::TYPE_BREAKOUT)),
        ];
    }

    /**
     * Seed variables for Agent generation — language/market/notes from Official Site Context.
     * Does not invent market or evidence.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function prepareGenerationSeed(string $key, string $name, array $siteIds, ?int $accountOwnerId = null): array
    {
        $key = trim($key) !== '' ? trim($key) : Str::slug($name);
        $name = trim($name) !== '' ? trim($name) : $key;
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        $summaries = $this->siteSummaries($siteIds);
        $items = (array) ($summaries['items'] ?? []);
        $languages = [];
        $markets = [];
        $domains = [];
        $notesParts = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $lang = trim((string) ($item['primary_language'] ?? ''));
            if ($lang !== '') {
                $languages[$lang] = ($languages[$lang] ?? 0) + 1;
            }
            $domain = trim((string) ($item['domain'] ?? ''));
            if ($domain !== '') {
                $domains[] = $domain.(! empty($item['is_primary_domain']) ? ' (Main Domain)' : '');
            }
            $company = trim((string) ($item['company'] ?? ''));
            $short = trim((string) ($item['short_description'] ?? ''));
            $typeLabel = trim((string) ($item['website_type_label'] ?? $item['website_type'] ?? ''));
            $line = array_values(array_filter([$domain !== '' ? $domain : null, $typeLabel !== '' ? $typeLabel : null, $company !== '' ? $company : null, $short !== '' ? $short : null]));
            if ($line !== []) {
                $notesParts[] = implode(' — ', $line);
            }
            // Market only when Official Site / identity already carries it (never invent).
            $identityMarket = $item['market'] ?? ($item['identity']['market'] ?? null);
            if (is_string($identityMarket) && trim($identityMarket) !== '') {
                $markets[trim($identityMarket)] = true;
            } elseif (is_array($identityMarket)) {
                foreach ($identityMarket as $m) {
                    $m = trim((string) $m);
                    if ($m !== '') {
                        $markets[$m] = true;
                    }
                }
            }
        }
        arsort($languages);
        $language = $languages !== [] ? (string) array_key_first($languages) : 'vi';
        $marketList = array_keys($markets);
        $primary = is_array($summaries['primary_domain'] ?? null) ? $summaries['primary_domain'] : null;
        $notes = 'Industry group sites: '.implode('; ', array_slice($notesParts, 0, 12));
        if (is_array($primary) && ($primary['status'] ?? '') === 'configured' && ! empty($primary['primary_domain'])) {
            $notes .= '. Main Domain: '.$primary['primary_domain'];
        }
        if ($key !== '') {
            $notes .= '. Industry key: '.$key;
        }

        return [
            'key' => $key,
            'name' => $name,
            'language' => $language,
            'market' => $marketList !== [] ? implode(',', $marketList) : null,
            'market_list' => $marketList,
            'notes' => $notes,
            'site_ids' => $siteIds,
            'domains' => $domains,
            'primary_domain' => $primary,
            'account_owner_id' => $accountOwnerId,
            'invented' => false,
        ];
    }

    /**
     * Persist Agent/API generated JSON without calling a provider here.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function persistGenerated(
        string $type,
        string $key,
        string $name,
        array $context,
        ?string $expiryPreset = null,
        mixed $expiresAtCustom = null,
        bool $activate = false,
        ?int $accountOwnerId = null,
    ): array {
        if ($accountOwnerId === null || $accountOwnerId <= 0) {
            throw new InvalidArgumentException('INDUSTRY_OWNER_REQUIRED: account_owner_id is required to persist Industry Context.');
        }
        $type = trim($type);
        $key = trim($key) !== '' ? trim($key) : Str::slug($name);
        $expiresAt = IndustryContextExpiry::resolve(
            $expiryPreset ?? ($type === IndustryContextProfile::TYPE_MATCH ? 'never' : '6_months'),
            $expiresAtCustom,
        );

        try {
            if ($type === IndustryContextProfile::TYPE_CORE) {
                IndustryContextSchema::assertValid($context);
                if (! $activate && ($same = $this->unchangedRevision($type, $key, $name, $context, $accountOwnerId)) !== null) {
                    return $same;
                }
                $existing = IndustryContextProfile::query()
                    ->where('key', $key)
                    ->where('type', IndustryContextProfile::TYPE_CORE)
                    ->where('account_owner_id', $accountOwnerId)
                    ->exists();
                $profile = $existing
                    ? $this->manager->createRevision(
                        $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $accountOwnerId)
                            ?? IndustryContextProfile::query()
                                ->where('key', $key)
                                ->where('type', IndustryContextProfile::TYPE_CORE)
                                ->where('account_owner_id', $accountOwnerId)
                                ->orderByDesc('id')
                                ->firstOrFail(),
                        $context,
                        $name,
                        $expiresAt,
                    )
                    : $this->manager->createInitial($key, $name, $context, $expiresAt, $accountOwnerId);
                // createInitial historically marks first Core active — honor activate=false for Agent drafts.
                if (! $activate && (bool) $profile->is_active) {
                    $profile->forceFill(['is_active' => false])->save();
                    $profile = $profile->refresh();
                }
            } else {
                // Server-side schema + Core dependency (createAuxiliaryRevision) — JSON parse alone is not enough.
                IndustryAuxiliarySchema::validatedOutput($type, $context);
                if ($type === IndustryContextProfile::TYPE_MATCH) {
                    // A new draft never carries two different concepts as one name; the active Match is not touched.
                    ['match' => $context, 'changes' => $taxonomyChanges] = IndustryTaxonomyRelations::separate($context);
                    IndustryAuxiliarySchema::validatedOutput($type, $context);
                }
                if (! $activate && ($same = $this->unchangedRevision($type, $key, '', $context, $accountOwnerId)) !== null) {
                    return $same;
                }
                $profile = $this->manager->createAuxiliaryRevision($key, $type, $context, $expiresAt, $accountOwnerId);
            }
        } catch (\UnexpectedValueException $e) {
            throw new InvalidArgumentException('INDUSTRY_SCHEMA_INVALID: '.$e->getMessage(), 0, $e);
        }

        // Never auto-activate unless Manager explicitly requested activate=true.
        if ($activate && ! (bool) $profile->is_active) {
            $profile = $this->manager->activate($profile);
        }

        return [
            'key' => $profile->key,
            'type' => $profile->type,
            'revision_id' => (int) $profile->getKey(),
            'is_active' => (bool) $profile->is_active,
            'account_owner_id' => (int) $profile->account_owner_id,
            'source_core_id' => $profile->source_core_id !== null ? (int) $profile->source_core_id : null,
        ] + (($taxonomyChanges ?? []) !== [] ? ['taxonomy_changes' => $taxonomyChanges] : []);
    }

    /**
     * The revision in use when the generated one says the same: no proposal is written, so nothing waits for a decision
     * and the three kept revisions stay real history. A part that is out of date (older Core, or running out of its
     * validity) still gets a revision: activating it is what marks it as right again.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function unchangedRevision(string $type, string $key, string $name, array $context, int $accountOwnerId): ?array
    {
        $active = $this->manager->active($key, $type, $accountOwnerId);
        $hash = app(\App\IndustryContext\IndustryContextFingerprint::class);
        if ($active === null || (trim($name) !== '' && trim($name) !== trim((string) $active->name))
            || ! in_array(IndustryContextExpiry::status($active->expires_at), ['never', 'valid'], true)
            || $this->manager->isStale($active)
            || $hash->hash((array) $active->context_json) !== $hash->hash($context)) {
            return null;
        }

        return [
            'key' => $active->key,
            'type' => $active->type,
            'revision_id' => (int) $active->getKey(),
            'is_active' => true,
            'unchanged' => true,
            'account_owner_id' => (int) $active->account_owner_id,
            'source_core_id' => $active->source_core_id !== null ? (int) $active->source_core_id : null,
        ];
    }

    /** Known errors of the active Match, added to the notes of its next generation (same flow, same Owner activation). */
    private function notesForGeneration(string $type, string $key, ?int $accountOwnerId, ?string $notes): ?string
    {
        $active = $type === IndustryContextProfile::TYPE_MATCH ? $this->manager->active($key, $type, $accountOwnerId)?->context_json : null;
        $corrections = is_array($active) ? IndustryTaxonomyRelations::generationNotes($active) : '';

        return $corrections === '' ? $notes : trim(trim((string) $notes)."\n\n".$corrections);
    }

    public function activateRevision(int $revisionId, ?int $accountOwnerId = null): array
    {
        $profile = IndustryContextProfile::query()->find($revisionId);
        if (! $profile instanceof IndustryContextProfile) {
            throw new InvalidArgumentException('INDUSTRY_REVISION_NOT_FOUND: Revision not found.');
        }
        if ($accountOwnerId === null || $accountOwnerId <= 0 || (int) $profile->account_owner_id !== $accountOwnerId) {
            throw new RuntimeException('INDUSTRY_REVISION_FORBIDDEN: Revision belongs to another account.', 403);
        }
        $profile = $this->manager->activate($profile);

        return [
            'key' => $profile->key,
            'type' => $profile->type,
            'revision_id' => (int) $profile->getKey(),
            'is_active' => true,
            'account_owner_id' => (int) $profile->account_owner_id,
        ];
    }

    /**
     * Compile generation prompt (no AI execution). Shared by API and Native paths.
     *
     * @return array{prompt: string, type: string}
     */
    public function compilePrompt(
        string $type,
        string $contextName,
        ?string $language = 'vi',
        ?string $market = null,
        ?string $notes = null,
        ?string $key = null,
        ?int $accountOwnerId = null,
    ): array {
        $service = app(IndustryContextGenerationService::class);
        $core = null;
        if ($type !== IndustryContextProfile::TYPE_CORE) {
            $lookup = $key !== null && $key !== '' ? $key : Str::slug($contextName);
            $active = $this->manager->active($lookup, IndustryContextProfile::TYPE_CORE, $accountOwnerId);
            if ($active === null) {
                throw new InvalidArgumentException('INDUSTRY_CORE_REQUIRED: Active Core required for auxiliary generation.');
            }
            $core = (array) $active->context_json;
            $contextName = (string) ($active->name ?: $contextName);
            $notes = $this->notesForGeneration($type, $lookup, $accountOwnerId, $notes);
        }
        $prompt = $service->compilePromptForType($type, $contextName, $language, $market, $core, $notes);

        return ['prompt' => $prompt, 'type' => $type];
    }

    /**
     * Optional generate path — uses the shared IndustryContextGenerationService (API or Native provider via Prompt hooks).
     * Must not be called by Cursor acceptance; Manager-triggered only.
     *
     * @return array<string, mixed>
     */
    public function generate(
        string $type,
        string $contextName,
        ?string $language = 'vi',
        ?string $market = null,
        ?string $notes = null,
        ?string $key = null,
        bool $persist = false,
        bool $activate = false,
        ?int $accountOwnerId = null,
    ): array {
        $service = app(IndustryContextGenerationService::class);
        $core = null;
        $name = trim($contextName);
        if ($type !== IndustryContextProfile::TYPE_CORE) {
            $lookup = $key !== null && trim($key) !== '' ? trim($key) : Str::slug($name);
            $active = $this->manager->active($lookup, IndustryContextProfile::TYPE_CORE, $accountOwnerId);
            if ($active === null) {
                throw new InvalidArgumentException('INDUSTRY_CORE_REQUIRED: Active Core required for auxiliary generation.');
            }
            $core = (array) $active->context_json;
            $name = (string) $active->name;
            $key = $lookup;
            $notes = $this->notesForGeneration($type, $lookup, $accountOwnerId, $notes);
        }
        $context = $service->generateForType($type, $name, $language, $market, $core, $notes);
        $out = ['type' => $type, 'context' => $context, 'persisted' => false];
        if ($persist) {
            $saved = $this->persistGenerated(
                $type,
                (string) ($key ?? Str::slug($name)),
                $name,
                $context,
                activate: $activate,
                accountOwnerId: $accountOwnerId,
            );
            $out = $out + $saved + ['persisted' => true];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function payloadForSite(int $siteId, bool $compact = false): array
    {
        $key = $this->bindingKey($siteId);
        if ($key === '') {
            return ['available' => false, 'industry_context_key' => null];
        }
        $ownerId = $this->accountOwnerIdForSite($siteId);
        $core = $ownerId > 0 ? $this->manager->active($key, IndustryContextProfile::TYPE_CORE, $ownerId) : null;
        if ($core === null) {
            return ['available' => false, 'industry_context_key' => $key, 'reason' => 'core_inactive'];
        }
        $payload = [
            'available' => true,
            'industry_context_key' => $key,
            'name' => $core->name,
            'core_revision_id' => (int) $core->getKey(),
            'core' => $compact ? $this->compactCore((array) $core->context_json) : $core->context_json,
            'discovery' => $this->manager->active($key, IndustryContextProfile::TYPE_DISCOVERY, $ownerId)?->context_json,
            'breakout' => $this->manager->active($key, IndustryContextProfile::TYPE_BREAKOUT, $ownerId)?->context_json,
            'match' => $this->manager->active($key, IndustryContextProfile::TYPE_MATCH, $ownerId)?->context_json,
            'step0' => $this->siteStatus($siteId),
        ];
        if (Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction')) {
            $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
            $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
            $dirState = $this->siteDirectionState($row, $hasCriteria);
            $cleanDirection = $dirState['direction_confirmed'] && is_string($row?->group_direction)
                ? trim($row->group_direction)
                : null;
            $criteria = $hasCriteria && $dirState['criteria_confirmed']
                ? $this->decodeDirectionCriteria($row?->group_direction_criteria)
                : null;
            $payload['confirmed_group_direction'] = $cleanDirection;
            $payload['confirmed_website_strategy'] = $cleanDirection !== null ? [
                'direction' => $cleanDirection,
                'criteria' => $criteria,
                'confirmed_at' => $row?->group_direction_confirmed_at,
            ] : null;
            $payload['cluster_website_directions'] = $this->clusterWebsiteDirectionsPayload($key, $ownerId, $siteId);
        }

        return $payload;
    }

    /** Active Industry Match of the website's Industry, without composing the whole Industry Context. */
    public function activeMatchForSite(int $siteId): ?array
    {
        $key = $this->bindingKey($siteId);
        $ownerId = $key === '' ? 0 : $this->accountOwnerIdForSite($siteId);
        $context = $ownerId > 0 ? $this->manager->active($key, IndustryContextProfile::TYPE_MATCH, $ownerId)?->context_json : null;

        return is_array($context) ? $context : null;
    }

    /** @return list<int> */
    private function clusterSiteIds(string $key, int $ownerId, ?int $fallbackSiteId = null): array
    {
        $ids = [];
        if ($key !== '' && $ownerId > 0) {
            $sites = Site::query()->where('user_id', $ownerId)->orderBy('id')->get();
            foreach ($sites as $site) {
                if (trim((string) $site->getMeta('seo_industry_context_key')) === $key) {
                    $ids[] = (int) $site->getKey();
                }
            }
        }
        if ($fallbackSiteId !== null && $fallbackSiteId > 0 && ! in_array($fallbackSiteId, $ids, true)) {
            if ($key === '' || $this->bindingKey($fallbackSiteId) === $key) {
                $ids[] = $fallbackSiteId;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array{direction_status: string, criteria_status: string, direction_confirmed: bool, criteria_confirmed: bool, confirmed: bool, direction_confirmed_at: mixed} */
    private function siteDirectionState(?object $row, bool $hasCriteria): array
    {
        $direction = $row?->group_direction;
        $directionDraft = $row?->group_direction_draft;
        $directionConfirmed = is_string($direction) && trim($direction) !== '' && ($row?->group_direction_confirmed_at ?? null) !== null;
        $hasDirectionDraft = is_string($directionDraft) && trim($directionDraft) !== '';
        $criteria = $hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria) : null;
        $criteriaDraft = $hasCriteria ? $this->decodeDirectionCriteria($row?->group_direction_criteria_draft) : null;
        $criteriaConfirmed = $hasCriteria ? ($criteria !== null) : true;

        return [
            'direction_status' => $directionConfirmed ? 'confirmed' : ($hasDirectionDraft ? 'draft' : 'pending'),
            'criteria_status' => $hasCriteria ? ($criteriaConfirmed ? 'confirmed' : ($criteriaDraft !== null ? 'draft' : 'pending')) : 'confirmed',
            'direction_confirmed' => $directionConfirmed,
            'criteria_confirmed' => $criteriaConfirmed,
            'confirmed' => $directionConfirmed && $criteriaConfirmed,
            'direction_confirmed_at' => $directionConfirmed ? ($row?->group_direction_confirmed_at ?? null) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function clusterDirectionStatus(string $key, int $ownerId, ?int $fallbackSiteId = null): array
    {
        $siteIds = $this->clusterSiteIds($key, $ownerId, $fallbackSiteId);
        if ($siteIds === []) {
            return [
                'cluster_ready' => false,
                'total_sites' => 0,
                'confirmed_count' => 0,
                'pending_sites' => [],
                'sites_by_id' => [],
            ];
        }
        $hasTable = Schema::connection(self::C)->hasTable('seo_site_foundations');
        $hasDirection = $hasTable && Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction');
        $hasCriteria = $hasTable && Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $rows = $hasDirection
            ? DB::connection(self::C)->table('seo_site_foundations')->whereIn('site_id', $siteIds)->get()->keyBy('site_id')
            : collect();
        $sitesById = [];
        $pendingSites = [];
        $confirmedCount = 0;
        foreach ($siteIds as $sid) {
            $state = $this->siteDirectionState($rows->get($sid), $hasCriteria);
            $sitesById[$sid] = $state;
            if ($state['confirmed']) {
                $confirmedCount++;
            } else {
                $site = Site::query()->find($sid);
                $pendingSites[] = [
                    'site_id' => $sid,
                    'domain' => $site?->domain,
                    'direction_status' => $state['direction_status'],
                    'criteria_status' => $state['criteria_status'],
                ];
            }
        }

        return [
            'cluster_ready' => $pendingSites === [],
            'total_sites' => count($siteIds),
            'confirmed_count' => $confirmedCount,
            'pending_sites' => $pendingSites,
            'sites_by_id' => $sitesById,
        ];
    }

    /**
     * Confirmed directions + active Strategic Topics of all sites in the same industry cluster.
     * Never includes unconfirmed drafts or sites from unrelated industry clusters.
     *
     * @return list<array<string, mixed>>
     */
    private function clusterWebsiteDirectionsPayload(string $key, int $ownerId, int $currentSiteId): array
    {
        $siteIds = $this->clusterSiteIds($key, $ownerId, $currentSiteId);
        if ($siteIds === []) {
            return [];
        }
        $hasCriteria = Schema::connection(self::C)->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $rows = DB::connection(self::C)->table('seo_site_foundations')->whereIn('site_id', $siteIds)->get()->keyBy('site_id');
        $strategies = Schema::connection(self::C)->hasTable('seo_master_strategies')
            ? DB::connection(self::C)->table('seo_master_strategies')->whereIn('site_id', $siteIds)->where('status', 'active')->get()->keyBy('site_id')
            : collect();

        $out = [];
        foreach ($siteIds as $sid) {
            $site = Site::query()->find($sid);
            $row = $rows->get($sid);
            $dirState = $this->siteDirectionState($row, $hasCriteria);
            $dir = $dirState['direction_confirmed'] && is_string($row?->group_direction) ? trim($row->group_direction) : null;
            $crit = $hasCriteria && $dirState['criteria_confirmed'] ? $this->decodeDirectionCriteria($row?->group_direction_criteria) : null;

            $existingTopics = [];
            $strategyRow = $strategies->get($sid);
            if ($strategyRow && is_string($strategyRow->body ?? null)) {
                $body = json_decode($strategyRow->body, true);
                foreach ((array) ($body['directions'] ?? []) as $d) {
                    if (! is_array($d) || ($d['status'] ?? 'active') !== 'active') {
                        continue;
                    }
                    $name = trim((string) ($d['name'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $existingTopics[] = array_filter([
                        'id' => $d['id'] ?? null,
                        'name' => $name,
                        'goal' => trim((string) ($d['goal'] ?? '')),
                        'objective' => trim((string) ($d['objective'] ?? '')),
                        'content_scope' => mb_substr(trim((string) ($d['content_scope'] ?? '')), 0, 240),
                    ], static fn ($v): bool => $v !== null && $v !== '');
                }
            }

            $out[] = [
                'site_id' => $sid,
                'domain' => $site?->domain,
                'is_primary_domain' => $site instanceof Site ? $this->mainDomain->isMain($site) : false,
                'is_current_site' => $sid === $currentSiteId,
                'confirmed' => $dirState['confirmed'],
                'direction' => $dir,
                'criteria' => $crit,
                'confirmed_at' => $dirState['direction_confirmed_at'],
                'existing_strategic_topics' => array_slice($existingTopics, 0, 20),
            ];
        }

        usort($out, static fn (array $a, array $b): int => ((int) $b['is_current_site'] <=> (int) $a['is_current_site'])
            ?: ((int) $b['is_primary_domain'] <=> (int) $a['is_primary_domain'])
            ?: ($a['site_id'] <=> $b['site_id']));

        return $out;
    }

    /** @param  array<string, mixed>  $context @return array<string, mixed> */
    private function compactCore(array $context): array
    {
        return [
            'schema_version' => $context['schema_version'] ?? IndustryContextSchema::VERSION,
            'identity' => $context['identity'] ?? [],
            'industry_taxonomy' => $context['industry_taxonomy'] ?? [],
            'business' => $context['business'] ?? [],
            'audiences' => array_slice(array_values((array) ($context['audiences'] ?? [])), 0, 12),
            'offerings' => $context['offerings'] ?? [],
            'customer_needs' => $context['customer_needs'] ?? [],
            'content_universe' => $context['content_universe'] ?? [],
            'content_boundaries' => $context['content_boundaries'] ?? [],
            'search_behavior' => $context['search_behavior'] ?? [],
        ];
    }

    private function bindingKey(int $siteId): string
    {
        $site = Site::query()->find($siteId);

        return $site instanceof Site ? trim((string) $site->getMeta('seo_industry_context_key')) : '';
    }

    private function accountOwnerIdForSite(int $siteId): int
    {
        $site = Site::query()->find($siteId);

        return $site instanceof Site ? (int) $site->user_id : 0;
    }

    /** @param  list<int>  $siteIds */
    private function accountOwnerIdForSites(array $siteIds): int
    {
        foreach ($siteIds as $siteId) {
            $ownerId = $this->accountOwnerIdForSite((int) $siteId);
            if ($ownerId > 0) {
                return $ownerId;
            }
        }

        return 0;
    }

    /**
     * Access = owned Profile, bound authorized site, or confirmed Auto Group pending_create for this account.
     * Creating a new Profile is allowed only for those authorized paths — never cross-tenant.
     *
     * @param  list<int>  $allowedSiteIds
     */
    private function assertCanAccessIndustryKey(string $key, int $accountOwnerId, array $allowedSiteIds): void
    {
        if ($accountOwnerId <= 0) {
            throw new RuntimeException('INDUSTRY_OWNER_REQUIRED: Missing account owner for Industry access.', 403);
        }
        $owned = IndustryContextProfile::query()
            ->where('key', $key)
            ->where('account_owner_id', $accountOwnerId)
            ->exists();
        if ($owned) {
            return;
        }
        foreach ($allowedSiteIds as $siteId) {
            if ($this->accountOwnerIdForSite((int) $siteId) === $accountOwnerId
                && $this->bindingKey((int) $siteId) === $key) {
                return;
            }
        }
        // New industry key from confirmed Auto Group (Profile not persisted yet).
        if ($this->authorizedPendingCreate($key, $accountOwnerId, $allowedSiteIds) !== null) {
            return;
        }
        throw new RuntimeException('INDUSTRY_FORBIDDEN: Industry Context is outside this account scope.', 403);
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @return array{name: string, key: string, site_ids: list<int>, scope_notes: string}|null
     */
    private function authorizedPendingCreate(string $key, int $accountOwnerId, array $allowedSiteIds): ?array
    {
        if ($key === '' || $accountOwnerId <= 0 || ! self::proposalsReady()) {
            return null;
        }
        $allowed = array_fill_keys(array_map('intval', $allowedSiteIds), true);
        $rows = DB::connection(self::C)->table('seo_industry_group_proposals')
            ->where('status', 'confirmed')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['proposal_json']);
        foreach ($rows as $row) {
            $json = json_decode((string) ($row->proposal_json ?? ''), true) ?: [];
            $candidates = array_values(array_filter(
                array_merge(
                    (array) ($json['apply']['pending_create'] ?? []),
                    // Fallback: confirmed groups still marked create in proposal body.
                    array_map(static function (array $g): array {
                        return [
                            'name' => (string) ($g['name'] ?? ''),
                            'key' => (string) ($g['key'] ?? ''),
                            'site_ids' => (array) ($g['site_ids'] ?? []),
                            'scope_notes' => (string) ($g['scope_notes'] ?? ''),
                        ];
                    }, array_values(array_filter(
                        (array) ($json['groups'] ?? []),
                        static fn ($g): bool => is_array($g) && (($g['key_action'] ?? '') === 'create' || ($g['use_existing'] ?? false) === false),
                    ))),
                ),
                static fn ($p): bool => is_array($p) && trim((string) ($p['key'] ?? '')) === $key,
            ));
            foreach ($candidates as $p) {
                $siteIds = array_values(array_unique(array_filter(
                    array_map('intval', (array) ($p['site_ids'] ?? [])),
                    static fn (int $id): bool => $id > 0 && isset($allowed[$id]),
                )));
                if ($siteIds === []) {
                    continue;
                }
                foreach ($siteIds as $siteId) {
                    if ($this->accountOwnerIdForSite($siteId) !== $accountOwnerId) {
                        continue 2;
                    }
                }

                return [
                    'name' => trim((string) ($p['name'] ?? '')) !== '' ? trim((string) $p['name']) : $key,
                    'key' => $key,
                    'site_ids' => $siteIds,
                    'scope_notes' => trim((string) ($p['scope_notes'] ?? '')),
                ];
            }
        }

        return null;
    }

    /**
     * @param  array{name: string, key: string, site_ids: list<int>, scope_notes: string}  $pending
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    private function emptyWorkspaceScaffold(string $key, array $pending, int $accountOwnerId, array $allowedSiteIds): array
    {
        $emptyBranch = static fn (): array => [
            'active_id' => null,
            'status' => 'not_generated',
            'source_core_id' => null,
            'revisions' => [],
        ];
        $name = (string) ($pending['name'] ?? $key);
        $siteIds = (array) ($pending['site_ids'] ?? []);

        return [
            'key' => $key,
            'name' => $name,
            'exists' => false,
            'pending_create' => true,
            'account_owner_id' => $accountOwnerId,
            'completeness' => [
                'core' => false,
                'discovery' => false,
                'breakout' => false,
                'match' => false,
                'complete' => false,
                'missing' => ['core', 'discovery', 'breakout', 'match'],
                'active_ids' => ['core' => null, 'discovery' => null, 'breakout' => null, 'match' => null],
            ],
            'ready_for_step0_confirm' => false,
            'skill_catalog' => app(IndustrySkillCatalogService::class)->workspaceSummary($key, $accountOwnerId, false),
            'core_groups' => IndustryContextSchema::TOP_LEVEL_KEYS,
            'match_research' => ['groups' => [], 'secondary' => []],
            'membership_site_ids' => $siteIds,
            'scope_notes' => (string) ($pending['scope_notes'] ?? ''),
            'generation_seed' => $this->prepareGenerationSeed(
                $key,
                $name,
                $siteIds !== [] ? $siteIds : $allowedSiteIds,
                $accountOwnerId,
            ),
            'branches' => [
                IndustryContextProfile::TYPE_CORE => $emptyBranch(),
                IndustryContextProfile::TYPE_DISCOVERY => $emptyBranch(),
                IndustryContextProfile::TYPE_BREAKOUT => $emptyBranch(),
                IndustryContextProfile::TYPE_MATCH => $emptyBranch(),
            ],
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    private function bindingsForSites(array $siteIds): array
    {
        $out = [];
        foreach ($siteIds as $siteId) {
            $out[$siteId] = $this->bindingKey($siteId);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function siteRow(int $siteId, ?string $key): array
    {
        $site = Site::query()->find($siteId);
        $isMain = $site instanceof Site ? $this->mainDomain->isMain($site) : false;
        $alignment = ['band' => 'unsurveyed', 'available' => false];
        $ownerId = $this->accountOwnerIdForSite($siteId);
        $industryKey = is_string($key) ? trim($key) : '';
        if ($industryKey !== '' && $ownerId > 0 && IndustrySkillCatalogService::ready()) {
            try {
                $metrics = app(IndustryAlignmentMetricsService::class)->forSite($siteId, $industryKey, $ownerId);
                $alignment = app(IndustryAlignmentMetricsService::class)->alignmentBand(
                    is_array($metrics['industry_alignment'] ?? null) ? $metrics['industry_alignment'] : []
                );
            } catch (Throwable) {
                $alignment = ['band' => 'unsurveyed', 'available' => false];
            }
        }

        return [
            'site_id' => $siteId,
            'site_ref' => 'site:'.$siteId,
            'domain' => $site?->domain,
            'status' => $site?->status,
            'is_primary_domain' => $isMain,
            'ecosystem_role' => $isMain ? 'main' : 'supporting',
            'industry_context_key' => $key,
            'step0' => $this->siteStatus($siteId),
            'alignment' => $alignment,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array{groups: list<array<string, mixed>>, ungrouped_site_ids: list<int>, notes: ?string}
     */
    private function normalizeProposal(array $proposal): array
    {
        $groups = [];
        foreach (array_values((array) ($proposal['groups'] ?? [])) as $g) {
            if (! is_array($g)) {
                continue;
            }
            $name = trim((string) ($g['name'] ?? ''));
            $key = trim((string) ($g['key'] ?? ''));
            if ($key === '' && $name !== '') {
                $key = Str::slug($name);
            }
            $siteIds = array_values(array_unique(array_filter(array_map('intval', (array) ($g['site_ids'] ?? [])), static fn (int $id): bool => $id > 0)));
            if ($name === '' || $siteIds === []) {
                continue;
            }
            $action = (string) ($g['key_action'] ?? (($g['use_existing'] ?? false) ? 'reuse' : 'create'));
            if (! in_array($action, ['reuse', 'create'], true)) {
                $action = 'create';
            }
            $groups[] = [
                'name' => $name,
                'key' => $key,
                'key_action' => $action,
                'scope_notes' => trim((string) ($g['scope_notes'] ?? $g['scope'] ?? '')),
                'site_ids' => $siteIds,
                'reasons' => array_values(array_filter(array_map('strval', (array) ($g['reasons'] ?? [])))),
                'differences' => array_values(array_filter(array_map('strval', (array) ($g['differences'] ?? [])))),
                'use_existing' => $action === 'reuse',
            ];
        }
        if ($groups === []) {
            throw new InvalidArgumentException('INDUSTRY_GROUP_EMPTY: Auto Group proposal needs at least one group with websites.');
        }

        return [
            'groups' => $groups,
            'ungrouped_site_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($proposal['ungrouped_site_ids'] ?? [])), static fn (int $id): bool => $id > 0))),
            'notes' => ($n = trim((string) ($proposal['notes'] ?? ''))) !== '' ? $n : null,
        ];
    }

    private function assertProposalsReady(): void
    {
        if (! self::proposalsReady()) {
            throw new RuntimeException('INDUSTRY_PROPOSALS_UNAVAILABLE: seo_industry_group_proposals is not migrated.', 409);
        }
    }

    /**
     * Step 0 completeness: active Core + Discovery + Breakout + Match for the shared industry key.
     *
     * @return array{core: bool, discovery: bool, breakout: bool, match: bool, complete: bool, missing: list<string>, active_ids: array<string, int|null>}
     */
    private function industryCompleteness(string $key, int $accountOwnerId): array
    {
        $types = [
            IndustryContextProfile::TYPE_CORE,
            IndustryContextProfile::TYPE_DISCOVERY,
            IndustryContextProfile::TYPE_BREAKOUT,
            IndustryContextProfile::TYPE_MATCH,
        ];
        $flags = [];
        $activeIds = [];
        $missing = [];
        foreach ($types as $type) {
            $active = $accountOwnerId > 0 ? $this->manager->active($key, $type, $accountOwnerId) : null;
            $ok = $active !== null;
            $flags[$type] = $ok;
            $activeIds[$type] = $active?->getKey();
            if (! $ok) {
                $missing[] = $type;
            }
        }

        return [
            'core' => $flags[IndustryContextProfile::TYPE_CORE],
            'discovery' => $flags[IndustryContextProfile::TYPE_DISCOVERY],
            'breakout' => $flags[IndustryContextProfile::TYPE_BREAKOUT],
            'match' => $flags[IndustryContextProfile::TYPE_MATCH],
            'complete' => $missing === [],
            'missing' => $missing,
            'active_ids' => $activeIds,
        ];
    }

    private function branchLifecycleStatus(string $type, ?IndustryContextProfile $active, ?IndustryContextProfile $latest): string
    {
        if ($active !== null) {
            if ($type !== IndustryContextProfile::TYPE_CORE && $this->manager->isStale($active)) {
                return 'needs_update';
            }

            return 'active';
        }
        if ($latest !== null) {
            return 'awaiting_review';
        }

        return 'not_generated';
    }

    /**
     * @param  array<string, mixed>  $matchBranch
     * @return array{groups: array<string, list<array<string, mixed>>>, secondary: array<string, list<array<string, mixed>>>}
     */
    private function matchResearchPresentation(string $key, int $accountOwnerId, array $matchBranch): array
    {
        $empty = ['groups' => [], 'secondary' => []];
        $revs = (array) ($matchBranch['revisions'] ?? []);
        $activeId = $matchBranch['active_id'] ?? null;
        $selected = null;
        foreach ($revs as $rev) {
            if (! is_array($rev)) {
                continue;
            }
            if ($activeId !== null && (int) ($rev['id'] ?? 0) === (int) $activeId) {
                $selected = $rev;
                break;
            }
        }
        if ($selected === null) {
            $selected = is_array($revs[0] ?? null) ? $revs[0] : null;
        }
        if ($selected === null || ! is_array($selected['context'] ?? null)) {
            return $empty;
        }

        try {
            $projector = app(\Omnichannel\Addons\SearchFoundation\Services\MatchResearch\IndustryMatchResearchProjector::class);
            $rules = \App\IndustryContext\ActiveIndustryMatchRuleProvider::rulesFromContext((array) $selected['context']);
            $resources = $projector->projectRules(
                $rules,
                [
                    'industry_context_key' => $key,
                    'match_revision_id' => (int) ($selected['id'] ?? 0),
                    'account_owner_id' => $accountOwnerId,
                ],
                'vi',
            );
        } catch (Throwable) {
            return $empty;
        }

        $groups = [];
        $secondary = [];
        $taxonomy = \Omnichannel\Addons\SearchFoundation\Enums\IndustryGroupType::values();
        foreach ($resources as $resource) {
            $group = (string) ($resource->payload['group'] ?? '');
            $row = [
                'canonical' => $resource->label,
                'aliases' => array_values(array_map('strval', (array) ($resource->payload['aliases'] ?? []))),
                'match_mode' => $resource->matchMode,
                'group_type' => $group,
                'enabled' => $resource->payload['enabled'] ?? null,
                'kind' => $resource->kind->value,
                'do_not_confuse_with' => array_values(array_map('strval', (array) ($resource->payload['do_not_confuse_with'] ?? []))),
            ];
            if (in_array($group, $taxonomy, true)) {
                $groups[$group][] = $row;
            } else {
                $secondary[$group][] = $row;
            }
        }

        return ['groups' => $groups, 'secondary' => $secondary];
    }
}
