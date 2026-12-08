<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Services\AiProviderFailureClassifier;
use Omnichannel\Addons\AiPrompt\Support\AiFailureClass;
use Omnichannel\Addons\AiPrompt\Support\AiFailureRuntimeAction;
use Omnichannel\Addons\AiPrompt\Support\AiFailureScope;
use PHPUnit\Framework\TestCase;
use TypeError;

final class AiProviderFailureClassifierTest extends TestCase
{
    private AiProviderFailureClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new AiProviderFailureClassifier();
    }

    public function test_402_insufficient_budget_is_recoverable_paid_scope(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider API error (402): This request requires more credits, or fewer max_tokens.',
            402,
        ));

        $this->assertSame(AiFailureClass::InsufficientBudgetForRequest, $decision->category);
        $this->assertSame(AiFailureScope::ConnectionPaid, $decision->scope);
        $this->assertTrue($decision->recoverable);
        $this->assertSame(AiFailureRuntimeAction::Continue, $decision->runtimeAction);
        $this->assertFalse($decision->lockConnectionPaid);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_401_credential_invalid_locks_connection(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('invalid api key', 401));
        $this->assertSame(AiFailureClass::CredentialInvalid, $decision->category);
        $this->assertTrue($decision->lockConnection);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_404_model_not_found_marks_model_unavailable(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('model not found', 404));
        $this->assertSame(AiFailureClass::ModelNotFound, $decision->category);
        $this->assertTrue($decision->markModelUnavailable);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_429_free_models_per_day_is_daily_free_quota_exhausted(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Rate limit exceeded: free-models-per-day. Add ten credits.',
            429,
        ));
        $this->assertSame(AiFailureClass::DailyFreeQuotaExhausted, $decision->category);
        $this->assertSame(AiFailureScope::ConnectionFree, $decision->scope);
        $this->assertTrue($decision->suppressConnectionFree);
        $this->assertFalse($decision->lockConnection);
        $this->assertFalse($decision->lockConnectionPaid);
        $this->assertFalse($decision->applyCooldown);
        $this->assertSame('openrouter_free_tier_daily', $decision->limitSource);
    }

    public function test_429_structured_openrouter_free_tier_daily_limit_source(): void
    {
        $body = [
            'error' => [
                'message' => 'Rate limit exceeded: free-models-per-day',
                'code' => 429,
                'metadata' => [
                    'limit_source' => 'openrouter_free_tier_daily',
                    'headers' => [
                        'X-RateLimit-Limit' => '50',
                        'X-RateLimit-Remaining' => '0',
                        'X-RateLimit-Reset' => '1789257600000',
                    ],
                ],
            ],
        ];
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider API error (429): '.json_encode($body),
            429,
            null,
            [
                'http_status' => 429,
                'response_body' => $body,
            ],
        ));
        $this->assertSame(AiFailureClass::DailyFreeQuotaExhausted, $decision->category);
        $this->assertSame(AiFailureScope::ConnectionFree, $decision->scope);
        $this->assertTrue($decision->suppressConnectionFree);
        $this->assertSame('openrouter_free_tier_daily', $decision->limitSource);
        $this->assertSame('50', $decision->rateLimitLimit);
        $this->assertSame('0', $decision->rateLimitRemaining);
        $this->assertSame('1789257600000', $decision->rateLimitReset);
        $this->assertNotNull($decision->freeDailyResetAt);
        $diag = $decision->toAttemptDiagnostics();
        $this->assertTrue($diag['free_lane_suppressed'] ?? false);
    }

    public function test_429_generic_rate_limit_stays_model_scoped(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('429 rate limit', 429));
        $this->assertSame(AiFailureClass::RateLimited, $decision->category);
        $this->assertSame(AiFailureScope::Model, $decision->scope);
        $this->assertTrue($decision->applyCooldown);
        $this->assertFalse($decision->suppressConnectionFree);
    }

    public function test_429_free_models_quota_stays_model_scoped(): void
    {
        // Legacy name retained: non-daily free-models wording (e.g. RPM) stays model-scoped.
        $decision = $this->classifier->classify(new PromptRunException(
            'Rate limit exceeded: free-models-per-minute.',
            429,
        ));
        $this->assertSame(AiFailureClass::RateLimited, $decision->category);
        $this->assertSame(AiFailureScope::Model, $decision->scope);
        $this->assertFalse($decision->lockConnection);
        $this->assertFalse($decision->suppressConnectionFree);
    }

    public function test_429_bare_quota_exceeded_stays_model_scoped(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('quota exceeded', 429));
        $this->assertSame(AiFailureClass::RateLimited, $decision->category);
        $this->assertSame(AiFailureScope::Model, $decision->scope);
    }

    public function test_429_account_quota_is_connection_scoped(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('organization quota exceeded', 429));
        $this->assertSame(AiFailureClass::RateLimited, $decision->category);
        $this->assertSame(AiFailureScope::Connection, $decision->scope);
        // In-request: suppress remaining routes on this connection (lockConnection).
        // Persistent cooldown is a separate policy — currently OFF for account-wide 429.
        $this->assertTrue($decision->lockConnection);
        $this->assertFalse($decision->applyCooldown);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_403_account_restriction_locks_connection(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('forbidden: account disabled', 403));
        $this->assertSame(AiFailureClass::AccountRestricted, $decision->category);
        $this->assertSame(AiFailureScope::Connection, $decision->scope);
        $this->assertTrue($decision->lockConnection);
    }

    public function test_503_transient_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('503 unavailable', 503));
        $this->assertSame(AiFailureClass::TransientProvider, $decision->category);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertSame('provider_http', $decision->failureStage);
        $this->assertFalse($decision->markModelUnavailable);
    }

    public function test_503_temporarily_unavailable_does_not_hard_poison_model(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider API error (503): content safety screening is temporarily unavailable',
            503,
        ));
        $this->assertSame(AiFailureClass::TransientProvider, $decision->category);
        $this->assertTrue($decision->applyCooldown);
        $this->assertFalse($decision->markModelUnavailable);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_timeout_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('cURL error 28: Operation timed out'));
        $this->assertSame(AiFailureClass::TransientProvider, $decision->category);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertSame('transport', $decision->failureStage);
    }

    public function test_response_timeout_is_model_scoped_transport_timeout(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'cURL error 28: Operation timed out after 70001 milliseconds with 0 bytes received',
        ));
        $this->assertSame(AiFailureClass::TransientProvider, $decision->category);
        $this->assertSame(\Omnichannel\Addons\AiPrompt\Support\AiFailureScope::Model, $decision->scope);
        $this->assertSame(AiProviderFailureClassifier::TRANSPORT_TIMEOUT_CODE, $decision->errorCode);
        $this->assertFalse($decision->lockConnection);
        $this->assertTrue($decision->fallbackAllowed());
    }

    public function test_connect_failure_is_connection_scoped_soft_cooldown(): void
    {
        foreach ([
            'cURL error 7: Failed to connect to openrouter.ai port 443: Connection refused',
            'cURL error 6: Could not resolve host: openrouter.ai',
            'cURL error 28: Connection timed out after 10001 milliseconds',
            'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL',
        ] as $message) {
            $decision = $this->classifier->classify(new PromptRunException($message));
            $this->assertSame(\Omnichannel\Addons\AiPrompt\Support\AiFailureScope::Connection, $decision->scope, $message);
            $this->assertSame('transport_connect', $decision->errorCode, $message);
            $this->assertTrue($decision->applyCooldown, $message);
            $this->assertFalse($decision->lockConnection, $message);
            $this->assertFalse($decision->manualUnlockRequired, $message);
            $this->assertTrue($decision->fallbackAllowed(), $message);
        }
    }

    public function test_http_503_with_response_stays_model_scoped(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('Provider API error (503): timeout upstream', 503));
        $this->assertSame(\Omnichannel\Addons\AiPrompt\Support\AiFailureScope::Model, $decision->scope);
        $this->assertNotSame(AiProviderFailureClassifier::TRANSPORT_TIMEOUT_CODE, $decision->errorCode);
    }

    public function test_system_error_stops_immediately(): void
    {
        $decision = $this->classifier->classify(new TypeError('Cannot access offset'));
        $this->assertSame(AiFailureClass::SystemError, $decision->category);
        $this->assertFalse($decision->recoverable);
        $this->assertSame(AiFailureRuntimeAction::Stop, $decision->runtimeAction);
        $this->assertFalse($decision->fallbackAllowed());
    }

    public function test_invalid_prompt_hook_is_system_error(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('invalid prompt hook definition'));
        $this->assertSame(AiFailureClass::SystemError, $decision->category);
        $this->assertFalse($decision->recoverable);
    }

    public function test_malformed_json_output_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider output invalid: malformed JSON / truncated response',
        ));
        $this->assertSame(AiFailureClass::ProviderInvalidOutput, $decision->category);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertSame(AiFailureRuntimeAction::Continue, $decision->runtimeAction);
        $this->assertFalse($decision->affectsRuntimeHealth);
        $this->assertSame('parse', $decision->failureStage);
    }

    public function test_schema_validation_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Planner structured output invalid after repair (schema validation failed)',
        ));
        $this->assertSame(AiFailureClass::ProviderInvalidOutput, $decision->category);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertFalse($decision->affectsRuntimeHealth);
    }

    public function test_empty_output_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('Provider returned empty content.'));
        $this->assertSame(AiFailureClass::ProviderEmptyOutput, $decision->category);
        $this->assertSame(AiFailureRuntimeAction::Continue, $decision->runtimeAction);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertFalse($decision->affectsRuntimeHealth);

        $vi = $this->classifier->classify(new PromptRunException('DeepSeek không trả về nội dung.'));
        $this->assertSame(AiFailureClass::ProviderEmptyOutput, $vi->category);
        $this->assertTrue($vi->fallbackAllowed());
        $this->assertFalse($vi->affectsRuntimeHealth);
    }

    public function test_output_quality_denies_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Content quality rejected: unexpected_script',
            0,
            null,
            ['classification' => AiFailureClass::OutputQuality->value, 'retryable' => true],
        ));
        $this->assertSame(AiFailureClass::OutputQuality, $decision->category);
        $this->assertFalse($decision->fallbackAllowed());
        $this->assertFalse($decision->affectsRuntimeHealth);
    }

    public function test_refusal_allows_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException('Model refused due to safety content policy'));
        $this->assertSame(AiFailureClass::ProviderRefusal, $decision->category);
        $this->assertSame(AiFailureRuntimeAction::Continue, $decision->runtimeAction);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertFalse($decision->affectsRuntimeHealth);
    }

    public function test_context_length_exceeded_denies_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'This model\'s maximum context length was exceeded',
            400,
        ));
        $this->assertSame(AiFailureClass::ContextLimitExceeded, $decision->category);
        $this->assertFalse($decision->fallbackAllowed());
    }

    public function test_http_400_invalid_request_denies_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider API error (400): unsupported parameter temperature',
            400,
        ));
        $this->assertSame(AiFailureClass::RequestInvalid, $decision->category);
        $this->assertFalse($decision->fallbackAllowed());
        $this->assertFalse($decision->affectsRuntimeHealth);
        $this->assertFalse($decision->lockConnection);
        $this->assertFalse($decision->applyCooldown);
    }

    public function test_http_400_relay_path_allows_connection_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Provider API error (400): Request path cannot be relayed',
            400,
        ));
        $this->assertSame(AiFailureClass::TransientProvider, $decision->category);
        $this->assertSame(AiFailureScope::Connection, $decision->scope);
        $this->assertTrue($decision->fallbackAllowed());
        $this->assertTrue($decision->applyCooldown);
        $this->assertSame('Provider relay path unavailable.', $decision->safeMessage);
    }

    public function test_retryable_flag_alone_does_not_allow_fallback(): void
    {
        $decision = $this->classifier->classify(new PromptRunException(
            'Business validation returned false for exact-count mismatch',
            0,
            null,
            ['retryable' => true],
        ));
        $this->assertFalse($decision->fallbackAllowed());
        $this->assertSame(AiFailureClass::SystemError, $decision->category);
    }

    public function test_unknown_exception_denies_fallback_by_default(): void
    {
        $decision = $this->classifier->classify(new \RuntimeException('something unexpected happened'));
        $this->assertFalse($decision->fallbackAllowed());
        $this->assertSame(AiFailureClass::SystemError, $decision->category);
    }
}
