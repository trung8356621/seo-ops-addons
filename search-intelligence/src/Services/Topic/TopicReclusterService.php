<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\Topic;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchFoundation\Contracts\GlobalMatchRuleProvider;
use Omnichannel\Addons\SearchFoundation\Services\MatchRules\IndustryMatchRuntime;
use Omnichannel\Addons\SearchIntelligence\Enums\Topic\TopicSource;
use Omnichannel\Addons\SearchIntelligence\Enums\Topic\TopicStatus;
use Omnichannel\Addons\SearchIntelligence\Models\SeoTopic;
use Omnichannel\Addons\SearchIntelligence\Models\SeoTopicKeyword;
use Omnichannel\Addons\SearchIntelligence\Models\SeoTopicKeywordDna;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\Contracts\TopicGroupingProvider;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\TopicGroupingInputFactory;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\TopicGroupingProposal;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Grouping\TopicGroupingProposalMapper;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordQuality\KeywordQualityTopicFilter;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceMetricCache;

/**
 * Recluster(site_id) — site-isolated Topic rebuild from Link List + product_cat seeds.
 *
 * Manual Topics (seo_topics.source=manual) are frozen inventory: same topic_id, exact
 * membership set, no rename/dissolve/merge/auto-attach, no automatic reconcile.
 * Explicit Detail "Rescan keywords" may still call TopicMembershipReconcileService.
 * Discovered Topics (auto + zero seeds) reuse topic_id via membership overlap.
 * Does not migrate legacy cluster-key / DNA. Does not force Focus⇒Topic.
 * Respects topic + membership locks (separate from source=manual).
 *
 * Grouping analysis goes through TopicGroupingProvider. This service keeps
 * identity reuse, manual freeze, locks, persistence, DNA, and cache.
 */
final class TopicReclusterService
{
    public function __construct(
        private readonly TopicSiteKeywordService $siteKeywords,
        private readonly TopicSeedResolver $seeds,
        private readonly TopicGroupingProvider $grouping,
        private readonly TopicDnaService $dna,
        private readonly TopicSeedIdentityResolver $identity = new TopicSeedIdentityResolver,
        private readonly TopicDiscoveredIdentityResolver $discoveredIdentity = new TopicDiscoveredIdentityResolver,
        private readonly ?IndustryMatchRuntime $industryRules = null,
        private readonly ?GlobalMatchRuleProvider $globalRules = null,
    ) {}

    public static function tablesReady(): bool
    {
        $schema = Schema::connection('omi_seo_ai');

        return $schema->hasTable('seo_topics')
            && $schema->hasTable('seo_topic_keywords')
            && $schema->hasTable('seo_site_keywords');
    }

