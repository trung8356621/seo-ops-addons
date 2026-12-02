<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Task 2A: a Semantic Tag confirmed after a saved internal link (site + language scope).
 * Natural key: (site_id, language, label_key). Never created from unconfirmed discovery candidates.
 */
final class SeoSemanticTag extends Model
{
    public const SOURCE_CONFIRMED = 'confirmed';

    public const SOURCE_MANUAL = 'manual';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_semantic_tags';

    protected $fillable = [
        'site_id',
        'language',
        'label',
        'label_key',
        'label_keyword_id',
        'source',
        'created_by',
        'last_confirmed_at',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'label_keyword_id' => 'integer',
        'created_by' => 'integer',
        'last_confirmed_at' => 'datetime',
    ];

    public function memberships(): HasMany
    {
        return $this->hasMany(SeoSemanticTagKeyword::class, 'tag_id');
    }
}
