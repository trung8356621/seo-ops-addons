<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SideEffect;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** A write that belongs to no article delivery: the media library, reviews, site data. It says who and where, for the ledger. */
final class DirectWordPressContext implements WordPressExecutionContext
{
    private readonly string $id;

    public function __construct(private readonly ?int $siteId, private readonly ?int $articleId = null)
    {
        $this->id = (string) Str::uuid();
    }

    public function origin(): string
    {
        return 'direct';
    }

    public function correlationId(): string
    {
        return $this->id;
    }

    public function articleId(): ?int
    {
        return $this->articleId;
    }

    public function siteId(): ?int
    {
        return $this->siteId;
    }

    public function actorId(): ?int
    {
        return Auth::id() !== null ? (int) Auth::id() : null;
    }
}
