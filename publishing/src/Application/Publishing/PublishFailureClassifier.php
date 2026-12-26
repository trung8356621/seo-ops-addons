<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Application\Publishing;

use Carbon\Carbon;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException;
use Throwable;

/**
 * Single place to classify publish failures as retryable vs permanent.
 */
final class PublishFailureClassifier
{
    public const CODE_REQUEST_BODY_LOST = 'WP_REQUEST_BODY_LOST';

    public const REQUEST_BODY_LOST_HINT = 'Máy chủ site không nhận đủ nội dung gửi lên (request lớn bị cắt trước khi tới WordPress) — cần kiểm tra giới hạn body của hosting; hệ thống tự thử lại.';

    private const RETRYABLE_HTTP = [408, 429, 500, 502, 503, 504, 520, 521, 522, 523, 524];

    /** Credentials rejected or bridge route missing — an admin must act. */
    private const PERMANENT_HTTP = [401, 403, 404];

    /** Classified by message/code; permanent only when the cause is recognised. */
    private const AMBIGUOUS_CLIENT_HTTP = [400, 409, 422];

    /** Codes that are infrastructure by definition (worker / lease / dispatch). */
    private const TRANSIENT_CODES = [
        'lease_expired',
        'worker_killed',
        'DELIVERY_WORKER_STALLED',
        'STALE_DISPATCH_CLAIM',
    ];

    /**
     * @param  array{http_status?: int|null, retry_after?: int|string|null, code?: string|null, message?: string|null}  $context
     */
    public function classify(?Throwable $exception = null, array $context = []): PublishFailureClassification
    {
        $http = isset($context['http_status']) ? (int) $context['http_status'] : null;
        if ($http !== null && $http <= 0) {
            $http = null;
        }

        $rawMessage = trim((string) ($context['message'] ?? $exception?->getMessage() ?? ''));
        if ($http === null) {
            // Pipeline results carry the WordPress status only inside the message
            // ("WordPress trả lỗi HTTP 422 — ..."); recover it so 4xx is not retried blindly.
            $http = $this->httpStatusFromMessage($rawMessage);
        }
        $rawCode = trim((string) ($context['code'] ?? ''));
        $sanitized = $this->sanitizeMessage($rawMessage !== '' ? $rawMessage : ($rawCode !== '' ? $rawCode : 'Publish failed.'));

        // Refused by the publishing gate: a person has to approve or confirm first, trying again cannot help.
        if (PublishingGateBlockedException::isGateCode($rawCode)) {
            return $rawCode === PublishingGateBlockedException::CODE_PREFIX.PublishingGateBlockedException::ALREADY_SENDING
                ? new PublishFailureClassification(retryable: true, code: $rawCode, message: $sanitized, httpStatus: $http)
                : $this->permanent($rawCode, $sanitized, $http);
        }

        $hay = strtolower($sanitized.' '.$rawCode);

        // Request body dropped by the site's web server before WordPress ran (production:
        // mayhopphat.com loses JSON bodies over ~16 KiB, so the bridge answers 422 "Post title is
        // required" / 400 "Missing parameter(s)" although Laravel sent them). Nothing was written
        // on WordPress, so retrying is safe; it heals once the hosting is fixed.
        if ($this->looksLikeLostRequestBody($hay, $http)) {
            return new PublishFailureClassification(
                retryable: true,
                code: self::CODE_REQUEST_BODY_LOST,
                message: $this->sanitizeMessage(self::REQUEST_BODY_LOST_HINT.' Chi tiết: '.$sanitized),
                httpStatus: $http,
                transient: true,
            );
        }

        if ($http === 429) {
            return new PublishFailureClassification(
                retryable: true,
                code: $rawCode !== '' ? $rawCode : 'http_429',
                message: $sanitized,
                httpStatus: 429,
                retryAfter: $this->resolveRetryAfter($context['retry_after'] ?? null),
                transient: true,
            );
        }

        if ($http !== null && in_array($http, self::RETRYABLE_HTTP, true)) {
            return new PublishFailureClassification(
                retryable: true,
                code: $rawCode !== '' ? $rawCode : 'http_'.$http,
                message: $sanitized,
                httpStatus: $http,
                transient: true,
            );
        }

        // Credentials / plugin route missing: an admin has to act, retrying cannot help.
        if ($http !== null && in_array($http, self::PERMANENT_HTTP, true)) {
            return $this->permanent($rawCode, $sanitized, $http);
        }

        if ($this->looksPermanent($hay)) {
            return $this->permanent($rawCode, $sanitized, $http);
        }

        // 400/409/422 are not automatically the user's fault: only the causes recognised above are
        // permanent. Anything else is "unknown" — retried with backoff, capped at MAX_ATTEMPTS.
        if ($http !== null && in_array($http, self::AMBIGUOUS_CLIENT_HTTP, true)) {
            return new PublishFailureClassification(
                retryable: true,
                code: $rawCode !== '' ? $rawCode : 'http_'.$http,
                message: $sanitized,
                httpStatus: $http,
            );
        }

        if ($this->looksRetryable($hay) || in_array($rawCode, self::TRANSIENT_CODES, true)) {
            return new PublishFailureClassification(
                retryable: true,
                code: $rawCode !== '' ? $rawCode : 'transient_error',
                message: $sanitized,
                httpStatus: $http,
                transient: true,
            );
        }

        if ($rawCode === 'WP_PUBLISHED_POST_NOT_FOUND') {
            return new PublishFailureClassification(
                retryable: true,
                code: $rawCode,
                message: $sanitized,
                httpStatus: $http,
            );
        }

        // Unknown → retryable but capped (safer than silent stuck, never endless).
        return new PublishFailureClassification(
            retryable: true,
            code: $rawCode !== '' ? $rawCode : 'unknown_error',
            message: $sanitized,
            httpStatus: $http,
        );
    }

