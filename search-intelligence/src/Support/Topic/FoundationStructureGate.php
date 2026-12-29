<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Support\Topic;

use Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard;

/**
 * Asked by every Full Reset before it releases the locked Topics and Keywords of a website. A website whose Keyword
 * Foundation is confirmed is reset only for a person who accepted that Prepare has to be confirmed again. Nothing bound
 * ({@see FoundationStructureGuard}) = no Foundation to protect. A guard that cannot answer stops the reset.
 */
final class FoundationStructureGate
{
    public const BLOCKED = 'FOUNDATION_CONFIRMED';

    public static function isConfirmed(int $siteId): bool
    {
        $guard = self::guard();

        return $guard !== null && $siteId > 0 && $guard->isConfirmed($siteId);
    }

    public static function blockedMessage(): string
    {
        return self::BLOCKED.': Keyword Foundation của website đã được xác nhận. Chỉ Owner hoặc Manager được xóa cấu trúc Topic, sau khi đồng ý xác nhận lại Prepare.';
    }

    /**
     * Call inside the transaction that resets the structure.
     *
     * @throws \RuntimeException the Foundation is confirmed and nobody accepted the reset
     */
    public static function beforeFullReset(int $siteId, ?int $acceptedBy): void
    {
        $guard = self::guard();
        if ($guard === null || ! $guard->isConfirmed($siteId)) {
            return;
        }
        if ($acceptedBy === null || $acceptedBy <= 0) {
            throw new \RuntimeException(self::blockedMessage(), 409);
        }
        $guard->markStructureReset($siteId, $acceptedBy);
    }

    private static function guard(): ?FoundationStructureGuard
    {
        return app()->bound(FoundationStructureGuard::class) ? app(FoundationStructureGuard::class) : null;
    }
}
