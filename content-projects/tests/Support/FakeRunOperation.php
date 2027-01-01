<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Support;

use App\Api\ExternalAgent\AgentRunRefusal;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Api\ExternalAgent\Contracts\ExternalAgentRunOperations;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\RunReceipts;

/** Tests only: a write into a scratch table, so the rules of P17B are proven without any business rule in the way. */
final class FakeRunOperation implements ExternalAgentRunOperations
{
    /** @var array<string, \Closure> hooks: before_commit, after_commit, written, seal */
    public array $on = [];

    public int $executed = 0;

    /** @param list<string> $effects */
    public function __construct(private readonly RunReceipts $receipts, public array $effects = ['creates_draft'], public int $level = 1) {}

    public function describe(string $workflow, string $action): ?array
    {
        return match ($workflow.'.'.$action) {
            'planning.ideas-add' => ['level' => $this->level, 'effects' => $this->effects, 'proposable' => true, 'undo' => 'ideas-undo'],
            'planning.ideas-undo' => ['level' => 1, 'effects' => ['deletes'], 'proposable' => false, 'undo' => null],
            default => null,
        };
    }

    public function normalize(string $workflow, string $action, array $input, ExternalAgentManagerActor $actor): array
    {
        $items = array_map(static fn (int $i): array => ['key' => 'i'.($i + 1), 'name' => (string) $input['names'][$i]], array_keys($input['names'] ?? []));

        return ['input' => ['site_id' => (int) $input['site_id'], 'items' => $items, 'selected' => array_column($items, 'key')], 'site_ids' => [(int) $input['site_id']]];
    }

    public function select(string $workflow, string $action, array $input, array $keys): array
    {
        if (array_diff($keys, array_column($input['items'], 'key')) !== []) {
            throw new AgentRunRefusal('action_invalid');
        }

        return ['selected' => $keys] + $input;
    }

    public function preview(string $workflow, string $action, array $input, ExternalAgentManagerActor $actor): array
    {
        $there = self::things()->pluck('name')->all();
        $names = $action === 'ideas-undo' ? array_values(array_intersect($input['names'], $there))
            : array_values(array_diff(array_column(array_filter($input['items'], static fn (array $i): bool => in_array($i['key'], $input['selected'], true)), 'name'), $there));

        return ['count' => count($names), 'names' => $names, 'context' => ['total' => count($there)]];
    }

    public function execute(string $workflow, string $action, string $actionRef, array $input, \Closure $agreed, ExternalAgentManagerActor $actor): array
    {
        $out = $this->receipts->write($actionRef, $workflow.'.'.$action, null, $input['of'] ?? null, $actor, function () use ($workflow, $action, $input, $agreed, $actor): array {
            $p = $this->preview($workflow, $action, $input, $actor);
            $agreed($p);
            foreach ($p['names'] as $name) {
                $action === 'ideas-undo' ? self::things()->where('name', $name)->delete() : self::things()->insert(['name' => $name]);
            }
            $this->executed++;
            ($this->on['before_commit'] ?? static fn () => null)();

            return ['names' => $p['names']];
        });
        ($this->on['after_commit'] ?? static fn () => null)();

        return $out;
    }

    public function written(string $actionRef): ?array
    {
        ($this->on['written'] ?? static fn () => null)();

        return $this->receipts->result($actionRef);
    }

    public function seal(string $workflow, string $action, string $actionRef, ExternalAgentManagerActor $actor): ?array
    {
        ($this->on['seal'] ?? static fn () => null)();

        return $this->receipts->seal($actionRef, $workflow.'.'.$action, $actor);
    }

    public function undoInput(string $workflow, string $action, string $actionRef, array $input, array $result): array
    {
        return ['of' => $actionRef, 'names' => $result['names']];
    }

    public static function things(): \Illuminate\Database\Query\Builder
    {
        return DB::connection('omi_seo_ai')->table('agent_run_lane_things');
    }
}
