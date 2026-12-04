<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\Ai;

use Anthropic;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\TransporterException;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use App\Models\ApiConnection;
use GuzzleHttp\Client;
use Throwable;

/**
 * Real Anthropic Messages API client for a single compiled prompt string.
 *
 * This is intentionally simpler than `AiExecutionService::executeClaude`, which still owns
 * the task-mode / sub-task chaining flow used internally by PromptRunnerService. This client
 * backs the extension boundary (`ClaudeAiTextProvider::generate`) used by AiProviderResolver
 * and any external/plugin caller that only needs "prompt in, text out".
 */
final class ClaudeMessagesClient
{
    private const HTTP_TIMEOUT_SECONDS = 180.0;

    private const HTTP_CONNECT_TIMEOUT_SECONDS = 30.0;

    private const MAX_OUTPUT_TOKENS = 8192;

    /**
     * Dev/bootstrap label only — production routing must pass an explicit model.
     *
     * @deprecated Do not use as production routing fallback.
     */
    private const DEFAULT_MODEL = 'claude-sonnet-4-20250514';

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    public function generate(ApiConnection $connection, string $prompt, string $model, array $options = []): array
    {
        if (blank($connection->api_key)) {
            throw new PromptRunException('Kết nối Claude chưa có API Key.');
        }

        $modelName = trim($model);
        if ($modelName === '') {
            throw new PromptRunException(
                'Thiếu model Claude từ routing. Đồng bộ catalog từ provider rồi chọn model trong AI Center.',
            );
        }
        $omitCeiling = \Omnichannel\Addons\AiPrompt\Support\ArticleOutboundCeilingPolicy::shouldOmitApplicationCeiling($options);

        if (! $omitCeiling && function_exists('app') && app()->bound(\Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService::class)) {
            $gate = new \Omnichannel\Addons\AiPrompt\Services\AiOutboundBudgetGate(
                app(\Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService::class),
            );
            $plan = $gate->verifyCompiled(
                null,
                $connection,
                $prompt,
                $modelName,
                'claude',
                is_string($options['hook_key'] ?? null) ? (string) $options['hook_key'] : null,
                $options,
            );
            if ($plan->requestedMaxOutputTokens > 0) {
                $options['max_output'] = $plan->requestedMaxOutputTokens;
            }
        }

        $client = Anthropic::factory()
            ->withApiKey((string) $connection->api_key)
            ->withHttpClient($this->createHttpClient())
            ->make();

        // Anthropic Messages requires max_tokens. For article gen this is PROVIDER_REQUIRED_OUTPUT_CEILING only.
        if ($omitCeiling) {
            $maxTokens = (int) ($options['provider_required_output_ceiling']
                ?? \Omnichannel\Addons\AiPrompt\Support\ArticleOutboundCeilingPolicy::PROVIDER_REQUIRED_OUTPUT_CEILING);
        } else {
            $maxTokens = (int) ($options['max_output'] ?? self::MAX_OUTPUT_TOKENS);
        }
        if ($maxTokens <= 0) {
            $maxTokens = self::MAX_OUTPUT_TOKENS;
        }

        $system = isset($options['system']) ? trim((string) $options['system']) : '';
        $user = $prompt;
        if (isset($options['user']) && is_string($options['user']) && trim($options['user']) !== '') {
            $user = (string) $options['user'];
        }
        $mapped = \Omnichannel\Addons\AiPrompt\Support\ProviderChatMessageBuilder::anthropic(
            $system !== '' ? $system : null,
            $user,
        );
        $payload = [
            'model' => $modelName,
            'max_tokens' => $maxTokens,
            'messages' => $mapped['messages'],
        ];
        if ($mapped['system'] !== null) {
            $payload['system'] = $mapped['system'];
        }

        try {
            $response = $client->messages()->create($payload);

            // Preserve whitespace-only text blocks — do not use filled()/blank()
            // (Laravel blank(' ') === true would drop meaningful spacing).
            $text = collect($response->content)
                ->filter(static fn ($chunk): bool => $chunk->type === 'text'
                    && is_string($chunk->text)
                    && $chunk->text !== '')
                ->map(static fn ($chunk): string => (string) $chunk->text)
                ->implode("\n");

            if ($text === '') {
                throw new PromptRunException('Claude không trả về nội dung.');
            }

            $usage = [];
            if (isset($response->usage) && method_exists($response->usage, 'toArray')) {
                $usageArray = $response->usage->toArray();
                if (is_array($usageArray)) {
                    $usage = $usageArray;
                }
            }

            $stopReason = '';
            if (isset($response->stopReason) && is_string($response->stopReason)) {
                $stopReason = trim($response->stopReason);
            } elseif (isset($response->stop_reason) && is_string($response->stop_reason)) {
                $stopReason = trim($response->stop_reason);
            }
            if ($stopReason !== '') {
                // Canonical finish_reason for cross-provider truncation / terminal normalizer.
                $usage['finish_reason'] = $stopReason;
                $usage['stop_reason'] = $stopReason;
            }

            return [$text, $usage !== [] ? $usage : null];
        } catch (PromptRunException $exception) {
            throw $exception;
        } catch (ErrorException $exception) {
            $statusCode = $exception->getStatusCode();
            $errorType = $exception->getErrorType();

            throw new PromptRunException(
                'Lỗi Anthropic API'
                .($statusCode !== null ? " ({$statusCode})" : '')
                .($errorType !== null && $errorType !== '' ? " [{$errorType}]" : '')
                .': '.$exception->getMessage(),
                (int) ($statusCode ?? 0),
                $exception,
            );
        } catch (TransporterException $exception) {
            throw new PromptRunException(
                'Lỗi kết nối máy chủ Anthropic (timeout/mạng): '.$exception->getMessage(),
                0,
                $exception,
            );
        } catch (Throwable $th) {
            throw new PromptRunException('Lỗi không xác định khi gọi Claude: '.$th->getMessage(), (int) $th->getCode(), $th);
        }
    }

    private function createHttpClient(): Client
    {
        return new Client([
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            // Lab safety: refuses non-allowlisted hosts when SEO-OPS lab mode is active (no-op otherwise).
            'handler' => \App\Support\LabSafety\ExternalEgressGuard::guzzleHandlerStack('claude-guzzle'),
        ]);
    }
}
