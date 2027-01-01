<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

use App\Api\ExternalAgent\AgentRunRefusal;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Receipts of confirmed Agent writes (AG-02 P17B). One row per action_ref, unique: whoever inserts it first decides. A write
 * inserts it before its data and in the same transaction; settling a lost write inserts a void one, after which the write
 * can no longer happen. So "was it written" always has one definite answer, without looking for names.
 */
final class RunReceipts
{
    private const TABLE = 'seo_external_agent_receipts';

    public const WRITTEN = 'written';

    public const VOID = 'void';

    /**
     * @param  \Closure(): array<string, mixed>  $write  writes the data and returns the result to keep
     * @return array<string, mixed>
     */
    public function write(string $actionRef, string $operation, ?int $siteId, ?string $ofActionRef, ExternalAgentManagerActor $actor, \Closure $write): array
    {
        return $this->db()->transaction(function () use ($actionRef, $operation, $siteId, $ofActionRef, $actor, $write): array {
            if (! $this->insert($actionRef, $operation, self::WRITTEN, $siteId, $ofActionRef, $actor)) {
                throw new AgentRunRefusal('action_failed');
            }
            $result = $write();
            $this->db()->table(self::TABLE)->where('action_ref', $actionRef)->update(['result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $result;
        });
    }

    /** @return array<string, mixed>|null */
    public function result(string $actionRef): ?array
    {
        $row = $this->db()->table(self::TABLE)->where('action_ref', $actionRef)->first();

        return $row !== null && $row->state === self::WRITTEN ? (array) json_decode((string) $row->result, true) : null;
    }

    /** @return list<array<string, mixed>> results of the finished actions that took (parts of) this one back */
    public function following(string $actionRef): array
    {
        return $this->db()->table(self::TABLE)->where('of_action_ref', $actionRef)->where('state', self::WRITTEN)->whereNotNull('result')->orderBy('id')->pluck('result')
            ->map(static fn ($r): array => (array) json_decode((string) $r, true))->all();
    }

    /** @return array<string, mixed>|null the result, or null once it is certain that nothing was and will be written */
    public function seal(string $actionRef, string $operation, ExternalAgentManagerActor $actor): ?array
    {
        return $this->db()->transaction(function () use ($actionRef, $operation, $actor): ?array {
            if ($this->db()->getDriverName() === 'pgsql') {
                // A write still on its way holds the row: wait for it a little, then stay with "not known yet".
                $this->db()->statement("set local lock_timeout = '5s'");
            }
            $this->insert($actionRef, $operation, self::VOID, null, null, $actor);

            return $this->result($actionRef);
        });
    }

    private function insert(string $actionRef, string $operation, string $state, ?int $siteId, ?string $of, ExternalAgentManagerActor $actor): bool
    {
        return $this->db()->table(self::TABLE)->insertOrIgnore([
            'action_ref' => $actionRef, 'operation' => $operation, 'state' => $state, 'site_id' => $siteId, 'of_action_ref' => $of,
            'actor_user_id' => $actor->userId, 'connection_id' => $actor->connectionId, 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
    }

    private function db(): Connection
    {
        return DB::connection('omi_seo_ai');
    }
}
