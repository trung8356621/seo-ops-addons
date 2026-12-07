<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Internal Link Pool requirement: "target article needs an inbound link". waiting → matched (reserved for one
 * Idea / task) → fulfilled (the generated article really contains the link). A failed generation releases the
 * match back to waiting; it never marks fulfilled.
 */
class SeoInternalLinkRequirement extends Model
{
    public const STATUS_WAITING = 'waiting';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_FULFILLED = 'fulfilled';

    public const STATUS_DROPPED = 'dropped';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_internal_link_requirements';

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'target_article_id' => 'integer',
        'matched_plan_item_id' => 'integer',
        'matched_task_id' => 'integer',
        'fulfilled_article_id' => 'integer',
        'created_by' => 'integer',
        'evidence' => 'array',
        'matched_at' => 'datetime',
        'fulfilled_at' => 'datetime',
    ];

    public static function activeKey(int $siteId, int $articleId): string
    {
        return $siteId.':article:'.$articleId;
    }
}
