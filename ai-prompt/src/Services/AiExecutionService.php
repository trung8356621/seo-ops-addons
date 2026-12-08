<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Anthropic;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\TransporterException;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoPromptPart;
use Omnichannel\Addons\AiPrompt\Services\AiOutboundBudgetGate;
use Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService;
use Omnichannel\Addons\Seo\Support\AiModelCategory;
use Omnichannel\Addons\Content\Support\Utf8Sanitizer;
use GuzzleHttp\Client;
use Throwable;

final class AiExecutionService
{
    private const HTTP_TIMEOUT_SECONDS = 180.0;

    private const HTTP_CONNECT_TIMEOUT_SECONDS = 30.0;

    private const MAX_OUTPUT_TOKENS = 8192;

    /**
     * Thực thi gọi API Claude qua mozex/anthropic-laravel (API key từ DB, không dùng .env).
     *
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $budgetOptions
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    public function executeClaude(
        SeoPrompt $prompt,
        ?string $inputData = null,
        bool $isTaskMode = true,
        array $variables = [],
        ?string $modelOverride = null,
        ?string $compiledPrompt = null,
        array $budgetOptions = [],
    ): array {
        $prompt->loadMissing(['aiConnection']);
        $variables = Utf8Sanitizer::variablesForAi($variables);
        $inputData = $inputData !== null ? Utf8Sanitizer::compactForAiVariable($inputData) : null;
        $compiledPrompt = $compiledPrompt !== null ? Utf8Sanitizer::string($compiledPrompt) : null;

        if (\Omnichannel\Addons\Media\Support\ImageToolType::fromMixed($prompt->tools ?? 'default')->isImagePipeline()) {
            throw new PromptRunException(
                'Prompt công cụ Hình ảnh phải chạy qua MediaGenerationService (Imagen/Nano Banana), không gọi executeClaude.',
            );
        }

        $connection = $prompt->aiConnection;
        if ($connection === null || $connection->provider !== 'claude') {
            throw new PromptRunException('Không tìm thấy kết nối Claude hợp lệ cho Prompt này.');
        }

        if ($connection->status !== 'active') {
            throw new PromptRunException('Kết nối AI đang tắt hoặc không khả dụng.');
        }

        if (blank($connection->api_key)) {
            throw new PromptRunException('Kết nối AI chưa có API Key.');
        }

        $apiKey = $connection->api_key;
        $modelName = trim((string) ($modelOverride ?? ''));
        if ($modelName === '') {
            $category = AiModelCategory::resolveForPrompt(
                filled($prompt->model_category ?? null) ? (string) $prompt->model_category : null,
                'claude',
            );
            $routed = app(AiModelRouterService::class)->getActiveModel((int) $connection->id, $category);
            $modelName = $routed !== null
                ? (string) $routed->raw_model_name
                : 'claude-sonnet-4-20250514';
        }

        $client = Anthropic::factory()
            ->withApiKey($apiKey)
            ->withHttpClient($this->createHttpClient(
                \Omnichannel\Addons\AiPrompt\Support\ShortPromptHookExecutionBounds::clientHttpTimeout($budgetOptions, self::HTTP_TIMEOUT_SECONDS),
            ))
            ->make();

        $compiledPrompt = trim((string) $compiledPrompt);
        $optSystem = isset($budgetOptions['system']) ? trim((string) $budgetOptions['system']) : '';
        $optUser = isset($budgetOptions['user']) ? trim((string) $budgetOptions['user']) : '';
        if ($optUser === '') {
            $optUser = isset($variables['_compiled_user']) ? trim((string) $variables['_compiled_user']) : '';
        }
        if ($optSystem === '') {
            $optSystem = isset($variables['_compiled_system']) ? trim((string) $variables['_compiled_system']) : '';
        }

        $structuredChat = $optUser !== '' || $optSystem !== '';
        if ($structuredChat) {
            $mapped = \Omnichannel\Addons\AiPrompt\Support\ProviderChatMessageBuilder::anthropic(
                $optSystem !== '' ? $optSystem : null,
                $optUser !== '' ? $optUser : $compiledPrompt,
            );
            $systemInstructions = $mapped['system'] !== null ? [$mapped['system']] : [];
            $userMessages = array_map(
                static fn (array $m): string => (string) $m['content'],
                $mapped['messages'],
            );
        } else {
            [$systemInstructions, $userMessages] = $compiledPrompt !== ''
                ? $this->buildMessagesFromCompiled($compiledPrompt, $inputData, $isTaskMode)
                : $this->buildMessagesFromParts($prompt, $variables, $isTaskMode, $inputData);
        }

        if ($userMessages === [] && $systemInstructions === []) {
            throw new PromptRunException('Prompt không có nội dung thành phần nào.');
        }

        if ($userMessages === []) {
            throw new PromptRunException('Prompt không có khối nhiệm vụ (task) để gửi tới Claude.');
        }

        $omitCeiling = \Omnichannel\Addons\AiPrompt\Support\ArticleOutboundCeilingPolicy::shouldOmitApplicationCeiling(
            array_merge($budgetOptions, [
                'hook_key' => is_string($budgetOptions['hook_key'] ?? null)
                    ? (string) $budgetOptions['hook_key']
                    : (string) ($prompt->hook_key ?? ''),
            ]),
        );

        if ($omitCeiling) {
            $maxTokens = (int) ($budgetOptions['provider_required_output_ceiling']
                ?? \Omnichannel\Addons\AiPrompt\Support\ArticleOutboundCeilingPolicy::PROVIDER_REQUIRED_OUTPUT_CEILING);
        } else {
            $maxTokens = (int) ($budgetOptions['max_output'] ?? self::MAX_OUTPUT_TOKENS);
        }
        if ($maxTokens <= 0) {
            $maxTokens = self::MAX_OUTPUT_TOKENS;
        }

        $payload = [
            'model' => $modelName,
            'max_tokens' => $maxTokens,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => implode("\n\n---\n\n", $userMessages),
                ],
            ],
        ];

        if ($systemInstructions !== [] && ($structuredChat || $isTaskMode)) {
            $payload['system'] = implode("\n\n", $systemInstructions);
        }

        if (! $omitCeiling && function_exists('app') && app()->bound(PromptBudgetPreflightService::class)) {
            $messages = [];
            if (isset($payload['system']) && is_string($payload['system'])) {
                $messages[] = ['role' => 'system', 'content' => $payload['system']];
            }
            $messages[] = ['role' => 'user', 'content' => (string) $payload['messages'][0]['content']];
            $gate = new AiOutboundBudgetGate(app(PromptBudgetPreflightService::class));
            $plan = $gate->verifyMessages(
                $gate->preflight()->capabilities()->resolveFor($connection, $modelName),
                $messages,
                'claude',
                $modelName,
                is_string($budgetOptions['hook_key'] ?? null) ? (string) $budgetOptions['hook_key'] : (string) ($prompt->hook_key ?? ''),
                array_merge($budgetOptions, [
                    'max_output' => $maxTokens,
                    'json_schema' => is_string($budgetOptions['json_schema'] ?? null) ? $budgetOptions['json_schema'] : null,
                ]),
            );
            if ($plan->requestedMaxOutputTokens > 0) {
                $payload['max_tokens'] = $plan->requestedMaxOutputTokens;
            }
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

            $usage = null;
            if (isset($response->usage) && method_exists($response->usage, 'toArray')) {
                $usage = $response->usage->toArray();
            }

            return [$text, $usage];
        } catch (PromptRunException $exception) {
            throw $exception;
        } catch (ErrorException $exception) {
            $statusCode = $exception->getStatusCode();
            $errorType = $exception->getErrorType();

            throw new PromptRunException(
                'Lỗi Anthropic API'
                . ($statusCode !== null ? " ({$statusCode})" : '')
                . ($errorType !== null && $errorType !== '' ? " [{$errorType}]" : '')
                . ': ' . $exception->getMessage(),
                (int) ($statusCode ?? 0),
                $exception,
            );
        } catch (TransporterException $exception) {
            throw new PromptRunException(
                'Lỗi kết nối máy chủ Anthropic (timeout/mạng): ' . $exception->getMessage(),
                0,
                $exception,
            );
        } catch (Throwable $th) {
            throw new PromptRunException('Lỗi không xác định khi gọi Claude: ' . $th->getMessage(), (int) $th->getCode(), $th);
        }
    }

    private function createHttpClient(?int $timeoutSeconds = null): Client
    {
        return new Client([
            'timeout' => $timeoutSeconds ?? self::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            // Lab safety: refuses non-allowlisted hosts when SEO-OPS lab mode is active (no-op otherwise).
            'handler' => \App\Support\LabSafety\ExternalEgressGuard::guzzleHandlerStack('ai-execution-guzzle'),
        ]);
    }

    /**
     * Prompt đã compile (chuỗi Task hoặc run đầy đủ). Task mode: tách system (trước ---) / user (sau ---).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function buildMessagesFromCompiled(string $compiledPrompt, ?string $inputData, bool $isTaskMode): array
    {
        $systemInstructions = [];
        $userMessages = [];

        if ($isTaskMode && str_contains($compiledPrompt, "\n\n---\n\n")) {
            $segments = explode("\n\n---\n\n", $compiledPrompt);
            $stepContent = trim((string) array_pop($segments));
            $systemBody = trim(implode("\n\n---\n\n", $segments));

            if ($systemBody !== '') {
                $systemInstructions[] = $systemBody;
            }

            $userMessages[] = $stepContent !== '' ? $stepContent : $compiledPrompt;
        } else {
            $userMessages[] = $compiledPrompt;
        }

        if (! empty($inputData)) {
            $userMessages[] = "DỮ LIỆU ĐẦU VÀO CẦN XỬ LÝ:\n" . $inputData;
        }

        return [$systemInstructions, $userMessages];
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{0: list<string>, 1: list<string>}
     */
    private function buildMessagesFromParts(
        SeoPrompt $prompt,
        array $variables,
        bool $isTaskMode,
        ?string $inputData,
    ): array {
        $parts = $prompt->resolvedParts();

        $systemInstructions = [];
        $userMessages = [];

        foreach ($parts as $part) {
            $type = strtolower((string) $part->role);
            $block = $this->buildPartBlock($part, $variables);
            if ($block === '') {
                continue;
            }

            if ($isTaskMode) {
                // Task mode: chỉ khối «task» vào user — tối ưu token; còn lại lên system.
                if ($type === 'task') {
                    $userMessages[] = $block;
                } else {
                    $systemInstructions[] = $block;
                }
            } else {
                // Test mode: toàn bộ block vào user để kiểm tra luồng thô.
                $userMessages[] = $block;
            }
        }

        if (! empty($inputData)) {
            $userMessages[] = "DỮ LIỆU ĐẦU VÀO CẦN XỬ LÝ:\n" . $inputData;
        }

        return [$systemInstructions, $userMessages];
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function buildPartBlock(SeoPromptPart $part, array $variables): string
    {
        $content = trim($this->substituteVariables((string) $part->content, $variables));
        if ($content === '') {
            return '';
        }

        $blockTitle = filled($part->name) ? strtoupper((string) $part->name) . ":\n" : '';

        $meta = is_array($part->meta) ? $part->meta : [];
        $formatExtra = '';
        if (isset($meta['format']) && trim((string) $meta['format']) !== '') {
            $formatExtra = "\nFormat yêu cầu: " . $this->substituteVariables((string) $meta['format'], $variables);
        }

        $rules = trim((string) ($meta['rules'] ?? ''));
        if ($rules !== '') {
            $formatExtra .= "\nQuy tắc:\n" . $this->substituteVariables($rules, $variables);
        }

        if ($part->role === 'sub_task') {
            $specific = trim((string) ($meta['specific_constraints'] ?? ''));
            if ($specific !== '') {
                $formatExtra .= "\nRàng buộc riêng (sub-prompt):\n"
                    . $this->substituteVariables($specific, $variables);
            }
        }

        return $blockTitle . $content . $formatExtra;
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function substituteVariables(string $text, array $variables): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static function (array $matches) use ($variables): string {
                $key = $matches[1];

                return array_key_exists($key, $variables)
                    ? (string) $variables[$key]
                    : $matches[0];
            },
            $text,
        );
    }
}
