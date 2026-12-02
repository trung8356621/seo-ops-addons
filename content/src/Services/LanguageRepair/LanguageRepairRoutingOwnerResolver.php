<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use App\Models\Site;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingOwnerResolver;

/**
 * AI routing owner of a BLR group, derived only from the routing-owner context stored on the
 * issues/batch (`routing_owner_type` + `routing_owner_id`) and validated by the canonical
 * {@see AiRoutingOwnerResolver}. Never falls back to the acting (CLI/web) user or a fixed ID.
 */
final class LanguageRepairRoutingOwnerResolver
{
    public function __construct(private readonly AiRoutingOwnerResolver $canonical) {}

    /**
     * @param  array{routing_owner_type: string, routing_owner_id: int|null}  $group
     * @return array{owner_id: int|null, source: string, reason: string|null}
     */
    public function resolve(array $group): array
    {
        $type = trim((string) $group['routing_owner_type']);
        $id = (int) ($group['routing_owner_id'] ?? 0);
        if ($id <= 0) {
            return ['owner_id' => null, 'source' => $type, 'reason' => 'routing_owner_id_missing'];
        }

        $candidate = match ($type) {
            'site' => (int) (Site::query()->whereKey($id)->value('user_id') ?? 0),
            'user' => $id,
            default => 0,
        };
        if ($candidate <= 0) {
            return [
                'owner_id' => null,
                'source' => $type,
                'reason' => in_array($type, ['site', 'user'], true) ? 'routing_owner_not_found' : 'routing_owner_type_unsupported',
            ];
        }

        // Canonical validation: an explicit owner is returned only when that user exists; any
        // other value (auth fallback / 0) means the stored context does not resolve.
        $validated = $this->canonical->resolve(explicitUserId: $candidate, prompt: null, connection: null);
        if ($validated !== $candidate) {
            return ['owner_id' => null, 'source' => $type, 'reason' => 'routing_owner_invalid'];
        }

        return ['owner_id' => $candidate, 'source' => $type.':'.$id, 'reason' => null];
    }
}
