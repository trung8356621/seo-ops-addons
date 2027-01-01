<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Objections of people to one finding and what the agent answered, kept in the revision log of the finding so every
 * computer sees the same ones. Part of MarketResearchService; no table of its own.
 *
 *   opinion_saved (v1) ─► opinion_saved (v2, edited) ─► verification_saved ─► opinion_closed
 *
 * - One open opinion per finding. An edit names the version it was made on; an older one is refused with the current
 *   text, never merged or overwritten.
 * - Writing one changes nothing in the report: not the finding, not its revision, not the draft hash, not an approved
 *   snapshot. It may therefore be written on the approved report in use.
 * - It belongs to the text it was written about. Once the finding changes it is history.
 * - The approved report and the revision opened from it show one shared opinion for as long as the finding reads the
 *   same in both: what is written in one is written in the other.
 * - An open opinion never blocks an approval, and the Agent never applies its own change over one.
 */
trait MarketResearchOpinionLog
{
    public const OPINION_CHARS = 12000;

    private const OPINION_SAVED = 'opinion_saved';

    private const OPINION_CLOSED = 'opinion_closed';

    private const OPINION_VERIFIED = 'verification_saved';

    private const OPINION_EVENTS = [self::OPINION_SAVED, self::OPINION_CLOSED, self::OPINION_VERIFIED];

