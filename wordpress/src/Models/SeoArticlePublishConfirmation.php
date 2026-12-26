<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A person said: send exactly this release. Good for one delivery. */
class SeoArticlePublishConfirmation extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_publish_confirmations';

    protected $guarded = [];

    protected $casts = [
        'article_id' => 'integer', 'site_id' => 'integer', 'release_id' => 'integer', 'confirmed_by' => 'integer',
        'scheduled_at' => 'datetime', 'claimed_at' => 'datetime', 'used_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('cancelled_at');
    }
}