    public function recluster(int $siteId): TopicReclusterResult
    {
        if ($siteId <= 0) {
            return TopicReclusterResult::failed('site_required');
        }
        if (! self::tablesReady()) {
            return TopicReclusterResult::failed('topic_tables_missing');
        }

        $metrics = [
            'site_id' => $siteId,
            'classifications_ensured' => 0,
            'seo_keywords' => 0,
            'seeds_link_list' => 0,
            'seeds_product_cat' => 0,
            'seeds_manual' => 0,
            'topics_before' => 0,
            'topics_after' => 0,
            'topics_locked_preserved' => 0,
            'topics_membership_lock_preserved' => 0,
            'memberships_written' => 0,
            'memberships_locked_preserved' => 0,
            'dna_rows' => 0,
            'topics_dissolved' => 0,
            'topics_reused' => 0,
            'topics_created' => 0,
            'members_attached_direct' => 0,
            'members_attached_core_fallback' => 0,
            'discovered_candidates' => 0,
            'discovered_proposals_before_collapse' => 0,
            'discovered_proposals_after_collapse' => 0,
            'discovered_topics_reused' => 0,
            'discovered_topics_created' => 0,
            'discovered_topics_dissolved' => 0,
            'discovered_memberships' => 0,
            'discovered_groups_pruned_below_threshold' => 0,
        ];

        try {
            $classified = $this->siteKeywords->ensureForSite($siteId);
            $metrics['classifications_ensured'] = $classified['ensured'];
            $metrics['seo_keywords'] = $classified['seo_keywords'];

            $seedRows = app(KeywordQualityTopicFilter::class)->withoutExcluded($siteId, $this->seeds->resolve($siteId));
            foreach ($seedRows as $seed) {
                if ($seed['source'] === 'link_list') {
                    $metrics['seeds_link_list']++;
                } elseif ($seed['source'] === 'product_cat') {
                    $metrics['seeds_product_cat']++;
                }
            }

            $manualTopicIds = SeoTopic::query()
                ->where('site_id', $siteId)
                ->where('source', TopicSource::MANUAL)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();
            $metrics['seeds_manual'] = count($manualTopicIds);

            $eligible = $this->siteKeywords->loadTopicCandidateKeywords($siteId);
            $locked = $this->loadLockedState($siteId);
            $seedIdentity = $this->loadSeedIdentityMap($siteId);
            $discoveredInventory = $this->loadDiscoveredIdentitySnapshot($siteId);
            $manualInventory = $this->loadManualInventoryTopics($siteId, $locked['locked_topic_ids']);
            $metrics['topics_before'] = SeoTopic::query()->where('site_id', $siteId)->count();
            $metrics['topics_locked_preserved'] = count($locked['locked_topic_ids']);
            $metrics['topics_membership_lock_preserved'] = count($locked['preserved_topic_ids'])
                - count($locked['locked_topic_ids']);
            $metrics['memberships_locked_preserved'] = count($locked['locked_keyword_ids']);

            $proposal = $this->grouping->analyze(TopicGroupingInputFactory::siteRecluster(
                $siteId,
                $seedRows,
                $eligible,
                $locked['topics'],
                $locked['locked_keyword_ids'],
                $manualInventory,
                $this->industryRules?->rulesForSite($siteId) ?? [],
                $this->globalRules?->globalMatchRules() ?? [],
            ));
            $engineMetrics = is_array($proposal->metadata[TopicGroupingProposal::META_ENGINE_METRICS] ?? null)
                ? $proposal->metadata[TopicGroupingProposal::META_ENGINE_METRICS]
                : [];
            $clusters = (new TopicGroupingProposalMapper)->toReclusterClusters($proposal);
            foreach (
                [
                    'members_attached_direct',
                    'members_attached_core_fallback',
                    'discovered_candidates',
                    'discovered_proposals_before_collapse',
                    'discovered_proposals_after_collapse',
                    'discovered_groups_pruned_below_threshold',
                ] as $key
            ) {
                $metrics[$key] = (int) ($engineMetrics[$key] ?? 0);
            }

            $clusters = $this->identity->apply($clusters, $seedIdentity);
            $discoveredApplied = $this->discoveredIdentity->apply($clusters, $discoveredInventory);
            $clusters = $discoveredApplied['clusters'];
            $metrics['discovered_topics_reused'] = $discoveredApplied['metrics']['discovered_topics_reused'];
            $metrics['discovered_topics_created'] = $discoveredApplied['metrics']['discovered_topics_created'];

            $discoveredMemberships = 0;
            foreach ($clusters as $cluster) {
                $hasSeed = false;
                foreach ($cluster['members'] as $member) {
                    if ($member['is_seed'] ?? false) {
                        $hasSeed = true;
                        break;
                    }
                }
                if ($hasSeed || ($cluster['is_locked'] ?? false)) {
                    continue;
                }
                $discoveredMemberships += count($cluster['members']);
            }
            $metrics['discovered_memberships'] = $discoveredMemberships;

            $written = $this->persistResolvedClusters($siteId, $clusters, true, $locked, $manualTopicIds, $discoveredInventory);

            // Global Recluster must NOT auto-reconcile manual Topics (source=manual = frozen).
            // Explicit Detail Rescan still calls TopicMembershipReconcileService.

            $metrics['topics_after'] = $written['topics_after'];
            $metrics['memberships_written'] = $written['memberships_written'];
            $metrics['dna_rows'] = $written['dna_rows'];
            $metrics['topics_dissolved'] = $written['topics_dissolved'];
            $metrics['topics_reused'] = $written['topics_reused'];
            $metrics['topics_created'] = $written['topics_created'];
            $metrics['discovered_topics_dissolved'] = $written['discovered_topics_dissolved'];

            return TopicReclusterResult::ok($metrics);
        } catch (\Throwable $e) {
            return TopicReclusterResult::failed($e->getMessage(), $metrics);
        }
    }

