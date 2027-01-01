<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Jobs\MarketResearchDriveExportJob;

/**
 * Prepare Step 1.5 — Market Research lifecycle (Owner cluster scoped).
 *
 *   start/refresh (Owner, once) ─► inputs collected automatically ─► awaiting_agent
 *   claim (Desktop agent, lease) ─► researching ─► submit (validated) ─► review  (+ Drive archive, comparison)
 *   approve (Owner) ─► immutable snapshot vN (previous one superseded, kept) ─► consumed downstream
 *   request-changes ─► awaiting_agent · reject / cancel ─► terminal · reopen: rejected ─► review (Owner, in place)
 *
 * Nothing is approved implicitly: approval needs status review, full scope, current Industry Context revision and
 * one explicit Owner approval of the exact draft version shown (draft_hash) together with its unresolved-gap
 * summary. History (sessions, sources, findings, finding revisions, snapshots, decisions) is never deleted.
 *
 * Draft findings keep their id for the life of the draft. An accepted selective re-audit (apply-audit) or a
 * resubmission updates the finding in place (revision + 1) and appends the previous content to
 * seo_market_research_finding_revisions. Withdrawn findings leave the active report but stay in history.
 * Approved snapshots are immutable; changing approved research means opening a new draft (openRevision).
 * Objections of people and the agent's answers to them: MarketResearchOpinionLog.
 */
final class MarketResearchService
{
    use MarketResearchOpinionLog;

    public const C = 'omi_seo_ai';

    /** What people decided about a finding, as events of its revision log (nothing in the finding changes). */
    private const REVIEW_EVENTS = ['skip' => 'review_skipped', 'reopen' => 'review_reopened', 'keep' => 'review_kept'];

    private const REVIEW_STATUSES = [MarketResearchContract::STATUS_REVIEW, MarketResearchContract::STATUS_REJECTED];

    public function __construct(
        private readonly MarketResearchClusterResolver $clusters,
        private readonly MarketResearchInputCollector $collector,
        private readonly MarketResearchOutputValidator $validator,
        private readonly MarketResearchComparator $comparator,
    ) {}

    public static function ready(): bool
    {
        try {
            return Schema::connection(self::C)->hasTable('seo_market_research_sessions')
                && Schema::connection(self::C)->hasTable('seo_market_research_snapshots')
                && Schema::connection(self::C)->hasTable('seo_market_research_finding_revisions');
        } catch (\Throwable) {
            return false;
        }
    }

    // ---------------------------------------------------------------- start / refresh

