<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\IdeaUseGate;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\AuditNotes\AuditNoteDnaNormalizer;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\AuditNotes\AuditNoteTargetAllocator;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaManager\IdeaManagerDistributionService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaManager\IdeaWorkspacePersistenceService;

/**
 * Connect Idea warehouse to Planning. Source Ideas stay reusable.
 * Does not call distributeWithAi / Shared Draft / confirmDistribution COPY.
 */
final class PlanningIdeaBridge
{
    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function warehouse(array $siteIds, ?int $filterSiteId = null): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_content_project_idea_workspaces')) {
            return ['available' => false, 'items' => [], 'reason' => 'idea_workspace_missing'];
        }
        $ids = $filterSiteId !== null ? array_values(array_intersect($siteIds, [$filterSiteId])) : $siteIds;
        $items = [];
        foreach ($ids as $siteId) {
            $row = DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('site_id', $siteId)->first();
            if ($row === null) {
                continue;
            }
            $notes = json_decode((string) ($row->note_items ?? '[]'), true) ?: [];
            foreach ($notes as $note) {
                if (! is_array($note)) {
                    continue;
                }
                $items[] = [
                    'site_id' => $siteId,
                    'cluster_ref' => $note['cluster_ref'] ?? null,
                    'seed_text' => $note['seed_text'] ?? $note['cluster_name_snapshot'] ?? null,
                    'source_type' => $note['source_type'] ?? null,
                    'dna' => $note['dna'] ?? [],
                    'idea_group_id' => $note['idea_group_id'] ?? null,
                    'reusable' => true,
                ];
            }
        }

        return ['available' => true, 'items' => $items, 'count' => count($items)];
    }

    /**
     * Manual/bulk add into warehouse JSON without deleting localStorage or source ideas.
     *
     * @param  list<array<string, mixed>>  $ideas
     * @return array<string, mixed>
     */
    public function addManual(int $siteId, array $ideas, int $actorId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_content_project_idea_workspaces')) {
            throw new \InvalidArgumentException('Kho Idea chưa có trên backend này.');
        }

        return DB::connection('omi_seo_ai')->transaction(fn (): array => $this->storeManual($siteId, $ideas, $actorId));
    }

    /**
     * An idea already in the store of the website is not added again (same rule as the Web: the name, whatever its case
     * or spacing). Nothing is written when nothing is new.
     *
     * @param  list<array<string, mixed>>  $ideas
     * @return array{added: int, duplicate: int, total: int, site_id: int}
     */
    private function storeManual(int $siteId, array $ideas, int $actorId): array
    {
        $row = DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('site_id', $siteId)->lockForUpdate()->first();
        $notes = $row ? (json_decode((string) ($row->note_items ?? '[]'), true) ?: []) : [];
        $known = [];
        foreach ($notes as $note) {
            $known[AuditNoteDnaNormalizer::normalizeKey((string) (($note['cluster_name_snapshot'] ?? '') ?: ($note['seed_text'] ?? '')))] = true;
        }
        $added = $duplicate = 0;
        foreach ($ideas as $idea) {
            $seed = trim((string) ($idea['seed_text'] ?? $idea['phrase'] ?? ''));
            if ($seed === '') {
                continue;
            }
            $key = AuditNoteDnaNormalizer::normalizeKey($seed);
            if (isset($known[$key])) {
                $duplicate++;

                continue;
            }
            $known[$key] = true;
            $notes[] = [
                'source_type' => 'manual_seed',
                'cluster_ref' => 'manual:'.substr(sha1($siteId.'|'.$seed.'|'.microtime(true)), 0, 16),
                'cluster_name_snapshot' => $seed,
                'seed_text' => $seed,
                'dna' => array_values((array) ($idea['dna'] ?? [])),
                'target_dna_count' => (int) ($idea['target_dna_count'] ?? 1),
                'target_mode' => 'manual',
            ];
            $added++;
        }
        $result = ['added' => $added, 'duplicate' => $duplicate, 'total' => count($notes), 'site_id' => $siteId];
        if ($added === 0) {
            return $result;
        }
        $payload = [
            'note_items' => json_encode($notes),
            // Required column: the Web compares it to tell a changed store from an unchanged one.
            'content_hash' => IdeaWorkspacePersistenceService::contentHash($notes),
            'updated_by' => $actorId,
            'updated_at' => now(),
            'revision' => $row ? ((int) $row->revision + 1) : 1,
        ];
        if ($row) {
            DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->where('id', $row->id)->update($payload);
        } else {
            DB::connection('omi_seo_ai')->table('seo_content_project_idea_workspaces')->insert($payload + [
                'site_id' => $siteId,
                'created_at' => now(),
            ]);
        }

        return $result;
    }

    /**
     * Build plan-item proposals from selected ideas. Does not write Shared Draft.
     *
     * @param  list<array<string, mixed>>  $selected
     * @return list<array<string, mixed>>
     */
    public function proposalsFromIdeas(array $selected, int $targetSiteId): array
    {
        $out = [];
        $seen = [];
        foreach ($selected as $idea) {
            $phrase = trim((string) ($idea['seed_text'] ?? $idea['phrase'] ?? $idea['cluster_name_snapshot'] ?? ''));
            $keywordId = (int) ($idea['keyword_id'] ?? $idea['object_id'] ?? 0);
            if ($phrase === '' && $keywordId <= 0) {
                continue;
            }
            $norm = mb_strtolower($phrase);
            $dup = isset($seen[$norm]);
            $seen[$norm] = true;
            $out[] = [
                'site_id' => $targetSiteId,
                'kind' => 'new',
                'object_type' => 'keyword',
                'object_id' => $keywordId > 0 ? $keywordId : abs(crc32($targetSiteId.'|'.$phrase)),
                'original' => $idea + ['source' => 'idea_warehouse'],
                'proposal' => [
                    'primary_keyword' => $phrase,
                    'title' => $idea['title'] ?? $phrase,
                    'description' => $idea['brief'] ?? '',
                    'writing_direction' => $idea['direction'] ?? '',
                ],
                'evidence' => ['idea_cluster_ref' => $idea['cluster_ref'] ?? null, 'semantic_duplicate' => $dup],
            ];
        }

        return $out;
    }

    /**
     * Keyword intake into the reusable warehouse. Does not create Shared Draft.
     *
     * @param  list<array<string, mixed>>  $keywords
     * @return array<string, mixed>
     */
    public function keywordIntake(int $siteId, array $keywords, int $actorId): array
    {
        $ideas = [];
        foreach ($keywords as $row) {
            $phrase = trim((string) ($row['phrase'] ?? $row['seed_text'] ?? ''));
            if ($phrase === '') {
                continue;
            }
            $ideas[] = [
                'seed_text' => $phrase,
                'phrase' => $phrase,
                'keyword_id' => (int) ($row['keyword_id'] ?? $row['object_id'] ?? 0),
                'dna' => array_values((array) ($row['dna'] ?? [$phrase])),
                'target_dna_count' => max(1, (int) ($row['target_dna_count'] ?? 1)),
            ];
        }

        return $this->addManual($siteId, $ideas, $actorId) + ['source' => 'keyword_intake'];
    }

    /**
     * Split from distributeWithAi: normalize + DNA allocation, then Plan Item proposals.
     * Never writes Shared Draft or Private Draft. Legacy distributeWithAi stays unchanged.
     *
     * @param  list<array<string, mixed>>  $selected
     * @return array<string, mixed>
     */
    public function generatePlanProposals(int $ownerId, int $siteId, array $selected, ?int $planId, int $actorId): array
    {
        $normalized = [];
        foreach ($selected as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $seed = trim((string) ($raw['seed_text'] ?? $raw['phrase'] ?? $raw['cluster_name_snapshot'] ?? ''));
            if ($seed !== '' && trim((string) ($raw['cluster_ref'] ?? '')) === '' && class_exists(AuditNoteDnaNormalizer::class)) {
                $raw['cluster_ref'] = AuditNoteDnaNormalizer::manualSeedRef();
                $raw['source_type'] = $raw['source_type'] ?? 'manual_seed';
                $raw['seed_text'] = $seed;
            }
            if (class_exists(AuditNoteDnaNormalizer::class)) {
                $item = AuditNoteDnaNormalizer::normalizeNoteItem($raw);
                if (is_array($item)) {
                    $normalized[] = $item + $raw;
                    continue;
                }
            }
            if ($seed === '') {
                continue;
            }
            $normalized[] = $raw + ['seed_text' => $seed, 'dna' => $raw['dna'] ?? [$seed], 'target_dna_count' => 1];
        }
        if ($normalized === []) {
            throw new \InvalidArgumentException('Chưa chọn Idea hợp lệ.');
        }

        $warnings = [];
        $seen = [];
        foreach ($normalized as $item) {
            $key = mb_strtolower(trim((string) ($item['seed_text'] ?? $item['cluster_name_snapshot'] ?? '')));
            if ($key !== '' && isset($seen[$key])) {
                $warnings[] = ['code' => 'semantic_duplicate', 'phrase' => $key];
            }
            $seen[$key] = true;
        }

        if (class_exists(AuditNoteTargetAllocator::class)) {
            try {
                $requested = max(1, array_sum(array_map(static fn (array $i): int => max(1, (int) ($i['target_dna_count'] ?? 1)), $normalized)));
                $allocation = AuditNoteTargetAllocator::apply($normalized, $requested);
                if (($allocation['code'] ?? '') === AuditNoteTargetAllocator::CODE_TOO_MANY_TOPICS) {
                    $warnings[] = ['code' => 'too_many_topics'];
                } elseif (isset($allocation['items']) && is_array($allocation['items']) && $allocation['items'] !== []) {
                    $normalized = $allocation['items'];
                } elseif (isset($allocation['items']) && $allocation['items'] === []) {
                    Log::warning('planning.idea.allocation_empty', ['site_id' => $siteId, 'selected' => count($normalized)]);
                    $warnings[] = ['code' => 'allocation_empty'];
                }
            } catch (\Throwable $e) {
                Log::warning('planning.idea.allocation_failed', ['error' => $e->getMessage()]);
                $warnings[] = ['code' => 'allocation_unavailable', 'message' => $e->getMessage()];
            }
        }

        $proposals = $this->proposalsFromIdeas($normalized, $siteId);
        $runRef = 'ir_'.Str::lower(Str::ulid()->toBase32());
        if (Schema::connection('omi_seo_ai')->hasTable('seo_planning_idea_runs')) {
            app(IdeaUseGate::class)->use(array_column($normalized, 'cluster_ref'), static fn (): bool => DB::connection('omi_seo_ai')->table('seo_planning_idea_runs')->insert([
                'run_ref' => $runRef,
                'owner_user_id' => $ownerId,
                'site_id' => $siteId,
                'plan_id' => $planId,
                'status' => 'proposed',
                'source_ideas' => json_encode($normalized),
                'proposals' => json_encode($proposals),
                'warnings' => json_encode($warnings),
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

        return [
            'run_ref' => $runRef,
            'proposals' => $proposals,
            'warnings' => $warnings,
            'creates_shared_draft' => false,
            'creates_private_draft' => false,
            'legacy_distribute_kept' => class_exists(IdeaManagerDistributionService::class),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function generationHistory(int $ownerId, ?int $siteId = null): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_idea_runs')) {
            return [];
        }
        $q = DB::connection('omi_seo_ai')->table('seo_planning_idea_runs')->where('owner_user_id', $ownerId)->orderByDesc('id')->limit(50);
        if ($siteId) {
            $q->where('site_id', $siteId);
        }

        return $q->get()->map(static fn ($r): array => [
            'run_ref' => $r->run_ref,
            'site_id' => (int) $r->site_id,
            'plan_id' => $r->plan_id ? (int) $r->plan_id : null,
            'status' => $r->status,
            'warnings' => json_decode((string) $r->warnings, true) ?: [],
            'created_at' => $r->created_at,
        ])->all();
    }

    /**
     * Record consumption of a generated plan proposal without deleting the source Idea.
     *
     * @return array<string, mixed>
     */
    public function markConsumed(string $runRef, int $ownerId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_idea_runs')) {
            throw new \RuntimeException('Lịch sử Generate Ideas chưa có.');
        }
        $updated = DB::connection('omi_seo_ai')->table('seo_planning_idea_runs')
            ->where('run_ref', $runRef)
            ->where('owner_user_id', $ownerId)
            ->update(['status' => 'consumed', 'updated_at' => now()]);
        if ($updated < 1) {
            throw new \InvalidArgumentException('Không tìm thấy lần Generate Ideas.');
        }

        return ['run_ref' => $runRef, 'status' => 'consumed', 'source_ideas_kept' => true];
    }
}
