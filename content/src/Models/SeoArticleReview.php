<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Models;

use Omnichannel\Addons\SearchFoundation\Models\Concerns\BelongsToOnDefaultConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Lịch sử hành động review bài viết (submit/approve/archive/...).
 * Bảng `seo_article_reviews`, connection `omi_seo_ai`.
 */
class SeoArticleReview extends Model
{
    use BelongsToOnDefaultConnection;

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_article_reviews';

    protected $guarded = [];

    protected $casts = [
        'article_id' => 'integer',
        'reviewer_id' => 'integer',
        'release_id' => 'integer',
        'cycle_closed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Archiving or reopening an article closes its review cycle. Closed rows stay as evidence, but every existing reader
     * sees only the open cycle, as when they were deleted.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('open_cycle', static function (Builder $query): void {
            if (self::hasCycles()) {
                $query->whereNull($query->getModel()->getTable().'.cycle_closed_at');
            }
        });
    }

    /** @return Builder<self> */
    public static function withClosedCycles(): Builder
    {
        return static::query()->withoutGlobalScope('open_cycle');
    }

    public static function hasCycles(): bool
    {
        static $has = false;

        return $has = $has || Schema::connection('omi_seo_ai')->hasColumn('seo_article_reviews', 'cycle_closed_at');
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(SeoArticle::class, 'article_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsToOnDefaultConnection(User::class, 'reviewer_id');
    }
}