    /**
     * Starts research for the cluster of $siteId (or $key). Idempotent: an open session is returned as is.
     *
     * @param  list<int>  $scope
     * @param  array{language?: ?string, market?: ?string, capabilities?: list<string>, notes?: ?string}  $options
     * @return array<string, mixed>
     */
    public function start(int $ownerId, int $actorId, array $scope, ?int $siteId, ?string $key, array $options = [], bool $refresh = false): array
    {
        $this->assertReady();
        $cluster = $this->clusters->cluster($ownerId, $scope, $siteId, $key);
        if ($cluster === null) {
            throw new MarketResearchException('market_research_cluster_required', 'Website chưa gắn Industry Context của Owner, hoặc nằm ngoài phạm vi kết nối. Hoàn tất Industry Context (Step 1) trước.', 423);
        }
        $ownerId = $cluster['owner_id'];
        if (! $cluster['step0_ready']) {
            throw new MarketResearchException('industry_context_required', 'Industry Context chưa được duyệt cho toàn bộ website trong cụm. Market Research dùng lại Industry Context đã duyệt.', 423, ['site_ids' => array_values(array_map(static fn (array $s): int => $s['site_id'], array_filter($cluster['sites'], static fn (array $s): bool => ! $s['step0_ready'])))]);
        }

        $open = $this->db()->table('seo_market_research_sessions')
            ->where('owner_user_id', $ownerId)->where('industry_context_key', $cluster['industry_context_key'])
            ->whereIn('status', MarketResearchContract::OPEN_STATUSES)->orderByDesc('id')->first();
        if ($open !== null) {
            return ['reused' => true] + $this->present($open, $scope);
        }

        $current = $this->currentSnapshotRow($ownerId, $cluster['industry_context_key']);
        $previous = $current !== null ? $this->compactContent($current, 'research') : null;
        $collected = $this->collector->collect($ownerId, $cluster, $previous, $options);
        $inputJson = $this->json($collected['input']);
        $ref = 'mr_'.strtolower((string) Str::ulid());

        try {
            $id = DB::connection(self::C)->transaction(function () use ($ownerId, $cluster, $refresh, $current, $options, $inputJson, $collected, $actorId, $ref): int {
            $id = (int) $this->db()->table('seo_market_research_sessions')->insertGetId([
                'ref' => $ref,
                'owner_user_id' => $ownerId,
                'industry_context_key' => $cluster['industry_context_key'],
                'open_lock' => self::openLock($ownerId, (string) $cluster['industry_context_key']),
                'cluster_name' => mb_substr($cluster['name'], 0, 255),
                'site_ids' => $this->json($cluster['site_ids']),
                'status' => MarketResearchContract::STATUS_AWAITING_AGENT,
                'trigger' => $refresh && $current !== null ? 'refresh' : 'start',
                'parent_snapshot_id' => $current?->id,
                'research_language' => isset($options['language']) ? mb_substr((string) $options['language'], 0, 16) : 'vi',
                'research_market' => isset($options['market']) ? mb_substr((string) $options['market'], 0, 64) : null,
                'input_snapshot' => $inputJson,
                'input_hash' => hash('sha256', $inputJson),
                'industry_core_revision_id' => $cluster['core_revision_id'],
                'capabilities' => $this->json($collected['capabilities']),
                'requested_by' => $actorId,
                'collected_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($collected['sources'] as $source) {
                $this->insertSource($id, $source);
            }

            return $id;
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // A concurrent start won the open_lock unique index: return that session instead of a duplicate.
            $open = $this->openSessionRow($ownerId, (string) $cluster['industry_context_key']);
            if ($open === null) {
                throw $e;
            }

            return ['reused' => true] + $this->present($open, $scope);
        }
        Log::info('market_research.session.started', ['ref' => $ref, 'owner' => $ownerId, 'key' => $cluster['industry_context_key'], 'refresh' => $refresh]);

        return ['reused' => false] + $this->present($this->sessionById($id), $scope);
    }

    // ---------------------------------------------------------------- agent

    /**
     * Sessions the Desktop agent should work on (awaiting agent, or researching with an expired lease).
     *
     * @param  list<int>  $scope
     * @return list<array<string, mixed>>
     */
    public function queue(int $ownerId, array $scope): array
    {
        $this->assertReady();
        $rows = $this->db()->table('seo_market_research_sessions')
            ->when($ownerId > 0, fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('status', [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING])
            ->orderBy('id')->limit(50)->get();
        $out = [];
        foreach ($rows as $row) {
            if (! $this->inScope($row, $scope)) {
                continue;
            }
            $leased = $row->status === MarketResearchContract::STATUS_RESEARCHING && $row->lease_expires_at !== null && now()->lessThan($row->lease_expires_at);
            $out[] = [
                'session_ref' => $row->ref,
                'status' => $row->status,
                'industry_context_key' => $row->industry_context_key,
                'cluster_name' => $row->cluster_name,
                'site_ids' => $this->decode($row->site_ids),
                'trigger' => $row->trigger,
                'claimable' => ! $leased,
                'lease_expires_at' => $row->lease_expires_at,
                'review_note' => $row->review_note,
            ];
        }

        return $out;
    }

    /**
     * Takes a lease so two agents do not research the same session.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function claim(string $ref, int $ownerId, array $scope, ?string $agentName = null, mixed $probe = null): array
    {
        $this->assertReady();
        $token = Str::random(40);

        return DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $token, $agentName, $probe): array {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            if (! in_array($row->status, [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING], true)) {
                throw new MarketResearchException('market_research_not_claimable', 'Phiên nghiên cứu không ở trạng thái chờ agent ('.$row->status.').', 409);
            }
            if ($row->status === MarketResearchContract::STATUS_RESEARCHING && $row->lease_expires_at !== null && now()->lessThan($row->lease_expires_at)) {
                throw new MarketResearchException('market_research_leased', 'Phiên đang được agent khác xử lý.', 409, ['lease_expires_at' => (string) $row->lease_expires_at]);
            }
            $expires = now()->addMinutes(MarketResearchFeature::leaseMinutes());
            $meta = $this->decode($row->agent_meta) ?: [];
            $meta['last_claim'] = ['agent' => $agentName !== null ? mb_substr($agentName, 0, 120) : null, 'at' => now()->toIso8601String()];
            // Agent capabilities count only when this claim's probe verified them; a previous claim's probe is dropped.
            $caps = $this->resetAgentCapabilities($this->decode($row->capabilities) ?: []);
            $applied = MarketResearchCapabilities::applyProbe($caps, $probe);
            $meta['last_claim']['probe_issues'] = $applied['issues'];
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_RESEARCHING,
                'lease_token' => hash('sha256', $token),
                'lease_expires_at' => $expires,
                'capabilities' => $this->json($applied['capabilities']),
                'agent_meta' => $this->json($meta),
                'updated_at' => now(),
            ]);

            return ['session_ref' => $ref, 'lease_token' => $token, 'lease_expires_at' => $expires->toIso8601String(), 'capabilities' => $applied['capabilities'], 'probe_issues' => $applied['issues'], 'input' => $this->agentInputFor($this->sessionById((int) $row->id))];
        });
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function agentInput(string $ref, int $ownerId, array $scope): array
    {
        $this->assertReady();

        return $this->agentInputFor($this->session($ref, $ownerId, $scope));
    }

    /**
     * Validates and stores the agent result. Invalid output changes nothing but the validation record.
     *
     * @param  array<string, mixed>  $output
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function submit(string $ref, int $ownerId, array $scope, array $output, int $actorId): array
    {
        $this->assertReady();
        $bytes = strlen($this->json($output));
        if ($bytes > MarketResearchContract::LIMITS['payload_bytes']) {
            throw new MarketResearchException('market_research_payload_too_large', 'Kết quả quá lớn ('.$bytes.' bytes).', 413);
        }
        $row = $this->session($ref, $ownerId, $scope);
        if (! in_array($row->status, [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING], true)) {
            throw new MarketResearchException('market_research_not_accepting', 'Phiên không nhận kết quả ở trạng thái '.$row->status.'. Dùng request-changes hoặc refresh.', 409);
        }
        if ($row->status === MarketResearchContract::STATUS_RESEARCHING && $row->lease_token !== null && $row->lease_expires_at !== null && now()->lessThan($row->lease_expires_at)
            && ! hash_equals((string) $row->lease_token, hash('sha256', (string) ($output['lease_token'] ?? '')))) {
            throw new MarketResearchException('market_research_lease_mismatch', 'lease_token không khớp phiên đang được claim.', 409);
        }

        $extra = $this->sourceRows((int) $row->id, ['system', 'import']);
        $caps = $this->decode($row->capabilities) ?: [];
        $result = $this->validator->validate($output, (string) $row->ref, $this->decode($row->site_ids) ?: [], $extra, array_values((array) ($caps['verified'] ?? [])));
        $attempt = (int) $row->attempt + 1;
        $validation = ['ok' => $result['ok'], 'attempt' => $attempt, 'checked_at' => now()->toIso8601String(), 'issues' => array_slice($result['issues'], 0, 200), 'warnings' => array_slice($result['warnings'], 0, 200)];
        if (! $result['ok']) {
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['attempt' => $attempt, 'validation' => $this->json($validation), 'updated_at' => now()]);

            throw new MarketResearchException('market_research_output_invalid', 'Kết quả agent không đạt contract '.MarketResearchContract::OUTPUT.' ('.count($result['issues']).' lỗi).', 422, ['validation' => $validation]);
        }
        $normalized = $result['normalized'];

        $exportId = DB::connection(self::C)->transaction(function () use ($row, $normalized, $validation, $attempt, $actorId): int {
            $fresh = $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->lockForUpdate()->first();
            if ($fresh === null || ! in_array($fresh->status, [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING], true)) {
                throw new MarketResearchException('market_research_not_accepting', 'Phiên đã đổi trạng thái.', 409);
            }
            $hadOutput = $fresh->agent_output !== null;
            if ($hadOutput) {
                // A resubmission after request-changes: keep the replaced output's fingerprint in the decision log.
                $this->decision((int) $row->id, null, 'resubmitted', $actorId, null, null, ['replaced_output_hash' => hash('sha256', (string) $fresh->agent_output), 'attempt' => $attempt]);
            }
            $this->db()->table('seo_market_research_sources')->where('session_id', $row->id)->where('origin', 'agent')->delete();
            foreach ($normalized['sources'] as $source) {
                $this->insertSource((int) $row->id, $source);
            }
            // Findings are upserted by (section, key): ids stay stable, changes become revisions, dropped keys are
            // withdrawn (kept in history), new keys are inserted.
            $changed = $this->upsertFindings((int) $row->id, $normalized['sections'], $actorId, $hadOutput);
            $stored = $normalized;
            foreach ($stored['sections'] as $s => $d) {
                $stored['sections'][$s] = ['label' => $d['label'], 'summary' => $d['summary']];
            }
            unset($stored['sources']);
            $stored['summary_basis'] = $this->summaryBasis($this->findingRows((int) $row->id));
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_REVIEW,
                'attempt' => $attempt,
                'draft_revision' => (int) ($fresh->draft_revision ?? 0) + ($hadOutput && $changed > 0 ? 1 : 0),
                'agent_output' => $this->json($stored),
                'validation' => $this->json($validation),
                'lease_token' => null,
                'lease_expires_at' => null,
                'review_note' => null,
                'submitted_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->queueExport((int) $row->owner_user_id, (int) $row->id, null, 'session');
        });
        $this->dispatchExport($exportId);
        Log::info('market_research.session.submitted', ['ref' => $row->ref, 'attempt' => $attempt]);

        return ['validation' => $validation] + $this->present($this->sessionById((int) $row->id), $scope);
    }

    // ---------------------------------------------------------------- imported research

    /**
     * Attaches one Desktop SEO data dataset (seo-data.dataset.v1: the dataset meta Desktop already produces in
     * seo-data/service.js, plus a bounded slice of its normalized rows) as citable evidence. The backend does not
     * parse vendor files: mapping, normalization and dedupe stay in Desktop's single import system.
     *
     * @param  array<string, mixed>  $input  {dataset: {...meta}, rows: list<object>}
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function import(string $ref, int $ownerId, array $scope, array $input, int $actorId): array
    {
        $this->assertReady();
        $row = $this->session($ref, $ownerId, $scope);
        if (! in_array($row->status, MarketResearchContract::OPEN_STATUSES, true)) {
            throw new MarketResearchException('market_research_not_accepting', 'Chỉ nhập dữ liệu cho phiên đang mở.', 409);
        }
        $meta = MarketResearchDatasetImport::validate($input, $this->decode($row->site_ids) ?: []);
        $rows = $meta['rows'];
        $payload = $this->json($rows);
        if (strlen($payload) > MarketResearchContract::LIMITS['import_bytes']) {
            throw new MarketResearchException('market_research_import_too_large', 'Dữ liệu nhập quá lớn (tối đa '.MarketResearchContract::LIMITS['import_bytes'].' bytes); gửi một phần dòng tiêu biểu.', 413);
        }
        $checksum = hash('sha256', $payload);
        $existing = $this->db()->table('seo_market_research_imports')->where('session_id', $row->id)
            ->where(function ($q) use ($meta, $checksum): void {
                $q->where('checksum', $checksum);
                if ($meta['dataset_id'] !== null) {
                    $q->orWhere('dataset_id', $meta['dataset_id']);
                }
                if ($meta['file_hash'] !== null) {
                    $q->orWhere('file_hash', $meta['file_hash']);
                }
            })->first();
        if ($existing !== null) {
            return ['import_ref' => $existing->ref, 'source_ref' => self::importSourceRef((string) $existing->ref), 'duplicate' => true, 'row_count' => (int) $existing->row_count];
        }
        $importRef = 'mri_'.strtolower((string) Str::ulid());
        $sourceRef = self::importSourceRef($importRef);
        DB::connection(self::C)->transaction(function () use ($row, $importRef, $sourceRef, $meta, $checksum, $actorId, $payload): void {
            $this->db()->table('seo_market_research_imports')->insert([
                'ref' => $importRef,
                'session_id' => $row->id,
                'format' => 'dataset',
                'dataset_id' => $meta['dataset_id'],
                'vendor' => $meta['vendor'],
                'dataset_type' => $meta['dataset_type'],
                'subject' => $meta['subject'],
                'tool' => $meta['tool_id'],
                'label' => $meta['label'],
                'capabilities' => $this->json(['desktop' => $meta['desktop_capabilities'], 'research' => $meta['research_capabilities']]),
                'row_count' => $meta['row_count'],
                'rows_stored' => count($meta['rows']),
                'checksum' => $checksum,
                'file_hash' => $meta['file_hash'],
                'research_date' => $meta['collected_at'],
                'imported_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->insertSource((int) $row->id, [
                'ref' => $sourceRef,
                'origin' => 'import',
                'source_type' => 'import',
                'tool' => $meta['tool_id'],
                'title' => $meta['label'],
                'publisher' => $meta['vendor_name'],
                'market' => $meta['market'],
                'url' => $meta['url'],
                'research_date' => $meta['collected_at'],
                'retrieved_at' => $meta['imported_at'],
                'excerpt' => $meta['note'],
                'checksum' => $checksum,
                'payload' => $payload,
                'import_ref' => $importRef,
            ]);
            $count = (int) $this->db()->table('seo_market_research_imports')->where('session_id', $row->id)->count();
            $caps = MarketResearchCapabilities::markImported($this->decode($row->capabilities) ?: [], $count);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['capabilities' => $this->json($caps), 'updated_at' => now()]);
        });

        return ['import_ref' => $importRef, 'source_ref' => $sourceRef, 'duplicate' => false, 'row_count' => $meta['row_count'], 'rows_stored' => count($meta['rows']), 'warnings' => $meta['warnings'], 'note' => 'Agent có thể trích dẫn nguồn '.$sourceRef.' trong evidence_refs.'];
    }

    public static function importSourceRef(string $importRef): string
    {
        return 'IMP-'.strtoupper(substr($importRef, -8));
    }

    // ---------------------------------------------------------------- gap acknowledgement

    /**
     * Records the Owner's acknowledgement of reviewed evidence gaps (bulk). gaps_hash guards against acknowledging
     * a list that changed (resubmission) since the Owner looked at it. Acknowledgements are bound to the attempt.
     *
     * @param  list<string>|string  $gapIds  ids, or "all"
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function acknowledgeGaps(string $ref, int $ownerId, array $scope, int $actorId, array|string $gapIds, ?string $gapsHash, ?string $note = null): array
    {
        $this->assertReady();
        $id = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $gapIds, $gapsHash, $note): int {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', 'Chỉ xác nhận khoảng trống khi phiên ở trạng thái review.', 409);
            }
            $gaps = array_map(static fn (array $g): string => $g['id'], $this->gaps($this->sessionContent($row)));
            $hash = self::gapsHash($gaps, (int) $row->attempt);
            if ($gapsHash === null || ! hash_equals($hash, $gapsHash)) {
                throw new MarketResearchException('market_research_gaps_changed', 'Danh sách khoảng trống đã thay đổi; tải lại phiên trước khi xác nhận.', 409, ['gaps_hash' => $hash]);
            }
            $requested = $gapIds === 'all' ? $gaps : array_values(array_unique(array_map('strval', (array) $gapIds)));
            $unknown = array_values(array_diff($requested, $gaps));
            if ($unknown !== []) {
                throw new MarketResearchException('market_research_gap_unknown', 'Có mã khoảng trống không thuộc phiên này.', 422, ['unknown' => $unknown]);
            }
            $stored = (int) ($row->acknowledged_attempt ?? 0) === (int) $row->attempt ? ($this->decode($row->acknowledged_gaps) ?: []) : [];
            $all = array_values(array_unique(array_merge($stored, $requested)));
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['acknowledged_gaps' => $this->json($all), 'acknowledged_attempt' => (int) $row->attempt, 'updated_at' => now()]);
            $this->decision((int) $row->id, null, 'gaps_acknowledged', $actorId, $note, $requested, ['attempt' => (int) $row->attempt, 'gaps_hash' => $hash]);

            return (int) $row->id;
        });

        return $this->present($this->sessionById($id), $scope);
    }

    /** @param list<string> $gapIds */
    public static function gapsHash(array $gapIds, int $attempt): string
    {
        sort($gapIds);

        return hash('sha256', $attempt.'|'.implode("\n", $gapIds));
    }

    // ---------------------------------------------------------------- Owner decisions

    /**
     * Approves the current draft version into an immutable snapshot. One explicit Owner approval covers the whole
     * version, including its unresolved evidence gaps (recorded as unresolved_gaps, never silently dropped). There is
     * no per-gap acknowledgement requirement any more; acknowledge-gaps is still accepted and recorded.
     *
     * $draftHash names the draft version the Owner saw (actions.draft_hash). A changed draft is refused (409). Without
     * it the call is accepted only while market_research.require_draft_hash is off (deployed Desktop compatibility).
     *
     * @param  list<int>  $scope
     * @param  list<string>  $acknowledgedGaps  legacy: gap ids the old Desktop sends; recorded, not required
     * @return array<string, mixed>
     */
    public function approve(string $ref, int $ownerId, array $scope, int $actorId, array $acknowledgedGaps = [], ?string $note = null, ?string $draftHash = null): array
    {
        $this->assertReady();
        $row = $this->session($ref, $ownerId, $scope);
        $this->assertFullScope($row, $scope);
        if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
            throw new MarketResearchException('market_research_not_reviewable', 'Chỉ duyệt được phiên ở trạng thái review (hiện tại: '.$row->status.').', 409);
        }
        if (($draftHash === null || $draftHash === '') && MarketResearchFeature::requireDraftHash()) {
            throw new MarketResearchException('market_research_draft_hash_required', 'Cần draft_hash của phiên bản đang xem để duyệt. Tải lại phiên.', 422, ['draft_hash' => $this->draftHash($row)]);
        }
        $siteIds = $this->decode($row->site_ids) ?: [];
        $cluster = $this->clusters->cluster((int) $row->owner_user_id, $siteIds, null, (string) $row->industry_context_key);
        $currentRevision = $cluster['core_revision_id'] ?? null;
        if ($row->industry_core_revision_id !== null && $currentRevision !== null && (int) $row->industry_core_revision_id !== (int) $currentRevision) {
            throw new MarketResearchException('market_research_input_stale', 'Industry Context đã đổi phiên bản sau khi thu thập dữ liệu. Chạy refresh để nghiên cứu trên bản hiện hành.', 409, ['session_revision' => (int) $row->industry_core_revision_id, 'current_revision' => (int) $currentRevision]);
        }

        [$snapshotId, $exportId] = DB::connection(self::C)->transaction(function () use ($row, $actorId, $acknowledgedGaps, $note, $siteIds, $draftHash): array {
            $fresh = $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', 'Phiên đã đổi trạng thái.', 409);
            }
            $currentHash = $this->draftHash($fresh);
            if ($draftHash !== null && $draftHash !== '' && ! hash_equals($currentHash, $draftHash)) {
                throw new MarketResearchException('market_research_draft_changed', 'Bản nháp đã thay đổi sau khi bạn xem (audit lại hoặc agent gửi lại). Tải lại và duyệt phiên bản hiện tại.', 409, ['draft_hash' => $currentHash, 'draft_revision' => (int) ($fresh->draft_revision ?? 0)]);
            }
            $content = $this->sessionContent($fresh);
            if (! $this->draftChange($fresh, $content)['has_changes']) {
                throw new MarketResearchException('market_research_no_changes', 'Bản sửa chưa có thay đổi nào so với báo cáo đang dùng nên không tạo phiên bản mới. Bản sửa và những gì đã ghi trong đó được giữ nguyên.', 409);
            }
            $gapList = $this->gaps($content);
            $gapIds = array_map(static fn (array $g): string => $g['id'], $gapList);
            $unresolved = self::unresolvedSummary($gapList);
            $stored = (int) ($fresh->acknowledged_attempt ?? 0) === (int) $fresh->attempt ? ($this->decode($fresh->acknowledged_gaps) ?: []) : [];
            $legacyAck = array_values(array_intersect(array_unique(array_merge($stored, array_map('strval', $acknowledgedGaps))), $gapIds));
            $owner = (int) $row->owner_user_id;
            $key = (string) $row->industry_context_key;
            $version = (int) $this->db()->table('seo_market_research_snapshots')->where('owner_user_id', $owner)->where('industry_context_key', $key)->max('version') + 1;
            $previous = $this->currentSnapshotRow($owner, $key);
            $snapshotRef = 'mrs_'.strtolower((string) Str::ulid());
            $approvedAt = now();
            $document = [
                'contract' => MarketResearchContract::SNAPSHOT_V2,
                'snapshot_ref' => $snapshotRef,
                'version' => $version,
                'cluster' => ['owner_user_id' => $owner, 'industry_context_key' => $key, 'name' => $row->cluster_name, 'site_ids' => $siteIds],
                'industry_core_revision_id' => $row->industry_core_revision_id !== null ? (int) $row->industry_core_revision_id : null,
                'research_date' => $content['research_date'],
                'language' => $content['language'],
                'approved_at' => $approvedAt->toIso8601String(),
                'approved_by' => $actorId,
                'approval_note' => $note !== null ? mb_substr($note, 0, 2000) : null,
                'approval' => ['mode' => 'single_version', 'draft_hash' => $currentHash, 'draft_revision' => (int) ($fresh->draft_revision ?? 0), 'attempt' => (int) $fresh->attempt],
                // v1 readers: every gap of the approved version (the Owner approved the version knowing them).
                'acknowledged_gaps' => $gapIds,
                'unresolved_gaps' => $unresolved,
                'summary' => $content['summary'],
                'summary_state' => $content['summary_state'],
                'sections' => $content['sections'],
                'sources' => $content['sources'],
                'claim_counts' => $content['claim_counts'],
                'finding_revisions' => $content['finding_revisions'],
                'withdrawn_findings' => array_map(static fn (array $w): array => ['id' => $w['id'], 'section' => $w['section'], 'key' => $w['key'], 'revision' => $w['revision']], $content['withdrawn']),
                'provenance' => [
                    'session_ref' => $row->ref,
                    'trigger' => $row->trigger,
                    'input_hash' => $row->input_hash,
                    'previous_snapshot_ref' => $previous?->ref,
                    'derived_from_snapshot_ref' => ($fresh->derived_from_snapshot_id ?? null) !== null ? $this->db()->table('seo_market_research_snapshots')->where('id', $fresh->derived_from_snapshot_id)->value('ref') : null,
                    'agent' => $content['agent'],
                    'capabilities_used' => $content['capabilities_used'],
                    'capabilities_missing' => $content['capabilities_missing'],
                    'imports' => $content['imports'],
                ],
            ];
            $json = $this->json($document);
            $snapshotId = (int) $this->db()->table('seo_market_research_snapshots')->insertGetId([
                'ref' => $snapshotRef,
                'session_id' => $row->id,
                'owner_user_id' => $owner,
                'industry_context_key' => $key,
                'version' => $version,
                'site_ids' => $this->json($siteIds),
                'industry_core_revision_id' => $row->industry_core_revision_id,
                'research_date' => $content['research_date'],
                'schema_version' => MarketResearchContract::SNAPSHOT_V2,
                'content' => $json,
                'content_hash' => hash('sha256', $json),
                'approved_by' => $actorId,
                'approved_at' => $approvedAt,
                'created_at' => $approvedAt,
                'updated_at' => $approvedAt,
            ]);
            if ($previous !== null) {
                // Metadata only: the previous snapshot's content and hash stay untouched.
                $this->db()->table('seo_market_research_snapshots')->where('id', $previous->id)->whereNull('superseded_at')
                    ->update(['superseded_at' => $approvedAt, 'superseded_by_snapshot_id' => $snapshotId]);
            }
            $this->decision((int) $row->id, $snapshotId, 'approved', $actorId, $note, $gapIds, ['version' => $version, 'content_hash' => hash('sha256', $json), 'supersedes' => $previous?->ref, 'mode' => 'single_version', 'draft_hash' => $currentHash, 'draft_revision' => (int) ($fresh->draft_revision ?? 0), 'unresolved_gaps' => ['count' => $unresolved['count'], 'by_section' => $unresolved['by_section'], 'capabilities' => $unresolved['capabilities']], 'legacy_acknowledged' => $legacyAck, 'hash_supplied' => $draftHash !== null && $draftHash !== '']);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_APPROVED,
                'open_lock' => null,
                'acknowledged_gaps' => $this->json($gapIds),
                'acknowledged_attempt' => (int) $fresh->attempt,
                'decided_by' => $actorId,
                'decided_at' => $approvedAt,
                'updated_at' => $approvedAt,
            ]);

            return [$snapshotId, $this->queueExport($owner, (int) $row->id, $snapshotId, 'snapshot')];
        });
        $this->dispatchExport($exportId);
        Log::info('market_research.snapshot.approved', ['session' => $row->ref, 'snapshot_id' => $snapshotId]);
        try {
            app(MarketResearchNoticeService::class)->afterApproval((int) $row->owner_user_id, (string) $row->industry_context_key, $snapshotId);
        } catch (\Throwable $e) {
            Log::warning('market_research.notice.after_approval_failed', ['error' => $e->getMessage()]);
        }
        $snap = $this->db()->table('seo_market_research_snapshots')->where('id', $snapshotId)->first();

        return ['snapshot' => $this->presentSnapshot($snap, false)] + $this->present($this->sessionById((int) $row->id), $scope);
    }

    /**
     * Unresolved-gap summary shown next to the single approval and stored with the snapshot.
     *
     * @param  list<array<string, mixed>>  $gaps
     * @return array{count: int, by_section: array<string, int>, capabilities: list<string>, items: list<array<string, mixed>>}
     */
    public static function unresolvedSummary(array $gaps): array
    {
        $bySection = [];
        $caps = [];
        foreach ($gaps as $g) {
            if (($g['kind'] ?? '') === 'capability_missing') {
                $caps[] = (string) $g['capability'];
            } else {
                $bySection[(string) $g['section']] = ($bySection[(string) $g['section']] ?? 0) + 1;
            }
        }

        return ['count' => count($gaps), 'by_section' => $bySection, 'capabilities' => $caps, 'items' => array_values(array_map(static fn (array $g): array => array_filter([
            'id' => $g['id'], 'kind' => $g['kind'], 'section' => $g['section'] ?? null, 'key' => $g['key'] ?? null, 'finding_id' => $g['finding_id'] ?? null,
            'statement' => isset($g['statement']) ? mb_substr((string) $g['statement'], 0, 500) : null, 'what' => $g['what'] ?? null, 'capability' => $g['capability'] ?? null, 'label' => $g['label'] ?? null,
        ], static fn ($v): bool => $v !== null), $gaps))];
    }

