<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Application\Publishing;

/**
 * Maps a PublishFailureClassification into a site-level incident signal,
 * or returns null when the failure is article-scoped (validation, media, etc.).
 */
final class PublishingSiteIncidentClassifier
{
    private const ARTICLE_CODES = [
        'automation_missing_rule',
        'automation_rejected',
        'publisher_resolution',
        'media_preflight_blocked',
        'wordpress_slug_fix',
        'PUBLISH_NOT_ELIGIBLE',
        'WP_PUBLISHED_POST_NOT_FOUND',
    ];

    /**
     * @param  array{endpoint?: string|null, raw_message?: string|null}  $context
     */
    public function classify(PublishFailureClassification $classification, array $context = []): ?PublishingSiteIncidentSignal
    {
        $code = trim($classification->code);
        $http = $classification->httpStatus;
        $endpoint = strtolower(trim((string) ($context['endpoint'] ?? '')));
        $hay = strtolower(trim($classification->message.' '.$code.' '.((string) ($context['raw_message'] ?? ''))));

        if ($code === PublishFailureClassifier::CODE_REQUEST_BODY_LOST) {
            return new PublishingSiteIncidentSignal(
                category: 'request_body_lost',
                stateStatus: 'degraded',
                severity: 'warning',
                errorCode: PublishFailureClassifier::CODE_REQUEST_BODY_LOST,
                fingerprint: 'publishing:request_body_lost',
                reason: 'Máy chủ website cắt bớt dữ liệu request lớn (> 16 KB) trước khi tới WordPress.',
                confirmThreshold: 2,
            );
        }

        // Direct disk/quota evidence only — never infer from HTTP 422.
        if ($http !== 422 && $this->hasDirectDiskFullEvidence($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'disk_full',
                stateStatus: 'action_required',
                severity: 'critical',
                errorCode: 'DISK_FULL',
                fingerprint: 'publishing:disk_full',
                reason: 'Hosting báo hết dung lượng đĩa hoặc vượt quota lưu trữ.',
                confirmThreshold: 2,
            );
        }

        if (in_array($code, self::ARTICLE_CODES, true) || $this->looksArticleLevel($hay)) {
            return null;
        }

        if ($http === 404) {
            return $this->classify404($hay, $endpoint);
        }

        if (in_array($http, [401, 403], true) || $this->looksLikeWpAuthOrConfig($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'wp_auth',
                stateStatus: 'action_required',
                severity: 'critical',
                errorCode: 'WP_BRIDGE_AUTH_ERROR',
                fingerprint: 'publishing:wp_auth',
                reason: 'Xác thực hoặc phân quyền WordPress Bridge thất bại (401/403). Cần kiểm tra token/plugin.',
                confirmThreshold: 2,
            );
        }

        if ($http === 429 || $code === 'http_429') {
            return new PublishingSiteIncidentSignal(
                category: 'http_429',
                stateStatus: 'degraded',
                severity: 'warning',
                errorCode: 'HTTP_429',
                fingerprint: 'publishing:http_429',
                reason: 'Website đích đang giới hạn tần suất (HTTP 429 Too Many Requests).',
                confirmThreshold: 3,
            );
        }

        if ($http === 508 || $this->looksLikeHostingOverload($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'hosting_overload',
                stateStatus: 'degraded',
                severity: 'warning',
                errorCode: 'HOSTING_OVERLOAD',
                fingerprint: 'publishing:hosting_overload',
                reason: 'PHP hoặc hosting của website có dấu hiệu quá tải / vượt giới hạn tài nguyên.',
                confirmThreshold: 3,
            );
        }

        if ($http !== null && $http >= 500 && $http <= 599) {
            return new PublishingSiteIncidentSignal(
                category: 'http_5xx',
                stateStatus: 'degraded',
                severity: $http >= 502 ? 'critical' : 'warning',
                errorCode: 'HTTP_5XX',
                fingerprint: 'publishing:http_5xx',
                reason: "Website đích trả về lỗi máy chủ HTTP {$http}.",
                confirmThreshold: 3,
            );
        }

        if ($this->looksLikeDns($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'connectivity',
                stateStatus: 'unreachable',
                severity: 'critical',
                errorCode: 'DNS_ERROR',
                fingerprint: 'publishing:connectivity_dns',
                reason: 'Không thể phân giải DNS của tên miền website đích.',
                confirmThreshold: 2,
            );
        }

        if ($this->looksLikeTls($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'connectivity',
                stateStatus: 'unreachable',
                severity: 'critical',
                errorCode: 'TLS_ERROR',
                fingerprint: 'publishing:connectivity_ssl',
                reason: 'Kết nối SSL/TLS tới website đích thất bại.',
                confirmThreshold: 2,
            );
        }

        if ($http === 408 || $this->looksLikeTimeout($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'connectivity',
                stateStatus: 'unreachable',
                severity: 'critical',
                errorCode: 'CONNECTION_TIMEOUT',
                fingerprint: 'publishing:connectivity_timeout',
                reason: 'Kết nối tới website đích bị quá thời gian chờ (timeout).',
                confirmThreshold: 3,
            );
        }

        if ($this->looksLikeConnectionError($hay)) {
            return new PublishingSiteIncidentSignal(
                category: 'connectivity',
                stateStatus: 'unreachable',
                severity: 'critical',
                errorCode: 'CONNECTION_ERROR',
                fingerprint: 'publishing:connectivity_error',
                reason: 'Không thể kết nối tới máy chủ website đích (refused/reset).',
                confirmThreshold: 3,
            );
        }

        // Ambiguous 400/409/422 or unknown single-article errors do not trigger site incidents.
        return null;
    }

