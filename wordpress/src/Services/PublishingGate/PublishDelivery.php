<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\PublishingGate;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\WordPress\Services\SideEffect\WordPressExecutionContext;

/** One article on its way to WordPress, in this process. */
final class PublishDelivery
{
    public ?int $confirmationId = null;

    public ?int $releaseId = null;

    /** WordPress has the text; the rest of the delivery only finishes its images. */
    public bool $landed = false;

    public function __construct(public readonly int $articleId, public readonly string $id, public readonly WordPressExecutionContext $context) {}

    public function is(SeoArticle $article, string $id): bool
    {
        return $this->articleId === (int) $article->id && $this->id === $id;
    }
}