    /**
     * Shared business mutation path for legacy recluster and semantic Apply.
     * Does not analyze. Does not call semantic HTTP.
     *
     * @param  list<array{group_key?: string, name: string, topic_id: int|null, is_locked: bool, keyword_group_id?: int|null, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}>  $clusters
     * @param  array{
     *     locked_topic_ids: array<int, true>,
     *     preserved_topic_ids: array<int, true>,
     *     locked_keyword_ids: array<int, true>,
     *     locked_memberships_by_topic: array<int, list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>>,
     *     topics: list<array{topic_id: int, name: string, is_locked: bool, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}>
     * }|null  $locked
     * @param  list<int>|null  $manualTopicIds
     * @param  list<array{topic_id: int, name: string, member_keyword_ids: list<int>, member_count: int, is_locked: bool}>|null  $discoveredInventory
     * @return array{
     *     topics_after: int,
     *     memberships_written: int,
     *     dna_rows: int,
     *     topics_dissolved: int,
     *     topics_reused: int,
     *     topics_created: int,
     *     discovered_topics_dissolved: int,
     *     topic_ids_by_group_key: array<string, int>
     * }
     */
    public function persistResolvedClusters(
        int $siteId,
        array $clusters,
        bool $wrapTransaction = true,
        ?array $locked = null,
        ?array $manualTopicIds = null,
        ?array $discoveredInventory = null,
    ): array {
        $locked ??= $this->loadLockedState($siteId);
        $manualTopicIds ??= SeoTopic::query()
            ->where('site_id', $siteId)
            ->where('source', TopicSource::MANUAL)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->values()
            ->all();
        $discoveredInventory ??= $this->loadDiscoveredIdentitySnapshot($siteId);

        $priorDiscoveredIds = [];
        foreach ($discoveredInventory as $row) {
            $priorDiscoveredIds[(int) $row['topic_id']] = true;
        }

        $write = function () use ($siteId, $clusters, $locked, $manualTopicIds, $priorDiscoveredIds): array {
            return $this->persistClusters($siteId, $clusters, $locked, $manualTopicIds, $priorDiscoveredIds);
        };

        $written = $wrapTransaction
            ? DB::connection('omi_seo_ai')->transaction($write)
            : $write();

        $workspaceMetrics = app(KeywordWorkspaceMetricCache::class);
        $workspaceMetrics->invalidateNamespace($siteId, KeywordWorkspaceMetricCache::TOPICS);
        $workspaceMetrics->invalidateMetric(
            $siteId,
            KeywordWorkspaceMetricCache::DICTIONARY,
            'no_topic',
        );

        return $written;
    }

    /**
     * @param  array<int, true>  $qualityExcluded
     * @param  array<int, array{topic_id: int, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>  $desiredByKeyword
     * @param  array<int, true>  $keepTopicIds
     * @param  array<int, true>  $dnaTopicIds
     */
    private function pinQualityExcludedMemberships(
        int $siteId,
        array $qualityExcluded,
        array &$desiredByKeyword,
        array &$keepTopicIds,
        array &$dnaTopicIds,
    ): void {
        if ($qualityExcluded === []) {
            return;
        }

        $rows = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->whereIn('keyword_id', array_keys($qualityExcluded))
            ->get(['keyword_id', 'topic_id', 'source', 'is_seed', 'confidence', 'is_locked']);
        foreach ($rows as $row) {
            $keywordId = (int) $row->keyword_id;
            $topicId = (int) $row->topic_id;
            if ($keywordId <= 0 || $topicId <= 0) {
                continue;
            }
            $desiredByKeyword[$keywordId] = [
                'topic_id' => $topicId,
                'source' => (string) $row->source,
                'is_seed' => (bool) $row->is_seed,
                'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                'is_locked' => (bool) $row->is_locked,
            ];
            $keepTopicIds[$topicId] = true;
            $dnaTopicIds[$topicId] = true;
        }
    }

    /**
     * Snapshot seed membership anchors: keyword_id → topic_id (site-scoped).
     *
     * @return array<int, int>
     */
    private function loadSeedIdentityMap(int $siteId): array
    {
        /** @var array<int, int> $map */
        $map = [];
        $rows = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->where('is_seed', true)
            ->get(['keyword_id', 'topic_id']);

        foreach ($rows as $row) {
            $keywordId = (int) $row->keyword_id;
            $topicId = (int) $row->topic_id;
            if ($keywordId > 0 && $topicId > 0) {
                $map[$keywordId] = $topicId;
            }
        }

        return $map;
    }

