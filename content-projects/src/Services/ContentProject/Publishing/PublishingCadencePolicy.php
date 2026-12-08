<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Publishing;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * System-owned Publishing Queue scheduling policy — exactly two cadences.
 *
 *  - urgent: one article every 5 minutes.
 *  - normal: one article per calendar day (system timezone).
 *
 * Pure slot allocation: no DB, no WordPress. Slots start at now + safety delay,
 * skip instants already taken by scheduled articles of the same site, and are
 * never bounded by the Content Project month.
 */
final class PublishingCadencePolicy
{
    public const URGENT = 'urgent';

    public const NORMAL = 'normal';

    public const URGENT_INTERVAL_MINUTES = 5;

    public const SAFETY_DELAY_MINUTES = 5;

    /** @return list<string> */
    public static function modes(): array
    {
        return [self::URGENT, self::NORMAL];
    }

    public static function isCadenceMode(string $mode): bool
    {
        return in_array($mode, self::modes(), true);
    }

    /**
     * @param  list<string|Carbon>  $occupied  already scheduled instants (any tz) for the same site
     * @return list<Carbon> UTC slots, ascending, length = $count
     */
    public function allocate(string $mode, int $count, array $occupied, string $tz, ?Carbon $now = null): array
    {
        if (! self::isCadenceMode($mode)) {
            throw new InvalidArgumentException("Unknown publishing cadence: {$mode}");
        }
        if ($count <= 0) {
            return [];
        }

        $start = ($now?->copy() ?? Carbon::now())
            ->timezone($tz)
            ->addMinutes(self::SAFETY_DELAY_MINUTES)
            ->second(0)
            ->microsecond(0);

        $taken = array_map(
            static fn (string|Carbon $at): Carbon => ($at instanceof Carbon ? $at->copy() : Carbon::parse($at))->timezone($tz),
            $occupied,
        );

        return $mode === self::URGENT
            ? $this->allocateUrgent($start, $count, $taken)
            : $this->allocateNormal($start, $count, $taken);
    }

    /**
     * @param  list<Carbon>  $taken
     * @return list<Carbon>
     */
    private function allocateUrgent(Carbon $cursor, int $count, array $taken): array
    {
        $gap = self::URGENT_INTERVAL_MINUTES * 60;
        $slots = [];

        while (count($slots) < $count) {
            $moved = true;
            while ($moved) {
                $moved = false;
                foreach ($taken as $at) {
                    if (abs($at->getTimestamp() - $cursor->getTimestamp()) < $gap) {
                        $cursor = $at->copy()->addMinutes(self::URGENT_INTERVAL_MINUTES)->second(0);
                        $moved = true;
                    }
                }
            }
            $slots[] = $cursor->copy()->utc();
            $taken[] = $cursor->copy();
            $cursor = $cursor->copy()->addMinutes(self::URGENT_INTERVAL_MINUTES);
        }

        return $slots;
    }

    /**
     * @param  list<Carbon>  $taken
     * @return list<Carbon>
     */
    private function allocateNormal(Carbon $cursor, int $count, array $taken): array
    {
        $days = [];
        foreach ($taken as $at) {
            $days[$at->format('Y-m-d')] = true;
        }

        $slots = [];
        while (count($slots) < $count) {
            while (isset($days[$cursor->format('Y-m-d')])) {
                $cursor = $cursor->copy()->addDay();
            }
            $slots[] = $cursor->copy()->utc();
            $days[$cursor->format('Y-m-d')] = true;
            $cursor = $cursor->copy()->addDay();
        }

        return $slots;
    }
}
