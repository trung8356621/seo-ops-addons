<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoContentPlanItem extends Model
{
    public const KIND_REWRITE = 'rewrite';

    public const KIND_NEW = 'new';

    public const STATE_CANDIDATE = 'candidate';

    public const STATE_IDEA = 'idea';

    public const STATE_EXCLUDED = 'excluded';

    public const STATE_QUARANTINED = 'quarantined';

    public const STATE_TRANSFERRED = 'transferred';

    public const STATE_FAILED = 'failed';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_content_plan_items';

    protected $guarded = [];

    protected $casts = [
        'plan_id' => 'integer',
        'site_id' => 'integer',
        'object_id' => 'integer',
        'urgency' => 'integer',
        'regen_count' => 'integer',
        'task_id' => 'integer',
        'original' => 'array',
        'proposal' => 'array',
        'embed_links' => 'array',
        'required_links' => 'array',
        'evidence' => 'array',
        'approved_at' => 'datetime',
        'approved_by' => 'integer',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SeoContentPlan::class, 'plan_id');
    }

    public static function reservationKey(int $siteId, string $objectType, int $objectId): string
    {
        return $siteId.':'.$objectType.':'.$objectId;
    }

    public function ref(): string
    {
        return $this->object_type.':'.$this->object_id;
    }
}
