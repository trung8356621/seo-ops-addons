<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\DataTransfer\AiFailureDecision;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\BudgetExceeded;
use Omnichannel\Addons\AiPrompt\Support\AiFailureClass;
use Omnichannel\Addons\AiPrompt\Support\AiFailureRuntimeAction;
use Omnichannel\Addons\AiPrompt\Support\AiFailureScope;
use Omnichannel\Addons\AiPrompt\Support\AiRuntimeHealthStatus;
use Omnichannel\Addons\Seo\Support\GeminiModelVersionPolicy;
use TypeError;
use Throwable;

/**
 * Central AI failure → fallback decision.
 *
 * STOP (no further candidates):
 *   - system/config/invariant / TypeError / LogicException
 *   - invalid workflow/hook definition
 *   - tenant/permission/database/internal serialization
 *   - deterministic application request bugs (400/422 unsupported parameter)
 *   - application output-quality / business validation (not provider transport)
 *
 * CONTINUE (try next candidate; do not treat as connection health failure):
 *   - provider empty output / refusal / invalid|malformed|truncated provider output
 *   - billing / credential / rate-limit / transient provider HTTP failures
 *
 * Only when all eligible routes fail → AiRoutesExhaustedException.
 */
final class AiProviderFailureClassifier
{
    public const TRANSPORT_TIMEOUT_CODE = 'transport_timeout';