    private function classify404(string $hay, string $endpoint): ?PublishingSiteIncidentSignal
    {
        if (str_contains($hay, 'post not found') || str_contains($hay, 'bài viết không tồn tại')) {
            return null;
        }

        $isBridgeRouteMissing = str_contains($hay, 'rest_no_route')
            || str_contains($hay, 'no route was found')
            || str_contains($hay, '/wp-json/omi-seo-ai')
            || str_contains($hay, 'omi-seo-ai/v1')
            || str_contains($endpoint, 'omi-seo-ai/v1')
            || str_contains($hay, 'plugin thiếu');

        if (! $isBridgeRouteMissing) {
            return null;
        }

        return new PublishingSiteIncidentSignal(
            category: 'wp_auth',
            stateStatus: 'action_required',
            severity: 'critical',
            errorCode: 'WP_BRIDGE_ROUTE_MISSING',
            fingerprint: 'publishing:wp_auth',
            reason: 'Không tìm thấy endpoint WordPress Bridge (HTTP 404 rest_no_route). Cần kiểm tra plugin/permalink.',
            confirmThreshold: 2,
        );
    }

    private function hasDirectDiskFullEvidence(string $hay): bool
    {
        foreach (['disk full', 'no space left on device', 'enospc', 'errno 28', 'quota exceeded', 'disk quota'] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function looksArticleLevel(string $hay): bool
    {
        foreach ([
            'invalid payload',
            'payload contract',
            'validation',
            'mapping sai',
            'duplicate',
            'conflict',
            'missing article',
            'media_preflight',
            'slug_fix',
            'wordpress_slug_fix',
            'cần xử lý trước khi xuất bản',
            'unsupported wordpress post type',
            'invalid post id',
            'không tìm thấy file local',
            'file ảnh hỏng',
        ] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeWpAuthOrConfig(string $hay): bool
    {
        foreach ([
            'authentication',
            'unauthorized',
            'forbidden',
            'permission',
            'capability',
            'domain/connection',
            'connection không hợp lệ',
            'not configured',
            'plugin thiếu',
        ] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeHostingOverload(string $hay): bool
    {
        foreach ([
            'allowed memory size',
            'maximum execution time',
            'fatal error',
            'resource limit',
            'too many requests',
            'server busy',
            'service unavailable',
        ] as $needle) {
            if (str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeDns(string $hay): bool
    {
        return str_contains($hay, 'could not resolve') || str_contains($hay, 'dns');
    }

    private function looksLikeTls(string $hay): bool
    {
        return str_contains($hay, 'ssl') || str_contains($hay, 'tls') || str_contains($hay, 'certificate');
    }

    private function looksLikeTimeout(string $hay): bool
    {
        return str_contains($hay, 'timed out') || str_contains($hay, 'timeout');
    }

    private function looksLikeConnectionError(string $hay): bool
    {
        return str_contains($hay, 'connection refused')
            || str_contains($hay, 'connection reset')
            || str_contains($hay, 'curl error');
    }
}