    /**
     * @param  array<string, mixed>  $input  {op: save|result|close, finding|finding_id, expected_revision, opinion_ref?, expected_version?, text?, contexts?, source?, written_at?, result?, reason?}
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function opinion(string $ref, int $ownerId, array $scope, int $actorId, array $input): array
    {
        $this->assertReady();
        $op = (string) ($input['op'] ?? '');
        if (! in_array($op, ['save', 'result', 'close'], true)) {
            throw new MarketResearchException('market_research_opinion_invalid', 'op phải là save, result hoặc close.', 422);
        }
        $record = match ($op) {
            'save' => $this->opinionRecord($input),
            'result' => $this->opinionResult((array) ($input['result'] ?? [])),
            'close' => ['close_reason' => in_array($input['reason'] ?? null, ['withdrawn', 'resolved'], true) ? $input['reason'] : 'withdrawn'],
        };

        [$id, $key, $recorded] = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $input, $op, $record): array {
            $row = $this->session($ref, $ownerId, $scope);
            $twin = $this->opinionTwin($row);
            // Always the older session first, whichever of the two the caller is looking at.
            $ids = array_filter([(int) $row->id, $twin !== null ? (int) $twin->id : null]);
            sort($ids);
            $this->db()->table('seo_market_research_sessions')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $row = $this->sessionById((int) $row->id);
            $twin = $this->opinionTwin($row);
            $this->assertFullScope($row, $scope);
            $this->assertTakesOpinions($row);
            $finding = $this->findingForUpdate((int) $row->id, $input);
            if ($finding->status !== 'active' || (int) ($input['expected_revision'] ?? 0) !== (int) $finding->revision) {
                throw new MarketResearchException('market_research_finding_stale', 'Phát hiện đã đổi nội dung sau khi bạn xem. Tải lại rồi ghi ý kiến trên nội dung mới.', 409, ['finding_id' => (int) $finding->id, 'revision' => (int) $finding->revision]);
            }
            $now = $this->opinionRows((int) $row->id, (int) $finding->id)[(int) $finding->id] ?? null;
            $open = $now !== null && $now['state'] === 'open' ? $now : null;
            $name = $finding->section.'/'.$finding->finding_key;
            $given = isset($input['opinion_ref']) && (string) $input['opinion_ref'] !== '' ? (string) $input['opinion_ref'] : null;
            $version = isset($input['expected_version']) && is_numeric($input['expected_version']) ? (int) $input['expected_version'] : null;

            if ($op === 'save') {
                // The same text again (a retry, the same upload) adds nothing.
                if ($open !== null && $open['text'] === $record['objection'] && $open['contexts'] === ($record['contexts'] ?? []) && ($given === null || $open['result'] === null)) {
                    return [(int) $row->id, $name, false];
                }
                if (($open['opinion_ref'] ?? null) !== $given || ($open !== null && $open['version'] !== $version)) {
                    throw $this->staleOpinion($open);
                }
                $record += ['opinion_ref' => $open['opinion_ref'] ?? 'op_'.strtolower((string) Str::ulid()), 'version' => ($open['version'] ?? 0) + 1];
                $event = self::OPINION_SAVED;
            } else {
                if ($given === null) {
                    throw new MarketResearchException('market_research_opinion_invalid', 'Cần opinion_ref và expected_version.', 422);
                }
                if ($op === 'close' && $now !== null && $now['opinion_ref'] === $given && $now['state'] === 'closed') {
                    return [(int) $row->id, $name, false];
                }
                if ($open === null || $open['opinion_ref'] !== $given || $open['version'] !== $version) {
                    throw $this->staleOpinion($open);
                }
                if ($op === 'result' && ($open['result']['audit_ref'] ?? null) === $record['audit_ref']) {
                    return [(int) $row->id, $name, false];
                }
                $record += ['opinion_ref' => $given, 'version' => $open['version']];
                $event = $op === 'result' ? self::OPINION_VERIFIED : self::OPINION_CLOSED;
            }
            $this->writeOpinion($row, $twin, $finding, $event, $actorId, $record);

            return [(int) $row->id, $name, true];
        });
        $opinions = $this->opinions($this->sessionById($id));

        return ['recorded' => $recorded, 'opinion' => array_values(array_filter($opinions, static fn (array $o): bool => $o['finding'] === $key))[0] ?? null, 'opinions' => $opinions];
    }

    /**
     * Puts a finding back that was taken out of the report under review, as a new version with the text it had before.
     * Nothing is removed from its history. Refused when the sources or findings it cites are no longer in the report.
     *
     * @param  array<string, mixed>  $input  {finding|finding_id, expected_revision, reason}
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function restoreFinding(string $ref, int $ownerId, array $scope, int $actorId, array $input): array
    {
        $this->assertReady();
        $reason = is_scalar($input['reason'] ?? null) ? mb_substr(trim((string) $input['reason']), 0, 4000) : '';
        if (mb_strlen($reason) < 10) {
            throw new MarketResearchException('market_research_reason_required', 'Ghi lý do đưa phát hiện trở lại (ít nhất 10 ký tự).', 422);
        }
        if (! isset($input['expected_revision']) || ! is_numeric($input['expected_revision'])) {
            throw new MarketResearchException('market_research_expected_revision_required', 'Cần expected_revision (revision của phát hiện khi bạn xem).', 422);
        }
        $record = ['reason' => $reason, 'decision_source' => 'owner'];
        $this->assertNoSecret($record);
        [$id, $findingId] = DB::connection(self::C)->transaction(function () use ($ref, $ownerId, $scope, $actorId, $input, $record, $reason): array {
            $row = $this->sessionForUpdate($ref, $ownerId, $scope);
            $this->assertFullScope($row, $scope);
            if ($row->status !== MarketResearchContract::STATUS_REVIEW) {
                throw new MarketResearchException('market_research_not_reviewable', 'Chỉ đưa phát hiện trở lại khi báo cáo đang chờ duyệt (hiện tại: '.$row->status.').', 409);
            }
            $finding = $this->findingForUpdate((int) $row->id, $input);
            if ((int) $finding->revision !== (int) $input['expected_revision']) {
                throw new MarketResearchException('market_research_finding_stale', 'Phát hiện đã đổi sau khi bạn xem. Tải lại rồi quyết định.', 409, ['finding_id' => (int) $finding->id, 'revision' => (int) $finding->revision]);
            }
            if ($finding->status !== 'withdrawn' || $finding->last_event !== 'reaudit_withdrawn') {
                throw new MarketResearchException('market_research_not_restorable', $finding->status === 'withdrawn'
                    ? 'Agent đã bỏ phát hiện này khi viết lại báo cáo nên không đưa trở lại được.'
                    : 'Phát hiện vẫn đang nằm trong báo cáo.', 409, ['finding_id' => (int) $finding->id]);
            }
            $before = $this->db()->table('seo_market_research_finding_revisions')->where('finding_id', $finding->id)->where('status', 'active')->where('changed', true)
                ->where('revision', '<', $finding->revision)->orderByDesc('id')->first();
            if ($before === null) {
                throw new MarketResearchException('market_research_not_restorable', 'Không còn nội dung trước khi rút của phát hiện này.', 409, ['finding_id' => (int) $finding->id]);
            }
            $gone = $this->missingEvidence((int) $row->id, $this->decode($before->evidence_refs) ?: []);
            if ($gone !== []) {
                throw new MarketResearchException('market_research_evidence_missing', 'Căn cứ của phát hiện không còn trong báo cáo ('.implode(', ', array_slice($gone, 0, 5)).'). Đưa các căn cứ đó trở lại trước.', 409, ['missing_refs' => $gone]);
            }
            $draft = (int) ($row->draft_revision ?? 0) + 1;
            $this->db()->table('seo_market_research_findings')->where('id', $finding->id)->update([
                'claim_type' => $before->claim_type, 'evidence_basis' => $before->evidence_basis, 'confidence' => $before->confidence, 'statement' => $before->statement,
                'evidence_refs' => $before->evidence_refs, 'site_ids' => $before->site_ids, 'data' => $before->data,
                'status' => 'active', 'withdrawn_at' => null, 'last_event' => 'finding_restored', 'revision' => (int) $finding->revision + 1, 'updated_by' => $actorId, 'updated_at' => now(),
            ]);
            $this->db()->table('seo_market_research_sessions')->where('id', $row->id)->update(['draft_revision' => $draft, 'updated_at' => now()]);
            $after = $this->db()->table('seo_market_research_findings')->where('id', $finding->id)->first();
            $this->appendRevision($after, 'finding_restored', true, $draft, $actorId, $record + ['restored_from' => (int) $before->revision]);
            $this->decision((int) $row->id, null, 'finding_restored', $actorId, mb_substr($reason, 0, 2000), null, [
                'finding_id' => (int) $finding->id, 'finding' => $finding->section.'/'.$finding->finding_key, 'from_revision' => (int) $finding->revision, 'restored_from' => (int) $before->revision, 'draft_revision' => $draft,
            ]);

            return [(int) $row->id, (int) $finding->id];
        });
        $after = $this->db()->table('seo_market_research_findings')->where('id', $findingId)->first();

        return ['restored' => ['finding_id' => $findingId, 'finding' => $after->section.'/'.$after->finding_key, 'revision' => (int) $after->revision, 'status' => $after->status]] + $this->present($this->sessionById($id), $scope);
    }

    /**
     * The latest opinion on the current text of each finding, open or closed.
     *
     * @return list<array<string, mixed>>
     */
    private function opinions(object $session): array
    {
        $rows = $this->opinionRows((int) $session->id);
        if ($rows === []) {
            return [];
        }
        $names = $this->opinionAuthors($rows);
        // Already decided in the revision that waits for approval: the report in use still shows the old text.
        $twin = $session->status === MarketResearchContract::STATUS_APPROVED ? $this->opinionTwin($session) : null;
        $mine = $twin !== null ? $this->findingTexts((int) $session->id) : [];
        $draft = $twin !== null ? $this->findingTexts((int) $twin->id) : [];

        return array_values(array_map(static fn (array $o): array => $o + [
            'author' => $names[$o['actor_id'] ?? 0] ?? null,
            'decided_in_draft' => $twin !== null && ($draft[$o['finding']] ?? null) !== ($mine[$o['finding']] ?? null),
        ], $rows));
    }

