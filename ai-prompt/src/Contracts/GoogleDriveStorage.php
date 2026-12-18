<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Contracts;

/**
 * Cross-addon capability `integration.google-drive`: owner-scoped Drive storage confined to the
 * Owner's selected root folder. Domain-neutral — consumers own their folder layout and documents.
 *
 * All methods throw Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException
 * (kind: not_connected | reauthorization_required | forbidden | not_found | rate_limited |
 * server_error | invalid_request | outside_root | unsupported_type | network).
 *
 * File arrays: {id, name, mime_type, is_folder, parent_id, version, md5_checksum, size_bytes,
 * modified_time, web_view_link, path}.
 */
interface GoogleDriveStorage
{
    /**
     * @return array{available: bool, status: string, connection_id: int|null, root_folder_id: string|null, root_folder_name: string|null, account_email: string|null}
     */
    public function status(int $ownerId): array;

    /**
     * @param  string|list<string>  $path  relative to root (or to $parentId inside root)
     * @return array{folder_id: string, path: string, created: list<string>}
     */
    public function ensureFolderPath(int $ownerId, string|array $path, ?string $parentId = null): array;

    /**
     * Create-or-update by name within the folder (.md / .json / .txt). Keeps the file ID on update.
     *
     * @return array<string, mixed> file + operation (created|updated|unchanged)
     */
    public function putDocument(int $ownerId, ?string $folderId, string $name, string $content, ?string $mimeType = null): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listFolder(int $ownerId, ?string $folderId = null): array;

    /**
     * @return array<string, mixed>
     */
    public function getFile(int $ownerId, string $fileId): array;

    /**
     * @return array{file: array<string, mixed>, content: string}
     */
    public function readDocument(int $ownerId, string $fileId): array;

    /**
     * @return array{file: array<string, mixed>, content: string}
     */
    public function download(int $ownerId, string $fileId): array;

    /**
     * @return array{changed: bool, file: array<string, mixed>}
     */
    public function detectUpdate(int $ownerId, string $fileId, ?int $knownVersion, ?string $knownMd5 = null): array;

    /**
     * @return array{mode: string, changed: list<array<string, mixed>>, removed: list<string>, scanned: int, truncated: bool}
     */
    public function syncChanges(int $ownerId): array;
}