    /**
     * Snapshot prior discovered Topics (auto + zero is_seed) before persist deletes memberships.
     *
     * Locked discovered Topics are excluded — they behave as protected inventory.
     *
     * @return list<array{
     *     topic_id: int,
     *     name: string,
     *     member_keyword_ids: list<int>,
     *     member_count: int,
     *     is_locked: bool
     * }>
     */
    private function loadDiscoveredIdentitySnapshot(int $siteId): array
    {
        $autoTopics = SeoTopic::query()
            ->where('site_id', $siteId)
            ->where('source', TopicSource::AUTO)
            ->where('is_locked', false)
            ->get(['id', 'name', 'is_locked']);

        if ($autoTopics->isEmpty()) {
            return [];
        }

        $topicIds = $autoTopics->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $seedCounts = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->whereIn('topic_id', $topicIds)
            ->where('is_seed', true)
            ->selectRaw('topic_id, COUNT(*) as seed_cnt')
            ->groupBy('topic_id')
            ->pluck('seed_cnt', 'topic_id');

        $memberRows = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->whereIn('topic_id', $topicIds)
            ->get(['topic_id', 'keyword_id']);

        /** @var array<int, list<int>> $membersByTopic */
        $membersByTopic = [];
        foreach ($memberRows as $row) {
            $membersByTopic[(int) $row->topic_id][] = (int) $row->keyword_id;
        }

        /** @var list<array{topic_id: int, name: string, member_keyword_ids: list<int>, member_count: int, is_locked: bool}> $snapshot */
        $snapshot = [];
        foreach ($autoTopics as $topic) {
            $topicId = (int) $topic->id;
            if ((int) ($seedCounts[$topicId] ?? 0) > 0) {
                continue;
            }
            $memberIds = array_values(array_unique($membersByTopic[$topicId] ?? []));
            $snapshot[] = [
                'topic_id' => $topicId,
                'name' => (string) $topic->name,
                'member_keyword_ids' => $memberIds,
                'member_count' => count($memberIds),
                'is_locked' => false,
            ];
        }

        return $snapshot;
    }