    /**
     * What a report in review changes against the report it replaces. A revision is a copy of the approved report the
     * moment it is opened: until a finding or a summary differs it is a draft being edited, with nothing to approve.
     * Decisions, upheld re-audits and evidence no finding cites yet do not change the report; they stay stored in the
     * draft and are counted under `kept`. A report an Agent researched always waits for approval.
     *
     * @param  array<string, mixed>|null  $content  sessionContent() when the caller already has it
     * @return array{has_changes: bool, changed_findings: ?int, summary_changed: bool, kept: array{decisions: int, upheld: int, evidence: int}}
     */
    public function draftChange(object $row, ?array $content = null): array
    {
        $content ??= $this->sessionContent($row);
        $revision = $row->trigger === 'revision' && ($row->derived_from_snapshot_id ?? null) !== null;
        $base = $revision
            ? $this->db()->table('seo_market_research_snapshots')->where('id', $row->derived_from_snapshot_id)->first()
            : $this->currentSnapshotRow((int) $row->owner_user_id, (string) $row->industry_context_key);
        $none = ['decisions' => 0, 'upheld' => 0, 'evidence' => 0];
        if ($base === null) {
            return ['has_changes' => true, 'changed_findings' => null, 'summary_changed' => false, 'kept' => $none];
        }
        $doc = $this->decode($base->content) ?: [];
        $from = self::findingContents($doc);
        $to = self::findingContents($content);
        $changed = count(array_diff_key($from, $to));
        foreach ($to as $k => $finding) {
            $changed += ($from[$k] ?? null) === $finding ? 0 : 1;
        }
        if (! $revision) {
            return ['has_changes' => true, 'changed_findings' => $changed, 'summary_changed' => false, 'kept' => $none];
        }
        // A summary hidden because its findings changed is not a change of its own; one written again is.
        $state = self::documentSummaryState($doc);
        $summary = $content['summary'] !== null && $content['summary'] !== ($state['overall'] === 'stale' ? null : ($doc['summary'] ?? null));
        foreach ($content['sections'] as $k => $data) {
            $summary = $summary || ($data['summary'] !== null && $data['summary'] !== (in_array($k, $state['stale'], true) ? null : ($doc['sections'][$k]['summary'] ?? null)));
        }

        return [
            'has_changes' => $changed > 0 || $summary,
            'changed_findings' => $changed,
            'summary_changed' => $summary,
            'kept' => [
                'decisions' => count(array_filter($this->reviewDecisions((int) $row->id), static fn (array $d): bool => $d['decision'] !== 'reopen')),
                'upheld' => $this->db()->table('seo_market_research_finding_revisions')->where('session_id', $row->id)->where('event', 'reaudit_upheld')->count(),
                'evidence' => count(array_diff(array_column($content['sources'], 'ref'), array_column((array) ($doc['sources'] ?? []), 'ref'))),
            ],
        ];
    }

