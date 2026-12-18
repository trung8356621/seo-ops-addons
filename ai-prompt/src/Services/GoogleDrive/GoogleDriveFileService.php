<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;

/**
 * Generic Drive file operations confined to the connection's root folder tree.
 * Domain-neutral: consumers (e.g. Market Research) pass their own folder paths and documents.
 */
class GoogleDriveFileService
{
    public function __construct(
        private readonly GoogleDriveClient $client,
        private readonly GoogleDriveFileIndex $index,
    ) {}

    /**
     * Find-or-create nested folders under the root (or under $parentId inside the root).
     *
     * @param  string|list<string>  $path  e.g. "Market Research/industry/session"
     * @return array{folder_id: string, path: string, created: list<string>}
     */
    public function ensureFolderPath(GoogleDriveConnection $connection, string|array $path, ?string $parentId = null): array
    {
        $parentId = $this->resolveParent($connection, $parentId);
        $segments = GoogleDrivePaths::segments($path);
        $created = [];

        foreach ($segments as $segment) {
            $existing = $this->findChild($connection, $parentId, $segment, foldersOnly: true);
            if ($existing !== null) {
                $parentId = (string) $existing['id'];

                continue;
            }

            $folder = $this->client->createFolder($connection, $segment, $parentId);
            $this->index->record($connection, $folder);
            $parentId = (string) $folder['id'];
            $created[] = $parentId;
        }

        return [
            'folder_id' => $parentId,
            'path' => implode('/', $segments),
            'created' => $created,
        ];
    }

    /**
     * @return array<string, mixed> normalized file
     */
    public function createFolder(GoogleDriveConnection $connection, string $name, ?string $parentId = null): array
    {
        $parentId = $this->resolveParent($connection, $parentId);
        $folder = $this->client->createFolder($connection, GoogleDrivePaths::sanitizeName($name), $parentId);
        $this->index->record($connection, $folder);

        return $this->normalize($connection, $folder);
    }

