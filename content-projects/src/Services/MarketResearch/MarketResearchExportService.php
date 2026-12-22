<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;

/**
 * Markdown/JSON exports and the Google Drive archive (capability integration.google-drive).
 *
 * Drive layout under the Owner's selected root:
 *   {drive_root}/{industry-key}/sessions/{session_ref}/attempt-{n}/  00-input.json 01-result.json 02-report.md 03-sources.json
 *   {drive_root}/{industry-key}/snapshots/v{NNN}-{snapshot_ref}/   snapshot.json snapshot.md manifest.json
 *   {drive_root}/{industry-key}/index.json                          (history index, rewritten on each export)
 *
 * Snapshot files carry the version and ref in their folder name, so an archive is never overwritten.
 * Drive is an archive, never a gate: when it is not connected the export is recorded as drive_unavailable and the
 * workflow continues. The database keeps only file IDs/versions.
 */
final class MarketResearchExportService
{
    private const C = 'omi_seo_ai';

    private const REDACT = [
        '/\bsk-(?:live|proj|ant)?-?[A-Za-z0-9_\-]{16,}/' => '[redacted]',
        '/\bya29\.[A-Za-z0-9_\-]{10,}/' => '[redacted]',
        '/\bAIza[0-9A-Za-z_\-]{30,}/' => '[redacted]',
    ];

    public function __construct(private readonly MarketResearchService $research) {}

    /**
     * Renders export files without touching Drive.
     *
     * @return array{kind: string, folder: list<string>, files: list<array{name: string, mime: string, content: string}>}
     */
    public function render(?object $session, ?object $snapshot): array
    {
        if ($snapshot !== null) {
            $doc = json_decode((string) $snapshot->content, true) ?: [];
            $folder = $this->clusterFolder((string) $snapshot->industry_context_key);
            $folder[] = 'snapshots';
            $folder[] = sprintf('v%03d-%s', (int) $snapshot->version, $snapshot->ref);

            return ['kind' => 'snapshot', 'folder' => $folder, 'files' => [
                // Verbatim stored content: its sha256 equals content_hash.
                ['name' => 'snapshot.json', 'mime' => 'application/json', 'content' => (string) $snapshot->content],
                ['name' => 'snapshot.md', 'mime' => 'text/markdown', 'content' => $this->markdown($doc, 'Snapshot v'.(int) $snapshot->version)],
                ['name' => 'manifest.json', 'mime' => 'application/json', 'content' => $this->json([
                    'contract' => $doc['contract'] ?? MarketResearchContract::SNAPSHOT,
                    'snapshot_ref' => $snapshot->ref,
                    'version' => (int) $snapshot->version,
                    'content_hash' => $snapshot->content_hash,
                    'hash_algorithm' => 'sha256(snapshot.json)',
                    'approved_at' => (string) $snapshot->approved_at,
                    'exported_at' => now()->toIso8601String(),
                ])],
            ]];
        }
        if ($session === null) {
            throw new MarketResearchException('market_research_export_target', 'Cần session hoặc snapshot để xuất.', 422);
        }
        $content = $session->agent_output !== null ? $this->research->sessionContent($session) : null;
        $folder = $this->clusterFolder((string) $session->industry_context_key);
        array_push($folder, 'sessions', (string) $session->ref, 'attempt-'.max(1, (int) $session->attempt));
        $sources = DB::connection(self::C)->table('seo_market_research_sources')->where('session_id', $session->id)->orderBy('id')->get()
            ->map(static fn ($s): array => ['ref' => $s->ref, 'origin' => $s->origin, 'source_type' => $s->source_type, 'tool' => $s->tool, 'url' => $s->url, 'title' => $s->title, 'publisher' => $s->publisher, 'research_date' => $s->research_date, 'retrieved_at' => $s->retrieved_at, 'excerpt' => $s->excerpt, 'checksum' => $s->checksum, 'rows' => $s->payload !== null ? json_decode((string) $s->payload, true) : null])->all();
        $files = [
            ['name' => '00-input.json', 'mime' => 'application/json', 'content' => $this->json(['contract' => MarketResearchContract::INPUT, 'session_ref' => $session->ref, 'input_hash' => $session->input_hash, 'input' => json_decode((string) $session->input_snapshot, true)])],
        ];
        if ($content !== null) {
            $files[] = ['name' => '01-result.json', 'mime' => 'application/json', 'content' => $this->json(['session_ref' => $session->ref, 'status' => $session->status, 'validation' => json_decode((string) $session->validation, true), 'result' => $content, 'gaps' => $this->research->gaps($content)])];
            $files[] = ['name' => '02-report.md', 'mime' => 'text/markdown', 'content' => $this->markdown($content + ['cluster' => ['name' => $session->cluster_name, 'industry_context_key' => $session->industry_context_key, 'site_ids' => json_decode((string) $session->site_ids, true)], 'session_ref' => $session->ref], 'Phiên '.$session->ref.' (đang duyệt)')];
        }
        $files[] = ['name' => '03-sources.json', 'mime' => 'application/json', 'content' => $this->json(['session_ref' => $session->ref, 'sources' => $sources])];
        // Finding revision history (previous versions, objections, audits): archived, never shown as a transcript.
        $revisions = DB::connection(self::C)->table('seo_market_research_finding_revisions')->where('session_id', $session->id)->orderBy('id')->get()
            ->map(static fn ($r): array => ['finding_id' => (int) $r->finding_id, 'finding' => $r->section.'/'.$r->finding_key, 'revision' => (int) $r->revision, 'event' => $r->event, 'changed' => (bool) $r->changed, 'draft_revision' => (int) $r->draft_revision, 'status' => $r->status, 'claim_type' => $r->claim_type, 'confidence' => $r->confidence, 'statement' => $r->statement, 'evidence_refs' => json_decode((string) $r->evidence_refs, true), 'audit' => json_decode((string) $r->audit, true), 'actor_id' => $r->actor_id, 'at' => (string) $r->created_at])->all();
        if ($revisions !== []) {
            $files[] = ['name' => '04-finding-revisions.json', 'mime' => 'application/json', 'content' => $this->json(['session_ref' => $session->ref, 'draft_revision' => (int) ($session->draft_revision ?? 0), 'revisions' => $revisions])];
        }

        return ['kind' => 'session', 'folder' => $folder, 'files' => $files];
    }

