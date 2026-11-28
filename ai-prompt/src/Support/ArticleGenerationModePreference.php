<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

use App\Models\User;
use App\Models\UserMeta;

/**
 * User-facing article generation mode: NORMAL | FREE_ONLY.
 *
 * Persists via existing {@see AiCostPolicy::SETTING_KEY} (`ai_cost_policy`) —
 * same SSOT as Content Project run snapshot. Not a universal account AI policy;
 * callers must stamp into run/variables at article-generation start.
 */
final class ArticleGenerationModePreference
{
    public const META_KEY = AiCostPolicy::SETTING_KEY;

    public const MODE_AUTO_COST = 'auto_cost';

    public const MODE_FREE_SPLIT = AiCostPolicy::FreeOnly->value;

    public const MODE_PAID_SINGLE = AiCostPolicy::Default->value;

    /**
     * @return array<string, array{label: string, description: string}>
     */
    public static function modeOptions(): array
    {
        return [
            self::MODE_AUTO_COST => [
                'label' => 'Auto Cost',
                'description' => 'Free → Paid → Auto Rerun',
            ],
            self::MODE_FREE_SPLIT => [
                'label' => 'Free Split',
                'description' => 'Chỉ chạy luồng Free Split (không fallback Paid)',
            ],
            self::MODE_PAID_SINGLE => [
                'label' => 'Paid Single',
                'description' => 'Chỉ chạy luồng Paid Single (không fallback Free)',
            ],
        ];
    }

    public static function normalizeMode(mixed $value): string
    {
        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            self::MODE_AUTO_COST, 'auto', '' => self::MODE_AUTO_COST,
            self::MODE_FREE_SPLIT, 'free', 'free-only', 'freeonly', 'chi_free', 'chỉ free' => self::MODE_FREE_SPLIT,
            self::MODE_PAID_SINGLE, 'normal', 'paid', 'paid_single', 'paid_only', 'binh_thuong', 'bình thường' => self::MODE_PAID_SINGLE,
            default => self::MODE_AUTO_COST,
        };
    }

    public static function modeLabel(mixed $value): string
    {
        $mode = self::normalizeMode($value);

        return self::modeOptions()[$mode]['label'] ?? 'Auto Cost';
    }

    public static function modeForUserId(?int $userId): string
    {
        if ($userId === null || $userId <= 0) {
            return self::MODE_AUTO_COST;
        }

        try {
            $raw = UserMeta::query()
                ->where('user_id', $userId)
                ->where('meta_key', self::META_KEY)
                ->value('meta_value');
        } catch (\Throwable) {
            return self::MODE_AUTO_COST;
        }

        if ($raw === null || trim((string) $raw) === '') {
            return self::MODE_AUTO_COST;
        }

        return self::normalizeMode($raw);
    }

    public static function persistModeForUserId(int $userId, mixed $mode): string
    {
        $normalized = self::normalizeMode($mode);
        if ($userId <= 0) {
            return $normalized;
        }

        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return $normalized;
        }

        $user->setMeta(self::META_KEY, $normalized);

        return $normalized;
    }

    /**
     * Snapshot settings for a new Article Generation run/job.
     *
     * @return array<string, mixed>
     */
    public static function launchSettingsForMode(mixed $mode): array
    {
        $normalized = self::normalizeMode($mode);

        if ($normalized === self::MODE_FREE_SPLIT) {
            return [
                AiCostPolicy::SETTING_KEY => AiCostPolicy::FreeOnly->value,
                'ai_generation_mode' => AiCostPolicy::FreeOnly->generationModeValue(),
                '_item_generation_mode' => 'free_only',
            ];
        }

        if ($normalized === self::MODE_PAID_SINGLE) {
            return [
                AiCostPolicy::SETTING_KEY => AiCostPolicy::Default->value,
                'ai_generation_mode' => AiCostPolicy::Default->generationModeValue(),
                '_item_generation_mode' => 'paid_preferred',
                'global_auto_cost_paid_only' => true,
            ];
        }

        return [
            AiCostPolicy::SETTING_KEY => self::MODE_AUTO_COST,
            'ai_generation_mode' => self::MODE_AUTO_COST,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function launchSettingsForUserId(?int $userId): array
    {
        return self::launchSettingsForMode(self::modeForUserId($userId));
    }

    public static function forUserId(?int $userId): AiCostPolicy
    {
        if ($userId === null || $userId <= 0) {
            return AiCostPolicy::Default;
        }

        try {
            $raw = UserMeta::query()
                ->where('user_id', $userId)
                ->where('meta_key', self::META_KEY)
                ->value('meta_value');
        } catch (\Throwable) {
            return AiCostPolicy::Default;
        }

        if ($raw === null) {
            return AiCostPolicy::Default;
        }

        return AiCostPolicy::tryFromMixed($raw);
    }

    public static function persistForUserId(int $userId, AiCostPolicy $policy): void
    {
        if ($userId <= 0) {
            return;
        }

        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return;
        }

        $user->setMeta(self::META_KEY, $policy->value);
    }

    /**
     * Snapshot for a new article-generation run. Prefer existing stamped value.
     *
     * @param  array<string, mixed>  $variablesOrSettings
     */
    public static function resolveForRun(array $variablesOrSettings, ?int $actorUserId = null): AiCostPolicy
    {
        if (array_key_exists(self::META_KEY, $variablesOrSettings)) {
            return AiCostPolicy::tryFromMixed($variablesOrSettings[self::META_KEY]);
        }

        // Alias accepted for BC / observability naming.
        if (array_key_exists('ai_generation_mode', $variablesOrSettings)) {
            return AiCostPolicy::tryFromMixed($variablesOrSettings['ai_generation_mode']);
        }

        $userId = $actorUserId !== null && $actorUserId > 0
            ? $actorUserId
            : self::resolveUserIdFromVariables($variablesOrSettings);

        return self::forUserId($userId);
    }

    /**
     * Stamp immutable mode into variables if absent. Returns updated bag.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function stampIntoVariables(array $variables, ?int $actorUserId = null): array
    {
        if (array_key_exists(self::META_KEY, $variables)) {
            $mode = self::normalizeMode($variables[self::META_KEY]);
            if ($mode === self::MODE_AUTO_COST) {
                $variables[self::META_KEY] = self::MODE_AUTO_COST;
                $variables['ai_generation_mode'] = self::MODE_AUTO_COST;

                return $variables;
            }

            $policy = AiCostPolicy::tryFromMixed($variables[self::META_KEY]);
            $variables[self::META_KEY] = $policy->value;
            $variables['ai_generation_mode'] = $policy->generationModeValue();

            return $variables;
        }

        $userId = $actorUserId !== null && $actorUserId > 0
            ? $actorUserId
            : self::resolveUserIdFromVariables($variables);
        $mode = self::modeForUserId($userId);

        return array_merge($variables, self::launchSettingsForMode($mode));
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private static function resolveUserIdFromVariables(array $variables): ?int
    {
        foreach (['preference_user_id', 'actor_user_id', 'initiated_by_user_id', 'user_id'] as $key) {
            $id = (int) ($variables[$key] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }

        try {
            $authId = (int) (auth()->id() ?? 0);
            if ($authId > 0) {
                return $authId;
            }
        } catch (\Throwable) {
            // queue / unbound auth
        }

        return null;
    }
}