    /**
     * @return array<int, array<string, mixed>> finding id => its latest opinion
     */
    private function opinionRows(int $sessionId, ?int $findingId = null): array
    {
        $rows = $this->db()->table('seo_market_research_finding_revisions as r')->join('seo_market_research_findings as f', 'f.id', '=', 'r.finding_id')
            ->where('r.session_id', $sessionId)->whereIn('r.event', self::OPINION_EVENTS)
            ->when($findingId !== null, static fn ($q) => $q->where('r.finding_id', $findingId))
            ->where('f.status', 'active')->whereColumn('f.revision', 'r.revision')->orderBy('r.id')
            ->get(['r.finding_id', 'r.section', 'r.finding_key', 'r.revision', 'r.event', 'r.audit', 'r.actor_id', 'r.created_at']);
        $out = [];
        foreach ($rows as $r) {
            $d = $this->decode($r->audit) ?: [];
            $id = (int) $r->finding_id;
            $at = $d['at'] ?? Carbon::parse($r->created_at)->toIso8601String();
            if ($r->event === self::OPINION_SAVED) {
                $same = ($out[$id]['opinion_ref'] ?? null) === $d['opinion_ref'];
                $out[$id] = [
                    'finding_id' => $id, 'finding' => $r->section.'/'.$r->finding_key, 'revision' => (int) $r->revision,
                    'opinion_ref' => $d['opinion_ref'], 'version' => (int) $d['version'], 'state' => 'open', 'close_reason' => null,
                    'text' => (string) $d['objection'], 'contexts' => $d['contexts'] ?? [], 'imported' => ($d['source'] ?? null) === 'import',
                    'actor_id' => $r->actor_id !== null ? (int) $r->actor_id : null, 'created_at' => $same ? $out[$id]['created_at'] : ($d['first_at'] ?? $at), 'updated_at' => $at, 'result' => null,
                ];
            } elseif (isset($out[$id]) && $out[$id]['opinion_ref'] === ($d['opinion_ref'] ?? null)) {
                if ($r->event === self::OPINION_VERIFIED) {
                    $out[$id]['result'] = array_diff_key($d, array_flip(['opinion_ref', 'version', 'at'])) + ['saved_at' => $at];
                } else {
                    $out[$id] = ['state' => 'closed', 'close_reason' => $d['close_reason'] ?? null, 'updated_at' => $at] + $out[$id];
                }
            }
        }

        return $out;
    }