    /**
     * @param  array<string, mixed>  $context
     */
    public function classify(Throwable $exception, array $context = []): AiFailureDecision
    {
        if ($exception instanceof \Omnichannel\Addons\AiPrompt\Exceptions\AiRouteCapabilitySkipException
            || (($exception instanceof PromptRunException) && ($exception->context['capability_skip'] ?? false) === true)
        ) {
            return $this->allow(
                category: AiFailureClass::ContextLimitExceeded,
                scope: AiFailureScope::Model,
                safeMessage: 'Route skipped: capability/budget mismatch before provider call.',
                errorCode: 'capability_skip',
                failureStage: 'pre_request',
                requestSent: false,
                responseReceived: false,
                affectsRuntimeHealth: false,
            );
        }

        if ($this->isOutputQualityFailure($exception, $context)) {
            $failureCode = (string) ($context['failure_code'] ?? '');
            if ($exception instanceof PromptRunException) {
                $failureCode = (string) ($exception->context['failure_code'] ?? $failureCode);
            }
            // sectioned_free section sanity checks: allow free-model fallback within the section.
            if (
                ($context['retryable'] ?? false) === true
                || ($exception instanceof PromptRunException && $exception->isRetryable())
            ) {
                if (in_array($failureCode, [
                    'SECTION_INCOMPLETE',
                    'SECTION_EMPTY',
                    'SECTION_TRUNCATED',
                    'SECTION_LANGUAGE_DRIFT',
                ], true)) {
                    return $this->allow(
                        category: AiFailureClass::OutputQuality,
                        scope: AiFailureScope::Model,
                        safeMessage: 'Section output incomplete — trying next free model.',
                        errorCode: $failureCode !== '' ? $failureCode : 'section_incomplete',
                        failureStage: 'validation',
                        requestSent: true,
                        responseReceived: true,
                        affectsRuntimeHealth: false,
                    );
                }
            }

            return $this->deny(
                category: AiFailureClass::OutputQuality,
                scope: AiFailureScope::Model,
                safeMessage: 'Provider output failed content quality checks.',
                errorCode: 'output_quality',
                failureStage: 'validation',
                requestSent: true,
                responseReceived: true,
                affectsRuntimeHealth: false,
            );
        }

        if ($exception instanceof BudgetExceeded) {
            return $this->deny(
                category: AiFailureClass::ContextLimitExceeded,
                scope: AiFailureScope::Model,
                safeMessage: 'Prompt hook budget exceeded.',
                errorCode: 'budget_exceeded',
                failureStage: 'pre_request',
                requestSent: false,
                responseReceived: false,
                affectsRuntimeHealth: false,
            );
        }

        // Application output-contract failures after a successful provider transport:
        // continue to the next physical route unless marked terminal (OutputQuality path above).
        if ($exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\OutputTruncated
            || $exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\InvalidOutput
            || $exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\MissingRequiredSection
            || $exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\InvalidSectionOutput
        ) {
            $code = $exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\PromptHookFailure
                ? $exception->failureCode->value
                : 'output_validation';
            if ($exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\InvalidOutput
                && preg_match('/^([A-Z][A-Z0-9_]+):/', $exception->getMessage(), $matches) === 1
            ) {
                $code = (string) $matches[1];
            }

            $safeMessage = $exception instanceof \Omnichannel\Addons\AiPrompt\PromptHooks\Exceptions\OutputTruncated
                ? 'OUTPUT_TRUNCATED — trying next eligible paid physical route.'
                : 'Output failed prompt validation contract — trying next route.';

            return $this->allow(
                category: AiFailureClass::ProviderInvalidOutput,
                scope: AiFailureScope::Model,
                safeMessage: $safeMessage,
                errorCode: $code,
                failureStage: 'validation',
                requestSent: true,
                responseReceived: true,
                affectsRuntimeHealth: false,
            );
        }

        if ($this->isSystemFailure($exception, $context)) {
            return $this->deny(
                category: AiFailureClass::SystemError,
                scope: AiFailureScope::System,
                safeMessage: $this->sanitizeMessage($exception->getMessage()),
                httpStatus: $this->httpStatus($exception) ?: null,
                failureStage: 'pipeline',
                requestSent: false,
                responseReceived: false,
                affectsRuntimeHealth: true,
            );
        }

        $httpStatus = $this->httpStatus($exception);
        $message = $exception->getMessage();
        $lower = strtolower($message);
        $providerCode = $this->providerErrorCode($exception);

        if ($this->matchesContextLimit($httpStatus, $lower, $providerCode)) {
            return $this->deny(
                category: AiFailureClass::ContextLimitExceeded,
                scope: AiFailureScope::Model,
                safeMessage: 'Context or output budget exceeded.',
                errorCode: $httpStatus > 0 ? (string) $httpStatus : 'context_limit',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: $httpStatus > 0,
            );
        }

        // OpenRouter (and similar relays) return HTTP 400 "Request path cannot be relayed"
        // for upstream/network path blocks — NOT an application payload bug. Stop retrying
        // the same connection; allow fallback to other providers/routes.
        if ($this->matchesProviderRelayPathBlocked($httpStatus, $lower)) {
            return $this->allow(
                category: AiFailureClass::TransientProvider,
                scope: AiFailureScope::Connection,
                safeMessage: 'Provider relay path unavailable.',
                errorCode: $httpStatus > 0 ? (string) $httpStatus : 'relay_path_blocked',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                healthStatus: AiRuntimeHealthStatus::Degraded,
                applyCooldown: true,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
            );
        }

        if ($this->matchesRequestInvalid($httpStatus, $lower, $providerCode)) {
            return $this->deny(
                category: AiFailureClass::RequestInvalid,
                scope: AiFailureScope::System,
                safeMessage: 'Invalid provider request payload or unsupported parameter.',
                errorCode: $httpStatus > 0 ? (string) $httpStatus : 'request_invalid',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                failureStage: 'pre_request',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: $httpStatus > 0,
                affectsRuntimeHealth: false,
            );
        }

        // --- BILLING (allow fallback) ---
        if ($httpStatus === 402 || $this->matchesBilling($lower, $providerCode)) {
            $billingExhausted = $this->matchesBillingExhausted($lower, $providerCode);

            // Account empty → global paid lock. Request-scoped budget (e.g. longform
            // needs more credits / fewer max_tokens) must NOT disable the provider for
            // other workloads/profiles (text.reasoning may still be usable).
            return $this->allow(
                category: $billingExhausted
                    ? AiFailureClass::BillingExhausted
                    : AiFailureClass::InsufficientBudgetForRequest,
                scope: AiFailureScope::ConnectionPaid,
                safeMessage: $billingExhausted
                    ? 'Paid balance exhausted.'
                    : 'Insufficient budget for this request.',
                errorCode: '402',
                httpStatus: 402,
                healthStatus: AiRuntimeHealthStatus::BudgetLimited,
                manualUnlockRequired: $billingExhausted,
                lockConnectionPaid: $billingExhausted,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
                // Request-scoped budget: observability + profile suppress only (no paid lock).
                affectsRuntimeHealth: true,
            );
        }

        // --- PROVIDER API REQUEST FAILURES (allow fallback) ---
        if ($httpStatus === 401 || $this->matchesCredentialInvalid($lower, $providerCode)) {
            return $this->allow(
                category: AiFailureClass::CredentialInvalid,
                scope: AiFailureScope::Connection,
                safeMessage: 'Invalid API credentials.',
                errorCode: '401',
                httpStatus: 401,
                healthStatus: AiRuntimeHealthStatus::ConnectionLocked,
                manualUnlockRequired: true,
                lockConnection: true,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
            );
        }

        if ($httpStatus === 403) {
            if ($this->matchesModelAccessDenied($lower)) {
                return $this->allow(
                    category: AiFailureClass::ModelAccessDenied,
                    scope: AiFailureScope::Model,
                    safeMessage: 'Model access denied.',
                    errorCode: '403',
                    httpStatus: 403,
                    healthStatus: AiRuntimeHealthStatus::Degraded,
                    failureStage: 'provider_http',
                    providerErrorCode: $providerCode,
                    requestSent: true,
                    responseReceived: true,
                );
            }

            return $this->allow(
                category: AiFailureClass::AccountRestricted,
                scope: AiFailureScope::Connection,
                safeMessage: 'Account or credential restriction.',
                errorCode: '403',
                httpStatus: 403,
                healthStatus: AiRuntimeHealthStatus::Degraded,
                manualUnlockRequired: true,
                lockConnection: true,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
            );
        }

        if ($httpStatus === 404 || $this->matchesModelNotFound($lower)) {
            return $this->allow(
                category: AiFailureClass::ModelNotFound,
                scope: AiFailureScope::Model,
                safeMessage: 'Model not found.',
                errorCode: '404',
                httpStatus: 404,
                healthStatus: AiRuntimeHealthStatus::Unavailable,
                markModelUnavailable: true,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
            );
        }

        if ($httpStatus === 429 || $this->matchesRateLimit($lower, $providerCode)) {
            if ($dailyFreeQuota = $this->extractDailyFreeQuotaExhausted($exception, $lower)) {
                return $this->allow(
                    category: AiFailureClass::DailyFreeQuotaExhausted,
                    scope: AiFailureScope::ConnectionFree,
                    safeMessage: 'OpenRouter daily free model quota exhausted.',
                    errorCode: '429',
                    httpStatus: 429,
                    healthStatus: AiRuntimeHealthStatus::Degraded,
                    manualUnlockRequired: false,
                    applyCooldown: false,
                    markModelUnavailable: false,
                    lockConnection: false,
                    lockConnectionPaid: false,
                    suppressConnectionFree: true,
                    failureStage: 'provider_http',
                    providerErrorCode: $providerCode,
                    requestSent: true,
                    responseReceived: true,
                    affectsRuntimeHealth: true,
                    limitSource: $dailyFreeQuota['limit_source'],
                    rateLimitLimit: $dailyFreeQuota['rate_limit_limit'],
                    rateLimitRemaining: $dailyFreeQuota['rate_limit_remaining'],
                    rateLimitReset: $dailyFreeQuota['rate_limit_reset'],
                    freeDailyResetAt: $dailyFreeQuota['free_daily_reset_at'],
                );
            }

            if ($this->matchesAccountWideQuota($lower, $providerCode) || $this->matchesBilling($lower, $providerCode)) {
                return $this->allow(
                    category: AiFailureClass::RateLimited,
                    scope: AiFailureScope::Connection,
                    safeMessage: 'Account or API-key quota exhausted.',
                    errorCode: '429',
                    httpStatus: 429,
                    healthStatus: AiRuntimeHealthStatus::ConnectionLocked,
                    manualUnlockRequired: true,
                    lockConnection: true,
                    applyCooldown: false,
                    failureStage: 'provider_http',
                    providerErrorCode: $providerCode,
                    requestSent: true,
                    responseReceived: true,
                );
            }

            return $this->allow(
                category: AiFailureClass::RateLimited,
                scope: AiFailureScope::Model,
                safeMessage: 'Rate limited.',
                errorCode: '429',
                httpStatus: 429,
                healthStatus: AiRuntimeHealthStatus::Degraded,
                applyCooldown: true,
                failureStage: 'provider_http',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
            );
        }

        // Transport failure with NO HTTP response. Connect-phase failures (DNS / refused / TLS /
        // connect timeout) mean the connection endpoint itself is unreachable → connection-scoped
        // bounded cooldown (half-open probe recovery, never a hard lock). A response timeout stays
        // model-scoped (one slow upstream model on a relay must not cool the whole key), but carries
        // errorCode transport_timeout so the router can prefer another connection in-execution and
        // health can escalate repeated timeouts to a bounded connection cooldown.
        if ($httpStatus === 0) {
            $transport = $this->transportFailureKind($exception, $lower);
            if ($transport === 'connect') {
                return $this->allow(
                    category: AiFailureClass::TransientProvider,
                    scope: AiFailureScope::Connection,
                    safeMessage: 'Provider connection unreachable (network / DNS / TLS).',
                    errorCode: 'transport_connect',
                    healthStatus: AiRuntimeHealthStatus::Degraded,
                    applyCooldown: true,
                    failureStage: 'transport',
                    providerErrorCode: $providerCode,
                    requestSent: false,
                    responseReceived: false,
                );
            }
            if ($transport === 'timeout') {
                return $this->allow(
                    category: AiFailureClass::TransientProvider,
                    scope: AiFailureScope::Model,
                    safeMessage: 'Provider request timed out without a response.',
                    errorCode: self::TRANSPORT_TIMEOUT_CODE,
                    healthStatus: AiRuntimeHealthStatus::Degraded,
                    applyCooldown: true,
                    failureStage: 'transport',
                    providerErrorCode: $providerCode,
                    requestSent: true,
                    responseReceived: false,
                );
            }
        }

        if ($this->matchesTransientProvider($httpStatus, $lower, $providerCode)
            || GeminiModelVersionPolicy::isProviderUnavailableError($message)
        ) {
            // 5xx / transport blips stay Degraded+cooldown — never hard Unavailable.
            // Hard unavailable is for retired/missing models (see 404 / explicit policy).
            $hardUnavailable = GeminiModelVersionPolicy::isProviderUnavailableError($message)
                && ! in_array($httpStatus, [0, 408, 425, 429, 500, 502, 503, 504], true);

            return $this->allow(
                category: AiFailureClass::TransientProvider,
                scope: AiFailureScope::Model,
                safeMessage: 'Transient provider failure.',
                errorCode: $httpStatus > 0 ? (string) $httpStatus : 'transient',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                healthStatus: AiRuntimeHealthStatus::Degraded,
                applyCooldown: true,
                markModelUnavailable: $hardUnavailable,
                failureStage: $httpStatus > 0 ? 'provider_http' : 'transport',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: $httpStatus > 0,
            );
        }

        // --- POST-RESPONSE PROVIDER OUTPUT (allow fallback; do not lock connection health) ---
        if ($this->matchesProviderRefusal($lower)) {
            return $this->allow(
                category: AiFailureClass::ProviderRefusal,
                scope: AiFailureScope::Model,
                safeMessage: 'Provider refused the request.',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                failureStage: 'output',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
                affectsRuntimeHealth: false,
            );
        }

        if ($this->matchesEmptyOutput($lower)) {
            return $this->allow(
                category: AiFailureClass::ProviderEmptyOutput,
                scope: AiFailureScope::Model,
                safeMessage: 'Provider returned empty output.',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                failureStage: 'output',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
                affectsRuntimeHealth: false,
            );
        }

        if ($this->matchesInvalidOutput($lower)) {
            return $this->allow(
                category: AiFailureClass::ProviderInvalidOutput,
                scope: AiFailureScope::Model,
                safeMessage: 'Provider output invalid for expected contract.',
                httpStatus: $httpStatus > 0 ? $httpStatus : null,
                failureStage: 'parse',
                providerErrorCode: $providerCode,
                requestSent: true,
                responseReceived: true,
                affectsRuntimeHealth: false,
            );
        }

        // Explicit retryable flag alone is NOT evidence of provider failure.
        // Only Continue when transport/provider patterns already matched above.
        return $this->deny(
            category: AiFailureClass::SystemError,
            scope: AiFailureScope::System,
            safeMessage: $this->sanitizeMessage($message),
            httpStatus: $httpStatus > 0 ? $httpStatus : null,
            failureStage: 'pipeline',
            providerErrorCode: $providerCode,
            requestSent: null,
            responseReceived: null,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function isOutputQualityFailure(Throwable $exception, array $context): bool
    {
        if (($context['classification'] ?? null) === AiFailureClass::OutputQuality->value) {
            return true;
        }

        if ($exception instanceof PromptRunException) {
            if ($exception->classification() === AiFailureClass::OutputQuality->value) {
                return true;
            }
            if (($exception->context['classification'] ?? null) === AiFailureClass::OutputQuality->value) {
                return true;
            }
        }

        $lower = strtolower($exception->getMessage());

        return str_contains($lower, 'output quality')
            || str_contains($lower, 'content quality rejected')
            || str_contains($lower, 'failed content quality');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function isSystemFailure(Throwable $exception, array $context): bool
    {
        if ($exception instanceof TypeError) {
            return true;
        }

        if ($exception instanceof \LogicException || $exception instanceof \InvalidArgumentException) {
            return true;
        }

        if ($context['system_error'] ?? false) {
            return true;
        }

        $lower = strtolower($exception->getMessage());
        $systemPatterns = [
            'invalid prompt hook',
            'hook definition',
            'missing required',
            'required internal variable',
            'invalid workflow',
            'workflow configuration',
            'tenant mismatch',
            'permission violation',
            'database',
            'sqlstate',
            'serialization',
            'invariant',
            'prompt không có nội dung',
            'prompt không có khối nhiệm vụ',
            'prompt thiếu khối',
            'unknown routing profile',
            'ai connection not found',
            'cross tenant',
            'model lacks capability',
            'capability mismatch',
            'keyword discovery prompt is not bound',
            'keyword discovery prompt record is missing',
        ];

        foreach ($systemPatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        if ($exception instanceof PromptRunException) {
            $classification = $exception->classification();
            if ($classification !== null && str_starts_with($classification, 'system.')) {
                return true;
            }
        }

        return false;
    }

    private function httpStatus(Throwable $exception): int
    {
        $code = (int) $exception->getCode();
        if ($code >= 400 && $code <= 599) {
            return $code;
        }

        if ($exception instanceof PromptRunException) {
            $audit = $exception->audit();
            $status = (int) ($audit['http_status'] ?? $audit['status'] ?? 0);
            if ($status >= 400 && $status <= 599) {
                return $status;
            }
        }

        if (preg_match(
            '/(?:\bHTTP[\/\s-]*)\b(401|402|403|404|408|413|422|429|5\d{2})\b|\((401|402|403|404|408|413|422|429|5\d{2})\)|\bstatus(?:\s+code)?[:\s]+(401|402|403|404|408|413|422|429|5\d{2})\b/i',
            $exception->getMessage(),
            $matches,
        )) {
            foreach ([1, 2, 3] as $group) {
                if (isset($matches[$group]) && $matches[$group] !== '') {
                    return (int) $matches[$group];
                }
            }
        }

        return 0;
    }

    private function providerErrorCode(Throwable $exception): ?string
    {
        if (! $exception instanceof PromptRunException) {
            return null;
        }

        $audit = $exception->audit();
        $code = $audit['provider_error_code'] ?? $audit['error_type'] ?? null;

        return is_string($code) && $code !== '' ? strtolower($code) : null;
    }

    private function matchesCredentialInvalid(string $lower, ?string $providerCode): bool
    {
        if ($providerCode !== null && in_array($providerCode, ['invalid_api_key', 'authentication_error', 'invalid_authentication'], true)) {
            return true;
        }

        return str_contains($lower, 'invalid api key')
            || str_contains($lower, 'invalid authentication')
            || str_contains($lower, 'unauthorized')
            || str_contains($lower, 'revoked key')
            || str_contains($lower, 'invalid credential');
    }

    private function matchesBilling(string $lower, ?string $providerCode): bool
    {
        if ($providerCode !== null && in_array($providerCode, [
            'insufficient_quota',
            'billing_hard_limit_reached',
            'insufficient_balance',
            'payment_required',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'requires more credits')
            || str_contains($lower, 'insufficient credits')
            || str_contains($lower, 'insufficient balance')
            || str_contains($lower, 'no credits')
            || str_contains($lower, 'zero balance')
            || str_contains($lower, 'billing exhausted')
            || str_contains($lower, 'payment required')
            || str_contains($lower, 'quota exceeded for billing')
            || str_contains($lower, 'billing hard limit');
    }

    private function matchesBillingExhausted(string $lower, ?string $providerCode): bool
    {
        if ($providerCode !== null && in_array($providerCode, [
            'insufficient_quota',
            'billing_hard_limit_reached',
            'insufficient_balance',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'no credits')
            || str_contains($lower, 'zero balance')
            || str_contains($lower, 'billing exhausted')
            || str_contains($lower, 'insufficient credits')
            || str_contains($lower, 'insufficient balance');
    }

    private function matchesModelAccessDenied(string $lower): bool
    {
        return str_contains($lower, 'model access denied')
            || str_contains($lower, 'model permission')
            || str_contains($lower, 'does not have access to model');
    }

    private function matchesModelNotFound(string $lower): bool
    {
        return str_contains($lower, 'model not found')
            || str_contains($lower, 'unknown_model')
            || str_contains($lower, 'unknown model')
            || str_contains($lower, 'unsupported_model')
            || str_contains($lower, 'unsupported model')
            || str_contains($lower, 'model_removed')
            || str_contains($lower, 'model removed')
            || str_contains($lower, 'no_endpoint_for_model')
            || str_contains($lower, 'no endpoint for model')
            || str_contains($lower, 'no longer exists')
            || str_contains($lower, 'endpoint model unavailable')
            || str_contains($lower, 'model unavailable')
            || str_contains($lower, 'model is deprecated')
            || str_contains($lower, 'model has been deprecated')
            || str_contains($lower, 'model no longer available');
    }

    private function matchesRateLimit(string $lower, ?string $providerCode): bool
    {
        if ($providerCode !== null && in_array($providerCode, ['rate_limit_exceeded', 'rate_limit_error', 'too_many_requests'], true)) {
            return true;
        }

        return str_contains($lower, 'rate limit')
            || str_contains($lower, 'rate_limit')
            || str_contains($lower, 'too many requests')
            || str_contains($lower, 'quota temporarily');
    }

    /**
     * Account / organization / API-key quota (connection-scoped), not a single-model limit.
     *
     * OpenRouter free-models-per-day is handled separately as DailyFreeQuotaExhausted
     * (ConnectionFree lane). Other free-tier / per-model rate limits MUST stay Model-scoped
     * so sibling paid models on the same API connection remain attemptable.
     */
    private function matchesAccountWideQuota(string $lower, ?string $providerCode): bool
    {
        if ($this->matchesFreeTierOrModelRateLimit($lower)) {
            return false;
        }

        if ($providerCode !== null && in_array($providerCode, [
            'insufficient_quota',
            'billing_hard_limit_reached',
            'organization_quota',
            'account_quota',
            'key_limit_exceeded',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'organization quota')
            || str_contains($lower, 'account quota')
            || str_contains($lower, 'api key quota')
            || str_contains($lower, 'key quota')
            || str_contains($lower, 'monthly limit')
            || (str_contains($lower, 'quota') && (
                str_contains($lower, 'account')
                || str_contains($lower, 'organization')
                || str_contains($lower, 'billing')
                || str_contains($lower, 'credits')
            ));
    }

    /**
     * OpenRouter / provider free-tier RPM-RPD style limits — model/lane scoped, not whole key.
     */
    private function matchesFreeTierOrModelRateLimit(string $lower): bool
    {
        if (
            str_contains($lower, 'free-models')
            || str_contains($lower, 'free models')
            || str_contains($lower, 'free_models')
            || str_contains($lower, 'free tier')
            || str_contains($lower, 'free-tier')
            || str_contains($lower, 'free route')
            || str_contains($lower, ':free')
        ) {
            return true;
        }

        // "quota exceeded" alone is common on free RPM messages — treat as model rate limit
        // unless clearly account/org/billing (handled by matchesAccountWideQuota after this gate).
        if (
            (str_contains($lower, 'quota exceeded') || str_contains($lower, 'usage limit'))
            && ! str_contains($lower, 'organization')
            && ! str_contains($lower, 'account')
            && ! str_contains($lower, 'billing')
            && ! str_contains($lower, 'api key')
        ) {
            return true;
        }

        return false;
    }

    /**
     * 'connect' | 'timeout' | null for a failure that produced no HTTP response.
     */
    private function transportFailureKind(Throwable $exception, string $lower): ?string
    {
        $isTransportException = $exception instanceof \Illuminate\Http\Client\ConnectionException
            || $exception->getPrevious() instanceof \Illuminate\Http\Client\ConnectionException
            || str_contains($lower, 'curl error');

        foreach ([
            'could not resolve host',
            'resolving timed out',
            'connection refused',
            'failed to connect',
            "couldn't connect",
            'connection timed out',
            'network is unreachable',
            'no route to host',
            'ssl connect error',
            'ssl certificate problem',
            'tls handshake',
            'curl error 6:',
            'curl error 7:',
            'curl error 35:',
            'curl error 60:',
        ] as $needle) {
            if (str_contains($lower, $needle)) {
                return 'connect';
            }
        }

        if (str_contains($lower, 'operation timed out')
            || str_contains($lower, 'curl error 28')
            || ($isTransportException && (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')))
        ) {
            return 'timeout';
        }

        return null;
    }

    private function matchesTransientProvider(int $httpStatus, string $lower, ?string $providerCode): bool
    {
        if (in_array($httpStatus, [408, 500, 502, 503, 504, 529], true)) {
            return true;
        }

        if ($providerCode !== null && in_array($providerCode, [
            'server_error',
            'timeout',
            'overloaded',
            'service_unavailable',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'timeout')
            || str_contains($lower, 'timed out')
            || str_contains($lower, 'connection reset')
            || str_contains($lower, 'connection refused')
            || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'dns')
            || str_contains($lower, 'ssl')
            || str_contains($lower, 'tls')
            || str_contains($lower, 'socket')
            || str_contains($lower, 'network failure')
            || str_contains($lower, 'provider unavailable')
            || str_contains($lower, 'service unavailable')
            || str_contains($lower, 'overloaded')
            || str_contains($lower, 'capacity exhausted')
            || str_contains($lower, 'temporary upstream')
            || str_contains($lower, 'temporarily unavailable');
    }

    private function matchesContextLimit(int $httpStatus, string $lower, ?string $providerCode): bool
    {
        if ($httpStatus === 413) {
            return true;
        }

        if ($providerCode !== null && in_array($providerCode, [
            'context_length_exceeded',
            'token_limit_exceeded',
            'prompt_too_long',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'context length')
            || str_contains($lower, 'context_length')
            || str_contains($lower, 'maximum context')
            || str_contains($lower, 'prompt is too long')
            || str_contains($lower, 'prompt too long')
            || str_contains($lower, 'too many tokens')
            || str_contains($lower, 'token limit exceeded')
            || str_contains($lower, 'tokens exceed')
            || str_contains($lower, 'request too large')
            || str_contains($lower, 'payload too large')
            || str_contains($lower, 'request entity too large');
    }

    /**
     * Provider relay/gateway rejected the outbound path (transport), not our JSON schema.
     */
    private function matchesProviderRelayPathBlocked(int $httpStatus, string $lower): bool
    {
        if ($httpStatus !== 400 && $httpStatus !== 0) {
            // Also match when status is embedded only in the message body.
            if ($httpStatus > 0) {
                return false;
            }
        }

        return str_contains($lower, 'request path cannot be relayed')
            || str_contains($lower, 'path cannot be relayed')
            || str_contains($lower, 'cannot be relayed');
    }

    private function matchesRequestInvalid(int $httpStatus, string $lower, ?string $providerCode): bool
    {
        if ($this->matchesProviderRelayPathBlocked($httpStatus, $lower)) {
            return false;
        }

        if (in_array($httpStatus, [400, 422], true)) {
            // Prefer context-limit wording when both match.
            if ($this->matchesContextLimit($httpStatus, $lower, $providerCode)) {
                return false;
            }

            return true;
        }

        if ($providerCode !== null && in_array($providerCode, [
            'invalid_request_error',
            'invalid_parameter',
            'unsupported_parameter',
        ], true)) {
            return true;
        }

        return str_contains($lower, 'unsupported parameter')
            || str_contains($lower, 'invalid parameter')
            || str_contains($lower, 'invalid_request_error')
            || str_contains($lower, 'invalid request');
    }

    private function matchesProviderRefusal(string $lower): bool
    {
        return str_contains($lower, 'refus')
            || str_contains($lower, 'safety')
            || str_contains($lower, 'content policy')
            || str_contains($lower, 'content_filter')
            || str_contains($lower, 'blocked by');
    }

    private function matchesEmptyOutput(string $lower): bool
    {
        return str_contains($lower, 'empty content')
            || str_contains($lower, 'returned empty')
            || str_contains($lower, 'provider returned empty')
            || str_contains($lower, 'không trả về nội dung');
    }

    private function matchesInvalidOutput(string $lower): bool
    {
        return str_contains($lower, 'output invalid')
            || str_contains($lower, 'malformed')
            || str_contains($lower, 'truncated response')
            || str_contains($lower, 'truncated output')
            || str_contains($lower, 'json decode')
            || str_contains($lower, 'schema validation')
            || str_contains($lower, 'structured output')
            || str_contains($lower, 'planner structured output')
            || str_contains($lower, 'prompt instructions, not seo copy')
            || str_contains($lower, 'looks like prompt instructions')
            || (str_contains($lower, 'validation failed') && ! str_contains($lower, 'business validation'));
    }

    private function sanitizeMessage(string $message): string
    {
        $message = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $message) ?? $message;
        $message = preg_replace('/(api[_-]?key|token|password|secret)([=:]+\s*)\S+/i', '$1$2[redacted]', $message) ?? $message;

        return mb_substr(trim($message), 0, 500);
    }

    private function allow(
        AiFailureClass $category,
        AiFailureScope $scope,
        string $safeMessage,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?AiRuntimeHealthStatus $healthStatus = null,
        bool $manualUnlockRequired = false,
        bool $applyCooldown = false,
        bool $markModelUnavailable = false,
        bool $lockConnection = false,
        bool $lockConnectionPaid = false,
        bool $suppressConnectionFree = false,
        ?string $failureStage = null,
        ?string $providerErrorCode = null,
        ?bool $requestSent = null,
        ?bool $responseReceived = null,
        bool $affectsRuntimeHealth = true,
        ?string $limitSource = null,
        ?string $rateLimitLimit = null,
        ?string $rateLimitRemaining = null,
        ?string $rateLimitReset = null,
        ?string $freeDailyResetAt = null,
    ): AiFailureDecision {
        return new AiFailureDecision(
            category: $category,
            scope: $scope,
            recoverable: true,
            runtimeAction: AiFailureRuntimeAction::Continue,
            healthStatus: $healthStatus,
            manualUnlockRequired: $manualUnlockRequired,
            errorCode: $errorCode,
            safeMessage: $safeMessage,
            httpStatus: $httpStatus,
            applyCooldown: $applyCooldown,
            markModelUnavailable: $markModelUnavailable,
            lockConnection: $lockConnection,
            lockConnectionPaid: $lockConnectionPaid,
            suppressConnectionFree: $suppressConnectionFree,
            affectsRuntimeHealth: $affectsRuntimeHealth,
            failureStage: $failureStage,
            providerErrorCode: $providerErrorCode,
            requestSent: $requestSent,
            responseReceived: $responseReceived,
            limitSource: $limitSource,
            rateLimitLimit: $rateLimitLimit,
            rateLimitRemaining: $rateLimitRemaining,
            rateLimitReset: $rateLimitReset,
            freeDailyResetAt: $freeDailyResetAt,
        );
    }

    /**
     * Detect OpenRouter free-tier daily quota exhaustion (free-models-per-day).
     *
     * Detection priority:
     * A. structured: metadata.limit_source === "openrouter_free_tier_daily"
     * B. fallback: provider error/message contains "free-models-per-day"
     *
     * @return array{
     *   limit_source: string,
     *   rate_limit_limit: ?string,
     *   rate_limit_remaining: ?string,
     *   rate_limit_reset: ?string,
     *   free_daily_reset_at: ?string
     * }|null
     */
    private function extractDailyFreeQuotaExhausted(\Throwable $exception, string $lower): ?array
    {
        $limitSource = null;
        $limit = null;
        $remaining = null;
        $reset = null;

        // Structured JSON inspection from context or raw message
        $json = null;
        if ($exception instanceof PromptRunException && is_array($exception->context['response_body'] ?? null)) {
            $json = $exception->context['response_body'];
        }
        if ($json === null) {
            $rawMessage = $exception->getMessage();
            if (preg_match('/\{[\s\S]*\}/', $rawMessage, $matches)) {
                $decoded = json_decode($matches[0], true);
                if (is_array($decoded)) {
                    $json = $decoded;
                }
            }
        }

        if (is_array($json)) {
            $metadata = data_get($json, 'error.metadata');
            if (is_array($metadata)) {
                if ((string) ($metadata['limit_source'] ?? '') === 'openrouter_free_tier_daily') {
                    $limitSource = 'openrouter_free_tier_daily';
                }
                $headers = is_array($metadata['headers'] ?? null) ? $metadata['headers'] : [];
                $limit = isset($headers['X-RateLimit-Limit']) ? (string) $headers['X-RateLimit-Limit'] : null;
                $remaining = isset($headers['X-RateLimit-Remaining']) ? (string) $headers['X-RateLimit-Remaining'] : null;
                $reset = isset($headers['X-RateLimit-Reset']) ? (string) $headers['X-RateLimit-Reset'] : null;
            }
        }

        // Detection priority A (structured / explicit limit_source)
        if ($limitSource === null && str_contains($lower, 'openrouter_free_tier_daily')) {
            $limitSource = 'openrouter_free_tier_daily';
        }

        // Detection priority B (fallback wording: free-models-per-day)
        if ($limitSource === null && str_contains($lower, 'free-models-per-day')) {
            $limitSource = 'openrouter_free_tier_daily';
        }

        if ($limitSource === null) {
            return null;
        }

        // Check context headers if not already found in metadata.headers
        if ($exception instanceof PromptRunException && is_array($exception->context['headers'] ?? null)) {
            $hdrs = $exception->context['headers'];
            $limit = $limit ?? (isset($hdrs['x-ratelimit-limit'][0]) ? (string) $hdrs['x-ratelimit-limit'][0] : null);
            $remaining = $remaining ?? (isset($hdrs['x-ratelimit-remaining'][0]) ? (string) $hdrs['x-ratelimit-remaining'][0] : null);
            $reset = $reset ?? (isset($hdrs['x-ratelimit-reset'][0]) ? (string) $hdrs['x-ratelimit-reset'][0] : null);
        }

        // Calculate free_daily_reset_at from reset timestamp (supports milliseconds or seconds)
        $freeDailyResetAt = null;
        if ($reset !== null && is_numeric($reset)) {
            $rawVal = (float) $reset;
            $seconds = $rawVal > 100_000_000_000 ? (int) ($rawVal / 1000) : (int) $rawVal;
            try {
                $freeDailyResetAt = \Illuminate\Support\Carbon::createFromTimestamp($seconds)->toIso8601String();
            } catch (\Throwable) {
            }
        }

        return [
            'limit_source' => $limitSource,
            'rate_limit_limit' => $limit,
            'rate_limit_remaining' => $remaining,
            'rate_limit_reset' => $reset,
            'free_daily_reset_at' => $freeDailyResetAt,
        ];
    }

    private function deny(
        AiFailureClass $category,
        AiFailureScope $scope,
        string $safeMessage,
        ?string $errorCode = null,
        ?int $httpStatus = null,
        ?string $failureStage = null,
        ?string $providerErrorCode = null,
        ?bool $requestSent = null,
        ?bool $responseReceived = null,
        bool $affectsRuntimeHealth = true,
    ): AiFailureDecision {
        return new AiFailureDecision(
            category: $category,
            scope: $scope,
            recoverable: false,
            runtimeAction: AiFailureRuntimeAction::Stop,
            errorCode: $errorCode,
            safeMessage: $safeMessage,
            httpStatus: $httpStatus,
            affectsRuntimeHealth: $affectsRuntimeHealth,
            failureStage: $failureStage,
            providerErrorCode: $providerErrorCode,
            requestSent: $requestSent,
            responseReceived: $responseReceived,
        );
    }
}
