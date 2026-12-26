<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchFoundation\Contracts;

/**
 * Protects the Topic structure a confirmed Keyword Foundation was verified on (bound by the product addon that owns the
 * Foundation). A Full Reset releases every locked Topic and Keyword: once the Foundation is confirmed it needs an
 * Owner or Manager who accepted the warning, and the Foundation must be confirmed again afterwards.
 * When nothing is bound there is no Foundation to protect.
 */
interface FoundationStructureGuard
{
    /** The website has a Keyword Foundation that was verified and is still in effect. */
    public function isConfirmed(int $siteId): bool;

    /** Call in the transaction that resets the structure: the Foundation has to be confirmed again. */
    public function markStructureReset(int $siteId, ?int $actorId): void;
}