    /** What a person said about the current text of a finding: an open objection, or that it stays as it is. */
    private function personDecided(object $finding): bool
    {
        if ((($this->opinionRows((int) $finding->session_id, (int) $finding->id)[(int) $finding->id] ?? [])['state'] ?? null) === 'open') {
            return true;
        }

        return array_filter($this->reviewDecisions((int) $finding->session_id), static fn (array $d): bool => $d['finding_id'] === (int) $finding->id && $d['decision'] === 'keep') !== [];
    }

    /** The user accepted the answer to an opinion (or kept the finding against it): the opinion is settled. */
    private function settleOpinion(object $session, object $finding, ?string $auditRef, ?int $actorId): void
    {
        $o = $this->opinionRows((int) $session->id, (int) $finding->id)[(int) $finding->id] ?? null;
        if ($auditRef !== null && $o !== null && $o['state'] === 'open' && ($o['result']['audit_ref'] ?? null) === $auditRef) {
            $this->writeOpinion($session, $this->opinionTwin($session), $finding, self::OPINION_CLOSED, $actorId, ['opinion_ref' => $o['opinion_ref'], 'version' => $o['version'], 'close_reason' => 'resolved']);
        }
    }

    /** Takes open opinions along into a revision, for findings that read the same there. */
    private function carryOpinions(object $from, int $toSessionId): void
    {
        $open = array_filter($this->opinionRows((int) $from->id), static fn (array $o): bool => $o['state'] === 'open');
        if ($open === []) {
            return;
        }
        $a = $this->findingTexts((int) $from->id);
        $b = $this->findingTexts($toSessionId);
        foreach ($open as $o) {
            if (($a[$o['finding']] ?? null) === null || $a[$o['finding']] !== ($b[$o['finding']] ?? null)) {
                continue;
            }
            $finding = $this->findingByKey($toSessionId, $o['finding']);
            $base = ['opinion_ref' => $o['opinion_ref'], 'version' => $o['version'], 'carried_from' => $from->ref];
            $this->appendRevision($finding, self::OPINION_SAVED, false, 0, $o['actor_id'], $base + array_filter(['objection' => $o['text'], 'contexts' => $o['contexts'] ?: null, 'source' => $o['imported'] ? 'import' : 'live', 'first_at' => $o['created_at'], 'at' => $o['updated_at']], static fn ($v): bool => $v !== null));
            if ($o['result'] !== null) {
                $this->appendRevision($finding, self::OPINION_VERIFIED, false, 0, $o['actor_id'], $base + array_diff_key($o['result'], ['saved_at' => 1]) + ['at' => $o['result']['saved_at']]);
            }
        }
    }

