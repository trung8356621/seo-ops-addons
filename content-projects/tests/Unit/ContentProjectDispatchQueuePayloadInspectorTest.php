<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\RunEngine\ContentProjectDispatchQueuePayloadInspector;
use Tests\TestCase;

final class ContentProjectDispatchQueuePayloadInspectorTest extends TestCase
{
    private string $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->table = 'jobs_dispatch_inspector_test';
        config()->set('queue.connections.database.connection', config('database.default'));
        config()->set('queue.connections.database.table', $this->table);
        config()->set('seo-content-ai.content_project.run_queue', 'seo-content-run');
        Schema::dropIfExists($this->table);
        Schema::create($this->table, function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedInteger('reserved_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists($this->table);
        parent::tearDown();
    }

    public function test_payload_present_including_reserved_row_is_not_missing(): void
    {
        DB::table($this->table)->insert([
            'queue' => 'seo-content-run',
            'payload' => '{"dispatchToken":"token-live-123"}',
        ]);

        self::assertFalse($this->inspector()->isConfirmedMissing(['token' => 'token-live-123']));
    }

    public function test_missing_matching_payload_is_confirmed_without_dispatching_any_job(): void
    {
        DB::table($this->table)->insert([
            'queue' => 'default',
            'payload' => '{"dispatchToken":"token-orphan-456"}',
        ]);

        self::assertTrue($this->inspector()->isConfirmedMissing(['token' => 'token-orphan-456']));
        self::assertSame(1, DB::table($this->table)->count());
    }

    public function test_missing_storage_or_token_fails_closed_as_potentially_live(): void
    {
        self::assertFalse($this->inspector()->isConfirmedMissing([]));
        Schema::drop($this->table);
        self::assertFalse($this->inspector()->isConfirmedMissing(['token' => 'unknown']));
    }

    public function test_purge_deletes_only_unreserved_matching_token_on_run_queue(): void
    {
        DB::table($this->table)->insert([
            ['queue' => 'seo-content-run', 'payload' => '{"dispatchToken":"tok-a"}', 'reserved_at' => null],
            ['queue' => 'seo-content-run', 'payload' => '{"dispatchToken":"tok-a"}', 'reserved_at' => 123],
            ['queue' => 'seo-content-run', 'payload' => '{"dispatchToken":"tok-b"}', 'reserved_at' => null],
            ['queue' => 'default', 'payload' => '{"dispatchToken":"tok-a"}', 'reserved_at' => null],
        ]);

        // Concurrent claim present ⇒ refuse purge entirely (do not delete sibling unreserved).
        self::assertTrue($this->inspector()->hasReservedMatchingPayload(['token' => 'tok-a']));
        self::assertSame(0, $this->inspector()->purgeUnreservedMatchingPayloads(['token' => 'tok-a']));
        self::assertSame(4, DB::table($this->table)->count());

        // Remove reserved claim — unreserved tok-a can be purged; reserved default queue untouched.
        DB::table($this->table)->whereNotNull('reserved_at')->delete();
        $purged = $this->inspector()->purgeUnreservedMatchingPayloads(['token' => 'tok-a']);
        self::assertSame(1, $purged);
        self::assertSame(2, DB::table($this->table)->count());
        self::assertTrue($this->inspector()->isConfirmedMissing(['token' => 'tok-a']));
        self::assertFalse($this->inspector()->isConfirmedMissing(['token' => 'tok-b']));
    }

    public function test_purge_refuses_when_worker_has_reserved_matching_job(): void
    {
        DB::table($this->table)->insert([
            'queue' => 'seo-content-run',
            'payload' => '{"dispatchToken":"tok-live"}',
            'reserved_at' => time(),
        ]);

        self::assertTrue($this->inspector()->hasReservedMatchingPayload(['token' => 'tok-live']));
        self::assertSame(0, $this->inspector()->purgeUnreservedMatchingPayloads(['token' => 'tok-live']));
        self::assertSame(1, DB::table($this->table)->count());
        self::assertFalse($this->inspector()->isConfirmedMissing(['token' => 'tok-live']));
    }

    private function inspector(): ContentProjectDispatchQueuePayloadInspector
    {
        return new ContentProjectDispatchQueuePayloadInspector();
    }
}
