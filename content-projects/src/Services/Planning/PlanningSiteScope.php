<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/** Websites a read of Planning is about: those asked for, in the order the caller shows them, never one outside the permission. */
final class PlanningSiteScope
{
    /**
     * @param  list<int>  $allowed
     * @param  mixed  $asked  website ids, or null for every allowed one
     * @return list<int>
     */
    public static function pick(array $allowed, mixed $asked): array
    {
        $clean = static fn (array $ids): array => array_values(array_unique(array_map(static fn ($id): int => is_scalar($id) ? (int) $id : 0, $ids)));
        $allowed = $clean($allowed);
        $sites = $asked === null ? $allowed : $clean((array) $asked);
        if ($sites === []) {
            throw new \InvalidArgumentException('Chưa có website nào để xem.');
        }
        if (array_diff($sites, $allowed) !== []) {
            throw new \InvalidArgumentException('Website ngoài phạm vi của bạn.');
        }

        return $sites;
    }
}