    /**
     * Pushes one queued export to Drive. Returns the final export status.
     */
    public function push(int $exportId): string
    {
        $db = DB::connection(self::C);
        $export = $db->table('seo_market_research_exports')->where('id', $exportId)->first();
        if ($export === null || $export->status === 'exported') {
            return $export->status ?? 'missing';
        }
        $session = $export->session_id !== null ? $db->table('seo_market_research_sessions')->where('id', $export->session_id)->first() : null;
        $snapshot = $export->snapshot_id !== null ? $db->table('seo_market_research_snapshots')->where('id', $export->snapshot_id)->first() : null;
        $ownerId = (int) $export->owner_user_id;
        $attempts = (int) $export->attempts + 1;
        if (! app()->bound(GoogleDriveStorage::class)) {
            $db->table('seo_market_research_exports')->where('id', $exportId)->update(['status' => 'drive_unavailable', 'error' => 'Google Drive integration not installed.', 'attempts' => $attempts, 'updated_at' => now()]);

            return 'drive_unavailable';
        }
        $drive = app(GoogleDriveStorage::class);
        try {
            $status = $drive->status($ownerId);
            if (($status['available'] ?? false) !== true) {
                $db->table('seo_market_research_exports')->where('id', $exportId)->update(['status' => 'drive_unavailable', 'error' => 'Google Drive chưa kết nối ('.($status['status'] ?? 'unknown').').', 'attempts' => $attempts, 'updated_at' => now()]);

                return 'drive_unavailable';
            }
            $rendered = $this->render($snapshot !== null ? null : $session, $snapshot);
            $folder = $drive->ensureFolderPath($ownerId, $rendered['folder']);
            $files = [];
            foreach ($rendered['files'] as $file) {
                $content = $file['name'] === 'snapshot.json' ? $file['content'] : $this->redact($file['content']);
                $put = $drive->putDocument($ownerId, $folder['folder_id'], $file['name'], $content, $file['mime']);
                $files[] = ['name' => $file['name'], 'id' => $put['id'] ?? null, 'version' => $put['version'] ?? null, 'md5' => $put['md5_checksum'] ?? null, 'web_view_link' => $put['web_view_link'] ?? null, 'operation' => $put['operation'] ?? null];
            }
            $db->table('seo_market_research_exports')->where('id', $exportId)->update([
                'status' => 'exported',
                'drive_folder_id' => $folder['folder_id'],
                'drive_path' => mb_substr((string) ($folder['path'] ?? implode('/', $rendered['folder'])), 0, 1000),
                'files' => $this->json($files),
                'error' => null,
                'attempts' => $attempts,
                'exported_at' => now(),
                'updated_at' => now(),
            ]);
            $this->writeIndex($drive, $ownerId, (string) ($snapshot->industry_context_key ?? $session->industry_context_key));

            return 'exported';
        } catch (\Throwable $e) {
            $kind = method_exists($e, 'toArray') ? (string) (($e->toArray()['kind'] ?? '') ?: 'error') : 'error';
            $final = in_array($kind, ['not_connected', 'reauthorization_required'], true) ? 'drive_unavailable' : 'failed';
            $db->table('seo_market_research_exports')->where('id', $exportId)->update(['status' => $final, 'error' => mb_substr($kind.': '.$this->redact($e->getMessage()), 0, 1000), 'attempts' => $attempts, 'updated_at' => now()]);
            Log::warning('market_research.export.failed', ['export_id' => $exportId, 'kind' => $kind]);
            if ($final === 'failed' && method_exists($e, 'isRetryable') && $e->isRetryable()) {
                throw $e; // let the queue retry transient Drive errors
            }

            return $final;
        }
    }