    /**
     * Manual Topics as frozen inventory: exact current members, no auto-attach.
     *
     * @param  array<int, true>  $lockedTopicIds
     * @return list<array{
     *     topic_id: int,
     *     name: string,
     *     is_locked: bool,
     *     accept_attach: bool,
     *     members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>
     * }>
     */
    private function loadManualInventoryTopics(int $siteId, array $lockedTopicIds): array
    {
        $manuals = SeoTopic::query()
            ->where('site_id', $siteId)
            ->where('source', TopicSource::MANUAL)
            ->get(['id', 'name', 'is_locked']);

        if ($manuals->isEmpty()) {
            return [];
        }

        /** @var array<int, true> $manualIds */
        $manualIds = [];
        foreach ($manuals as $topic) {
            $topicId = (int) $topic->id;
            if ($topicId > 0 && ! isset($lockedTopicIds[$topicId])) {
                $manualIds[$topicId] = true;
            }
        }
        if ($manualIds === []) {
            return [];
        }

        $memberRows = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->whereIn('topic_id', array_keys($manualIds))
            ->get(['topic_id', 'keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);

        /** @var array<int, list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>> $membersByTopic */
        $membersByTopic = [];
        foreach ($memberRows as $row) {
            $topicId = (int) $row->topic_id;
            $membersByTopic[$topicId][] = [
                'keyword_id' => (int) $row->keyword_id,
                'phrase' => '',
                'source' => (string) $row->source,
                'is_seed' => (bool) $row->is_seed,
                'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                'is_locked' => (bool) $row->is_locked,
            ];
        }

        /** @var list<array{topic_id: int, name: string, is_locked: bool, accept_attach: bool, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}> $inventory */
        $inventory = [];
        foreach ($manuals as $topic) {
            $topicId = (int) $topic->id;
            if (! isset($manualIds[$topicId])) {
                continue;
            }
            $inventory[] = [
                'topic_id' => $topicId,
                'name' => (string) $topic->name,
                'is_locked' => (bool) $topic->is_locked,
                'accept_attach' => false,
                'members' => $membersByTopic[$topicId] ?? [],
            ];
        }

        return $inventory;
    }

    /**
     * @return array{
     *     locked_topic_ids: array<int, true>,
     *     preserved_topic_ids: array<int, true>,
     *     locked_keyword_ids: array<int, true>,
     *     locked_memberships_by_topic: array<int, list<array{
     *         keyword_id: int,
     *         source: string,
     *         is_seed: bool,
     *         confidence: float|null,
     *         is_locked: bool,
     *         phrase: string
     *     }>>,
     *     topics: list<array{
     *         topic_id: int,
     *         name: string,
     *         is_locked: bool,
     *         members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>
     *     }>
     * }
     */
    private function loadLockedState(int $siteId): array
    {
        /** @var array<int, true> $lockedTopicIds */
        $lockedTopicIds = [];
        /** @var array<int, true> $preservedTopicIds */
        $preservedTopicIds = [];
        /** @var array<int, true> $lockedKeywordIds */
        $lockedKeywordIds = [];
        /** @var array<int, list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>> $lockedMembershipsByTopic */
        $lockedMembershipsByTopic = [];
        /** @var list<array{topic_id: int, name: string, is_locked: bool, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}> $topicsForEngine */
        $topicsForEngine = [];

        $lockedTopics = SeoTopic::query()
            ->where('site_id', $siteId)
            ->where('is_locked', true)
            ->get(['id', 'name']);

        foreach ($lockedTopics as $topic) {
            $topicId = (int) $topic->id;
            $lockedTopicIds[$topicId] = true;
            $preservedTopicIds[$topicId] = true;

            $members = [];
            $rows = SeoTopicKeyword::query()
                ->where('site_id', $siteId)
                ->where('topic_id', $topicId)
                ->get(['keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);

            foreach ($rows as $row) {
                $keywordId = (int) $row->keyword_id;
                $lockedKeywordIds[$keywordId] = true;
                $member = [
                    'keyword_id' => $keywordId,
                    'phrase' => '',
                    'source' => (string) $row->source,
                    'is_seed' => (bool) $row->is_seed,
                    'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                    'is_locked' => (bool) $row->is_locked,
                ];
                $members[] = $member;
            }

            $topicsForEngine[] = [
                'topic_id' => $topicId,
                'name' => (string) $topic->name,
                'is_locked' => true,
                'members' => $members,
            ];
        }

        $membershipLocks = SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->where('is_locked', true)
            ->get(['topic_id', 'keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);

        foreach ($membershipLocks as $row) {
            $topicId = (int) $row->topic_id;
            $keywordId = (int) $row->keyword_id;
            $lockedKeywordIds[$keywordId] = true;
            $preservedTopicIds[$topicId] = true;

            if (isset($lockedTopicIds[$topicId])) {
                // Already fully covered by topic lock.
                continue;
            }

            $lockedMembershipsByTopic[$topicId][] = [
                'keyword_id' => $keywordId,
                'phrase' => '',
                'source' => (string) $row->source,
                'is_seed' => (bool) $row->is_seed,
                'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                'is_locked' => true,
            ];
        }

        // MCP-quarantined Topics must not be dissolved by Recluster (flag is on the row).
        if (TopicMcpExclusionService::columnReady()) {
            $mcpExcluded = SeoTopic::query()
                ->where('site_id', $siteId)
                ->where('mcp_excluded', true)
                ->pluck('id');
            foreach ($mcpExcluded as $id) {
                $preservedTopicIds[(int) $id] = true;
            }
        }

        return [
            'locked_topic_ids' => $lockedTopicIds,
            'preserved_topic_ids' => $preservedTopicIds,
            'locked_keyword_ids' => $lockedKeywordIds,
            'locked_memberships_by_topic' => $lockedMembershipsByTopic,
            'topics' => $topicsForEngine,
        ];
    }

    /**
     * Persist proposals without deleting first. Stale unlocked Topics dissolve last.
     *
     * @param  list<array{group_key?: string, name: string, topic_id: int|null, is_locked: bool, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}>  $clusters
     * @param  array{
     *     locked_topic_ids: array<int, true>,
     *     preserved_topic_ids: array<int, true>,
     *     locked_keyword_ids: array<int, true>,
     *     locked_memberships_by_topic: array<int, list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>>,
     *     topics: list<array{topic_id: int, name: string, is_locked: bool, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}>
     * }  $locked
     * @param  list<int>  $manualTopicIds
     * @param  array<int, true>  $priorDiscoveredIds
     * @return array{
     *     topics_after: int,
     *     memberships_written: int,
     *     dna_rows: int,
     *     topics_dissolved: int,
     *     topics_reused: int,
     *     topics_created: int,
     *     discovered_topics_dissolved: int,
     *     topic_ids_by_group_key: array<string, int>
     * }
     */
    private function persistClusters(
        int $siteId,
        array $clusters,
        array $locked,
        array $manualTopicIds = [],
        array $priorDiscoveredIds = [],
    ): array {

        /** @var array<int, true> $keepTopicIds */
        $keepTopicIds = $locked['preserved_topic_ids'];
        /** @var array<int, true> $manualIdSet */
        $manualIdSet = [];
        foreach ($manualTopicIds as $manualTopicId) {
            $manualId = (int) $manualTopicId;
            $keepTopicIds[$manualId] = true;
            $manualIdSet[$manualId] = true;
        }
        /** @var array<int, true> $claimedTopicIds */
        $claimedTopicIds = [];
        /** @var array<int, array{topic_id: int, source: string, is_seed: bool, confidence: float|null, is_locked: bool}> $desiredByKeyword */
        $desiredByKeyword = [];
        /** @var array<int, true> $dnaTopicIds */
        $dnaTopicIds = [];
        /** @var array<string, int> $topicIdsByGroupKey */
        $topicIdsByGroupKey = [];

        $membershipsWritten = 0;
        $topicsReused = 0;
        $topicsCreated = 0;
        $qualityExcluded = app(KeywordQualityTopicFilter::class)->excludedIdSet($siteId);

        // Membership-lock-only parents: lock rows stay on their topic (not whole-topic lock).
        foreach ($locked['locked_memberships_by_topic'] as $topicId => $members) {
            $topicId = (int) $topicId;
            $keepTopicIds[$topicId] = true;
            foreach ($members as $member) {
                $keywordId = (int) $member['keyword_id'];
                $desiredByKeyword[$keywordId] = [
                    'topic_id' => $topicId,
                    'source' => (string) $member['source'],
                    'is_seed' => (bool) $member['is_seed'],
                    'confidence' => $member['confidence'],
                    'is_locked' => true,
                ];
            }
        }

        foreach ($clusters as $cluster) {
            $resolved = $this->resolveTopicRow($siteId, $cluster, $keepTopicIds, $claimedTopicIds);
            $topic = $resolved['topic'];
            $topicId = (int) $topic->id;
            $keepTopicIds[$topicId] = true;
            $claimedTopicIds[$topicId] = true;
            $dnaTopicIds[$topicId] = true;

            $groupKey = trim((string) ($cluster['group_key'] ?? ''));
            if ($groupKey !== '') {
                $topicIdsByGroupKey[$groupKey] = $topicId;
            }

            if ($resolved['created']) {
                $topicsCreated++;
            } else {
                $topicsReused++;
            }

            $isFullyTopicLocked = isset($locked['locked_topic_ids'][$topicId]);
            $isManualFrozen = isset($manualIdSet[$topicId]);

            if ($isFullyTopicLocked) {
                // Topic lock: preserve every current membership; allow net-new unlocked matches.
                $existing = SeoTopicKeyword::query()
                    ->where('site_id', $siteId)
                    ->where('topic_id', $topicId)
                    ->get(['keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);
                foreach ($existing as $row) {
                    $keywordId = (int) $row->keyword_id;
                    $desiredByKeyword[$keywordId] = [
                        'topic_id' => $topicId,
                        'source' => (string) $row->source,
                        'is_seed' => (bool) $row->is_seed,
                        'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                        'is_locked' => (bool) $row->is_locked,
                    ];
                }
            }

            if ($isManualFrozen) {
                // Manual freeze: exact current membership set only — ignore engine net-new.
                $existing = SeoTopicKeyword::query()
                    ->where('site_id', $siteId)
                    ->where('topic_id', $topicId)
                    ->get(['keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);
                foreach ($existing as $row) {
                    $keywordId = (int) $row->keyword_id;
                    $desiredByKeyword[$keywordId] = [
                        'topic_id' => $topicId,
                        'source' => (string) $row->source,
                        'is_seed' => (bool) $row->is_seed,
                        'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                        'is_locked' => (bool) $row->is_locked,
                    ];
                }

                continue;
            }

            foreach ($cluster['members'] as $member) {
                $keywordId = (int) $member['keyword_id'];
                if ($keywordId <= 0 || isset($qualityExcluded[$keywordId])) {
                    continue;
                }

                // Never steal a locked membership belonging to another topic.
                if (isset($locked['locked_keyword_ids'][$keywordId])) {
                    $ownerTopicId = $desiredByKeyword[$keywordId]['topic_id'] ?? null;
                    if ($ownerTopicId === null) {
                        $owner = SeoTopicKeyword::query()
                            ->where('site_id', $siteId)
                            ->where('keyword_id', $keywordId)
                            ->where('is_locked', true)
                            ->first();
                        $ownerTopicId = $owner instanceof SeoTopicKeyword ? (int) $owner->topic_id : null;
                    }
                    if ($ownerTopicId !== null && $ownerTopicId !== $topicId) {
                        continue;
                    }
                }

                if ($isFullyTopicLocked && isset($desiredByKeyword[$keywordId])) {
                    continue;
                }

                $desiredByKeyword[$keywordId] = [
                    'topic_id' => $topicId,
                    'source' => (string) $member['source'],
                    'is_seed' => (bool) $member['is_seed'],
                    'confidence' => $member['confidence'],
                    'is_locked' => (bool) $member['is_locked'],
                ];
            }
        }

        // Manual Topics with 0 members (or omitted from clusters): still freeze + keep.
        foreach (array_keys($manualIdSet) as $manualTopicId) {
            $manualTopicId = (int) $manualTopicId;
            $keepTopicIds[$manualTopicId] = true;
            $dnaTopicIds[$manualTopicId] = true;
            $existing = SeoTopicKeyword::query()
                ->where('site_id', $siteId)
                ->where('topic_id', $manualTopicId)
                ->get(['keyword_id', 'source', 'is_seed', 'confidence', 'is_locked']);
            foreach ($existing as $row) {
                $keywordId = (int) $row->keyword_id;
                $desiredByKeyword[$keywordId] = [
                    'topic_id' => $manualTopicId,
                    'source' => (string) $row->source,
                    'is_seed' => (bool) $row->is_seed,
                    'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                    'is_locked' => (bool) $row->is_locked,
                ];
            }
        }

        // Ensure membership-lock parent Topics still exist even if no proposal reused them.
        foreach (array_keys($locked['locked_memberships_by_topic']) as $topicId) {
            $topicId = (int) $topicId;
            $exists = SeoTopic::query()
                ->where('site_id', $siteId)
                ->where('id', $topicId)
                ->exists();
            if (! $exists) {
                // Should not happen: we never deleted yet. Defensive no-op.
                continue;
            }
            $keepTopicIds[$topicId] = true;
            $dnaTopicIds[$topicId] = true;
        }

        foreach ($desiredByKeyword as $keywordId => $payload) {
            SeoTopicKeyword::query()->updateOrCreate(
                [
                    'site_id' => $siteId,
                    'keyword_id' => $keywordId,
                ],
                [
                    'topic_id' => $payload['topic_id'],
                    'source' => $payload['source'],
                    'is_seed' => $payload['is_seed'],
                    'is_locked' => $payload['is_locked'],
                    'confidence' => $payload['confidence'],
                ],
            );
            $membershipsWritten++;
        }

        $this->pinQualityExcludedMemberships($siteId, $qualityExcluded, $desiredByKeyword, $keepTopicIds, $dnaTopicIds);

        // Drop unlocked memberships that are not part of the desired set (unmatched SEO → no row).
        SeoTopicKeyword::query()
            ->where('site_id', $siteId)
            ->where('is_locked', false)
            ->when(
                $desiredByKeyword !== [],
                static fn ($q) => $q->whereNotIn('keyword_id', array_keys($desiredByKeyword)),
                static fn ($q) => $q,
            )
            ->delete();

        // Rebuild DNA for every touched / preserved Topic (site-scoped).
        $dnaRows = 0;
        foreach (array_keys($dnaTopicIds) as $topicId) {
            $topic = SeoTopic::query()
                ->where('site_id', $siteId)
                ->where('id', $topicId)
                ->first();
            if (! $topic instanceof SeoTopic) {
                continue;
            }
            $memberKeywordIds = SeoTopicKeyword::query()
                ->where('site_id', $siteId)
                ->where('topic_id', $topicId)
                ->pluck('keyword_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $dnaRows += $this->dna->rebuildForTopic($siteId, $topicId, (string) $topic->name, $memberKeywordIds);
        }

        // Dissolve stale unlocked Topics last — keepTopicIds already known.
        $staleIds = SeoTopic::query()
            ->where('site_id', $siteId)
            ->where('is_locked', false)
            ->when(
                $keepTopicIds !== [],
                static fn ($q) => $q->whereNotIn('id', array_keys($keepTopicIds)),
                static fn ($q) => $q,
            )
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        // QĐ-6: a Topic carrying Canonical Tags survives a recluster (its remaining memberships stay with it).
        $tagged = \Omnichannel\Addons\SearchIntelligence\Support\Topic\TopicTagProtectionGate::protectedIds($siteId, $staleIds);
        if ($tagged !== []) {
            $staleIds = array_values(array_filter($staleIds, static fn (int $id): bool => ! isset($tagged[$id])));
        }

        if ($staleIds !== []) {
            SeoTopicKeywordDna::query()
                ->where('site_id', $siteId)
                ->whereIn('topic_id', $staleIds)
                ->delete();
            // Only unlocked memberships should remain; never orphan locked rows.
            SeoTopicKeyword::query()
                ->where('site_id', $siteId)
                ->whereIn('topic_id', $staleIds)
                ->where('is_locked', false)
                ->delete();

            $orphanLocked = SeoTopicKeyword::query()
                ->where('site_id', $siteId)
                ->whereIn('topic_id', $staleIds)
                ->where('is_locked', true)
                ->exists();
            if ($orphanLocked) {
                throw new \RuntimeException('recluster_refused_orphan_locked_membership');
            }

            app(TopicUserTagService::class)->deleteForTopics($staleIds);

            SeoTopic::query()
                ->where('site_id', $siteId)
                ->whereIn('id', $staleIds)
                ->delete();
        }

        $discoveredDissolved = 0;
        foreach ($staleIds as $staleId) {
            if (isset($priorDiscoveredIds[(int) $staleId])) {
                $discoveredDissolved++;
            }
        }

        return [
            'topics_after' => SeoTopic::query()->where('site_id', $siteId)->count(),
            'memberships_written' => $membershipsWritten,
            'dna_rows' => $dnaRows,
            'topics_dissolved' => count($staleIds),
            'topics_reused' => $topicsReused,
            'topics_created' => $topicsCreated,
            'discovered_topics_dissolved' => $discoveredDissolved,
            'topic_ids_by_group_key' => $topicIdsByGroupKey,
        ];
    }

    /**
     * @param  array{group_key?: string, name: string, topic_id: int|null, is_locked: bool, keyword_group_id?: int|null, members: list<array{keyword_id: int, phrase: string, source: string, is_seed: bool, confidence: float|null, is_locked: bool}>}  $cluster
     * @param  array<int, true>  $keepTopicIds
     * @param  array<int, true>  $claimedTopicIds
     * @return array{topic: SeoTopic, created: bool}
     */
    private function resolveTopicRow(
        int $siteId,
        array $cluster,
        array &$keepTopicIds,
        array $claimedTopicIds,
    ): array {
        $topicId = $cluster['topic_id'];
        $topic = null;
        $keywordGroupId = isset($cluster['keyword_group_id'])
            ? (int) $cluster['keyword_group_id']
            : null;
        if ($keywordGroupId !== null && $keywordGroupId <= 0) {
            $keywordGroupId = null;
        }

        if ($topicId !== null && ! isset($claimedTopicIds[$topicId])) {
            $topic = SeoTopic::query()
                ->where('site_id', $siteId)
                ->where('id', $topicId)
                ->first();
        }

        if ($topic instanceof SeoTopic) {
            // Reuse identity: keep id + created_at; do NOT overwrite user-facing name.
            $keepTopicIds[(int) $topic->id] = true;
            if ($keywordGroupId !== null
                && (int) ($topic->keyword_group_id ?? 0) !== $keywordGroupId
                && Schema::connection('omi_seo_ai')->hasColumn('seo_topics', 'keyword_group_id')
            ) {
                $topic->keyword_group_id = $keywordGroupId;
                $topic->save();
            }

            return ['topic' => $topic, 'created' => false];
        }

        $payload = [
            'site_id' => $siteId,
            'name' => $cluster['name'],
            'source' => TopicSource::AUTO,
            'status' => TopicStatus::ACTIVE,
            'is_locked' => (bool) $cluster['is_locked'],
        ];
        if ($keywordGroupId !== null
            && Schema::connection('omi_seo_ai')->hasColumn('seo_topics', 'keyword_group_id')
        ) {
            $payload['keyword_group_id'] = $keywordGroupId;
        }

        $topic = SeoTopic::query()->create($payload);
        $keepTopicIds[(int) $topic->id] = true;

        return ['topic' => $topic, 'created' => true];
    }
}