    /** @param array<string, mixed> $record */
    private function writeOpinion(object $session, ?object $twin, object $finding, string $event, ?int $actorId, array $record): void
    {
        $this->appendRevision($finding, $event, false, (int) ($session->draft_revision ?? 0), $actorId, $record);
        if ($twin === null) {
            return;
        }
        $name = $finding->section.'/'.$finding->finding_key;
        $other = $this->findingByKey((int) $twin->id, $name);
        if ($other === null || $other->status !== 'active' || self::findingText($other) !== self::findingText($finding)) {
            return;
        }
        $there = $this->opinionRows((int) $twin->id, (int) $other->id)[(int) $other->id] ?? null;
        // A new opinion goes to both; later events only where that same opinion is the one in force.
        if ($event === self::OPINION_SAVED && (int) $record['version'] === 1 ? ($there['state'] ?? null) !== 'open' : ($there['opinion_ref'] ?? null) === $record['opinion_ref']) {
            $this->appendRevision($other, $event, false, (int) ($twin->draft_revision ?? 0), $actorId, $record);
        }
    }

    /** The other half of the pair "report in use" and "revision of it waiting for approval"; null when there is none. */
    private function opinionTwin(object $session): ?object
    {
        if ($session->status === MarketResearchContract::STATUS_REVIEW && $session->trigger === 'revision' && ($session->derived_from_snapshot_id ?? null) !== null) {
            $snap = $this->db()->table('seo_market_research_snapshots')->where('id', $session->derived_from_snapshot_id)->whereNull('superseded_at')->first(['session_id']);

            return $snap !== null ? $this->sessionById((int) $snap->session_id) : null;
        }
        if ($session->status === MarketResearchContract::STATUS_APPROVED) {
            $snap = $this->db()->table('seo_market_research_snapshots')->where('session_id', $session->id)->whereNull('superseded_at')->first(['id']);

            return $snap !== null ? $this->db()->table('seo_market_research_sessions')->where('derived_from_snapshot_id', $snap->id)->where('trigger', 'revision')->where('status', MarketResearchContract::STATUS_REVIEW)->orderByDesc('id')->first() : null;
        }

        return null;
    }

    private function takesOpinions(object $session): bool
    {
        return $session->status === MarketResearchContract::STATUS_REVIEW
            || ($session->status === MarketResearchContract::STATUS_APPROVED && $this->db()->table('seo_market_research_snapshots')->where('session_id', $session->id)->whereNull('superseded_at')->exists());
    }

    private function assertTakesOpinions(object $session): void
    {
        if (! $this->takesOpinions($session)) {
            throw new MarketResearchException('market_research_not_reviewable', $session->status === MarketResearchContract::STATUS_APPROVED
                ? 'Báo cáo này đã được thay bằng bản mới hơn, chỉ để xem lại.'
                : 'Chỉ ghi ý kiến cho báo cáo đang dùng hoặc đang chờ duyệt (hiện tại: '.$session->status.').', 409);
        }
    }

