<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners;

use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Services\ArticleOutlineResolver;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceCleanupContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Contracts\ContentProjectWorkspaceCleaner;

/**
 * Removes project-scoped outline + intermediate article vocabulary workspace meta.
 * Published body, URL, SEO fields, Keyword Module rows, and shared tags are not in this set.
 */
final class OutlineWorkspaceCleaner implements ContentProjectWorkspaceCleaner
{
    public function key(): string
    {
        return 'outline';
    }

    public function clean(ContentProjectWorkspaceCleanupContext $context): void
    {
        if (! $context->hasArticles()) {
            return;
        }

        $deleted = ArticleMeta::query()
            ->whereIn('article_id', $context->articleIds())
            ->whereIn('meta_key', [
                ArticleOutlineResolver::META_KEY,
                ArticleOutlineResolver::META_KEY_PARSED,
                ArticleOutlineResolver::META_KEY_ROWS,
                // Intermediate Generate/Writing vocab; Keyword Module inventory is out of scope.
                ArticleKeywordDistinctCounter::META_KEY,
            ])
            ->delete();

        $context->bumpStat('outline_metas_deleted', (int) $deleted);
    }
}
