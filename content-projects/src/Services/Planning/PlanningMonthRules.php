<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Which month may be planned, how much of it is free and how that is split. One set of rules for the real plan and the
 * trial plan (no database).
 */
final class PlanningMonthRules
{
    /** How far ahead a plan may start. */
    public const MONTHS_AHEAD = 6;

    /** The Owner may plan ahead; a month that is over is never planned again. No month given: the current one. */
    public static function start(mixed $input, string $today): string
    {
        $current = substr($today, 0, 7);
        if ($input === null || $input === '') {
            return $current;
        }
        if (! is_string($input) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $input) !== 1) {
            throw new \InvalidArgumentException('Tháng bắt đầu phải là YYYY-MM.');
        }
        if ($input < $current) {
            throw new \InvalidArgumentException('Tháng '.self::label($input).' đã kết thúc, không lập kế hoạch mới cho tháng này.');
        }
        if ($input > (new \DateTimeImmutable($current.'-01'))->modify('+'.self::MONTHS_AHEAD.' months')->format('Y-m')) {
            throw new \InvalidArgumentException('Chỉ lập trước tối đa '.self::MONTHS_AHEAD.' tháng.');
        }

        return $input;
    }

    public static function label(string $month): string
    {
        [$y, $m] = explode('-', $month);

        return $m.'/'.$y;
    }

    /**
     * Capacity used to plan a month: what is still free, not the full team capacity (no double counting).
     *
     * @param  array<string, mixed>  $snap  PlanningCapacityService::snapshot()
     */
    public static function capacity(array $snap): int
    {
        if (($snap['usage_available'] ?? false) === true && $snap['team_remaining'] !== null) {
            return max(0, (int) $snap['team_remaining']);
        }

        return 0;
    }

    /**
     * Month first: the month keeps the exact Settings mix; then each kind is split over websites by weight.
     *
     * @param  array<int, float>  $weights  site => weight
     * @return array{new: array<int, int>, rewrite: array<int, int>}
     */
    public static function split(int $capacity, int $newPercent, array $weights): array
    {
        $kinds = PlanningMath::allocate($capacity, ['new' => $newPercent, 'rewrite' => 100 - $newPercent]);

        return [
            'new' => PlanningMath::allocate((int) $kinds['new'], $weights),
            'rewrite' => PlanningMath::allocate((int) $kinds['rewrite'], $weights),
        ];
    }
}
