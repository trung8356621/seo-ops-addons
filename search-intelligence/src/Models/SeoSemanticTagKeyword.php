<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;

/**
 * Task 2A: Keyword membership of a confirmed Semantic Tag. A Keyword may belong to several tags.
 * Removing a membership never touches the site-wide Keyword.
 */
final class SeoSemanticTagKeyword extends Model
{
    public const SOURCE_DISCOVERED = 'discovered';

    public const SOURCE_USER_ADDED = 'user_added';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_semantic_tag_keywords';

    protected $fillable = [
        'site_id',
        'tag_id',
        'keyword_id',
        'source',
        'first_article_id',
        'last_confirmed_at',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'tag_id' => 'integer',
        'keyword_id' => 'integer',
        'first_article_id' => 'integer',
        'last_confirmed_at' => 'datetime',
    ];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(SeoSemanticTag::class, 'tag_id');
    }

    public function keyword(): BelongsTo
    {
        return $this->belongsTo(Keyword::class, 'keyword_id');
    }
}
