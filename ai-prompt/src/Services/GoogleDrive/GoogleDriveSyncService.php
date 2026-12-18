<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Carbon\CarbonInterface;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveFile;

/**
 * Incremental sync of the root folder tree via the Drive Changes API.
 * First run (or invalid cursor): full scan of the root tree, then stores a start page token.
 * Next runs: only changes since the stored token; out-of-root changes are ignored.
 */
class GoogleDriveSyncService
{
    private const MAX_FULL_SCAN_ITEMS = 5000;

    private const MAX_CHANGE_PAGES = 50;

    public function __construct(
        private readonly GoogleDriveClient $client,
        private readonly GoogleDriveFileIndex $index,
    ) {}

    /**
     * @return array{mode: string, changed: list<array<string, mixed>>, removed: list<string>, scanned: int, truncated: bool}
     */
    public function sync(GoogleDriveConnection $connection): array
    {
        if (trim((string) $connection->root_folder_id) === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'root_folder_not_selected');
        }

        $token = trim((string) $connection->changes_page_token);
        if ($token === '') {
            return $this->fullScan($connection);
        }

        try {
            return $this->incremental($connection, $token);
        } catch (GoogleDriveApiException $e) {
            // Expired / invalid cursor: rebuild from a full scan.
            if (in_array($e->httpStatus, [400, 404, 410], true) && ! $e->requiresReauthorization()) {
                $connection->changes_page_token = null;
                $connection->save();

                return $this->fullScan($connection);
            }
            throw $e;
        }
    }

    /**
     * Index rows changed since a moment (for consumers polling local state cheaply).
     *
     * @return list<array<string, mixed>>
     */
    public function changedSince(GoogleDriveConnection $connection, CarbonInterface $since): array
    {
        return GoogleDriveFile::query()
            ->where('connection_id', $connection->id)
            ->where('changed_at', '>=', $since)
            ->orderBy('changed_at')
            ->limit(2000)
            ->get()
            ->map(fn (GoogleDriveFile $f): array => $this->row($connection, $f))
            ->all();
    }

    /**
     * @return array{mode: string, changed: list<array<string, mixed>>, removed: list<string>, scanned: int, truncated: bool}
     */
    private function fullScan(GoogleDriveConnection $connection): array
    {
        // Take the cursor first so changes made during the scan are replayed next run.
        $startToken = $this->client->getStartPageToken($connection);

        $root = (string) $connection->root_folder_id;
        $rootFile = $this->client->getFile($connection, $root);
        $this->index->record($connection, $rootFile);

        $queue = [$root];
        $seen = [$root => true];
        $changed = [];
        $scanned = 0;
        $truncated = false;

        while ($queue !== []) {
            $folderId = array_shift($queue);
            $pageToken = null;
            do {
                $page = $this->client->listFiles(
                    $connection,
                    "'".GoogleDrivePaths::escapeQueryValue($folderId)."' in parents and trashed = false",
                    $pageToken,
                    200,
                );
                foreach ($page['files'] as $file) {
                    $scanned++;
                    $result = $this->index->record($connection, $file);
                    $seen[(string) $file['id']] = true;
                    if ($result['changed']) {
                        $changed[] = $this->row($connection, $result['record']);
                    }
                    if ($result['record']->is_folder) {
                        $queue[] = (string) $file['id'];
                    }
                    if ($scanned >= self::MAX_FULL_SCAN_ITEMS) {
                        $truncated = true;
                        break 3;
                    }
                }
                $pageToken = $page['nextPageToken'];
            } while ($pageToken !== null);
        }

        $removed = [];
        if (! $truncated) {
            // Items indexed before but no longer in the tree.
            GoogleDriveFile::query()
                ->where('connection_id', $connection->id)
                ->where('removed', false)
                ->get(['drive_file_id'])
                ->each(function (GoogleDriveFile $f) use ($connection, $seen, &$removed): void {
                    if (! isset($seen[(string) $f->drive_file_id]) && $this->index->markRemoved($connection, (string) $f->drive_file_id)) {
                        $removed[] = (string) $f->drive_file_id;
                    }
                });
        }

        $connection->changes_page_token = $startToken;
        $connection->last_synced_at = now();
        $connection->save();

        return ['mode' => 'full', 'changed' => $changed, 'removed' => $removed, 'scanned' => $scanned, 'truncated' => $truncated];
    }

    /**
     * @return array{mode: string, changed: list<array<string, mixed>>, removed: list<string>, scanned: int, truncated: bool}
     */
    private function incremental(GoogleDriveConnection $connection, string $token): array
    {
        $pending = [];
        $newStart = null;
        $pages = 0;
        $truncated = false;

        while (true) {
            $page = $this->client->listChanges($connection, $token);
            foreach ($page['changes'] as $change) {
                $pending[] = $change;
            }
            $pages++;

            if ($page['newStartPageToken'] !== null) {
                $newStart = $page['newStartPageToken'];
                break;
            }
            if ($page['nextPageToken'] === null) {
                break;
            }
            $token = $page['nextPageToken'];
            if ($pages >= self::MAX_CHANGE_PAGES) {
                // Resume from here next run.
                $newStart = $token;
                $truncated = true;
                break;
            }
        }

        $changed = [];
        $removed = [];

        // Resolve in passes so new folders are indexed before their children.
        for ($pass = 0; $pass < 8 && $pending !== []; $pass++) {
            $unresolved = [];
            foreach ($pending as $change) {
                $fileId = (string) ($change['fileId'] ?? ($change['file']['id'] ?? ''));
                if ($fileId === '') {
                    continue;
                }
                $file = is_array($change['file'] ?? null) ? $change['file'] : null;

                if ((bool) ($change['removed'] ?? false) || $file === null || (bool) ($file['trashed'] ?? false)) {
                    if ($this->index->markRemoved($connection, $fileId)) {
                        $removed[] = $fileId;
                    }

                    continue;
                }

                $parent = is_array($file['parents'] ?? null) ? (string) ($file['parents'][0] ?? '') : '';
                $isRoot = $fileId === (string) $connection->root_folder_id;
                if (! $isRoot && ($parent === '' || ! $this->index->isKnownLiveFolder($connection, $parent))) {
                    $unresolved[] = $change;

                    continue;
                }

                $result = $this->index->record($connection, $file);
                if ($result['changed']) {
                    $changed[] = $this->row($connection, $result['record']);
                }
            }

            if (count($unresolved) === count($pending)) {
                // Remaining changes are outside the root tree. If they were indexed (moved out), mark removed.
                foreach ($unresolved as $change) {
                    $fileId = (string) ($change['fileId'] ?? '');
                    if ($fileId !== '' && $this->index->markRemoved($connection, $fileId)) {
                        $removed[] = $fileId;
                    }
                }
                break;
            }
            $pending = $unresolved;
        }

        if ($newStart !== null) {
            $connection->changes_page_token = $newStart;
        }
        $connection->last_synced_at = now();
        $connection->save();

        return ['mode' => 'incremental', 'changed' => $changed, 'removed' => array_values(array_unique($removed)), 'scanned' => count($changed), 'truncated' => $truncated];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(GoogleDriveConnection $connection, GoogleDriveFile $file): array
    {
        return [
            'id' => (string) $file->drive_file_id,
            'name' => (string) $file->name,
            'mime_type' => (string) $file->mime_type,
            'is_folder' => (bool) $file->is_folder,
            'parent_id' => $file->parent_drive_id,
            'version' => $file->drive_version,
            'md5_checksum' => $file->md5_checksum,
            'modified_time' => $file->modified_time?->toIso8601String(),
            'removed' => (bool) $file->removed,
            'path' => $this->index->relativePath($connection, (string) $file->drive_file_id),
        ];
    }
}
