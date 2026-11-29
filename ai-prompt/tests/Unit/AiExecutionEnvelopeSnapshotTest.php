<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\AiExecutionEnvelopeSnapshot;
use PHPUnit\Framework\TestCase;

final class AiExecutionEnvelopeSnapshotTest extends TestCase
{
    public function test_snapshot_preserves_roles_and_distinguishes_absent_from_explicit_parameters(): void
    {
        $envelope = AiExecutionEnvelopeSnapshot::capture('openrouter', 'model-a', [
            'model' => 'model-a',
            'messages' => [
                ['role' => 'system', 'content' => 'system text'],
                ['role' => 'user', 'content' => 'user text'],
            ],
            'temperature' => 0.0,
            'reasoning' => ['max_tokens' => 700],
        ], [
            'execution_profile' => 'text.longform',
            'execution_transport' => 'background',
        ]);

        self::assertSame(['system', 'user'], $envelope['message_roles']);
        self::assertTrue($envelope['parameters']['temperature']['sent']);
        self::assertSame(0.0, $envelope['parameters']['temperature']['value']);
        self::assertFalse($envelope['parameters']['max_tokens']['sent']);
        self::assertNull($envelope['parameters']['max_tokens']['value']);
        self::assertSame(700, $envelope['parameters']['reasoning']['value']['max_tokens']);
        self::assertSame('text.longform', $envelope['execution_profile']);
        self::assertSame('background', $envelope['transport']);
    }

    public function test_snapshot_never_keeps_credentials_or_headers(): void
    {
        $envelope = AiExecutionEnvelopeSnapshot::capture('openrouter', 'model-a', [
            'model' => 'model-a',
            'messages' => [['role' => 'user', 'content' => [
                'text' => 'safe',
                'authorization' => 'secret',
                'api_key' => 'secret',
            ]]],
        ], []);

        $encoded = json_encode($envelope);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('secret', $encoded);
        self::assertStringNotContainsString('authorization', $encoded);
        self::assertStringNotContainsString('api_key', $encoded);
    }
}
