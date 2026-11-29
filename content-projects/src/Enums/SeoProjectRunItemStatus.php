<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Enums;

/**
 * Status của seo_project_run_items — khớp legacy JSON run.items.status.
 */
enum SeoProjectRunItemStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Success = 'success';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Manual = 'manual';
    /** Intentional pause (e.g. outline review checkpoint) — not a failure. */
    case Paused = 'paused';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }

    public static function fromLegacy(?string $status): self
    {
        return match (trim((string) $status)) {
            'success' => self::Success,
            'failed' => self::Failed,
            'manual' => self::Manual,
            'processing' => self::Processing,
            'skipped' => self::Skipped,
            'paused' => self::Paused,
            default => self::Pending,
        };
    }

    /**
     * Processing remains legacy-pending; skipped must stay explicit so the UI
     * never presents a no-op as a successful generation.
     */
    public function toLegacyJsonStatus(): string
    {
        return match ($this) {
            self::Processing => self::Pending->value,
            self::Skipped => self::Skipped->value,
            // Keep paused visible — never map to failed/success.
            self::Paused => self::Paused->value,
            default => $this->value,
        };
    }
}