    /**
     * Findings of a report by section/key, reduced to what a reader of the report gets: no ids, revisions or events.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, string>
     */
    private static function findingContents(array $content): array
    {
        $sorted = static function (mixed $v) use (&$sorted): mixed {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sorted, $v);
            if (! array_is_list($v)) {
                ksort($v);
            }

            return $v;
        };
        $out = [];
        foreach ((array) ($content['sections'] ?? []) as $section => $data) {
            foreach ((array) ($data['findings'] ?? []) as $f) {
                $refs = array_values(array_unique(array_map('strval', (array) ($f['evidence_refs'] ?? []))));
                $sites = array_values(array_unique(array_map('intval', (array) ($f['site_ids'] ?? []))));
                sort($refs);
                sort($sites);
                $out[$section.'/'.$f['key']] = (string) json_encode([
                    $f['statement'] ?? null, $f['claim_type'] ?? null, $f['evidence_basis'] ?? null, $f['confidence'] ?? null, $refs, $sites, $sorted($f['missing'] ?? null), $sorted($f['data'] ?? null),
                ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }

        return $out;
    }

    /** Fingerprint of the exact draft version the Owner reviews: attempt, draft revision and every finding's revision. */
    public function draftHash(object $session): string
    {
        $parts = $this->db()->table('seo_market_research_findings')->where('session_id', $session->id)->orderBy('id')->get(['id', 'revision', 'status'])
            ->map(static fn ($f): string => $f->id.':'.(int) $f->revision.':'.$f->status)->all();

        return hash('sha256', (int) $session->attempt.'|'.(int) ($session->draft_revision ?? 0).'|'.implode(',', $parts));
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function requestChanges(string $ref, int $ownerId, array $scope, int $actorId, string $note): array
    {
        return $this->decide($ref, $ownerId, $scope, $actorId, 'changes_requested', $note, [MarketResearchContract::STATUS_REVIEW], MarketResearchContract::STATUS_AWAITING_AGENT);
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function reject(string $ref, int $ownerId, array $scope, int $actorId, ?string $note): array
    {
        return $this->decide($ref, $ownerId, $scope, $actorId, 'rejected', $note, [MarketResearchContract::STATUS_REVIEW], MarketResearchContract::STATUS_REJECTED);
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function cancel(string $ref, int $ownerId, array $scope, int $actorId, ?string $note): array
    {
        return $this->decide($ref, $ownerId, $scope, $actorId, 'cancelled', $note, MarketResearchContract::OPEN_STATUSES, MarketResearchContract::STATUS_CANCELLED);
    }

    /**
     * Owner reopens a REJECTED session for review, in place: same session ref, same finding ids, revisions, objections,
     * evidence and decision log (a "reopened" decision is appended; the rejection stays in the log). No agent run, no
     * AI or API call, no snapshot touched. Refused when another session of the cluster is open, when research approved
     * after the rejection exists (that research is newer), or without full cluster scope.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function reopen(string $ref, int $ownerId, array $scope, int $actorId, ?string $note): array
    {
        $this->assertReady();
        $id = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $note): int {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if ($row->status !== MarketResearchContract::STATUS_REJECTED) {
                throw new MarketResearchException('market_research_invalid_transition', 'Chỉ mở lại được phiên đã bị từ chối (hiện tại: '.$row->status.').', 409);
            }
            $owner = (int) $row->owner_user_id;
            $key = (string) $row->industry_context_key;
            if (($open = $this->openSessionRow($owner, $key)) !== null) {
                throw new MarketResearchException('market_research_session_open', 'Cụm đang có phiên nghiên cứu mở ('.$open->ref.'). Hoàn tất hoặc hủy phiên đó trước.', 409, ['session_ref' => $open->ref]);
            }
            $newer = $this->db()->table('seo_market_research_snapshots')->where('owner_user_id', $owner)->where('industry_context_key', $key)
                ->when($row->decided_at !== null, fn ($q) => $q->where('approved_at', '>', $row->decided_at))->orderByDesc('version')->first();
            if ($newer !== null && $row->decided_at !== null) {
                throw new MarketResearchException('market_research_reopen_superseded', 'Đã có nghiên cứu được duyệt sau lần từ chối ('.$newer->ref.'). Mở bản nháp mới từ snapshot đó thay vì mở lại phiên cũ.', 409, ['snapshot_ref' => $newer->ref]);
            }
            $this->decision((int) $row->id, null, 'reopened', $actorId, $note !== null ? mb_substr($note, 0, 2000) : null, null, ['from' => $row->status, 'rejected_at' => $row->decided_at !== null ? (string) $row->decided_at : null, 'rejected_by' => $row->decided_by !== null ? (int) $row->decided_by : null]);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_REVIEW,
                'open_lock' => self::openLock($owner, $key),
                'decided_by' => null,
                'decided_at' => null,
                'updated_at' => now(),
            ]);

            return (int) $row->id;
        });

        return $this->present($this->sessionById($id), $scope);
    }

    /**
     * Most recent session of a cluster that is no longer open (rejected / cancelled / approved), so a client can tell
     * "no research yet" from "the last research was rejected". Read only.
     *
     * @return array<string, mixed>|null
     */
    public function latestClosedSession(int $ownerId, string $key): ?array
    {
        $row = $this->db()->table('seo_market_research_sessions')->where('owner_user_id', $ownerId)->where('industry_context_key', $key)
            ->whereNotIn('status', MarketResearchContract::OPEN_STATUSES)->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }
        $last = $this->db()->table('seo_market_research_decisions')->where('session_id', $row->id)->orderByDesc('id')->first();
        $findings = $this->db()->table('seo_market_research_findings')->where('session_id', $row->id);

        return [
            'session_ref' => $row->ref,
            'status' => $row->status,
            'trigger' => $row->trigger,
            'decided_at' => $row->decided_at !== null ? (string) $row->decided_at : null,
            'last_decision' => $last !== null ? ['decision' => $last->decision, 'actor_id' => (int) $last->actor_id, 'at' => (string) $last->created_at, 'note' => $last->note] : null,
            'findings' => (clone $findings)->count(),
            'active_findings' => (clone $findings)->where('status', 'active')->count(),
        ];
    }

    // ---------------------------------------------------------------- draft finding revisions

    /** Allowed shapes of evidence a re-audit may bring in (Quick Audit SERP, trends, Owner context, external, report). */
    public const AUDIT_EVIDENCE_REF = '/^(SERP|TRD|CTX|EXT|API|RPT)-[A-Za-z0-9_.-]{1,48}$/';

    /** Claim strength, weakest first. Moving right is a promotion and needs the evidence that claim type requires. */
    public const CLAIM_STRENGTH = ['missing_evidence' => 0, 'assumption' => 1, 'inference' => 2, 'verified_fact' => 3];

    /**
     * Applies an Owner-accepted selective re-audit to ONE finding of the draft under review. The finding keeps its
     * id; content changes become revision N+1 and the previous content stays in the revision log together with the
     * audit (objection, verdict, reasoning, evidence, provider/model). Counts, gaps and colours follow because they
     * are recomputed from the current rows.
     *
     *  - revised   : statement / claim_type / confidence / evidence_refs replaced (evidence rules re-checked)
     *  - withdrawn : finding leaves the active report and every downstream input; kept in history (not a gap)
     *  - upheld    : no content change; the audit is recorded in the finding history
     *  - needs_evidence : not applicable (the finding stays as it is until evidence exists)
     *
     * Refused: session not in review (an approved session is never edited: open a new draft with openRevision),
     * stale expected_revision (409), unknown evidence refs, and promotions the evidence does not support (422).
     *
     * @param  array<string, mixed>  $input
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function applyAudit(string $ref, int $ownerId, array $scope, int $actorId, array $input): array
    {
        $this->assertReady();
        $verdict = (string) ($input['verdict'] ?? '');
        if (! in_array($verdict, ['revised', 'withdrawn', 'upheld'], true)) {
            throw new MarketResearchException('market_research_audit_not_applicable', $verdict === 'needs_evidence'
                ? 'Kết quả "cần thêm bằng chứng" không thay đổi phát hiện. Bổ sung bằng chứng rồi audit lại.'
                : 'verdict phải là revised, withdrawn hoặc upheld.', 422);
        }
        if (! isset($input['expected_revision']) || ! is_numeric($input['expected_revision'])) {
            throw new MarketResearchException('market_research_expected_revision_required', 'Cần expected_revision (revision của phát hiện khi audit).', 422);
        }
        $expected = (int) $input['expected_revision'];
        $audit = $this->auditRecord($input);

        $id = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $input, $verdict, $expected, $audit): int {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', $row->status === MarketResearchContract::STATUS_APPROVED
                    ? 'Phiên đã được duyệt: snapshot không bao giờ bị sửa. Mở bản nháp mới từ snapshot (revise) để audit lại.'
                    : 'Chỉ áp dụng audit cho bản nháp đang chờ duyệt (hiện tại: '.$row->status.').', 409);
            }
            $finding = $this->findingForUpdate((int) $row->id, $input);
            if ((int) $finding->revision !== $expected) {
                throw new MarketResearchException('market_research_finding_stale', 'Phát hiện đã đổi sau lần audit này (revision '.(int) $finding->revision.'). Audit lại trên nội dung hiện tại.', 409, ['finding_id' => (int) $finding->id, 'revision' => (int) $finding->revision]);
            }
            if ($finding->status !== 'active') {
                throw new MarketResearchException('market_research_finding_withdrawn', 'Phát hiện đã bị rút khỏi báo cáo.', 409, ['finding_id' => (int) $finding->id]);
            }
            // The Agent narrows its own claims by itself, never one a person objected to or decided to keep.
            if (($audit['decision_source'] ?? null) === 'auto' && $this->personDecided($finding)) {
                throw new MarketResearchException('market_research_opinion_open', 'Phát hiện này đang có ý kiến của người dùng nên Agent không tự thay đổi.', 409, ['finding_id' => (int) $finding->id]);
            }
            $draft = (int) ($row->draft_revision ?? 0);
            if ($verdict === 'upheld') {
                $this->appendRevision($finding, 'reaudit_upheld', false, $draft, $actorId, $audit);
                $this->settleOpinion($row, $finding, $audit['audit_ref'] ?? null, $actorId);
                $this->decision((int) $row->id, null, 'audit_upheld', $actorId, null, null, ['finding_id' => (int) $finding->id, 'finding' => $finding->section.'/'.$finding->finding_key, 'revision' => (int) $finding->revision, 'audit_ref' => $audit['audit_ref'] ?? null]);

                return (int) $row->id;
            }
            $update = ['updated_by' => $actorId, 'updated_at' => now()];
            if ($verdict === 'withdrawn') {
                $update += ['status' => 'withdrawn', 'withdrawn_at' => now(), 'last_event' => 'reaudit_withdrawn'];
                $event = 'reaudit_withdrawn';
            } else {
                $update += $this->revisedContent($row, $finding, (array) ($input['revised'] ?? []), $input) + ['last_event' => 'reaudit_revised'];
                $event = 'reaudit_revised';
            }
            $update['revision'] = (int) $finding->revision + 1;
            $this->db()->table('seo_market_research_findings')->where('id', $finding->id)->update($update);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['draft_revision' => $draft + 1, 'updated_at' => now()]);
            $after = $this->db()->table('seo_market_research_findings')->where('id', $finding->id)->first();
            $this->appendRevision($after, $event, true, $draft + 1, $actorId, $audit);
            $this->decision((int) $row->id, null, $event === 'reaudit_withdrawn' ? 'finding_withdrawn' : 'finding_revised', $actorId, null, null, [
                'finding_id' => (int) $finding->id, 'finding' => $finding->section.'/'.$finding->finding_key,
                'from' => ['revision' => (int) $finding->revision, 'claim_type' => $finding->claim_type, 'confidence' => $finding->confidence],
                'to' => ['revision' => (int) $after->revision, 'claim_type' => $after->claim_type, 'confidence' => $after->confidence, 'status' => $after->status],
                'draft_revision' => $draft + 1, 'audit_ref' => $audit['audit_ref'] ?? null,
            ]);

            return (int) $row->id;
        });
        $session = $this->sessionById($id);
        $finding = $this->db()->table('seo_market_research_findings')->where('session_id', $id)->where('id', (int) ($input['finding_id'] ?? 0))->first()
            ?? $this->findingByKey($id, (string) ($input['finding'] ?? ''));

        return ['applied' => ['verdict' => $verdict, 'finding_id' => $finding !== null ? (int) $finding->id : null, 'revision' => $finding !== null ? (int) $finding->revision : null, 'status' => $finding?->status]] + $this->present($session, $scope);
    }

    /**
     * Review decisions of people, kept with the finding so every computer sees them:
     *
     *  - skip   : leave the finding out of this review cycle, for the evidence known now (evidence_refs)
     *  - reopen : undo a skip
     *  - keep   : a quality exception stays as it is
     *
     * Each is an event in the revision log. The finding, its revision and the draft hash stay as they are, so a
     * decision never invalidates an approval on screen. It belongs to one version of the finding: once the finding
     * changes it no longer counts. Every item answers for itself (`ok`/`code`); sending the same decision again adds
     * nothing.
     *
     * @param  array<string, mixed>  $input  {decision, items: [{finding|finding_id, expected_revision, reason?, reasons?, evidence_refs?, audit_ref?, verdict?, decided_at?}], source?: live|import}
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function reviewDecision(string $ref, int $ownerId, array $scope, int $actorId, array $input): array
    {
        $this->assertReady();
        $decision = (string) ($input['decision'] ?? '');
        $items = array_values(array_filter((array) ($input['items'] ?? []), 'is_array'));
        if (! isset(self::REVIEW_EVENTS[$decision]) || $items === [] || count($items) > 200) {
            throw new MarketResearchException('market_research_decision_invalid', 'Cần decision (skip, reopen hoặc keep) và từ 1 đến 200 phát hiện.', 422);
        }
        $import = ($input['source'] ?? null) === 'import';
        $records = array_map(fn (array $i): array => $this->reviewRecord($i, $import), $items);

        [$id, $results] = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $decision, $items, $records, $import): array {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if (! in_array($row->status, self::REVIEW_STATUSES, true)) {
                throw new MarketResearchException('market_research_not_reviewable', 'Chỉ ghi quyết định cho báo cáo đang chờ duyệt hoặc đã bị từ chối (hiện tại: '.$row->status.').', 409);
            }
            $current = [];
            foreach ($this->reviewDecisions((int) $row->id) as $d) {
                $current[$d['finding_id']][$d['decision'] === 'keep' ? 'keep' : 'skip'] = $d;
            }
            $results = [];
            foreach ($items as $i => $item) {
                $name = (string) ($item['finding'] ?? $item['finding_id'] ?? '');
                try {
                    $finding = $this->findingForUpdate((int) $row->id, $item);
                } catch (MarketResearchException $e) {
                    $results[] = ['finding' => $name, 'ok' => false, 'code' => $e->errorCode(), 'message' => $e->getMessage()];

                    continue;
                }
                $name = $finding->section.'/'.$finding->finding_key;
                if ($finding->status !== 'active' || (int) ($item['expected_revision'] ?? 0) !== (int) $finding->revision) {
                    $results[] = ['finding' => $name, 'ok' => false, 'code' => 'market_research_finding_stale', 'message' => 'Phát hiện đã đổi nội dung sau khi bạn xem. Tải lại rồi quyết định trên nội dung mới.', 'revision' => (int) $finding->revision];

                    continue;
                }
                $kind = $decision === 'keep' ? 'keep' : 'skip';
                $old = $current[(int) $finding->id][$kind] ?? null;
                // An uploaded decision never replaces one already made on the server for this version.
                $same = $decision === 'reopen'
                    ? ($old === null || $old['decision'] === 'reopen')
                    : ($old !== null && ($import || ($old['decision'] === $decision && $old['evidence_refs'] === $records[$i]['evidence_refs'] && $old['audit_ref'] === ($records[$i]['audit_ref'] ?? null))));
                if (! $same) {
                    $this->appendRevision($finding, self::REVIEW_EVENTS[$decision], false, (int) ($row->draft_revision ?? 0), $actorId, $records[$i]);
                    if ($decision === 'keep') {
                        $this->settleOpinion($row, $finding, $records[$i]['audit_ref'] ?? null, $actorId);
                    }
                    $current[(int) $finding->id][$kind] = ['decision' => $decision, 'evidence_refs' => $records[$i]['evidence_refs'], 'audit_ref' => $records[$i]['audit_ref'] ?? null];
                }
                $results[] = ['finding' => $name, 'ok' => true, 'recorded' => ! $same, 'revision' => (int) $finding->revision];
            }

            return [(int) $row->id, $results];
        });

        return ['decision' => $decision, 'results' => $results, 'review_decisions' => $this->reviewDecisions($id)];
    }

    /**
     * The decision in force for the current version of each finding: at most one skip/reopen and one keep.
     *
     * @return list<array<string, mixed>>
     */
    private function reviewDecisions(int $sessionId): array
    {
        $out = [];
        $rows = $this->db()->table('seo_market_research_finding_revisions as r')->join('seo_market_research_findings as f', 'f.id', '=', 'r.finding_id')
            ->where('r.session_id', $sessionId)->whereIn('r.event', array_values(self::REVIEW_EVENTS))
            ->where('f.status', 'active')->whereColumn('f.revision', 'r.revision')->orderBy('r.id')
            ->get(['r.finding_id', 'r.section', 'r.finding_key', 'r.revision', 'r.event', 'r.audit', 'r.actor_id', 'r.created_at']);
        foreach ($rows as $r) {
            $decision = (string) array_search($r->event, self::REVIEW_EVENTS, true);
            $data = $this->decode($r->audit) ?: [];
            $out[$r->finding_id.($decision === 'keep' ? ':keep' : ':skip')] = [
                'finding_id' => (int) $r->finding_id,
                'finding' => $r->section.'/'.$r->finding_key,
                'decision' => $decision,
                'revision' => (int) $r->revision,
                'reason' => $data['reason'] ?? null,
                'reasons' => $data['reasons'] ?? [],
                'evidence_refs' => $data['evidence_refs'] ?? [],
                'audit_ref' => $data['audit_ref'] ?? null,
                'verdict' => $data['verdict'] ?? null,
                'imported' => ($data['source'] ?? null) === 'import',
                'at' => $data['decided_at'] ?? \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
                'actor_id' => $r->actor_id !== null ? (int) $r->actor_id : null,
            ];
        }

        return array_values($out);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function reviewRecord(array $item, bool $import): array
    {
        $clip = static fn (mixed $v, int $n): ?string => is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim((string) $v), 0, $n) : null;
        $list = static fn (mixed $v, int $max, int $chars): array => array_slice(array_values(array_unique(array_map(static fn ($x): string => mb_substr(trim((string) $x), 0, $chars), array_filter((array) $v, 'is_scalar')))), 0, $max);
        $refs = $list($item['evidence_refs'] ?? [], 200, 64);
        sort($refs);
        $decidedAt = null;
        if ($import && is_string($item['decided_at'] ?? null)) {
            try {
                $at = \Illuminate\Support\Carbon::parse($item['decided_at']);
                $decidedAt = $at->isFuture() ? null : $at->toIso8601String();
            } catch (\Throwable) {
                $decidedAt = null;
            }
        }
        $record = array_filter([
            'reason' => $clip($item['reason'] ?? null, 500),
            'reasons' => $list($item['reasons'] ?? [], 20, 64) ?: null,
            'audit_ref' => $clip($item['audit_ref'] ?? null, 64),
            'verdict' => $clip($item['verdict'] ?? null, 24),
            'decided_at' => $decidedAt,
            'decision_source' => 'owner',
            'source' => $import ? 'import' : 'live',
        ], static fn ($v): bool => $v !== null) + ['evidence_refs' => $refs];
        $text = json_encode($record, JSON_UNESCAPED_UNICODE) ?: '';
        foreach (MarketResearchOutputValidator::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                throw new MarketResearchException('market_research_secret_detected', 'Lý do chứa thứ giống thông tin đăng nhập. Xóa rồi gửi lại.', 422);
            }
        }

        return $record;
    }

    /**
     * What is stored of each source, for the number check: the collected input for SYS-*, rows and excerpts otherwise.
     *
     * @return array<string, mixed> source ref => content
     */
    private function sourceEvidence(object $session): array
    {
        $input = $this->decode($session->input_snapshot) ?: [];
        $sites = array_column((array) ($input['sites'] ?? []), null, 'site_id');
        $out = [];
        foreach ($this->db()->table('seo_market_research_sources')->where('session_id', $session->id)->get(['ref', 'title', 'excerpt', 'payload']) as $s) {
            $collected = match (true) {
                $s->ref === 'SYS-INDUSTRY' => $input['industry_context'] ?? null,
                preg_match('/^SYS-[A-Z]+-(\d+)$/', (string) $s->ref, $m) === 1 => $sites[(int) $m[1]] ?? null,
                default => null,
            };
            $out[(string) $s->ref] = [$s->title, $s->excerpt, $this->decode($s->payload), $collected];
        }

        return $out;
    }

    /**
     * Stores summaries rewritten from the CURRENT findings of a draft (after a re-audit changed some of them). Only
     * stale ones are taken; the replaced texts stay in the decision log. The caller names the draft version it read
     * (draft_hash), and every number must be stated by a current finding, so a summary never carries an old figure.
     * `without` = active findings the Agent withdrew and the Owner has not ruled on: the text leaves them out, so their
     * numbers do not count as stated. `rewrite` = sections to replace although no finding version changed.
     *
     * @param  array<string, mixed>  $input  {draft_hash, summary, sections: {section: string|null}, rewrite?: list<string>, without?: list<string>, provider?, model?}
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function syncSummary(string $ref, int $ownerId, array $scope, int $actorId, array $input): array
    {
        $this->assertReady();
        $id = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $input): int {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', 'Chỉ cập nhật tóm tắt của bản nháp đang chờ duyệt (hiện tại: '.$row->status.').', 409);
            }
            $hash = $this->draftHash($row);
            if (! hash_equals($hash, (string) ($input['draft_hash'] ?? ''))) {
                throw new MarketResearchException('market_research_draft_changed', 'Bản nháp đã thay đổi sau khi đọc. Đọc lại các phát hiện rồi viết tóm tắt.', 409, ['draft_hash' => $hash]);
            }
            $content = $this->sessionContent($row);
            $state = $content['summary_state'];
            $names = static fn (mixed $v): array => is_array($v) ? array_values(array_unique(array_filter($v, 'is_string'))) : [];
            $active = [];
            foreach ($content['sections'] as $k => $data) {
                foreach ($data['findings'] as $f) {
                    $active[] = $k.'/'.$f['key'];
                }
            }
            $without = $names($input['without'] ?? null);
            if (array_diff($without, $active) !== [] || array_diff($names($input['rewrite'] ?? null), array_keys($content['sections'])) !== []) {
                throw new MarketResearchException('market_research_summary_invalid', 'Phát hiện hoặc mục không thuộc bản nháp hiện tại.', 422);
            }
            sort($without);
            $rewrite = array_values(array_unique([...$state['stale'], ...$names($input['rewrite'] ?? null)]));
            if ($rewrite === [] && $state['overall'] !== 'stale') {
                throw new MarketResearchException('market_research_summary_current', 'Tóm tắt đang khớp với các phát hiện hiện tại.', 409);
            }
            $clean = static fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, MarketResearchContract::LIMITS['summary_chars']) : null;
            $usable = static fn (array $findings): string => implode("\n", array_map(static fn (array $f): string => (string) $f['statement'], array_filter($findings, static fn (array $f): bool => $f['claim_type'] !== 'missing_evidence')));
            $summary = $clean($input['summary'] ?? null);
            if ($summary === null) {
                throw new MarketResearchException('market_research_summary_invalid', 'Thiếu tóm tắt chung.', 422);
            }
            $given = is_array($input['sections'] ?? null) ? $input['sections'] : [];
            $sections = $statements = [];
            foreach ($content['sections'] as $k => $data) {
                $statements[$k] = $usable(array_filter($data['findings'], static fn (array $f): bool => ! in_array($k.'/'.$f['key'], $without, true)));
                $sections[$k] = in_array($k, $rewrite, true) ? $clean($given[$k] ?? null) : $data['summary'];
            }
            $checks = ['summary' => [$summary, implode("\n", $statements)]];
            foreach ($rewrite as $k) {
                $checks[$k] = [(string) $sections[$k], $statements[$k]];
            }
            foreach ($checks as $where => [$text, $source]) {
                $unknown = self::numbersNotIn($text, $source);
                if ($unknown !== []) {
                    throw new MarketResearchException('market_research_summary_invalid', 'Tóm tắt có số không nằm trong phát hiện hiện tại.', 422, ['where' => $where, 'numbers' => $unknown]);
                }
                foreach (MarketResearchOutputValidator::SECRET_PATTERNS as $pattern) {
                    if (preg_match($pattern, $text) === 1) {
                        throw new MarketResearchException('market_research_secret_detected', 'Tóm tắt chứa thứ giống thông tin đăng nhập.', 422);
                    }
                }
            }
            $draft = (int) ($row->draft_revision ?? 0) + 1;
            $this->decision((int) $row->id, null, 'summary_revised', $actorId, null, null, [
                'attempt' => (int) $row->attempt, 'draft_revision' => $draft, 'summary' => $summary, 'sections' => $sections,
                'summary_basis' => $this->summaryBasis($this->findingRows((int) $row->id)), 'rewritten' => $rewrite, 'without' => $without,
                'replaced' => $this->summarySet($row), 'provider' => mb_substr((string) ($input['provider'] ?? ''), 0, 64), 'model' => mb_substr((string) ($input['model'] ?? ''), 0, 120),
            ]);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['draft_revision' => $draft, 'updated_at' => now()]);

            return (int) $row->id;
        });

        return $this->present($this->sessionById($id), $scope);
    }

    /** @return list<string> numbers of a text that the source text does not state literally */
    private static function numbersNotIn(string $text, string $source): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $m);

        return array_values(array_unique(array_filter($m[0], static fn (string $n): bool => preg_match('/(?<![\d.,])'.preg_quote($n, '/').'(?!\d|[.,]\d)/u', $source) !== 1)));
    }

    private function findingRows(int $sessionId): \Illuminate\Support\Collection
    {
        return $this->db()->table('seo_market_research_findings')->where('session_id', $sessionId)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Which finding versions a summary was written from: section => fingerprint.
     *
     * @param  iterable<object>  $findings
     * @return array<string, string>
     */
    private function summaryBasis(iterable $findings): array
    {
        $parts = array_fill_keys(array_keys(MarketResearchContract::SECTIONS), []);
        foreach ($findings as $f) {
            $parts[$f->section][] = $f->finding_key.':'.(int) ($f->revision ?? 1).':'.($f->status ?? 'active');
        }

        return array_map(static function (array $p): string {
            sort($p);

            return substr(hash('sha256', implode(',', $p)), 0, 16);
        }, $parts);
    }

    /**
     * Latest stored summaries of the current attempt: the last sync, else what the agent submitted.
     *
     * @return array{summary: ?string, sections: array<string, ?string>, basis: ?array<string, string>, without?: list<string>}
     */
    private function summarySet(object $row): array
    {
        $last = $this->db()->table('seo_market_research_decisions')->where('session_id', $row->id)->where('decision', 'summary_revised')->orderByDesc('id')->first();
        $sync = $last !== null ? ($this->decode($last->context) ?: []) : [];
        if ((int) ($sync['attempt'] ?? 0) === (int) $row->attempt) {
            return ['summary' => $sync['summary'] ?? null, 'sections' => (array) ($sync['sections'] ?? []), 'basis' => (array) ($sync['summary_basis'] ?? []), 'without' => (array) ($sync['without'] ?? [])];
        }
        $out = $this->decode($row->agent_output) ?: [];

        return ['summary' => $out['summary'] ?? null, 'sections' => array_map(static fn ($d): ?string => $d['summary'] ?? null, (array) ($out['sections'] ?? [])), 'basis' => isset($out['summary_basis']) ? (array) $out['summary_basis'] : null];
    }

    /**
     * Summaries that still describe the current findings. A stale one is left out (its text stays in the history):
     * no reader, report or later step gets a conclusion the findings no longer carry.
     *
     * @param  iterable<object>  $findings
     * @return array{summary: ?string, sections: array<string, ?string>, state: array{overall: string, stale: list<string>, without: list<string>}}
     */
    private function currentSummaries(object $row, iterable $findings): array
    {
        $set = $this->summarySet($row);
        $now = $this->summaryBasis($findings);
        $stale = [];
        if ($set['basis'] !== null) {
            $stale = array_keys(array_filter($now, static fn (string $h, string $k): bool => ($set['basis'][$k] ?? null) !== $h, ARRAY_FILTER_USE_BOTH));
        } else {
            // Submitted before the basis was recorded: any accepted re-audit since then outdates the text.
            foreach ($findings as $f) {
                if (str_starts_with((string) ($f->last_event ?? ''), 'reaudit_') && ! in_array($f->section, $stale, true)) {
                    $stale[] = $f->section;
                }
            }
        }

        return [
            'summary' => $stale === [] ? $set['summary'] : null,
            'sections' => array_map(static fn (string $k): ?string => in_array($k, $stale, true) ? null : ($set['sections'][$k] ?? null), array_combine(array_keys($now), array_keys($now))),
            'state' => ['overall' => $stale === [] ? 'current' : 'stale', 'stale' => array_values($stale), 'without' => array_values($set['without'] ?? [])],
        ];
    }

    /**
     * Sections of an approved document whose summary may not describe its findings. Documents written since the
     * summaries follow the findings say so themselves; an older one is judged by its finding revisions.
     *
     * @param  array<string, mixed>  $doc
     * @return array{overall: string, stale: list<string>}
     */
    private static function documentSummaryState(array $doc): array
    {
        if (isset($doc['summary_state'])) {
            return $doc['summary_state'];
        }
        $stale = ($doc['provenance']['derived_from_snapshot_ref'] ?? null) !== null
            ? array_keys((array) ($doc['sections'] ?? []))
            : array_values(array_unique(array_map(static fn (array $r): string => (string) $r['section'], array_filter((array) ($doc['finding_revisions'] ?? []), static fn ($r): bool => is_array($r) && isset($r['section']) && str_starts_with((string) ($r['last_event'] ?? ''), 'reaudit_')))));

        return ['overall' => $stale === [] ? 'current' : 'stale', 'stale' => $stale];
    }

    /**
     * Revision history of one draft finding (oldest first). Read-only; shown collapsed in Desktop.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function findingHistory(string $ref, int $ownerId, array $scope, int $findingId): array
    {
        $this->assertReady();
        $row = $this->session($ref, $ownerId, $scope);
        $finding = $this->db()->table('seo_market_research_findings')->where('session_id', $row->id)->where('id', $findingId)->first();
        if ($finding === null) {
            throw new MarketResearchException('market_research_finding_not_found', 'Không tìm thấy phát hiện trong phiên.', 404);
        }

        $revisions = $this->db()->table('seo_market_research_finding_revisions')->where('finding_id', $finding->id)->orderBy('id')->get();
        $names = $this->opinionAuthors($revisions->map(static fn ($r): array => ['actor_id' => $r->actor_id])->all());

        return [
            'session_ref' => $row->ref,
            'finding' => ['id' => (int) $finding->id, 'section' => $finding->section, 'key' => $finding->finding_key, 'revision' => (int) $finding->revision, 'status' => $finding->status],
            'revisions' => $revisions
                ->map(fn ($r): array => [
                    'revision' => (int) $r->revision,
                    'event' => $r->event,
                    'changed' => (bool) $r->changed,
                    'draft_revision' => (int) $r->draft_revision,
                    'status' => $r->status,
                    'claim_type' => $r->claim_type,
                    'evidence_basis' => $r->evidence_basis,
                    'confidence' => $r->confidence,
                    'statement' => $r->statement,
                    'evidence_refs' => $this->decode($r->evidence_refs) ?: [],
                    'audit' => $this->decode($r->audit),
                    'actor_id' => $r->actor_id !== null ? (int) $r->actor_id : null,
                    'actor_name' => $names[(int) $r->actor_id] ?? null,
                    'at' => (string) $r->created_at,
                ])->all(),
        ];
    }

    /**
     * Opens a new draft from the current approved snapshot of a cluster without touching the snapshot or its
     * session. Findings, sources and the original input are copied; the copy is in review immediately so the Owner
     * can re-audit findings and approve it as the next version. Refused while another session is open.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function openRevision(string $snapshotRef, int $ownerId, array $scope, int $actorId, ?string $note = null): array
    {
        $this->assertReady();
        $snap = $this->db()->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->first();
        if ($snap === null || ($ownerId > 0 && (int) $snap->owner_user_id !== $ownerId) || ! $this->inScope($snap, $scope)) {
            throw new MarketResearchException('market_research_snapshot_not_found', 'Không tìm thấy snapshot trong phạm vi của bạn.', 404);
        }
        if ($snap->superseded_at !== null) {
            throw new MarketResearchException('market_research_snapshot_superseded', 'Chỉ mở bản nháp mới từ snapshot hiện hành.', 409);
        }
        $source = $this->sessionById((int) $snap->session_id);
        $this->assertFullScope($source, $scope);
        $owner = (int) $snap->owner_user_id;
        $key = (string) $snap->industry_context_key;
        if (($open = $this->openSessionRow($owner, $key)) !== null) {
            throw new MarketResearchException('market_research_session_open', 'Cụm đang có phiên nghiên cứu mở ('.$open->ref.'). Hoàn tất hoặc hủy phiên đó trước.', 409, ['session_ref' => $open->ref]);
        }
        $ref = 'mr_'.strtolower((string) Str::ulid());
        $doc = $this->decode($snap->content) ?: [];
        try {
            $id = DB::connection(self::C)->transaction(function () use ($snap, $source, $owner, $key, $ref, $actorId, $note, $doc): int {
                $id = (int) $this->db()->table('seo_market_research_sessions')->insertGetId([
                    'ref' => $ref,
                    'owner_user_id' => $owner,
                    'industry_context_key' => $key,
                    'open_lock' => self::openLock($owner, $key),
                    'cluster_name' => $source->cluster_name,
                    'site_ids' => $snap->site_ids,
                    'status' => MarketResearchContract::STATUS_REVIEW,
                    'trigger' => 'revision',
                    'parent_snapshot_id' => $snap->id,
                    'derived_from_snapshot_id' => $snap->id,
                    'attempt' => 1,
                    'draft_revision' => 0,
                    'research_language' => $source->research_language,
                    'research_market' => $source->research_market,
                    'input_snapshot' => $source->input_snapshot,
                    'input_hash' => $source->input_hash,
                    'industry_core_revision_id' => $snap->industry_core_revision_id,
                    'capabilities' => $source->capabilities,
                    'agent_output' => $source->agent_output,
                    'validation' => $source->validation,
                    'requested_by' => $actorId,
                    'collected_at' => $source->collected_at,
                    'submitted_at' => now(),
                    'review_note' => $note !== null ? mb_substr($note, 0, 2000) : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($this->db()->table('seo_market_research_sources')->where('session_id', $source->id)->orderBy('id')->get() as $src) {
                    $copy = (array) $src;
                    unset($copy['id']);
                    $this->db()->table('seo_market_research_sources')->insert(['session_id' => $id, 'created_at' => now(), 'updated_at' => now()] + $copy);
                }
                // Findings come from the approved document (what the Owner approved), not from mutable rows.
                $position = 0;
                foreach ((array) ($doc['sections'] ?? []) as $section => $data) {
                    foreach ((array) ($data['findings'] ?? []) as $f) {
                        $fid = (int) $this->db()->table('seo_market_research_findings')->insertGetId([
                            'session_id' => $id,
                            'section' => $section,
                            'finding_key' => (string) $f['key'],
                            'claim_type' => (string) $f['claim_type'],
                            'evidence_basis' => $f['evidence_basis'] ?? null,
                            'confidence' => $f['confidence'] ?? null,
                            'statement' => (string) $f['statement'],
                            'evidence_refs' => $this->json($f['evidence_refs'] ?? []),
                            'site_ids' => $this->json($f['site_ids'] ?? []),
                            'data' => $this->json(array_filter(['data' => $f['data'] ?? null, 'missing' => $f['missing'] ?? null, 'derived_from' => ['snapshot_ref' => $snap->ref, 'finding_id' => $f['id'] ?? null, 'revision' => $f['revision'] ?? null]], static fn ($v): bool => $v !== null)),
                            'position' => $position++,
                            'revision' => 1,
                            'status' => 'active',
                            'last_event' => 'derived',
                            'updated_by' => $actorId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $this->appendRevision($this->db()->table('seo_market_research_findings')->where('id', $fid)->first(), 'derived', true, 0, $actorId, null);
                    }
                }
                $this->carryOpinions($source, $id);
                // The draft starts from the approved text, its summaries included; one that was already outdated is dropped.
                $output = $this->decode($source->agent_output) ?: [];
                $state = self::documentSummaryState($doc);
                $output['summary'] = $state['overall'] === 'stale' ? null : ($doc['summary'] ?? null);
                foreach ((array) ($doc['sections'] ?? []) as $section => $data) {
                    $output['sections'][$section] = ['label' => $data['label'] ?? null, 'summary' => in_array($section, $state['stale'], true) ? null : ($data['summary'] ?? null)];
                }
                $basis = $this->summaryBasis($this->findingRows($id));
                $output['summary_basis'] = array_diff_key($basis, array_flip($state['stale']));
                $this->db()->table('seo_market_research_sessions')->where('id', $id)->update(['agent_output' => $this->json($output)]);
                $this->decision($id, null, 'revision_opened', $actorId, $note, null, ['from_snapshot' => $snap->ref, 'version' => (int) $snap->version]);

                return $id;
            });
        } catch (\Illuminate\Database\QueryException $e) {
            $open = $this->openSessionRow($owner, $key);
            if ($open === null) {
                throw $e;
            }
            throw new MarketResearchException('market_research_session_open', 'Cụm đang có phiên nghiên cứu mở ('.$open->ref.').', 409, ['session_ref' => $open->ref]);
        }
        Log::info('market_research.revision.opened', ['ref' => $ref, 'from' => $snap->ref]);

        return $this->present($this->sessionById($id), $scope);
    }

    /**
     * Upserts the normalized agent findings of a (re)submission. Returns how many findings changed.
     *
     * @param  array<string, array<string, mixed>>  $sections
     */
    private function upsertFindings(int $sessionId, array $sections, int $actorId, bool $resubmission): int
    {
        $existing = [];
        foreach ($this->db()->table('seo_market_research_findings')->where('session_id', $sessionId)->lockForUpdate()->get() as $f) {
            $existing[$f->section.'/'.$f->finding_key] = $f;
        }
        $draft = (int) ($this->db()->table('seo_market_research_sessions')->where('id', $sessionId)->value('draft_revision') ?? 0);
        $changed = 0;
        $seen = [];
        $position = 0;
        foreach ($sections as $section => $data) {
            foreach ($data['findings'] as $f) {
                $k = $section.'/'.$f['key'];
                $seen[$k] = true;
                $content = [
                    'claim_type' => $f['claim_type'],
                    'evidence_basis' => $f['evidence_basis'] ?? null,
                    'confidence' => $f['confidence'],
                    'statement' => $f['statement'],
                    'evidence_refs' => $this->json($f['evidence_refs']),
                    'site_ids' => $this->json($f['site_ids']),
                    'data' => $this->json(array_filter(['data' => $f['data'], 'missing' => $f['missing']], static fn ($v): bool => $v !== null)),
                ];
                $old = $existing[$k] ?? null;
                if ($old === null) {
                    $id = (int) $this->db()->table('seo_market_research_findings')->insertGetId(['session_id' => $sessionId, 'section' => $section, 'finding_key' => $f['key'], 'position' => $position++, 'revision' => 1, 'status' => 'active', 'last_event' => 'created', 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now()] + $content);
                    $this->appendRevision($this->db()->table('seo_market_research_findings')->where('id', $id)->first(), 'created', true, $draft + ($resubmission ? 1 : 0), $actorId, null);
                    $changed++;

                    continue;
                }
                $same = $old->status === 'active';
                foreach ($content as $col => $val) {
                    $same = $same && (string) ($old->{$col} ?? '') === (string) ($val ?? '');
                }
                if ($same) {
                    $this->db()->table('seo_market_research_findings')->where('id', $old->id)->update(['position' => $position++]);

                    continue;
                }
                $this->db()->table('seo_market_research_findings')->where('id', $old->id)->update($content + ['position' => $position++, 'revision' => (int) $old->revision + 1, 'status' => 'active', 'withdrawn_at' => null, 'last_event' => 'agent_resubmit', 'updated_by' => $actorId, 'updated_at' => now()]);
                $this->appendRevision($this->db()->table('seo_market_research_findings')->where('id', $old->id)->first(), 'agent_resubmit', true, $draft + 1, $actorId, null);
                $changed++;
            }
        }
        foreach ($existing as $k => $old) {
            if (isset($seen[$k]) || $old->status !== 'active') {
                continue;
            }
            $this->db()->table('seo_market_research_findings')->where('id', $old->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now(), 'revision' => (int) $old->revision + 1, 'last_event' => 'agent_dropped', 'updated_by' => $actorId, 'updated_at' => now()]);
            $this->appendRevision($this->db()->table('seo_market_research_findings')->where('id', $old->id)->first(), 'agent_dropped', true, $draft + 1, $actorId, null);
            $changed++;
        }

        return $changed;
    }

    /** @param array<string, mixed>|null $audit */
    private function appendRevision(object $finding, string $event, bool $changed, int $draftRevision, ?int $actorId, ?array $audit): void
    {
        $this->db()->table('seo_market_research_finding_revisions')->insert([
            'finding_id' => $finding->id,
            'session_id' => $finding->session_id,
            'revision' => (int) $finding->revision,
            'event' => $event,
            'changed' => $changed,
            'draft_revision' => $draftRevision,
            'section' => $finding->section,
            'finding_key' => $finding->finding_key,
            'status' => $finding->status ?? 'active',
            'claim_type' => $finding->claim_type,
            'evidence_basis' => $finding->evidence_basis,
            'confidence' => $finding->confidence,
            'statement' => $finding->statement,
            'evidence_refs' => $finding->evidence_refs,
            'site_ids' => $finding->site_ids,
            'data' => $finding->data,
            'audit' => $audit !== null ? $this->json($audit) : null,
            'actor_id' => $actorId,
            'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $input */
    private function findingForUpdate(int $sessionId, array $input): object
    {
        $q = $this->db()->table('seo_market_research_findings')->where('session_id', $sessionId);
        if (isset($input['finding_id']) && is_numeric($input['finding_id'])) {
            $q->where('id', (int) $input['finding_id']);
        } else {
            [$section, $key] = array_pad(explode('/', (string) ($input['finding'] ?? ''), 2), 2, '');
            $q->where('section', $section)->where('finding_key', $key);
        }
        $row = $q->lockForUpdate()->first();
        if ($row === null) {
            throw new MarketResearchException('market_research_finding_not_found', 'Không tìm thấy phát hiện trong bản nháp.', 404);
        }

        return $row;
    }

    private function findingByKey(int $sessionId, string $finding): ?object
    {
        [$section, $key] = array_pad(explode('/', $finding, 2), 2, '');

        return $this->db()->table('seo_market_research_findings')->where('session_id', $sessionId)->where('section', $section)->where('finding_key', $key)->first();
    }

    /**
     * The audit that caused a revision, as stored in history (bounded, no secrets).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function auditRecord(array $input): array
    {
        $clip = static fn (mixed $v, int $n): ?string => is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim((string) $v), 0, $n) : null;
        $record = array_filter([
            'audit_ref' => $clip($input['audit_ref'] ?? null, 64),
            'verdict' => $clip($input['verdict'] ?? null, 24),
            'objection' => $clip($input['objection'] ?? null, 4000),
            'reasoning' => $clip($input['reasoning'] ?? null, 4000),
            'provider' => $clip($input['provider'] ?? null, 64),
            'model' => $clip($input['model'] ?? null, 120),
            // Who decided: auto = the Agent narrowed its own claim (Auto Allow), owner = the Owner applied it.
            'decision_source' => in_array($input['decision_source'] ?? null, ['auto', 'owner'], true) ? $input['decision_source'] : null,
            'audited_at' => $clip($input['audited_at'] ?? null, 40),
            'untraced_numbers' => array_slice(array_values(array_map('strval', array_filter((array) ($input['untraced_numbers'] ?? []), 'is_scalar'))), 0, 30) ?: null,
            'evidence' => array_slice(array_values(array_map(static fn ($e): array => array_filter([
                'ref' => is_array($e) ? mb_substr((string) ($e['ref'] ?? ''), 0, 64) : null,
                'title' => is_array($e) && isset($e['title']) ? mb_substr((string) $e['title'], 0, 300) : null,
                'url' => is_array($e) && isset($e['url']) ? mb_substr((string) $e['url'], 0, 2048) : null,
                'date' => is_array($e) && isset($e['retrieved_at']) ? mb_substr((string) $e['retrieved_at'], 0, 40) : (is_array($e) && isset($e['date']) ? mb_substr((string) $e['date'], 0, 40) : null),
            ], static fn ($v): bool => $v !== null && $v !== ''), array_filter((array) ($input['evidence'] ?? []), 'is_array'))), 0, 30) ?: null,
        ], static fn ($v): bool => $v !== null);
        $text = json_encode($record, JSON_UNESCAPED_UNICODE) ?: '';
        foreach (MarketResearchOutputValidator::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                throw new MarketResearchException('market_research_secret_detected', 'Nội dung audit chứa thứ giống thông tin đăng nhập. Xóa rồi gửi lại.', 422);
            }
        }

        return $record;
    }

    /**
     * Validates a revised finding against the evidence discipline of the agent contract and imports new evidence
     * items as session sources (origin review). Returns the finding columns to write.
     *
     * @param  array<string, mixed>  $revised
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function revisedContent(object $session, object $finding, array $revised, array $input): array
    {
        $claim = (string) ($revised['claim_type'] ?? $finding->claim_type);
        $statement = trim((string) ($revised['statement'] ?? ''));
        $confidence = $revised['confidence'] ?? $finding->confidence;
        if (! array_key_exists($claim, MarketResearchContract::CLAIM_TYPES)) {
            throw new MarketResearchException('market_research_audit_invalid', 'claim_type không hợp lệ.', 422);
        }
        if ($statement === '') {
            throw new MarketResearchException('market_research_audit_invalid', 'revised.statement là bắt buộc.', 422);
        }
        if ($confidence !== null && ! in_array($confidence, MarketResearchContract::CONFIDENCE, true)) {
            throw new MarketResearchException('market_research_audit_invalid', 'confidence phải là high|medium|low.', 422);
        }
        $refs = array_values(array_unique(array_filter(array_map(static fn ($r): string => trim((string) $r), (array) ($revised['evidence_refs'] ?? $input['evidence_refs'] ?? [])), static fn (string $r): bool => $r !== '')));
        $siteIds = $this->decode($finding->site_ids) ?: [];

        // Known sources of the session plus the evidence items the audit brings in.
        $sources = [];
        foreach ($this->sourceRows((int) $session->id, ['agent', 'import', 'system', 'review']) as $s) {
            $sources[$s['ref']] = $s;
        }
        $incoming = [];
        foreach ((array) ($input['evidence'] ?? []) as $e) {
            if (! is_array($e) || ! isset($e['ref'])) {
                continue;
            }
            $r = (string) $e['ref'];
            if (isset($sources[$r]) || ! in_array($r, $refs, true)) {
                continue;
            }
            if (preg_match(self::AUDIT_EVIDENCE_REF, $r) !== 1) {
                throw new MarketResearchException('market_research_evidence_invalid', 'Ref bằng chứng '.$r.' không hợp lệ.', 422);
            }
            $incoming[$r] = $this->reviewSource($e);
        }
        $active = [];
        foreach ($this->db()->table('seo_market_research_findings')->where('session_id', $session->id)->where('status', 'active')->get(['section', 'finding_key']) as $f) {
            $active[$f->section.'/'.$f->finding_key] = true;
        }
        $sourceRefs = [];
        foreach ($refs as $r) {
            if (str_contains($r, '/')) {
                if (! isset($active[$r]) || $r === $finding->section.'/'.$finding->finding_key) {
                    throw new MarketResearchException('market_research_evidence_invalid', 'Tham chiếu phát hiện '.$r.' không có trong báo cáo hiện hành.', 422);
                }

                continue;
            }
            if (! isset($sources[$r]) && ! isset($incoming[$r])) {
                throw new MarketResearchException('market_research_evidence_invalid', 'Ref bằng chứng '.$r.' không có trong phiên và không kèm dữ liệu nguồn.', 422);
            }
            $sourceRefs[] = $r;
        }
        $all = $sources + $incoming;
        $internal = array_values(array_filter($sourceRefs, static fn (string $r): bool => in_array($all[$r]['source_type'] ?? '', MarketResearchContract::INTERNAL_SOURCE_TYPES, true)));
        $external = array_values(array_diff($sourceRefs, $internal));
        $basis = $sourceRefs === [] ? ($refs !== [] ? 'findings' : 'none') : ($internal === [] ? 'external' : ($external === [] ? 'internal' : 'mixed'));
        $promotion = self::CLAIM_STRENGTH[$claim] > (self::CLAIM_STRENGTH[$finding->claim_type] ?? 0);

        if ($claim === 'verified_fact') {
            $verifiable = array_values(array_filter($sourceRefs, static fn (string $r): bool => ($all[$r]['verifiable'] ?? false) === true));
            if ($verifiable === []) {
                throw new MarketResearchException('market_research_evidence_insufficient', 'verified_fact cần ít nhất một nguồn có URL và ngày truy xuất (báo cáo Owner dán và tham chiếu phát hiện khác không đủ). Phát hiện giữ nguyên.', 422, ['finding' => $finding->section.'/'.$finding->finding_key]);
            }
            if ($siteIds === [] && array_filter($verifiable, static fn (string $r): bool => ! in_array($all[$r]['source_type'] ?? '', MarketResearchContract::INTERNAL_SOURCE_TYPES, true)) === []) {
                throw new MarketResearchException('market_research_evidence_insufficient', 'Phát hiện cấp thị trường cần nguồn bên ngoài; dữ liệu GSC/website chỉ xác minh các website của bạn. Phát hiện giữ nguyên.', 422, ['finding' => $finding->section.'/'.$finding->finding_key]);
            }
            if (array_filter((array) ($input['untraced_numbers'] ?? []), 'is_scalar') !== []) {
                throw new MarketResearchException('market_research_evidence_insufficient', 'Kết luận có số liệu không truy được về nguồn; không thể nâng thành dữ kiện. Phát hiện giữ nguyên.', 422, ['untraced_numbers' => array_values((array) $input['untraced_numbers'])]);
            }
        }
        if ($claim === 'inference' && $refs === []) {
            throw new MarketResearchException('market_research_evidence_insufficient', 'inference cần trích nguồn hoặc phát hiện làm cơ sở.', 422);
        }
        if ($promotion && $claim !== 'assumption' && $sourceRefs !== [] && array_filter($sourceRefs, static fn (string $r): bool => ! isset($all[$r]) || ! str_starts_with($r, 'RPT-')) === []) {
            throw new MarketResearchException('market_research_evidence_insufficient', 'Chỉ có báo cáo Owner dán (chưa xác minh): không đủ để nâng mức bằng chứng. Phát hiện giữ nguyên.', 422);
        }
        $extra = $this->decode($finding->data) ?: [];
        if ($claim === 'missing_evidence') {
            $what = trim((string) ($revised['missing_what'] ?? ($extra['missing']['what'] ?? '')));
            $extra['missing'] = ['what' => $what !== '' ? mb_substr($what, 0, 500) : mb_substr($statement, 0, 500)] + (array) ($extra['missing'] ?? []);
        } else {
            unset($extra['missing']);
        }
        foreach ($incoming as $r => $src) {
            $this->insertSource((int) $session->id, $src);
        }

        return [
            'claim_type' => $claim,
            'statement' => mb_substr($statement, 0, 2000),
            'confidence' => $confidence,
            'evidence_refs' => $this->json($refs),
            'evidence_basis' => $basis,
            'data' => $this->json($extra),
        ];
    }

    /**
     * A re-audit evidence item turned into a session source (origin review). Report text pasted by the Owner (RPT-)
     * is stored unverified: no URL/date, so it can never back a verified fact.
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private function reviewSource(array $e): array
    {
        $ref = (string) $e['ref'];
        $url = isset($e['url']) && is_string($e['url']) && preg_match('#^https?://#i', $e['url']) === 1 && filter_var($e['url'], FILTER_VALIDATE_URL) !== false ? $e['url'] : null;
        $type = match (true) {
            str_starts_with($ref, 'SERP-') => 'serp',
            str_starts_with($ref, 'TRD-'), str_starts_with($ref, 'API-') => 'tool',
            str_starts_with($ref, 'EXT-') => 'web',
            default => 'manual',
        };
        $retrieved = null;
        $rawDate = $e['retrieved_at'] ?? $e['date'] ?? null;
        if (! str_starts_with($ref, 'RPT-') && is_string($rawDate) && trim($rawDate) !== '') {
            try {
                $at = \Illuminate\Support\Carbon::parse($rawDate);
                $retrieved = $at->greaterThan(now()->addDay()) ? null : $at->toIso8601String();
            } catch (\Throwable) {
                $retrieved = null;
            }
        }
        if (str_starts_with($ref, 'RPT-')) {
            $url = null;
        }

        return [
            'ref' => $ref,
            'origin' => 'review',
            'source_type' => $type,
            'tool' => isset($e['tool']) ? (string) $e['tool'] : ($type === 'serp' ? 'serpapi' : null),
            'capability' => $type === 'serp' ? 'serp_snapshot' : ($type === 'tool' && str_starts_with($ref, 'TRD-') ? 'trend_tool' : null),
            'url' => $url,
            'title' => isset($e['title']) ? (string) $e['title'] : null,
            'publisher' => isset($e['publisher']) ? (string) $e['publisher'] : null,
            'retrieved_at' => $retrieved,
            'excerpt' => isset($e['excerpt']) ? mb_substr((string) $e['excerpt'], 0, MarketResearchContract::LIMITS['excerpt_chars']) : null,
            // Same rule as session sources: dated and locatable. Never true for a pasted report.
            'verifiable' => $retrieved !== null && $url !== null,
        ];
    }

    // ---------------------------------------------------------------- reads

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function show(string $ref, int $ownerId, array $scope): array
    {
        $this->assertReady();

        return $this->present($this->session($ref, $ownerId, $scope), $scope);
    }

    /**
     * Sessions and snapshots of one cluster, newest first.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function history(int $ownerId, array $scope, ?int $siteId, ?string $key): array
    {
        $this->assertReady();
        $cluster = $this->clusters->cluster($ownerId, $scope, $siteId, $key);
        if ($cluster === null) {
            throw new MarketResearchException('market_research_cluster_required', 'Không xác định được cụm website (Industry Context).', 404);
        }
        $owner = $cluster['owner_id'];
        $k = $cluster['industry_context_key'];
        $sessions = $this->db()->table('seo_market_research_sessions')->where('owner_user_id', $owner)->where('industry_context_key', $k)->orderByDesc('id')->limit(100)->get();
        $snapshots = $this->db()->table('seo_market_research_snapshots')->where('owner_user_id', $owner)->where('industry_context_key', $k)->orderByDesc('version')->limit(100)->get();

        return [
            'cluster' => ['industry_context_key' => $k, 'name' => $cluster['name'], 'site_ids' => $cluster['site_ids']],
            'current_snapshot' => ($cur = $snapshots->first(fn ($s) => $s->superseded_at === null)) !== null ? $this->presentSnapshot($cur, false) : null,
            'snapshots' => $snapshots->map(fn ($s): array => $this->presentSnapshot($s, false))->all(),
            'sessions' => $sessions->map(fn ($s): array => [
                'session_ref' => $s->ref,
                'status' => $s->status,
                'trigger' => $s->trigger,
                'attempt' => (int) $s->attempt,
                'created_at' => (string) $s->created_at,
                'submitted_at' => $s->submitted_at,
                'decided_at' => $s->decided_at,
            ])->all(),
        ];
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function snapshot(string $snapshotRef, int $ownerId, array $scope, bool $compact = false): array
    {
        $this->assertReady();
        $row = $this->db()->table('seo_market_research_snapshots')->where('ref', $snapshotRef)->first();
        if ($row === null || ($ownerId > 0 && (int) $row->owner_user_id !== $ownerId) || ! $this->inScope($row, $scope)) {
            throw new MarketResearchException('market_research_snapshot_not_found', 'Không tìm thấy snapshot trong phạm vi của bạn.', 404);
        }

        return $compact ? $this->compactContent($row) : $this->presentSnapshot($row, true);
    }

    /**
     * Compares two versions. Each ref is a snapshot ref (mrs_…) or a session ref (mr_…, its submitted result).
     * With only $targetRef, the base is the snapshot current at that time (the parent for a session).
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function compare(?string $baseRef, string $targetRef, int $ownerId, array $scope): array
    {
        $this->assertReady();
        [$target, $targetLabel, $targetRow] = $this->contentByRef($targetRef, $ownerId, $scope);
        if ($baseRef === null || $baseRef === '') {
            $parentId = str_starts_with($targetRef, 'mrs_')
                ? $this->db()->table('seo_market_research_snapshots')->where('superseded_by_snapshot_id', $targetRow->id)->value('ref')
                : ($targetRow->parent_snapshot_id !== null ? $this->db()->table('seo_market_research_snapshots')->where('id', $targetRow->parent_snapshot_id)->value('ref') : null);
            if ($parentId === null) {
                return ['base' => null, 'target' => $targetLabel, 'has_changes' => null, 'note' => 'Chưa có phiên bản trước để so sánh.'];
            }
            $baseRef = (string) $parentId;
        }
        [$base, $baseLabel, $baseRow] = $this->contentByRef($baseRef, $ownerId, $scope);
        if ((string) $baseRow->industry_context_key !== (string) $targetRow->industry_context_key) {
            throw new MarketResearchException('market_research_compare_mismatch', 'Chỉ so sánh các phiên bản cùng một cụm.', 422);
        }

        return $this->comparator->compare($base, $target, ['base' => $baseLabel, 'target' => $targetLabel]);
    }

    /** Current approved snapshot row for an Owner cluster (null when none). */
    public function currentSnapshotRow(int $ownerId, string $key): ?object
    {
        return $this->db()->table('seo_market_research_snapshots')
            ->where('owner_user_id', $ownerId)->where('industry_context_key', $key)
            ->whereNull('superseded_at')->orderByDesc('version')->first();
    }

    /** Latest open session for a cluster (null when none). */
    public function openSessionRow(int $ownerId, string $key): ?object
    {
        return $this->db()->table('seo_market_research_sessions')
            ->where('owner_user_id', $ownerId)->where('industry_context_key', $key)
            ->whereIn('status', MarketResearchContract::OPEN_STATUSES)->orderByDesc('id')->first();
    }

    /**
     * Compact, consumer-facing view of a snapshot.
     *
     * consumer 'analysis' (default: Website Direction, Master Strategy, Planning): only verified facts, inferences and
     * assumptions are analytical input, each with its claim type and usage rule. missing_evidence findings are NOT
     * input: they are listed separately under evidence_gaps (ids, so a decision that depends on one can be flagged).
     * Withdrawn findings never reach a snapshot. The 15-per-section cap applies after filtering.
     * consumer 'research' (the next research session): every finding, gaps included, so the agent can close them.
     *
     * @return array<string, mixed>
     */
    public function compactContent(object $snapshot, string $consumer = 'analysis'): array
    {
        $doc = $this->decode($snapshot->content) ?: [];
        $outdated = self::documentSummaryState($doc);
        $analysis = $consumer !== 'research';
        $order = array_keys(MarketResearchContract::CLAIM_TYPES);
        $sections = [];
        $gapItems = [];
        $bySection = [];
        foreach ((array) ($doc['sections'] ?? []) as $section => $data) {
            $findings = (array) ($data['findings'] ?? []);
            if ($analysis) {
                foreach ($findings as $f) {
                    if (($f['claim_type'] ?? null) === 'missing_evidence') {
                        $gapItems[] = array_filter(['id' => $section.'/'.($f['key'] ?? ''), 'section' => $section, 'key' => $f['key'] ?? null, 'statement' => isset($f['statement']) ? mb_substr((string) $f['statement'], 0, 300) : null, 'what' => $f['missing']['what'] ?? null, 'capability' => $f['missing']['capability'] ?? null], static fn ($v): bool => $v !== null);
                        $bySection[$section] = ($bySection[$section] ?? 0) + 1;
                    }
                }
                $findings = array_values(array_filter($findings, static fn (array $f): bool => in_array($f['claim_type'] ?? null, MarketResearchContract::ANALYTICAL_CLAIM_TYPES, true) && ($f['status'] ?? 'active') === 'active'));
            }
            usort($findings, static fn (array $a, array $b): int => array_search($a['claim_type'] ?? '', $order, true) <=> array_search($b['claim_type'] ?? '', $order, true));
            $sections[$section] = [
                'label' => $data['label'] ?? (MarketResearchContract::SECTIONS[$section] ?? $section),
                'summary' => in_array($section, $outdated['stale'], true) ? null : ($data['summary'] ?? null),
                'findings' => array_map(static fn (array $f): array => array_filter([
                    'key' => $f['key'] ?? null,
                    'statement' => $f['statement'] ?? null,
                    'claim_type' => $f['claim_type'] ?? null,
                    'confidence' => $f['confidence'] ?? null,
                    'evidence_basis' => $f['evidence_basis'] ?? null,
                    'site_ids' => ($f['site_ids'] ?? []) ?: null,
                    'evidence_refs' => ($f['evidence_refs'] ?? []) ?: null,
                    'missing' => ($f['claim_type'] ?? null) === 'missing_evidence' ? ($f['missing'] ?? null) : null,
                ], static fn ($v): bool => $v !== null), array_slice($findings, 0, 15)),
                'finding_count' => count($findings),
            ];
        }
        $capabilities = array_values((array) ($doc['unresolved_gaps']['capabilities'] ?? array_map(static fn (string $id): string => substr($id, 11), array_values(array_filter((array) ($doc['acknowledged_gaps'] ?? []), static fn ($id): bool => is_string($id) && str_starts_with($id, 'capability:'))))));
        $counts = $doc['claim_counts'] ?? null;

        $out = [
            'contract' => MarketResearchContract::COMPACT,
            'consumer' => $analysis ? 'analysis' : 'research',
            'snapshot_ref' => $snapshot->ref,
            'version' => (int) $snapshot->version,
            'snapshot_contract' => $doc['contract'] ?? $snapshot->schema_version ?? null,
            'industry_context_key' => $snapshot->industry_context_key,
            'site_ids' => $this->decode($snapshot->site_ids) ?: [],
            'research_date' => $doc['research_date'] ?? null,
            'approved_at' => $doc['approved_at'] ?? null,
            'content_hash' => $snapshot->content_hash,
            'superseded' => $snapshot->superseded_at !== null,
            'summary' => $outdated['overall'] === 'stale' ? null : ($doc['summary'] ?? null),
            'claim_counts' => $counts,
            'acknowledged_gaps' => $doc['acknowledged_gaps'] ?? [],
            'sections' => $sections,
            'sources' => array_map(static fn (array $s): array => array_filter(['ref' => $s['ref'] ?? null, 'source_type' => $s['source_type'] ?? null, 'url' => $s['url'] ?? null, 'title' => $s['title'] ?? null, 'retrieved_at' => $s['retrieved_at'] ?? null], static fn ($v): bool => $v !== null), array_slice((array) ($doc['sources'] ?? []), 0, 100)),
            'usage_rules' => [
                'verified_fact' => 'Dùng như dữ kiện, giữ nguồn.',
                'inference' => 'Dùng như nhận định, không trình bày là dữ kiện.',
                'assumption' => 'Chỉ dùng khi ghi rõ là giả định; giữ giới hạn của giả định, không đặt mục tiêu bắt buộc trên nó.',
                'missing_evidence' => $analysis
                    ? 'Không phải dữ liệu đầu vào phân tích. Chỉ liệt kê trong evidence_gaps; không suy diễn, không ước tính. Quyết định phụ thuộc trực tiếp vào một khoảng trống phải ghi id vào depends_on_gaps.'
                    : 'Không suy diễn số liệu cho mục này.',
                'internal_evidence' => 'evidence_basis=internal: dữ liệu GSC/website của chính các site, không phải quy mô thị trường.',
                'site_scope' => 'Có site_ids: chỉ áp dụng cho các website đó; không có: cấp thị trường.',
            ],
            'consumer_rules' => MarketResearchContract::consumerRules(),
        ];
        if ($analysis) {
            $out['analytical_input'] = ['claim_types' => MarketResearchContract::ANALYTICAL_CLAIM_TYPES, 'excluded' => ['missing_evidence', 'withdrawn']];
            $out['evidence_gaps'] = [
                'note' => 'Không phải phát hiện; không dùng làm đầu vào phân tích.',
                'count' => count($gapItems),
                'by_section' => $bySection,
                'capabilities' => $capabilities,
                'items' => array_slice($gapItems, 0, 60),
            ];
        }

        return $out;
    }

    /**
     * Gap ids of the CURRENT approved snapshot of a website's cluster: what a Master Strategy topic may name in
     * depends_on_gaps. Empty when the cluster has no approved research (a gap reference then means nothing);
     * null when Market Research cannot be read (callers keep their input unvalidated rather than drop it blindly).
     *
     * @return list<string>|null
     */
    public function currentGapIdsForSite(int $siteId): ?array
    {
        try {
            if (! self::ready()) {
                return null;
            }
            $site = $this->clusters->site($siteId);
            if ($site === null || $site['industry_context_key'] === null) {
                return [];
            }
            $snap = $this->currentSnapshotRow((int) $site['owner_id'], (string) $site['industry_context_key']);

            return $snap !== null ? $this->snapshotGapIds($snap) : [];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Gap ids (section/key) of a snapshot: the only values a decision may name in depends_on_gaps. @return list<string> */
    public function snapshotGapIds(object $snapshot): array
    {
        $doc = $this->decode($snapshot->content) ?: [];
        $ids = [];
        foreach ((array) ($doc['sections'] ?? []) as $section => $data) {
            foreach ((array) ($data['findings'] ?? []) as $f) {
                if (($f['claim_type'] ?? null) === 'missing_evidence') {
                    $ids[] = $section.'/'.($f['key'] ?? '');
                }
            }
        }

        return $ids;
    }

    // ---------------------------------------------------------------- presentation

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function present(object $row, array $scope = []): array
    {
        $content = $row->agent_output !== null ? $this->sessionContent($row) : null;
        $gaps = $content !== null ? $this->gaps($content) : [];
        $snapshot = $row->status === MarketResearchContract::STATUS_APPROVED
            ? $this->db()->table('seo_market_research_snapshots')->where('session_id', $row->id)->first() : null;
        $comparison = null;
        if ($content !== null && $row->status === MarketResearchContract::STATUS_REVIEW) {
            $current = $this->currentSnapshotRow((int) $row->owner_user_id, (string) $row->industry_context_key);
            if ($current !== null) {
                $comparison = $this->comparator->compare($this->decode($current->content) ?: [], $content, ['base' => ['snapshot_ref' => $current->ref, 'version' => (int) $current->version], 'target' => ['session_ref' => $row->ref]]);
            }
        }
        $change = $content !== null && $row->status === MarketResearchContract::STATUS_REVIEW ? $this->draftChange($row, $content) : null;
        $siteIds = $this->decode($row->site_ids) ?: [];
        $fullScope = $scope === [] || array_diff($siteIds, $scope) === [];
        $deciding = $content !== null && in_array($row->status, self::REVIEW_STATUSES, true);
        $acked = (int) ($row->acknowledged_attempt ?? 0) === (int) $row->attempt ? array_values(array_intersect($this->decode($row->acknowledged_gaps) ?: [], array_map(static fn (array $g): string => $g['id'], $gaps))) : [];

        return [
            'session' => [
                'session_ref' => $row->ref,
                'status' => $row->status,
                'trigger' => $row->trigger,
                'attempt' => (int) $row->attempt,
                'cluster' => ['industry_context_key' => $row->industry_context_key, 'name' => $row->cluster_name, 'site_ids' => $siteIds],
                'industry_core_revision_id' => $row->industry_core_revision_id !== null ? (int) $row->industry_core_revision_id : null,
                'parent_snapshot_ref' => $row->parent_snapshot_id !== null ? $this->db()->table('seo_market_research_snapshots')->where('id', $row->parent_snapshot_id)->value('ref') : null,
                'research_language' => $row->research_language,
                'research_market' => $row->research_market,
                'capabilities' => $this->decode($row->capabilities),
                'lease_expires_at' => $row->lease_expires_at,
                'review_note' => $row->review_note,
                'collected_at' => $row->collected_at,
                'submitted_at' => $row->submitted_at,
                'decided_at' => $row->decided_at,
                'created_at' => (string) $row->created_at,
            ],
            'result' => $content !== null ? [
                'research_date' => $content['research_date'],
                'summary' => $content['summary'],
                'summary_state' => $content['summary_state'],
                'claim_counts' => $content['claim_counts'],
                'sections' => $content['sections'],
                'withdrawn' => $this->withdrawnDetail($content['withdrawn']),
                'sources' => $content['sources'],
                'capabilities_used' => $content['capabilities_used'],
                'capabilities_missing' => $content['capabilities_missing'],
            ] : null,
            'imports' => $this->db()->table('seo_market_research_imports')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(static fn ($i): array => ['import_ref' => $i->ref, 'source_ref' => self::importSourceRef((string) $i->ref), 'dataset_id' => $i->dataset_id, 'vendor' => $i->vendor, 'dataset_type' => $i->dataset_type, 'subject' => $i->subject, 'tool' => $i->tool, 'label' => $i->label, 'row_count' => (int) $i->row_count, 'rows_stored' => (int) $i->rows_stored, 'collected_at' => $i->research_date])->all(),
            'gaps' => $gaps,
            'unresolved_gaps' => $content !== null ? self::unresolvedSummary($gaps) : null,
            'draft' => $content !== null ? ['draft_revision' => (int) ($row->draft_revision ?? 0), 'draft_hash' => $this->draftHash($row), 'derived_from_snapshot_ref' => ($row->derived_from_snapshot_id ?? null) !== null ? $this->db()->table('seo_market_research_snapshots')->where('id', $row->derived_from_snapshot_id)->value('ref') : null, 'revised_findings' => count(array_filter($content['finding_revisions'], static fn (array $r): bool => $r['revision'] > 1)), 'withdrawn_findings' => count($content['withdrawn'])] + ($change ?? []) : null,
            'validation' => $this->decode($row->validation),
            'review_decisions' => $content !== null ? $this->reviewDecisions((int) $row->id) : [],
            'opinions' => $content !== null ? $this->opinions($row) : [],
            // Warning only: figures the cited sources do not carry (or the Agent worked out itself).
            'number_warnings' => $deciding ? MarketResearchNumberTrace::check($content['sections'], $this->sourceEvidence($row)) : [],
            'comparison' => $comparison,
            'snapshot' => $snapshot !== null ? $this->presentSnapshot($snapshot, false) : null,
            'decisions' => $this->db()->table('seo_market_research_decisions')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(fn ($d): array => ['decision' => $d->decision, 'actor_id' => (int) $d->actor_id, 'note' => $d->note, 'acknowledged_gaps' => $this->decode($d->acknowledged_gaps), 'at' => (string) $d->created_at])->all(),
            'exports' => $this->db()->table('seo_market_research_exports')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(fn ($e): array => ['kind' => $e->kind, 'status' => $e->status, 'drive_path' => $e->drive_path, 'files' => $this->decode($e->files), 'error' => $e->error, 'exported_at' => $e->exported_at])->all(),
            'actions' => [
                'can_claim' => in_array($row->status, [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING], true),
                'can_import' => in_array($row->status, MarketResearchContract::OPEN_STATUSES, true),
                'can_approve' => $change !== null && $change['has_changes'] && $fullScope,
                'approval_mode' => 'single_version',
                'draft_hash' => $content !== null ? $this->draftHash($row) : null,
                'can_apply_audit' => $row->status === MarketResearchContract::STATUS_REVIEW && $fullScope,
                'can_record_decisions' => $deciding && $fullScope,
                // Also on the approved report in use: an opinion changes nothing in it.
                'can_save_opinions' => $content !== null && $fullScope && $this->takesOpinions($row),
                'can_restore_findings' => $row->status === MarketResearchContract::STATUS_REVIEW && $fullScope,
                // Legacy (deployed Desktop): no longer required; an empty list lets the old approval path proceed.
                'approve_requires_ack' => [],
                'gaps_hash' => $content !== null ? self::gapsHash(array_map(static fn (array $g): string => $g['id'], $gaps), (int) $row->attempt) : null,
                'acknowledged_gaps' => $acked,
                'can_request_changes' => $row->status === MarketResearchContract::STATUS_REVIEW,
                // Approved research is never edited: a new draft can be opened from the current snapshot.
                'can_open_revision' => $snapshot !== null && $snapshot->superseded_at === null && $fullScope,
                'can_cancel' => in_array($row->status, MarketResearchContract::OPEN_STATUSES, true),
                // A rejected session can be reopened for review in place (no agent run); refused server-side when stale.
                'can_reopen' => $row->status === MarketResearchContract::STATUS_REJECTED && $fullScope,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function presentSnapshot(object $row, bool $withContent): array
    {
        $out = [
            'snapshot_ref' => $row->ref,
            'version' => (int) $row->version,
            'industry_context_key' => $row->industry_context_key,
            'site_ids' => $this->decode($row->site_ids) ?: [],
            'industry_core_revision_id' => $row->industry_core_revision_id !== null ? (int) $row->industry_core_revision_id : null,
            'research_date' => $row->research_date,
            'schema_version' => $row->schema_version,
            'content_hash' => $row->content_hash,
            'approved_by' => (int) $row->approved_by,
            'approved_at' => (string) $row->approved_at,
            'current' => $row->superseded_at === null,
            'superseded_at' => $row->superseded_at,
            'superseded_by' => $row->superseded_by_snapshot_id !== null ? $this->db()->table('seo_market_research_snapshots')->where('id', $row->superseded_by_snapshot_id)->value('ref') : null,
            'integrity' => hash_equals((string) $row->content_hash, hash('sha256', (string) $row->content)) ? 'ok' : 'mismatch',
        ];
        if ($withContent) {
            $out['content'] = $this->decode($row->content);
        }

        return $out;
    }

    /**
     * Research content of a session: the CURRENT revision of every active finding (withdrawn findings are listed
     * apart and never counted), with all sources. Counts and gaps are recomputed here, so they always follow the
     * current revision.
     *
     * @return array<string, mixed>
     */
    public function sessionContent(object $row): array
    {
        $out = $this->decode($row->agent_output) ?: [];
        $findings = $this->findingRows((int) $row->id);
        $summaries = $this->currentSummaries($row, $findings);
        $sections = [];
        $counts = array_fill_keys(array_keys(MarketResearchContract::CLAIM_TYPES), 0);
        foreach (MarketResearchContract::SECTIONS as $section => $label) {
            $sections[$section] = ['label' => $label, 'summary' => $summaries['sections'][$section] ?? null, 'findings' => []];
        }
        $revisions = [];
        $withdrawn = [];
        foreach ($findings as $f) {
            $extra = $this->decode($f->data) ?: [];
            $status = $f->status ?? 'active';
            $revisions[] = ['id' => (int) $f->id, 'section' => $f->section, 'key' => $f->finding_key, 'revision' => (int) ($f->revision ?? 1), 'status' => $status, 'last_event' => $f->last_event ?? null];
            if ($status !== 'active') {
                $withdrawn[] = ['id' => (int) $f->id, 'section' => $f->section, 'key' => $f->finding_key, 'statement' => $f->statement, 'claim_type' => $f->claim_type, 'revision' => (int) ($f->revision ?? 1), 'last_event' => $f->last_event ?? null, 'withdrawn_at' => $f->withdrawn_at ?? null];

                continue;
            }
            $sections[$f->section]['findings'][] = [
                'id' => (int) $f->id,
                'revision' => (int) ($f->revision ?? 1),
                'key' => $f->finding_key,
                'statement' => $f->statement,
                'claim_type' => $f->claim_type,
                'evidence_basis' => $f->evidence_basis ?? null,
                'confidence' => $f->confidence,
                'evidence_refs' => $this->decode($f->evidence_refs) ?: [],
                'site_ids' => $this->decode($f->site_ids) ?: [],
                'missing' => $extra['missing'] ?? null,
                'data' => $extra['data'] ?? null,
                'last_event' => $f->last_event ?? null,
                'revised_at' => (int) ($f->revision ?? 1) > 1 ? (string) $f->updated_at : null,
            ];
            $counts[$f->claim_type] = ($counts[$f->claim_type] ?? 0) + 1;
        }
        $sources = $this->sourceRows((int) $row->id, ['agent', 'import', 'system', 'review']);

        return [
            'research_date' => $out['research_date'] ?? null,
            'language' => $out['language'] ?? $row->research_language,
            'summary' => $summaries['summary'],
            'summary_state' => $summaries['state'],
            'sections' => $sections,
            'sources' => $sources,
            'claim_counts' => $counts,
            'withdrawn' => $withdrawn,
            'finding_revisions' => $revisions,
            'agent' => $out['agent'] ?? [],
            'capabilities_used' => $out['capabilities_used'] ?? [],
            'capabilities_missing' => $out['capabilities_missing'] ?? [],
            'imports' => $this->db()->table('seo_market_research_sources')->where('session_id', $row->id)->where('origin', 'import')->whereNotNull('import_ref')->orderBy('id')->pluck('import_ref')->unique()->values()->all(),
        ];
    }

    /**
     * Unresolved evidence gaps of the current draft (active missing_evidence findings and missing capabilities).
     * Shown as one summary next to the single approval; no per-gap acknowledgement is required.
     *
     * @param  array<string, mixed>  $content
     * @return list<array<string, mixed>>
     */
    public function gaps(array $content): array
    {
        $gaps = [];
        foreach ((array) ($content['sections'] ?? []) as $section => $data) {
            foreach ((array) ($data['findings'] ?? []) as $f) {
                if (($f['claim_type'] ?? null) === 'missing_evidence') {
                    $gaps[] = ['id' => $section.'/'.$f['key'], 'kind' => 'missing_evidence', 'section' => $section, 'key' => $f['key'], 'finding_id' => $f['id'] ?? null, 'statement' => $f['statement'], 'what' => $f['missing']['what'] ?? null, 'capability' => $f['missing']['capability'] ?? null];
                }
            }
        }
        foreach ((array) ($content['capabilities_missing'] ?? []) as $cap) {
            $gaps[] = ['id' => 'capability:'.$cap, 'kind' => 'capability_missing', 'capability' => $cap, 'label' => MarketResearchContract::CAPABILITIES[$cap]['label'] ?? $cap];
        }

        return $gaps;
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string, mixed> */
    private function agentInputFor(object $row): array
    {
        $input = $this->decode($row->input_snapshot) ?: [];
        $sources = $this->sourceRows((int) $row->id, ['system', 'import']);

        return [
            'contract' => MarketResearchContract::INPUT,
            'session_ref' => $row->ref,
            'status' => $row->status,
            'trigger' => $row->trigger,
            'research_date' => now()->toDateString(),
            'required_sections' => MarketResearchContract::SECTIONS,
            'claim_types' => MarketResearchContract::CLAIM_TYPES,
            'capabilities' => $this->decode($row->capabilities),
            'citable_sources' => array_map(static fn (array $s): array => array_filter(['ref' => $s['ref'], 'source_type' => $s['source_type'], 'scope' => $s['internal'] ? 'internal' : 'external', 'title' => $s['title'], 'url' => $s['url'], 'retrieved_at' => $s['retrieved_at'], 'tool' => $s['tool']], static fn ($v): bool => $v !== null), $sources),
            'imported_data' => $this->db()->table('seo_market_research_sources')->where('session_id', $row->id)->where('origin', 'import')->orderBy('id')->get()
                ->map(fn ($s): array => ['source_ref' => $s->ref, 'tool' => $s->tool, 'title' => $s->title, 'collected_at' => $s->research_date, 'rows' => array_slice($this->decode($s->payload) ?: [], 0, 500)])->all(),
            'probe' => ['contract' => MarketResearchContract::PROBE, 'schema' => MarketResearchContract::probeSchema(), 'note' => 'Send capability_probe with claim. Unprobed agent capabilities stay unverified and cannot back sources.'],
            'gsc_retrieval' => ['workflow' => 'market-research', 'action' => 'gsc-queries', 'method' => 'GET', 'params' => ['session_ref' => $row->ref, 'site_id' => '<cluster site>', 'terms' => 'comma separated, ≤'.MarketResearchContract::LIMITS['gsc_query_terms'], 'days' => '28|90|180|365', 'limit' => '≤'.MarketResearchContract::LIMITS['gsc_query_rows'], 'sort' => 'impressions|clicks|position']],
            'review_note' => $row->review_note,
            'input' => $input,
            'output_contract' => MarketResearchContract::outputSchema(),
            'rules' => MarketResearchContract::rules(),
            'submit' => ['workflow' => 'market-research', 'action' => 'submit', 'method' => 'POST', 'body' => ['session_ref' => $row->ref, 'lease_token' => '<from claim>', 'output' => '<'.MarketResearchContract::OUTPUT.'>']],
        ];
    }

    /**
     * @param  list<int>  $scope
     * @param  list<string>  $from
     * @return array<string, mixed>
     */
    private function decide(string $ref, int $ownerId, array $scope, int $actorId, string $decision, ?string $note, array $from, string $to): array
    {
        $this->assertReady();
        if ($decision === 'changes_requested' && trim((string) $note) === '') {
            throw new MarketResearchException('market_research_note_required', 'Ghi rõ yêu cầu chỉnh sửa cho agent.', 422);
        }
        $id = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $decision, $note, $from, $to): int {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            if (! in_array($row->status, $from, true)) {
                throw new MarketResearchException('market_research_invalid_transition', 'Không thể '.$decision.' phiên ở trạng thái '.$row->status.'.', 409);
            }
            $this->decision((int) $row->id, null, $decision, $actorId, $note, null, ['from' => $row->status]);
            $update = ['status' => $to, 'lease_token' => null, 'lease_expires_at' => null, 'updated_at' => now()];
            if ($decision === 'changes_requested') {
                $update['review_note'] = mb_substr((string) $note, 0, 2000);
            } else {
                $update['decided_by'] = $actorId;
                $update['decided_at'] = now();
                $update['open_lock'] = null;
            }
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update($update);

            return (int) $row->id;
        });

        return $this->present($this->sessionById($id), $scope);
    }

    /**
     * @param  list<int>  $scope
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: object}
     */
    private function contentByRef(string $ref, int $ownerId, array $scope): array
    {
        if (str_starts_with($ref, 'mrs_')) {
            $row = $this->db()->table('seo_market_research_snapshots')->where('ref', $ref)->first();
            if ($row === null || ($ownerId > 0 && (int) $row->owner_user_id !== $ownerId) || ! $this->inScope($row, $scope)) {
                throw new MarketResearchException('market_research_snapshot_not_found', 'Không tìm thấy snapshot '.$ref.'.', 404);
            }

            return [$this->decode($row->content) ?: [], ['snapshot_ref' => $row->ref, 'version' => (int) $row->version, 'approved_at' => (string) $row->approved_at], $row];
        }
        $row = $this->session($ref, $ownerId, $scope);
        if ($row->agent_output === null) {
            throw new MarketResearchException('market_research_no_result', 'Phiên chưa có kết quả để so sánh.', 409);
        }

        return [$this->sessionContent($row), ['session_ref' => $row->ref, 'status' => $row->status], $row];
    }

    /**
     * @param  list<string>  $origins
     * @return list<array<string, mixed>>
     */
    private function sourceRows(int $sessionId, array $origins): array
    {
        return $this->db()->table('seo_market_research_sources')->where('session_id', $sessionId)->whereIn('origin', $origins)->orderBy('id')->get()
            ->map(static fn ($s): array => [
                'ref' => $s->ref,
                'origin' => $s->origin,
                'source_type' => $s->source_type,
                'tool' => $s->tool,
                'capability' => $s->capability ?? null,
                'market' => $s->market ?? null,
                'url' => $s->url,
                'title' => $s->title,
                'publisher' => $s->publisher,
                'research_date' => $s->research_date,
                'published_at' => $s->origin === 'import' ? $s->research_date : null,
                'retrieved_at' => $s->retrieved_at !== null ? \Illuminate\Support\Carbon::parse($s->retrieved_at)->toIso8601String() : null,
                'excerpt' => $s->excerpt,
                'checksum' => $s->checksum,
                'internal' => in_array($s->source_type, MarketResearchContract::INTERNAL_SOURCE_TYPES, true),
                'verifiable' => $s->retrieved_at !== null && ($s->url !== null || in_array($s->source_type, array_merge(MarketResearchContract::INTERNAL_SOURCE_TYPES, ['import']), true)),
            ])->all();
    }

    /** @param array<string, mixed> $s */
    private function insertSource(int $sessionId, array $s): void
    {
        $retrieved = null;
        if (! empty($s['retrieved_at'])) {
            try {
                $retrieved = \Illuminate\Support\Carbon::parse((string) $s['retrieved_at']);
            } catch (\Throwable) {
                $retrieved = null;
            }
        }
        $this->db()->table('seo_market_research_sources')->insert([
            'session_id' => $sessionId,
            'ref' => mb_substr((string) $s['ref'], 0, 64),
            'origin' => (string) ($s['origin'] ?? 'agent'),
            'source_type' => (string) ($s['source_type'] ?? 'web'),
            'tool' => isset($s['tool']) ? mb_substr((string) $s['tool'], 0, 64) : null,
            'capability' => isset($s['capability']) ? mb_substr((string) $s['capability'], 0, 40) : null,
            'market' => isset($s['market']) ? mb_substr((string) $s['market'], 0, 64) : null,
            'url' => isset($s['url']) && $s['url'] !== '' ? mb_substr((string) $s['url'], 0, 2048) : null,
            'title' => isset($s['title']) ? mb_substr((string) $s['title'], 0, 500) : null,
            'publisher' => isset($s['publisher']) ? mb_substr((string) $s['publisher'], 0, 255) : null,
            'research_date' => $s['research_date'] ?? $s['published_at'] ?? ($retrieved?->toDateString()),
            'retrieved_at' => $retrieved,
            'excerpt' => $s['excerpt'] ?? null,
            'checksum' => $s['checksum'] ?? null,
            'payload' => $s['payload'] ?? null,
            'import_ref' => $s['import_ref'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<string>|null  $ack
     * @param  array<string, mixed>  $context
     */
    private function decision(int $sessionId, ?int $snapshotId, string $decision, int $actorId, ?string $note, ?array $ack, array $context): void
    {
        $this->db()->table('seo_market_research_decisions')->insert([
            'session_id' => $sessionId,
            'snapshot_id' => $snapshotId,
            'decision' => $decision,
            'actor_id' => $actorId,
            'note' => $note !== null ? mb_substr($note, 0, 2000) : null,
            'acknowledged_gaps' => $ack !== null ? $this->json($ack) : null,
            'context' => $this->json($context),
            'created_at' => now(),
        ]);
    }

    private function queueExport(int $ownerId, int $sessionId, ?int $snapshotId, string $kind): int
    {
        return (int) $this->db()->table('seo_market_research_exports')->insertGetId([
            'owner_user_id' => $ownerId,
            'session_id' => $sessionId,
            'snapshot_id' => $snapshotId,
            'kind' => $kind,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function dispatchExport(int $exportId): void
    {
        try {
            MarketResearchDriveExportJob::dispatch($exportId)->afterCommit();
        } catch (\Throwable $e) {
            // Drive is an archive, never a gate: a failed dispatch leaves the export pending for retry.
            Log::warning('market_research.export.dispatch_failed', ['export_id' => $exportId, 'error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $caps */
    private function resetAgentCapabilities(array $caps): array
    {
        $statuses = (array) ($caps['statuses'] ?? []);
        foreach (MarketResearchContract::CAPABILITIES as $cap => $def) {
            if ($def['verified_by'] === 'agent' && ($statuses[$cap]['status'] ?? null) !== 'declared') {
                $statuses[$cap] = ['status' => 'unverified', 'verified_by' => null, 'checked_at' => null];
            }
        }

        return MarketResearchCapabilities::summarize($statuses, (array) ($caps['drive'] ?? []));
    }

    public static function openLock(int $ownerId, string $key): string
    {
        return hash('sha256', $ownerId.'|'.$key);
    }

    /**
     * Insert-only provenance: a downstream decision was taken on this snapshot (or without one).
     */
    public function recordLink(string $consumer, ?int $siteId, ?string $consumerRef, ?object $snapshot, ?int $actorId): void
    {
        try {
            if (! Schema::connection(self::C)->hasTable('seo_market_research_links')) {
                return;
            }
            $this->db()->table('seo_market_research_links')->insert([
                'consumer' => mb_substr($consumer, 0, 32),
                'site_id' => $siteId,
                'consumer_ref' => $consumerRef !== null ? mb_substr($consumerRef, 0, 120) : null,
                'snapshot_id' => $snapshot?->id,
                'snapshot_ref' => $snapshot?->ref,
                'gate_mode' => MarketResearchFeature::gateMode(),
                'actor_id' => $actorId,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('market_research.link.failed', ['consumer' => $consumer, 'error' => $e->getMessage()]);
        }
    }

    /** @param list<int> $scope */
    private function session(string $ref, int $ownerId, array $scope): object
    {
        $row = $this->db()->table('seo_market_research_sessions')->where('ref', $ref)->first();
        if ($row === null || ($ownerId > 0 && (int) $row->owner_user_id !== $ownerId) || ! $this->inScope($row, $scope)) {
            throw new MarketResearchException('market_research_session_not_found', 'Không tìm thấy phiên nghiên cứu trong phạm vi của bạn.', 404);
        }

        return $row;
    }

    /** @param list<int> $scope */
    private function sessionForUpdate(string $ref, int $ownerId, array $scope): object
    {
        $row = $this->session($ref, $ownerId, $scope);

        return $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->lockForUpdate()->first() ?? $row;
    }

    private function sessionById(int $id): object
    {
        return $this->db()->table('seo_market_research_sessions')->where('id', $id)->first();
    }

    /** Visible when at least one of its websites is in the caller's scope. Empty scope = internal caller. */
    private function inScope(object $row, array $scope): bool
    {
        if ($scope === []) {
            return true;
        }

        return array_intersect($this->decode($row->site_ids) ?: [], array_map('intval', $scope)) !== [];
    }

    /** Approval affects every website of the cluster: the caller must see all of them. */
    private function assertFullScope(object $row, array $scope): void
    {
        $missing = array_values(array_diff($this->decode($row->site_ids) ?: [], array_map('intval', $scope)));
        if ($scope !== [] && $missing !== []) {
            throw new MarketResearchException('market_research_scope_incomplete', 'Phạm vi kết nối không bao gồm toàn bộ website của cụm; không thể duyệt thay cho cụm.', 403, ['missing_site_ids' => $missing]);
        }
    }

    private function assertReady(): void
    {
        if (! self::ready()) {
            throw new MarketResearchException('market_research_unavailable', 'Market Research chưa được migrate trên máy chủ này.', 503);
        }
    }

    private function db(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection(self::C);
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function decode(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        $v = json_decode((string) $raw, true);

        return $v;
    }
}