    /**
     * Creates or updates (same name in same folder) a Markdown / JSON / text document.
     * Updating keeps the Drive file ID; Drive bumps `version`.
     *
     * @return array<string, mixed> normalized file + `operation` (created|updated|unchanged)
     */
    public function putDocument(
        GoogleDriveConnection $connection,
        ?string $parentId,
        string $name,
        string $content,
        ?string $mimeType = null,
    ): array {
        $parentId = $this->resolveParent($connection, $parentId);
        $name = GoogleDrivePaths::sanitizeName($name);
        $mimeType = GoogleDrivePaths::documentMimeType($name, $mimeType);

        if (strlen($content) > GoogleDrivePaths::MAX_DOCUMENT_BYTES) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'document_too_large');
        }
        if ($mimeType === 'application/json' && ! json_validate($content)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'invalid_json_document');
        }

        $existing = $this->findChild($connection, $parentId, $name, foldersOnly: false);
        if ($existing !== null && (string) ($existing['md5Checksum'] ?? '') === md5($content)) {
            $this->index->record($connection, $existing);

            return $this->normalize($connection, $existing) + ['operation' => 'unchanged'];
        }

        if ($existing !== null) {
            $file = $this->client->updateFileContent($connection, (string) $existing['id'], $mimeType, $content);
            $operation = 'updated';
        } else {
            $file = $this->client->uploadFile($connection, $name, $parentId, $mimeType, $content);
            $operation = 'created';
        }

        if (! isset($file['parents'])) {
            $file['parents'] = [$parentId];
        }
        $this->index->record($connection, $file);

        return $this->normalize($connection, $file) + ['operation' => $operation];
    }

    /**
     * Lists direct children of a folder inside the root (all pages, bounded).
     *
     * @return list<array<string, mixed>>
     */
    public function listFolder(GoogleDriveConnection $connection, ?string $folderId = null, int $maxItems = 1000): array
    {
        $folderId = $this->resolveParent($connection, $folderId);
        $query = "'".GoogleDrivePaths::escapeQueryValue($folderId)."' in parents and trashed = false";

        $items = [];
        $pageToken = null;
        do {
            $page = $this->client->listFiles($connection, $query, $pageToken, 200);
            foreach ($page['files'] as $file) {
                $this->index->record($connection, $file);
                $items[] = $this->normalize($connection, $file);
            }
            $pageToken = $page['nextPageToken'];
        } while ($pageToken !== null && count($items) < $maxItems);

        return array_slice($items, 0, $maxItems);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetadata(GoogleDriveConnection $connection, string $fileId): array
    {
        $file = $this->authorizedFile($connection, $fileId);

        return $this->normalize($connection, $file);
    }

    /**
     * @return array{file: array<string, mixed>, content: string}
     */
    public function readText(GoogleDriveConnection $connection, string $fileId): array
    {
        $download = $this->download($connection, $fileId);
        if (! GoogleDrivePaths::isReadableText((string) $download['file']['mime_type'])) {
            throw new GoogleDriveApiException(GoogleDriveApiException::UNSUPPORTED_TYPE, 'not_a_text_document');
        }

        return $download;
    }

    /**
     * @return array{file: array<string, mixed>, content: string}
     */
    public function download(GoogleDriveConnection $connection, string $fileId): array
    {
        $file = $this->authorizedFile($connection, $fileId);
        $mime = (string) ($file['mimeType'] ?? '');
        if ($mime === GoogleDriveClient::FOLDER_MIME || str_starts_with($mime, 'application/vnd.google-apps.')) {
            throw new GoogleDriveApiException(GoogleDriveApiException::UNSUPPORTED_TYPE, 'google_native_or_folder_not_downloadable');
        }

        return [
            'file' => $this->normalize($connection, $file),
            'content' => $this->client->downloadContent($connection, $fileId),
        ];
    }

    /**
     * Compares a known version/checksum with Drive (cheap metadata call).
     *
     * @return array{changed: bool, file: array<string, mixed>}
     */
    public function detectUpdate(GoogleDriveConnection $connection, string $fileId, ?int $knownVersion, ?string $knownMd5 = null): array
    {
        $file = $this->authorizedFile($connection, $fileId);
        $version = isset($file['version']) ? (int) $file['version'] : null;
        $md5 = isset($file['md5Checksum']) ? (string) $file['md5Checksum'] : null;

        $changed = ($knownVersion !== null && $version !== null && $version !== $knownVersion)
            || ($knownMd5 !== null && $md5 !== null && $md5 !== $knownMd5)
            || ($knownVersion === null && $knownMd5 === null);

        return ['changed' => $changed, 'file' => $this->normalize($connection, $file)];
    }

    /**
     * Fetches metadata and enforces that the item lives under the configured root folder.
     *
     * @return array<string, mixed>
     */
    public function authorizedFile(GoogleDriveConnection $connection, string $fileId): array
    {
        $fileId = trim($fileId);
        if (! GoogleDrivePaths::isValidId($fileId)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'invalid_file_id');
        }
        $this->requireRoot($connection);

        $file = $this->client->getFile($connection, $fileId);
        if ((bool) ($file['trashed'] ?? false)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::NOT_FOUND, 'file_trashed', 404);
        }

        if (! $this->isUnderRoot($connection, $file)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::OUTSIDE_ROOT, 'file_outside_root_folder', 403);
        }

        $this->index->record($connection, $file);

        return $file;
    }

    /**
     * @param  array<string, mixed>  $file
     */
    private function isUnderRoot(GoogleDriveConnection $connection, array $file): bool
    {
        $root = (string) $connection->root_folder_id;
        if ((string) ($file['id'] ?? '') === $root) {
            return true;
        }

        $parents = is_array($file['parents'] ?? null) ? $file['parents'] : [];
        $current = (string) ($parents[0] ?? '');

        for ($depth = 0; $depth < 32 && $current !== ''; $depth++) {
            if ($current === $root) {
                return true;
            }

            $known = $this->index->isUnderRoot($connection, $current);
            if ($known !== null) {
                return $known;
            }

            try {
                $parent = $this->client->getFile($connection, $current);
            } catch (GoogleDriveApiException $e) {
                if (in_array($e->kind, [GoogleDriveApiException::NOT_FOUND, GoogleDriveApiException::FORBIDDEN], true)) {
                    return false;
                }
                throw $e;
            }
            $grand = is_array($parent['parents'] ?? null) ? (string) ($parent['parents'][0] ?? '') : '';
            if ($grand === '') {
                return false;
            }
            $this->index->record($connection, $parent);
            $current = $grand;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findChild(GoogleDriveConnection $connection, string $parentId, string $name, bool $foldersOnly): ?array
    {
        $query = "'".GoogleDrivePaths::escapeQueryValue($parentId)."' in parents"
            ." and name = '".GoogleDrivePaths::escapeQueryValue($name)."'"
            .' and trashed = false'
            .($foldersOnly
                ? " and mimeType = '".GoogleDriveClient::FOLDER_MIME."'"
                : " and mimeType != '".GoogleDriveClient::FOLDER_MIME."'");

        $page = $this->client->listFiles($connection, $query, null, 10);

        return $page['files'][0] ?? null;
    }

    private function resolveParent(GoogleDriveConnection $connection, ?string $parentId): string
    {
        $root = $this->requireRoot($connection);
        $parentId = trim((string) $parentId);
        if ($parentId === '' || $parentId === $root) {
            return $root;
        }

        if ($this->index->isKnownLiveFolder($connection, $parentId)
            && $this->index->isUnderRoot($connection, $parentId) === true) {
            return $parentId;
        }

        $file = $this->authorizedFile($connection, $parentId);
        if (($file['mimeType'] ?? '') !== GoogleDriveClient::FOLDER_MIME) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'parent_not_a_folder');
        }

        return $parentId;
    }

    private function requireRoot(GoogleDriveConnection $connection): string
    {
        $root = trim((string) $connection->root_folder_id);
        if ($root === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'root_folder_not_selected');
        }

        return $root;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    private function normalize(GoogleDriveConnection $connection, array $file): array
    {
        $id = (string) ($file['id'] ?? '');
        $parents = is_array($file['parents'] ?? null) ? array_values($file['parents']) : [];

        return [
            'id' => $id,
            'name' => (string) ($file['name'] ?? ''),
            'mime_type' => (string) ($file['mimeType'] ?? ''),
            'is_folder' => ($file['mimeType'] ?? '') === GoogleDriveClient::FOLDER_MIME,
            'parent_id' => $parents[0] ?? null,
            'version' => isset($file['version']) ? (int) $file['version'] : null,
            'md5_checksum' => $file['md5Checksum'] ?? null,
            'size_bytes' => isset($file['size']) ? (int) $file['size'] : null,
            'modified_time' => $file['modifiedTime'] ?? null,
            'web_view_link' => $file['webViewLink'] ?? null,
            'path' => $id !== '' ? $this->index->relativePath($connection, $id) : null,
        ];
    }
}
