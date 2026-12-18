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
 *   request-changes ─► awaiting_agent · reject / cancel ─► terminal
 *
 * Nothing is approved implicitly: approval needs status review, full scope, current Industry Context revision and
 * an explicit acknowledgement of every evidence gap. History (sessions, sources, findings, snapshots, decisions)
 * is never deleted or rewritten.
 */
final class MarketResearchService
{
    public const C = 'omi_seo_ai';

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
                && Schema::connection(self::C)->hasTable('seo_market_research_snapshots');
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
        $previous = $current !== null ? $this->compactContent($current) : null;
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
            $this->db()->table('seo_market_research_findings')->where('session_id', $row->id)->delete();
            $this->db()->table('seo_market_research_sources')->where('session_id', $row->id)->where('origin', 'agent')->delete();
            foreach ($normalized['sources'] as $source) {
                $this->insertSource((int) $row->id, $source);
            }
            $position = 0;
            foreach ($normalized['sections'] as $section => $data) {
                foreach ($data['findings'] as $f) {
                    $this->db()->table('seo_market_research_findings')->insert([
                        'session_id' => $row->id,
                        'section' => $section,
                        'finding_key' => $f['key'],
                        'claim_type' => $f['claim_type'],
                        'evidence_basis' => $f['evidence_basis'] ?? null,
                        'confidence' => $f['confidence'],
                        'statement' => $f['statement'],
                        'evidence_refs' => $this->json($f['evidence_refs']),
                        'site_ids' => $this->json($f['site_ids']),
                        'data' => $this->json(array_filter(['data' => $f['data'], 'missing' => $f['missing']], static fn ($v): bool => $v !== null)),
                        'position' => $position++,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
            $stored = $normalized;
            foreach ($stored['sections'] as $s => $d) {
                $stored['sections'][$s] = ['label' => $d['label'], 'summary' => $d['summary']];
            }
            unset($stored['sources']);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_REVIEW,
                'attempt' => $attempt,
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
     * Approves the session into an immutable snapshot.
     *
     * @param  list<int>  $scope
     * @param  list<string>  $acknowledgedGaps  gap ids from the review ("section/key" or "capability:x")
     * @return array<string, mixed>
     */
    public function approve(string $ref, int $ownerId, array $scope, int $actorId, array $acknowledgedGaps = [], ?string $note = null): array
    {
        $this->assertReady();
        $row = $this->session($ref, $ownerId, $scope);
        $this->assertFullScope($row, $scope);
        if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
            throw new MarketResearchException('market_research_not_reviewable', 'Chỉ duyệt được phiên ở trạng thái review (hiện tại: '.$row->status.').', 409);
        }
        $content = $this->sessionContent($row);
        $gaps = array_map(static fn (array $g): string => $g['id'], $this->gaps($content));
        $stored = (int) ($row->acknowledged_attempt ?? 0) === (int) $row->attempt ? ($this->decode($row->acknowledged_gaps) ?: []) : [];
        $ack = array_values(array_intersect(array_unique(array_merge($stored, array_map('strval', $acknowledgedGaps))), $gaps));
        $unack = array_values(array_diff($gaps, $ack));
        if ($unack !== []) {
            throw new MarketResearchException('market_research_gaps_unacknowledged', 'Còn '.count($unack).' khoảng trống bằng chứng chưa được Owner xác nhận. Không duyệt ngầm khi thiếu nghiên cứu.', 422, ['unacknowledged_gaps' => $unack]);
        }
        $siteIds = $this->decode($row->site_ids) ?: [];
        $cluster = $this->clusters->cluster((int) $row->owner_user_id, $siteIds, null, (string) $row->industry_context_key);
        $currentRevision = $cluster['core_revision_id'] ?? null;
        if ($row->industry_core_revision_id !== null && $currentRevision !== null && (int) $row->industry_core_revision_id !== (int) $currentRevision) {
            throw new MarketResearchException('market_research_input_stale', 'Industry Context đã đổi phiên bản sau khi thu thập dữ liệu. Chạy refresh để nghiên cứu trên bản hiện hành.', 409, ['session_revision' => (int) $row->industry_core_revision_id, 'current_revision' => (int) $currentRevision]);
        }

        [$snapshotId, $exportId] = DB::connection(self::C)->transaction(function () use ($row, $content, $actorId, $ack, $note, $siteIds): array {
            $fresh = $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', 'Phiên đã đổi trạng thái.', 409);
            }
            $owner = (int) $row->owner_user_id;
            $key = (string) $row->industry_context_key;
            $version = (int) $this->db()->table('seo_market_research_snapshots')->where('owner_user_id', $owner)->where('industry_context_key', $key)->max('version') + 1;
            $previous = $this->currentSnapshotRow($owner, $key);
            $snapshotRef = 'mrs_'.strtolower((string) Str::ulid());
            $approvedAt = now();
            $document = [
                'contract' => MarketResearchContract::SNAPSHOT,
                'snapshot_ref' => $snapshotRef,
                'version' => $version,
                'cluster' => ['owner_user_id' => $owner, 'industry_context_key' => $key, 'name' => $row->cluster_name, 'site_ids' => $siteIds],
                'industry_core_revision_id' => $row->industry_core_revision_id !== null ? (int) $row->industry_core_revision_id : null,
                'research_date' => $content['research_date'],
                'language' => $content['language'],
                'approved_at' => $approvedAt->toIso8601String(),
                'approved_by' => $actorId,
                'approval_note' => $note !== null ? mb_substr($note, 0, 2000) : null,
                'acknowledged_gaps' => $ack,
                'summary' => $content['summary'],
                'sections' => $content['sections'],
                'sources' => $content['sources'],
                'claim_counts' => $content['claim_counts'],
                'provenance' => [
                    'session_ref' => $row->ref,
                    'trigger' => $row->trigger,
                    'input_hash' => $row->input_hash,
                    'previous_snapshot_ref' => $previous?->ref,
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
                'schema_version' => MarketResearchContract::SNAPSHOT,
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
            $this->decision((int) $row->id, $snapshotId, 'approved', $actorId, $note, $ack, ['version' => $version, 'content_hash' => hash('sha256', $json), 'supersedes' => $previous?->ref]);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update([
                'status' => MarketResearchContract::STATUS_APPROVED,
                'open_lock' => null,
                'acknowledged_gaps' => $this->json($ack),
                'acknowledged_attempt' => (int) $row->attempt,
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
     * Compact, consumer-facing view of a snapshot (Website Direction, Master Strategy, Planning).
     *
     * @return array<string, mixed>
     */
    public function compactContent(object $snapshot): array
    {
        $doc = $this->decode($snapshot->content) ?: [];
        $sections = [];
        foreach ((array) ($doc['sections'] ?? []) as $section => $data) {
            $findings = (array) ($data['findings'] ?? []);
            usort($findings, static fn (array $a, array $b): int => array_search($a['claim_type'] ?? '', array_keys(MarketResearchContract::CLAIM_TYPES), true) <=> array_search($b['claim_type'] ?? '', array_keys(MarketResearchContract::CLAIM_TYPES), true));
            $sections[$section] = [
                'label' => $data['label'] ?? (MarketResearchContract::SECTIONS[$section] ?? $section),
                'summary' => $data['summary'] ?? null,
                'findings' => array_map(static fn (array $f): array => array_filter([
                    'key' => $f['key'] ?? null,
                    'statement' => $f['statement'] ?? null,
                    'claim_type' => $f['claim_type'] ?? null,
                    'confidence' => $f['confidence'] ?? null,
                    'evidence_basis' => $f['evidence_basis'] ?? null,
                    'site_ids' => ($f['site_ids'] ?? []) ?: null,
                    'evidence_refs' => ($f['evidence_refs'] ?? []) ?: null,
                ], static fn ($v): bool => $v !== null), array_slice($findings, 0, 15)),
                'finding_count' => count($findings),
            ];
        }

        return [
            'contract' => MarketResearchContract::COMPACT,
            'snapshot_ref' => $snapshot->ref,
            'version' => (int) $snapshot->version,
            'industry_context_key' => $snapshot->industry_context_key,
            'site_ids' => $this->decode($snapshot->site_ids) ?: [],
            'research_date' => $doc['research_date'] ?? null,
            'approved_at' => $doc['approved_at'] ?? null,
            'content_hash' => $snapshot->content_hash,
            'superseded' => $snapshot->superseded_at !== null,
            'summary' => $doc['summary'] ?? null,
            'claim_counts' => $doc['claim_counts'] ?? null,
            'acknowledged_gaps' => $doc['acknowledged_gaps'] ?? [],
            'sections' => $sections,
            'sources' => array_map(static fn (array $s): array => array_filter(['ref' => $s['ref'] ?? null, 'source_type' => $s['source_type'] ?? null, 'url' => $s['url'] ?? null, 'title' => $s['title'] ?? null, 'retrieved_at' => $s['retrieved_at'] ?? null], static fn ($v): bool => $v !== null), array_slice((array) ($doc['sources'] ?? []), 0, 100)),
            'usage_rules' => [
                'verified_fact' => 'Dùng như dữ kiện, giữ nguồn.',
                'inference' => 'Dùng như nhận định, không trình bày là dữ kiện.',
                'assumption' => 'Chỉ dùng khi ghi rõ là giả định.',
                'missing_evidence' => 'Không suy diễn số liệu cho mục này.',
                'internal_evidence' => 'evidence_basis=internal: dữ liệu GSC/website của chính các site, không phải quy mô thị trường.',
                'site_scope' => 'Có site_ids: chỉ áp dụng cho các website đó; không có: cấp thị trường.',
            ],
            'consumer_rules' => MarketResearchContract::consumerRules(),
        ];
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
        $siteIds = $this->decode($row->site_ids) ?: [];
        $fullScope = $scope === [] || array_diff($siteIds, $scope) === [];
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
                'claim_counts' => $content['claim_counts'],
                'sections' => $content['sections'],
                'sources' => $content['sources'],
                'capabilities_used' => $content['capabilities_used'],
                'capabilities_missing' => $content['capabilities_missing'],
            ] : null,
            'imports' => $this->db()->table('seo_market_research_imports')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(static fn ($i): array => ['import_ref' => $i->ref, 'source_ref' => self::importSourceRef((string) $i->ref), 'dataset_id' => $i->dataset_id, 'vendor' => $i->vendor, 'dataset_type' => $i->dataset_type, 'subject' => $i->subject, 'tool' => $i->tool, 'label' => $i->label, 'row_count' => (int) $i->row_count, 'rows_stored' => (int) $i->rows_stored, 'collected_at' => $i->research_date])->all(),
            'gaps' => $gaps,
            'validation' => $this->decode($row->validation),
            'comparison' => $comparison,
            'snapshot' => $snapshot !== null ? $this->presentSnapshot($snapshot, false) : null,
            'decisions' => $this->db()->table('seo_market_research_decisions')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(fn ($d): array => ['decision' => $d->decision, 'actor_id' => (int) $d->actor_id, 'note' => $d->note, 'acknowledged_gaps' => $this->decode($d->acknowledged_gaps), 'at' => (string) $d->created_at])->all(),
            'exports' => $this->db()->table('seo_market_research_exports')->where('session_id', $row->id)->orderBy('id')->get()
                ->map(fn ($e): array => ['kind' => $e->kind, 'status' => $e->status, 'drive_path' => $e->drive_path, 'files' => $this->decode($e->files), 'error' => $e->error, 'exported_at' => $e->exported_at])->all(),
            'actions' => [
                'can_claim' => in_array($row->status, [MarketResearchContract::STATUS_AWAITING_AGENT, MarketResearchContract::STATUS_RESEARCHING], true),
                'can_import' => in_array($row->status, MarketResearchContract::OPEN_STATUSES, true),
                'can_approve' => $row->status === MarketResearchContract::STATUS_REVIEW && $fullScope,
                'approve_requires_ack' => array_values(array_diff(array_map(static fn (array $g): string => $g['id'], $gaps), $acked)),
                'gaps_hash' => $content !== null ? self::gapsHash(array_map(static fn (array $g): string => $g['id'], $gaps), (int) $row->attempt) : null,
                'acknowledged_gaps' => $acked,
                'can_request_changes' => $row->status === MarketResearchContract::STATUS_REVIEW,
                'can_cancel' => in_array($row->status, MarketResearchContract::OPEN_STATUSES, true),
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
     * Research content of a session (normalized output + findings + all sources).
     *
     * @return array<string, mixed>
     */
    public function sessionContent(object $row): array
    {
        $out = $this->decode($row->agent_output) ?: [];
        $findings = $this->db()->table('seo_market_research_findings')->where('session_id', $row->id)->orderBy('position')->get();
        $sections = [];
        $counts = array_fill_keys(array_keys(MarketResearchContract::CLAIM_TYPES), 0);
        foreach (MarketResearchContract::SECTIONS as $section => $label) {
            $sections[$section] = ['label' => $label, 'summary' => $out['sections'][$section]['summary'] ?? null, 'findings' => []];
        }
        foreach ($findings as $f) {
            $extra = $this->decode($f->data) ?: [];
            $sections[$f->section]['findings'][] = [
                'key' => $f->finding_key,
                'statement' => $f->statement,
                'claim_type' => $f->claim_type,
                'evidence_basis' => $f->evidence_basis ?? null,
                'confidence' => $f->confidence,
                'evidence_refs' => $this->decode($f->evidence_refs) ?: [],
                'site_ids' => $this->decode($f->site_ids) ?: [],
                'missing' => $extra['missing'] ?? null,
                'data' => $extra['data'] ?? null,
            ];
            $counts[$f->claim_type] = ($counts[$f->claim_type] ?? 0) + 1;
        }

        return [
            'research_date' => $out['research_date'] ?? null,
            'language' => $out['language'] ?? $row->research_language,
            'summary' => $out['summary'] ?? null,
            'sections' => $sections,
            'sources' => $this->sourceRows((int) $row->id, ['agent', 'import', 'system']),
            'claim_counts' => $counts,
            'agent' => $out['agent'] ?? [],
            'capabilities_used' => $out['capabilities_used'] ?? [],
            'capabilities_missing' => $out['capabilities_missing'] ?? [],
            'imports' => $this->db()->table('seo_market_research_imports')->where('session_id', $row->id)->orderBy('id')->pluck('ref')->all(),
        ];
    }

    /**
     * Evidence gaps the Owner must acknowledge before approval.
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
                    $gaps[] = ['id' => $section.'/'.$f['key'], 'kind' => 'missing_evidence', 'section' => $section, 'key' => $f['key'], 'statement' => $f['statement'], 'what' => $f['missing']['what'] ?? null, 'capability' => $f['missing']['capability'] ?? null];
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
