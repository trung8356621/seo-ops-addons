<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Illuminate\Support\Str;

final class GoogleDriveErrorSanitizer
{
    public static function clean(string $message): string
    {
        $message = Str::limit(trim($message), 240, '');
        $message = (string) preg_replace('/ya29\.[A-Za-z0-9._\-]+/', '[redacted]', $message);
        $message = (string) preg_replace('/1\/\/[A-Za-z0-9._\-]{10,}/', '[redacted]', $message);

        return (string) preg_replace(
            '/(password|api[_ -]?key|secret|token|refresh_token|access_token|authorization_code|client_secret|code)\s*[:=]\s*\S+/i',
            '$1=[redacted]',
            $message,
        );
    }
}
