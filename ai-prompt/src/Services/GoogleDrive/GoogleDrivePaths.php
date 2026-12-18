<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;

/**
 * Pure helpers: names, IDs, query escaping, document MIME policy.
 */
final class GoogleDrivePaths
{
    public const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024;

    /** @var array<string, string> extension => MIME */
    public const DOCUMENT_TYPES = [
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'json' => 'application/json',
        'txt' => 'text/plain',
    ];

    public static function sanitizeName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '-', trim($name));
        $name = trim($name, " .\t");
        if ($name === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'invalid_name');
        }

        return mb_substr($name, 0, 255);
    }

    public static function isValidId(string $id): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_\-]{5,128}$/', $id);
    }

    public static function escapeQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /**
     * Splits "A/B/C" or ['A','B','C'] into sanitized segments.
     *
     * @param  string|list<string>  $path
     * @return list<string>
     */
    public static function segments(string|array $path): array
    {
        $parts = is_array($path) ? $path : explode('/', $path);
        $segments = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'invalid_path');
            }
            $segments[] = self::sanitizeName($part);
        }

        return $segments;
    }

    /**
     * Resolves the upload MIME type. Only Markdown, JSON and plain text are accepted.
     */
    public static function documentMimeType(string $name, ?string $mimeType = null): string
    {
        $allowed = array_unique(array_values(self::DOCUMENT_TYPES));
        $mimeType = $mimeType !== null ? strtolower(trim(explode(';', $mimeType)[0])) : '';

        if ($mimeType !== '') {
            if (! in_array($mimeType, $allowed, true)) {
                throw new GoogleDriveApiException(GoogleDriveApiException::UNSUPPORTED_TYPE, 'unsupported_mime_type');
            }

            return $mimeType;
        }

        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (! isset(self::DOCUMENT_TYPES[$extension])) {
            throw new GoogleDriveApiException(GoogleDriveApiException::UNSUPPORTED_TYPE, 'unsupported_extension');
        }

        return self::DOCUMENT_TYPES[$extension];
    }

    public static function isReadableText(string $mimeType): bool
    {
        $mimeType = strtolower($mimeType);

        return str_starts_with($mimeType, 'text/') || $mimeType === 'application/json';
    }
}
