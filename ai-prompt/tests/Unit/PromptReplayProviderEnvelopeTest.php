<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\ApiConnection;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\AiPrompt\Services\ProviderTemplates\OpenAiCompatibleProtocolAdapter;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Tests\TestCase;

final class PromptReplayProviderEnvelopeTest extends TestCase
{
    public function test_source_envelope_reaches_adapter_with_roles_and_without_implicit_ceiling(): void
    {
        Http::fake([ '*' => Http::response([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['content' => 'mock output'],
            ]],
            'usage' => ['completion_tokens' => 20, 'total_tokens' => 30],
        ])]);
        $connection = new ApiConnection([
            'user_id' => 1,
            'provider' => ApiConnectionProviders::OPENROUTER,
            'name' => 'OpenRouter',
            'api_key' => 'test-key',
            'status' => 'active',
        ]);

        [$text, $usage] = (new OpenAiCompatibleProtocolAdapter())->generate(
            $connection,
            'flat prompt',
            'test/model',
            [
                'messages' => [
                    ['role' => 'system', 'content' => 'source system'],
                    ['role' => 'user', 'content' => 'source user'],
                ],
                'omit_application_output_ceiling' => true,
                'execution_profile' => 'text.longform',
                'execution_transport' => 'interactive',
            ],
        );

        self::assertSame('mock output', $text);
        self::assertSame(['system', 'user'], $usage['execution_envelope']['message_roles']);
        self::assertFalse($usage['execution_envelope']['parameters']['max_tokens']['sent']);
        Http::assertSent(function ($request): bool {
            $payload = $request->data();
            self::assertSame('source system', $payload['messages'][0]['content'] ?? null);
            self::assertSame('source user', $payload['messages'][1]['content'] ?? null);
            self::assertArrayNotHasKey('max_tokens', $payload);
            self::assertArrayNotHasKey('max_completion_tokens', $payload);

            return true;
        });
    }

}
