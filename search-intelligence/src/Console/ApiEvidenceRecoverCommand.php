<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceException;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceService;

/**
 * Recover SERP evidence captured by a Desktop client into the shared server-side store, without any provider
 * request. Accepts a Desktop evidence file ({"evidence": [...]}, a list, or one record). Validation runs first;
 * --dry-run stops there. Records that fail validation are reported and never stored.
 *
 *   php artisan seo-ops:api-evidence:recover serp-evidence.json --owner=2 --connection-ref=serp:1 --dry-run
 */
final class ApiEvidenceRecoverCommand extends Command
{
    protected $signature = 'seo-ops:api-evidence:recover
        {file : Desktop SERP evidence JSON file}
        {--owner= : Account owner user id the evidence belongs to}
        {--connection-ref= : API Connection row id that produced it, e.g. serp:1 (marks serp_snapshot verified)}
        {--only= : Comma-separated refs to recover (default: all records in the file)}
        {--no-verify : Do not mark the capability verified}
        {--dry-run : Validate and show what would be stored}';

    protected $description = 'Recover Desktop-captured SERP evidence into the shared API Evidence store (0 provider requests).';

    public function handle(ApiEvidenceService $service): int
    {
        $file = (string) $this->argument('file');
        $owner = (int) $this->option('owner');
        if ($owner <= 0 || ! is_file($file) || filesize($file) > 5 * 1024 * 1024) {
            $this->error('Cần --owner>0 và một file JSON tồn tại (≤5 MB).');

            return self::INVALID;
        }
        $raw = (string) file_get_contents($file);
        $doc = json_decode($raw, true);
        if (! is_array($doc)) {
            $this->error('File không phải JSON hợp lệ.');

            return self::INVALID;
        }
        $records = isset($doc['evidence']) && is_array($doc['evidence']) ? $doc['evidence'] : (array_is_list($doc) ? $doc : [$doc]);
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        if ($only !== []) {
            $records = array_values(array_filter($records, static fn ($r): bool => is_array($r) && in_array($r['ref'] ?? null, $only, true)));
        }
        try {
            $result = $service->recoverSerp($owner, array_values($records), [
                'connection_ref' => $this->option('connection-ref') ?: null,
                'created_via' => 'artisan.recover',
                'source_file_sha256' => hash('sha256', $raw),
                'source_label' => basename($file),
                'dry_run' => (bool) $this->option('dry-run'),
                'mark_verified' => ! $this->option('no-verify'),
            ]);
        } catch (ApiEvidenceException $e) {
            $this->error($e->errorCode().': '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line(json_encode($result + ['source_file_sha256' => hash('sha256', $raw)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $failed = array_filter($result['results'], static fn (array $r): bool => ! $r['ok']);

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }
}
