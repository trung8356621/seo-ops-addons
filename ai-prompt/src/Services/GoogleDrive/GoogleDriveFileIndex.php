<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveFile;

/**
 * Local index of Drive items under a connection's root folder (IDs preserved, change detection).
 */
class GoogleDriveFileIndex
{
    /**
     * Upserts one Drive file resource. Returns the record and whether content/metadata changed.
     *
     * @param  array<string, mixed>  $file
     * @return array{record: GoogleDriveFile, changed: bool}
     */
    public function record(GoogleDriveConnection $connection, array $file): array
    {
        $id = (string) ($file['id'] ?? '');
        $record = GoogleDriveFile::query()->firstOrNew([
            'connection_id' => (int) $connection->id,
            'drive_file_id' => $id,
        ]);

        $parents = is_array($file['parents'] ?? null) ? $file['parents'] : [];
        $version = isset($file['version']) ? (int) $file['version'] : null;
        $md5 = isset($file['md5Checksum']) ? (string) $file['md5Checksum'] : null;
        $name = (string) ($file['name'] ?? $record->name ?? $id);
        $trashed = (bool) ($file['trashed'] ?? false);
        $parent = $parents !== [] ? (string) $parents[0] : $record->parent_drive_id;

        $changed = ! $record->exists
            || ($version !== null && $version !== $record->drive_version)
            || ($md5 !== null && $md5 !== $record->md5_checksum)
            || $name !== $record->name
            || $parent !== $record->parent_drive_id
            || $trashed !== (bool) $record->trashed
            || (bool) $record->removed;

        $mime = (string) ($file['mimeType'] ?? $record->mime_type ?? '');
        $record->fill([
            'parent_drive_id' => $parent,
            'name' => mb_substr($name, 0, 512),
            'mime_type' => $mime !== '' ? $mime : null,
            'is_folder' => $mime === GoogleDriveClient::FOLDER_MIME,
            'md5_checksum' => $md5,
            'size_bytes' => isset($file['size']) ? (int) $file['size'] : null,
            'drive_version' => $version,
            'modified_time' => isset($file['modifiedTime']) ? \Carbon\Carbon::parse((string) $file['modifiedTime']) : $record->modified_time,
            'trashed' => $trashed,
            'removed' => false,
            'last_seen_at' => now(),
        ]);
        if ($changed) {
            $record->changed_at = now();
        }
        $record->save();

        return ['record' => $record, 'changed' => $changed];
    }

    public function markRemoved(GoogleDriveConnection $connection, string $fileId): bool
    {
        return GoogleDriveFile::query()
            ->where('connection_id', $connection->id)
            ->where('drive_file_id', $fileId)
            ->where('removed', false)
            ->update(['removed' => true, 'changed_at' => now(), 'updated_at' => now()]) > 0;
    }

    public function find(GoogleDriveConnection $connection, string $fileId): ?GoogleDriveFile
    {
        return GoogleDriveFile::query()
            ->where('connection_id', $connection->id)
            ->where('drive_file_id', $fileId)
            ->first();
    }

    public function isKnownLiveFolder(GoogleDriveConnection $connection, string $folderId): bool
    {
        if ($folderId === (string) $connection->root_folder_id) {
            return true;
        }

        return GoogleDriveFile::query()
            ->where('connection_id', $connection->id)
            ->where('drive_file_id', $folderId)
            ->where('is_folder', true)
            ->where('removed', false)
            ->where('trashed', false)
            ->exists();
    }

    /**
     * Walks indexed parents up to the root. null = chain not fully indexed (caller may verify via API).
     */
    public function isUnderRoot(GoogleDriveConnection $connection, string $fileId): ?bool
    {
        $root = (string) $connection->root_folder_id;
        if ($root === '') {
            return false;
        }

        $current = $fileId;
        for ($depth = 0; $depth < 64; $depth++) {
            if ($current === $root) {
                return true;
            }
            $record = $this->find($connection, $current);
            if ($record === null || $record->removed) {
                return null;
            }
            $parent = (string) $record->parent_drive_id;
            if ($parent === '') {
                return false;
            }
            $current = $parent;
        }

        return false;
    }

    /**
     * Relative path from root ("Market Research/x/manifest.json"), or null when unknown.
     */
    public function relativePath(GoogleDriveConnection $connection, string $fileId): ?string
    {
        $root = (string) $connection->root_folder_id;
        $names = [];
        $current = $fileId;
        for ($depth = 0; $depth < 64; $depth++) {
            if ($current === $root) {
                return implode('/', array_reverse($names));
            }
            $record = $this->find($connection, $current);
            if ($record === null) {
                return null;
            }
            $names[] = (string) $record->name;
            $current = (string) $record->parent_drive_id;
            if ($current === '') {
                return null;
            }
        }

        return null;
    }
}
