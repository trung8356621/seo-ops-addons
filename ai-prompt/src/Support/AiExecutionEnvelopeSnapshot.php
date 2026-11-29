<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

/** Sanitized provider-boundary request shape; credentials and HTTP headers never enter it. */
final class AiExecutionEnvelopeSnapshot
{
    /** @var list<string> */
    private const PARAMETER_KEYS = [
        'max_tokens', 'max_completion_tokens', 'temperature', 'reasoning',
        'reasoning_effort', 'include_reasoning', 'top_p', 'seed', 'response_format',
    ];

    /** @param array<string, mixed> $payload @param array<string, mixed> $options */
    public static function capture(string $provider, string $model, array $payload, array $options): array
    {
        $parameters = [];
        foreach (self::PARAMETER_KEYS as $key) {
            $parameters[$key] = [
                'sent' => array_key_exists($key, $payload),
                'value' => array_key_exists($key, $payload) ? self::sanitizeValue($payload[$key]) : null,
            ];
        }
        $messages = self::sanitizeMessages($payload['messages'] ?? []);
        $request = ['model' => $model, 'messages' => $messages];
        if (array_key_exists('system', $payload)) {
            $request['system'] = self::sanitizeValue($payload['system']);
        }
        foreach (self::PARAMETER_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $request[$key] = self::sanitizeValue($payload[$key]);
            }
        }

        return [
            'version' => 1,
            'captured_at' => now()->toIso8601String(),
            'provider' => $provider,
            'model' => $model,
            'execution_profile' => self::nullableString($options['execution_profile'] ?? null),
            'transport' => self::nullableString($options['execution_transport'] ?? null),
            'messages' => $messages,
            'message_roles' => array_values(array_map(
                static fn (array $message): string => (string) ($message['role'] ?? ''),
                $messages,
            )),
            'parameters' => $parameters,
            'provider_request' => $request,
            'exact' => true,
        ];
    }

    /** @param array<string, mixed>|null $usage */
    public static function attach(?array $usage, array $envelope): array
    {
        $usage ??= [];
        $usage['execution_envelope'] = $envelope;

        return $usage;
    }

    private static function sanitizeMessages(mixed $messages): array
    {
        if (! is_array($messages)) {
            return [];
        }
        $out = [];
        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }
            $role = trim((string) ($message['role'] ?? ''));
            if ($role !== '' && array_key_exists('content', $message)) {
                $out[] = ['role' => $role, 'content' => self::sanitizeValue($message['content'])];
            }
        }

        return $out;
    }

    private static function sanitizeValue(mixed $value): mixed
    {
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if (! is_array($value)) {
            return (string) $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (in_array(strtolower((string) $key), ['api_key', 'authorization', 'credential', 'credentials', 'headers'], true)) {
                continue;
            }
            $out[$key] = self::sanitizeValue($item);
        }

        return $out;
    }

    private static function nullableString(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
