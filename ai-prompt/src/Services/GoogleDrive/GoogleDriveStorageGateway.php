<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;

/**
 * Owner-scoped implementation of the GoogleDriveStorage capability.
 */
final class GoogleDriveStorageGateway implements GoogleDriveStorage
{
    public function __construct(
        private readonly GoogleDriveConnectionService $connections,
        private readonly GoogleDriveFileService $files,
        private readonly GoogleDriveSyncService $sync,
    ) {}

    public function status(int $ownerId): array
    {
        $connection = $this->connections->resolveForOwner($ownerId);
        if ($connection === null) {
            return [
                'available' => false,
                'status' => 'not_configured',
                'connection_id' => null,
                'root_folder_id' => null,
                'root_folder_name' => null,
                'account_email' => null,
            ];
        }

        $status = $this->connections->uiStatus($connection);

        return [
            'available' => in_array($status, ['connected', 'token_expired'], true),
            'status' => $status,
            'connection_id' => (int) $connection->id,
            'root_folder_id' => $connection->root_folder_id,
            'root_folder_name' => $connection->root_folder_name,
            'account_email' => $connection->account_email,
        ];
    }

    public function ensureFolderPath(int $ownerId, string|array $path, ?string $parentId = null): array
    {
        return $this->files->ensureFolderPath($this->ready($ownerId), $path, $parentId);
    }

    public function putDocument(int $ownerId, ?string $folderId, string $name, string $content, ?string $mimeType = null): array
    {
        return $this->files->putDocument($this->ready($ownerId), $folderId, $name, $content, $mimeType);
    }

    public function listFolder(int $ownerId, ?string $folderId = null): array
    {
        return $this->files->listFolder($this->ready($ownerId), $folderId);
    }

    public function getFile(int $ownerId, string $fileId): array
    {
        return $this->files->getMetadata($this->ready($ownerId), $fileId);
    }

    public function readDocument(int $ownerId, string $fileId): array
    {
        return $this->files->readText($this->ready($ownerId), $fileId);
    }

    public function download(int $ownerId, string $fileId): array
    {
        return $this->files->download($this->ready($ownerId), $fileId);
    }

    public function detectUpdate(int $ownerId, string $fileId, ?int $knownVersion, ?string $knownMd5 = null): array
    {
        return $this->files->detectUpdate($this->ready($ownerId), $fileId, $knownVersion, $knownMd5);
    }

    public function syncChanges(int $ownerId): array
    {
        return $this->sync->sync($this->ready($ownerId));
    }

    private function ready(int $ownerId): GoogleDriveConnection
    {
        $connection = $this->connections->resolveForOwner($ownerId);
        if ($connection === null) {
            throw new GoogleDriveApiException(GoogleDriveApiException::NOT_CONNECTED, 'google_drive_not_configured');
        }

        $status = $this->connections->resolveEffectiveStatus($connection);
        if ($status === 'reauthorization_required') {
            throw new GoogleDriveApiException(GoogleDriveApiException::REAUTHORIZATION_REQUIRED, 'google_drive_reauthorization_required');
        }
        if (! in_array($status, ['connected', 'token_expired'], true)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::NOT_CONNECTED, 'google_drive_not_connected');
        }
        if (trim((string) $connection->root_folder_id) === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'root_folder_not_selected');
        }

        return $connection;
    }
}