    /**
     * Re-queues every pending/failed/drive_unavailable export of an Owner (after Drive gets connected).
     *
     * @return list<int>
     */
    public function retryOwner(int $ownerId): array
    {
        $ids = DB::connection(self::C)->table('seo_market_research_exports')->where('owner_user_id', $ownerId)
            ->whereIn('status', ['pending', 'failed', 'drive_unavailable'])->orderBy('id')->limit(100)->pluck('id')->map('intval')->all();
        foreach ($ids as $id) {
            $this->research->dispatchExport($id);
        }

        return $ids;
    }

    private function writeIndex(GoogleDriveStorage $drive, int $ownerId, string $key): void
    {
        try {
            $snapshots = DB::connection(self::C)->table('seo_market_research_snapshots')->where('owner_user_id', $ownerId)->where('industry_context_key', $key)->orderBy('version')->get()
                ->map(static fn ($s): array => ['snapshot_ref' => $s->ref, 'version' => (int) $s->version, 'approved_at' => (string) $s->approved_at, 'research_date' => $s->research_date, 'content_hash' => $s->content_hash, 'current' => $s->superseded_at === null, 'folder' => sprintf('snapshots/v%03d-%s', (int) $s->version, $s->ref)])->all();
            $folder = $drive->ensureFolderPath($ownerId, $this->clusterFolder($key));
            $drive->putDocument($ownerId, $folder['folder_id'], 'index.json', $this->json(['industry_context_key' => $key, 'updated_at' => now()->toIso8601String(), 'snapshots' => $snapshots]), 'application/json');
        } catch (\Throwable $e) {
            Log::info('market_research.export.index_failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<string> */
    private function clusterFolder(string $key): array
    {
        $parts = array_values(array_filter(explode('/', MarketResearchFeature::driveRoot()), static fn (string $p): bool => $p !== ''));
        $parts[] = Str::slug($key) !== '' ? Str::slug($key) : 'industry-'.substr(hash('sha256', $key), 0, 8);

        return $parts;
    }

    /** @param array<string, mixed> $doc */
    public function markdown(array $doc, string $title): string
    {
        $cluster = $doc['cluster'] ?? [];
        $lines = ['# Market Research — '.($cluster['name'] ?? $cluster['industry_context_key'] ?? ''), '', '_'.$title.'_', ''];
        $lines[] = '- Ngày nghiên cứu: '.($doc['research_date'] ?? 'không rõ');
        if (isset($doc['approved_at'])) {
            $lines[] = '- Duyệt lúc: '.$doc['approved_at'].' · phiên bản '.($doc['version'] ?? '?').' · ref `'.($doc['snapshot_ref'] ?? '').'`';
        }
        $lines[] = '- Website: '.implode(', ', array_map('strval', (array) ($cluster['site_ids'] ?? [])));
        $counts = (array) ($doc['claim_counts'] ?? []);
        $lines[] = '- Phân loại: '.implode(' · ', array_map(static fn (string $k): string => MarketResearchContract::CLAIM_TYPES[$k].' '.(int) ($counts[$k] ?? 0), array_keys(MarketResearchContract::CLAIM_TYPES)));
        $lines[] = '';
        $lines[] = '## Tóm tắt';
        $lines[] = '';
        $lines[] = (string) ($doc['summary'] ?? '') ?: (($doc['summary_state']['overall'] ?? null) === 'stale' ? '_Các phát hiện đã được sửa sau khi viết tóm tắt; đọc trực tiếp các phát hiện bên dưới._' : '');
        $lines[] = '';
        $tag = ['verified_fact' => '[Dữ kiện]', 'inference' => '[Suy luận]', 'assumption' => '[Giả định]', 'missing_evidence' => '[Thiếu bằng chứng]'];
        foreach (MarketResearchContract::SECTIONS as $section => $label) {
            $data = $doc['sections'][$section] ?? null;
            $lines[] = '## '.$label;
            $lines[] = '';
            if (! empty($data['summary'])) {
                $lines[] = (string) $data['summary'];
                $lines[] = '';
            }
            foreach ((array) ($data['findings'] ?? []) as $f) {
                $refs = (array) ($f['evidence_refs'] ?? []);
                $line = '- '.($tag[$f['claim_type'] ?? ''] ?? '[?]').' '.str_replace("\n", ' ', (string) ($f['statement'] ?? ''));
                if (! empty($f['confidence'])) {
                    $line .= ' _(tin cậy: '.$f['confidence'].')_';
                }
                if ($refs !== []) {
                    $line .= ' — nguồn: '.implode(', ', array_map(static fn ($r): string => '`'.$r.'`', $refs));
                }
                if (! empty($f['missing']['what'])) {
                    $line .= ' — thiếu: '.$f['missing']['what'];
                }
                $lines[] = $line;
            }
            $lines[] = '';
        }
        if (! empty($doc['acknowledged_gaps'])) {
            $lines[] = '## Khoảng trống Owner đã chấp nhận';
            $lines[] = '';
            foreach ((array) $doc['acknowledged_gaps'] as $g) {
                $lines[] = '- `'.$g.'`';
            }
            $lines[] = '';
        }
        $lines[] = '## Nguồn';
        $lines[] = '';
        foreach ((array) ($doc['sources'] ?? []) as $s) {
            $lines[] = '- `'.($s['ref'] ?? '').'` '.($s['source_type'] ?? '').' — '.($s['title'] ?? '').($s['url'] ? ' <'.$s['url'].'>' : '').' (truy xuất: '.($s['retrieved_at'] ?? 'không rõ').')';
        }

        return $this->redact(implode("\n", $lines)."\n");
    }

    private function redact(string $text): string
    {
        return (string) preg_replace(array_keys(self::REDACT), array_values(self::REDACT), $text);
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