    /** @param array<string, mixed>|null $open */
    private function staleOpinion(?array $open): MarketResearchException
    {
        return $open === null
            ? new MarketResearchException('market_research_opinion_stale', 'Ý kiến này đã được đóng ở nơi khác. Tải lại để xem nội dung hiện tại.', 409)
            : new MarketResearchException('market_research_opinion_stale', 'Phát hiện này đang có ý kiến mới hơn bản bạn xem. Đọc ý kiến hiện tại rồi sửa tiếp trên đó; nội dung bạn vừa viết chưa được lưu.', 409, ['opinion' => array_diff_key($open, ['result' => 1])]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function opinionRecord(array $input): array
    {
        $text = is_scalar($input['text'] ?? null) ? trim((string) $input['text']) : '';
        // Never cut in silence: what a person wrote is stored whole or refused.
        if (mb_strlen($text) < 10 || mb_strlen($text) > self::OPINION_CHARS) {
            throw new MarketResearchException('market_research_opinion_invalid', 'Ý kiến cần từ 10 đến 12.000 ký tự.', 422, ['chars' => mb_strlen($text)]);
        }
        $contexts = [];
        foreach (array_slice(array_filter((array) ($input['contexts'] ?? []), 'is_array'), 0, 10) as $c) {
            if (is_scalar($c['id'] ?? null) && trim((string) $c['id']) !== '') {
                $contexts[] = ['id' => mb_substr(trim((string) $c['id']), 0, 64), 'name' => mb_substr(trim((string) ($c['name'] ?? '')), 0, 200)];
            }
        }
        $import = ($input['source'] ?? null) === 'import';
        $at = null;
        if ($import && is_string($input['written_at'] ?? null)) {
            try {
                $t = Carbon::parse($input['written_at']);
                $at = $t->isFuture() ? null : $t->toIso8601String();
            } catch (\Throwable) {
                $at = null;
            }
        }
        $record = array_filter(['objection' => $text, 'contexts' => $contexts ?: null, 'source' => $import ? 'import' : 'live', 'at' => $at], static fn ($v): bool => $v !== null);
        $this->assertNoSecret($record);

        return $record;
    }

    /**
     * What the agent answered. Advisory: it never changes the finding, and applying it goes through applyAudit.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function opinionResult(array $r): array
    {
        if (! in_array($r['verdict'] ?? null, ['revised', 'withdrawn', 'upheld', 'needs_evidence'], true) || ! is_scalar($r['audit_ref'] ?? null) || trim((string) $r['audit_ref']) === '') {
            throw new MarketResearchException('market_research_opinion_invalid', 'Kết quả xác minh cần audit_ref và verdict hợp lệ.', 422);
        }
        $clip = static fn (mixed $v, int $n): ?string => is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim((string) $v), 0, $n) : null;
        $list = static fn (mixed $v, int $max, int $chars): ?array => array_slice(array_values(array_map(static fn ($x): string => mb_substr(trim((string) $x), 0, $chars), array_filter((array) $v, 'is_scalar'))), 0, $max) ?: null;
        $content = static fn (mixed $c): ?array => is_array($c) && trim((string) ($c['statement'] ?? '')) !== '' ? array_filter([
            'statement' => $clip($c['statement'], MarketResearchContract::LIMITS['statement_chars']),
            'claim_type' => array_key_exists((string) ($c['claim_type'] ?? ''), MarketResearchContract::CLAIM_TYPES) ? $c['claim_type'] : null,
            'confidence' => in_array($c['confidence'] ?? null, MarketResearchContract::CONFIDENCE, true) ? $c['confidence'] : null,
            'evidence_refs' => $list($c['evidence_refs'] ?? [], 60, 160),
        ], static fn ($v): bool => $v !== null) : null;
        $revised = $content($r['revised'] ?? null);
        if ($r['verdict'] === 'revised' && $revised === null) {
            throw new MarketResearchException('market_research_opinion_invalid', 'Kết quả "sửa" cần nội dung đề xuất.', 422);
        }
        $record = array_filter([
            'audit_ref' => $clip($r['audit_ref'], 64), 'verdict' => $r['verdict'], 'revised' => $revised, 'original' => $content($r['original'] ?? null),
            'reasoning' => $clip($r['reasoning'] ?? null, 4000), 'remaining_gaps' => $list($r['remaining_gaps'] ?? [], 20, 500), 'untraced_numbers' => $list($r['untraced_numbers'] ?? [], 30, 64),
            'provider' => $clip($r['provider'] ?? null, 64), 'provider_label' => $clip($r['provider_label'] ?? null, 120), 'model' => $clip($r['model'] ?? null, 120), 'audited_at' => $clip($r['audited_at'] ?? null, 40),
            'evidence' => array_slice(array_values(array_map(static fn (array $e): array => array_filter([
                'ref' => $clip($e['ref'] ?? null, 160), 'title' => $clip($e['title'] ?? null, 300), 'url' => $clip($e['url'] ?? null, 2048), 'date' => $clip($e['date'] ?? null, 40),
                'excerpt' => $clip($e['excerpt'] ?? null, 400), 'unverified' => ($e['unverified'] ?? false) === true ? true : null,
            ], static fn ($v): bool => $v !== null), array_filter((array) ($r['evidence'] ?? []), 'is_array'))), 0, 30) ?: null,
        ], static fn ($v): bool => $v !== null);
        $this->assertNoSecret($record);

        return $record;
    }

    /** @param array<string, mixed> $record */
    private function assertNoSecret(array $record): void
    {
        $text = json_encode($record, JSON_UNESCAPED_UNICODE) ?: '';
        foreach (MarketResearchOutputValidator::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                throw new MarketResearchException('market_research_secret_detected', 'Nội dung chứa thứ giống thông tin đăng nhập. Xóa rồi gửi lại.', 422);
            }
        }
    }

    /**
     * Who took each finding out, and why: a person's refusal and an agent's answer share one event in the log. Only
     * for reading a session; the approved document keeps its own shape.
     *
     * @param  list<array<string, mixed>>  $withdrawn
     * @return list<array<string, mixed>>
     */
    private function withdrawnDetail(array $withdrawn): array
    {
        if ($withdrawn === []) {
            return [];
        }
        $why = [];
        $rows = $this->db()->table('seo_market_research_finding_revisions')->whereIn('finding_id', array_column($withdrawn, 'id'))->where('status', 'withdrawn')->orderBy('id')->get(['finding_id', 'event', 'audit', 'actor_id']);
        $names = $this->opinionAuthors($rows->map(static fn ($r): array => ['actor_id' => $r->actor_id])->all());
        foreach ($rows as $r) {
            $a = $this->decode($r->audit) ?: [];
            $why[(int) $r->finding_id] = ['withdrawn_by' => $r->event === 'agent_dropped' ? 'agent_resubmit' : (isset($a['provider']) ? 'verification' : 'person'), 'reason' => $a['reasoning'] ?? null, 'restorable' => $r->event === 'reaudit_withdrawn', 'withdrawn_by_name' => $names[(int) $r->actor_id] ?? null];
        }

        return array_map(static fn (array $w): array => $w + ($why[$w['id']] ?? ['withdrawn_by' => null, 'reason' => null, 'restorable' => false]), $withdrawn);
    }

    /**
     * Cited sources and findings that are not in the report any more.
     *
     * @param  list<mixed>  $refs
     * @return list<string>
     */
    private function missingEvidence(int $sessionId, array $refs): array
    {
        $known = array_fill_keys(array_column($this->sourceRows($sessionId, ['agent', 'import', 'system', 'review']), 'ref'), true);
        foreach ($this->db()->table('seo_market_research_findings')->where('session_id', $sessionId)->where('status', 'active')->get(['section', 'finding_key']) as $f) {
            $known[$f->section.'/'.$f->finding_key] = true;
        }

        return array_values(array_filter(array_map('strval', $refs), static fn (string $r): bool => ! isset($known[$r])));
    }

    /** @return array<string, string|null> section/key => what it says; null when it is no longer in the report */
    private function findingTexts(int $sessionId): array
    {
        $out = [];
        foreach ($this->db()->table('seo_market_research_findings')->where('session_id', $sessionId)->get() as $f) {
            $out[$f->section.'/'.$f->finding_key] = $f->status === 'active' ? self::findingText($f) : null;
        }

        return $out;
    }

    private static function findingText(object $f): string
    {
        $refs = json_decode((string) $f->evidence_refs, true) ?: [];
        sort($refs);

        return (string) json_encode([$f->statement, $f->claim_type, $f->confidence, $refs], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private function opinionAuthors(array $rows): array
    {
        try {
            return DB::table('users')->whereIn('id', array_values(array_unique(array_filter(array_column($rows, 'actor_id')))))->pluck('name', 'id')->map(static fn ($n): string => (string) $n)->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