    public function isTransientCode(string $code): bool
    {
        return in_array($code, self::TRANSIENT_CODES, true) || $code === self::CODE_REQUEST_BODY_LOST;
    }

    private function permanent(string $rawCode, string $message, ?int $http): PublishFailureClassification
    {
        return new PublishFailureClassification(
            retryable: false,
            code: $rawCode !== '' ? $rawCode : ($http !== null ? 'http_'.$http : 'permanent_error'),
            message: $message,
            httpStatus: $http,
        );
    }

    /**
     * The bridge validates fields Laravel always sends (title, attachment_id …). Seeing them
     * reported missing, or WordPress failing to parse the JSON, means the body never arrived.
     */
    private function looksLikeLostRequestBody(string $hay, ?int $http): bool
    {
        if ($http !== null && ! in_array($http, [400, 422], true)) {
            return false;
        }

        foreach ([
            'post title is required',
            'missing parameter(s)',
            'rest_missing_callback_param',
            'invalid json body passed',
            'rest_invalid_json',
            self::CODE_REQUEST_BODY_LOST,
        ] as $needle) {
            if (str_contains($hay, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    public function sanitizeMessage(string $message): string
    {
        $message = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [redacted]', $message) ?? $message;
        $message = preg_replace('/(authorization|token|password|secret|api[_-]?key)\s*[:=]\s*\S+/i', '$1=[redacted]', $message) ?? $message;
        $message = preg_replace('/https?:\/\/[^\s]+@(?:[^\s\/]+)/i', '[redacted-url]', $message) ?? $message;

        return mb_substr(trim($message), 0, 500);
    }

    private function looksPermanent(string $hay): bool
    {
        foreach ([
            'authentication',
            'unauthorized',
            'forbidden',
            'permission',
            'capability',
            'invalid payload',
            'payload contract',
            'validation',
            'domain/connection',
            'connection không hợp lệ',
            'mapping sai',
            'duplicate',
            'conflict',
            'not configured',
            'missing article',
            'plugin thiếu',
            'media_preflight',
            'slug_fix',
            'wordpress_slug_fix',
            'cần xử lý trước khi xuất bản',
            'unsupported wordpress post type',
            'invalid post id',
            // Local media file missing/corrupt — the user must re-upload; retrying cannot fix it.
            'không tìm thấy file local',
            'file ảnh hỏng',
        ] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function httpStatusFromMessage(string $message): ?int
    {
        if ($message === '' || preg_match('/\bHTTP[\s_:]*([1-5]\d{2})\b/i', $message, $m) !== 1) {
            return null;
        }

        $status = (int) $m[1];

        return $status >= 400 ? $status : null;
    }

    private function looksRetryable(string $hay): bool
    {
        foreach ([
            'timeout',
            'timed out',
            'connection reset',
            'connection refused',
            'could not resolve',
            'dns',
            'curl error',
            'ssl',
            'temporarily unavailable',
            'lease expired',
            'worker',
            '503',
            '502',
            '504',
            '429',
            '408',
        ] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function resolveRetryAfter(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $seconds = (int) $raw;

            return $seconds > 0 ? now()->addSeconds($seconds) : null;
        }

        if (is_string($raw)) {
            try {
                $parsed = Carbon::parse($raw);
                if ($parsed->isFuture()) {
                    return $parsed;
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
