<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Agent Content Plan (Native Manager): Step 1 candidates → Step 2 ideas → Step 3 publishing → Step 4 completed. */
class SeoContentPlan extends Model
{
    public const STATUS_CANDIDATES = 'candidates';

    public const STATUS_IDEAS = 'ideas';

    public const STATUS_PUBLISHING = 'publishing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [self::STATUS_CANDIDATES, self::STATUS_IDEAS, self::STATUS_PUBLISHING];

    public const SCOPE_OUTSIDE = 'outside_projects';

    public const SCOPE_INSIDE = 'inside_projects';

    public const SCOPE_ALL = 'entire_site';

    public const SCOPES = [self::SCOPE_OUTSIDE, self::SCOPE_INSIDE, self::SCOPE_ALL];

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_content_plans';

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'owner_user_id' => 'integer',
        'planning_session_id' => 'integer',
        'planning_revision' => 'integer',
        'requested_count' => 'integer',
        'rewrite_percent' => 'integer',
        'draft_project_id' => 'integer',
        'created_by' => 'integer',
        'skill_versions' => 'array',
        'meta' => 'array',
        'publish_started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(SeoContentPlanItem::class, 'plan_id');
    }

    public function isActive(): bool
    {
        return in_array((string) $this->status, self::ACTIVE_STATUSES, true);
    }

    /**
     * Can the articles still in the plan change? Yes after a partial hand-over too: Planning marks the plan
     * `publishing` at its first part and the rest stays open. A Step 3 Publish run (publish_started_at) locks it.
     */
    public function acceptsEdits(): bool
    {
        return in_array($this->status, [self::STATUS_CANDIDATES, self::STATUS_IDEAS], true)
            || ($this->status === self::STATUS_PUBLISHING && $this->source === 'planning_v2' && $this->publish_started_at === null);
    }

    /** Step number shown to the Manager (1..4); cancelled plans report the step they stopped at as 0. */
    public function step(): int
    {
        return match ((string) $this->status) {
            self::STATUS_CANDIDATES => 1,
            self::STATUS_IDEAS => 2,
            self::STATUS_PUBLISHING => 3,
            self::STATUS_COMPLETED => 4,
            default => 0,
        };
    }
}
