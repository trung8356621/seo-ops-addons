<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Copies what the task of a new product says to its page: product type and description. The Web and the Native Agent use
 * it, so both keep the same two values. A value the task does not have is left alone; nothing is guessed.
 *
 * The page keeps the settled design when there is one: a brief lists choices, and images are made from this field.
 */
final class ProductArticleMetaWriter
{
    /** @return bool true when a value of the page changed */
    public function store(SeoArticle $article, SeoProjectTask $task): bool
    {
        if (! ProductContextResolver::describesProduct($task)) {
            return false;
        }
        $changed = false;
        foreach (['loai_san_pham' => trim((string) $task->loai_san_pham), 'gallery_description' => self::description($task->description)] as $key => $value) {
            if ($value === '') {
                continue;
            }
            $meta = $article->articleMetas()->updateOrCreate(['meta_key' => $key], ['meta_value' => $value]);
            $changed = $changed || $meta->wasRecentlyCreated || $meta->wasChanged('meta_value');
        }
        if ($changed) {
            $article->unsetRelation('articleMetas');
        }

        return $changed;
    }

    /** The settled design in a task description, else its brief. */
    public static function description(?string $taskDescription): string
    {
        return ProductContextResolver::design($taskDescription) ?: ProductContextResolver::brief($taskDescription);
    }
}
