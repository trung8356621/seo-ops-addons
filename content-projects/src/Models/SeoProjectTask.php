<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Models;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\SearchFoundation\Models\Concerns\BelongsToOnDefaultConnection;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SeoProjectTask extends Model
{
    use BelongsToOnDefaultConnection;
    use SoftDeletes;

    /**
     * Rewrite Eligibility safety net: no Eloquent path (manual, Agent, sheet, planner) may attach
     * a known WP Draft / Pending / Future / Private post to a Rewrite or Improve item.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $task): void {
            $articleId = (int) ($task->article_id ?? 0);
            if ($articleId <= 0 || ! $task->isDirty(['article_id', 'type'])) {
                return;
            }
            if (! in_array(self::normalizeType($task->type ?? null), self::articlePickerTypes(), true)) {
                return;
            }
            $article = SeoArticle::query()->find($articleId);
            if (! $article instanceof SeoArticle) {
                return;
            }
            $eligibility = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility::verify($article);
            if (! $eligibility['eligible']) {
                throw new \DomainException(
                    \Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility::message($eligibility)
                    .' (article #'.$articleId.')'
                );
            }
        });
    }

    public const TYPE_CREATE = 'create';

    public const TYPE_REWRITE = 'rewrite';

    public const TYPE_IMPROVE = 'improve';

    /** @deprecated Use TYPE_CREATE — kept for legacy form/payload aliases. */
    public const TYPE_NEW_KEYWORD = 'create';

    /** @deprecated Use TYPE_CREATE — kept for legacy form/payload aliases. */
    public const TYPE_NEW_TITLE = 'create';

    public const REWRITE_MODE_KEYWORD = 'keyword';

    public const REWRITE_MODE_CONTENT = 'content';

    public const POST_TYPE_POST = 'post';

    /** @deprecated Legacy DB value — always load/save via {@see normalizePostType()}. */
    public const POST_TYPE_ARTICLE = 'article';

    public const POST_TYPE_PRODUCT = 'product';

    public const POST_TYPE_CATEGORY = 'category';

    public const POST_TYPE_PRODUCT_CATEGORY = 'product_category';

    public const STATUS_PENDING = 'pending';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_WRITING = 'writing';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_REVIEWING = 'reviewing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_CANCELLED = 'cancelled';

    protected $connection = 'omi_seo_ai';

    protected $table = 'seo_project_tasks';

    protected $guarded = [];

    protected $casts = [
        'site_id' => 'integer',
        'article_id' => 'integer',
        'archived_from_project_id' => 'integer',
        'target_date' => 'date',
        'scheduled_publish_at' => 'datetime',
        'publish_retry_count' => 'integer',
        'publish_attempt_count' => 'integer',
        'dispatch_count' => 'integer',
        'last_publish_attempt_at' => 'datetime',
        'publishing_started_at' => 'datetime',
        'delivery_dispatched_at' => 'datetime',
        'publisher_started_at' => 'datetime',
        'publish_lease_expires_at' => 'datetime',
        'next_publish_retry_at' => 'datetime',
        'last_publish_failed_at' => 'datetime',
        'last_publish_http_status' => 'integer',
        'publish_published_at' => 'datetime',
        'connected_at' => 'datetime',
        'completed_at' => 'datetime',
        'content_manager_reviewed_at' => 'datetime',
        'content_manager_reviewed_by' => 'integer',
        'planning_reviewed_at' => 'datetime',
        'planning_reviewed_by' => 'integer',
        'publishing_queued_at' => 'datetime',
        'publishing_queued_by' => 'integer',
        'generation_blocked_at' => 'datetime',
        'generation_blocked_by' => 'integer',
        'review_checkpoint_enabled' => 'boolean',
        'generation_paused_at' => 'datetime',
        'archived_at' => 'datetime',
        'deleted_at' => 'datetime',
        'embed_links' => 'array',
    ];

    public function isReviewCheckpointEnabled(): bool
    {
        return (bool) ($this->review_checkpoint_enabled ?? false);
    }

    public function isWaitingOutlineReview(): bool
    {
        return \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::isWaitingReview($this);
    }

    /**
     * Active = chưa archive. SoftDeletes tự loại deleted_at.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /**
     * Đã generate trên list: completed/reviewing, hoặc CREATE đã gắn article kết quả.
     * article_id trên rewrite/improve là bài nguồn — chưa tính generated.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeActiveGenerated(Builder $query): Builder
    {
        return $query->active()->where(static function (Builder $inner): void {
            $inner->whereIn('status', [
                self::STATUS_COMPLETED,
                self::STATUS_REVIEWING,
            ])->orWhere(static function (Builder $createGenerated): void {
                $createGenerated->where('type', self::TYPE_CREATE)
                    ->whereNotNull('article_id')
                    ->where('article_id', '>', 0);
            });
        });
    }

    /**
     * Chưa generate: pending và chưa có article kết quả (CREATE). Rewrite/improve pending vẫn chờ generate dù đã gắn bài nguồn.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeActiveNeverGenerated(Builder $query): Builder
    {
        return $query->active()->where(static function (Builder $inner): void {
            $inner->where('status', self::STATUS_PENDING)
                ->where(static function (Builder $plan): void {
                    $plan->where('type', '!=', self::TYPE_CREATE)
                        ->orWhereNull('article_id')
                        ->orWhere('article_id', '<=', 0);
                });
        });
    }

    public static function isUngeneratedPlanStatus(?string $status, ?string $type, mixed $articleId): bool
    {
        return (string) $status === self::STATUS_PENDING
            && ($type !== self::TYPE_CREATE || (int) $articleId <= 0);
    }

    /**
     * Operational rows. Planning-only tasks stay in planned counters and planner screens.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeExceptUngeneratedPlans(Builder $query): Builder
    {
        return $query->where(static function (Builder $inner): void {
            $inner->where('status', '!=', self::STATUS_PENDING)
                ->orWhere(static function (Builder $create): void {
                    $create->where('type', self::TYPE_CREATE)
                        ->whereNotNull('article_id')
                        ->where('article_id', '>', 0);
                });
        });
    }

    /**
     * Canonical eligibility for Generate / retry / resume / bulk selection.
     * planned() + not operator-blocked.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeEligibleForGeneration(Builder $query): Builder
    {
        $query = $query->planned();
        try {
            if (\Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'generation_blocked_at')) {
                $query->whereNull('generation_blocked_at');
            }
        } catch (\Throwable) {
            // Schema unavailable — keep planned set.
        }

        return $query;
    }

    public function isGenerationBlocked(): bool
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'generation_blocked_at')) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return $this->generation_blocked_at !== null;
    }

    public function isEligibleForGeneration(): bool
    {
        if ($this->archived_at !== null || (string) $this->status === self::STATUS_CANCELLED) {
            return false;
        }

        return ! $this->isGenerationBlocked();
    }

    /**
     * Content Project working set — not handed to Publishing Queue.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeInContentProjectWorkingSet(Builder $query): Builder
    {
        $query = $query->active();
        try {
            if (\Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'publishing_queued_at')) {
                $query->whereNull('publishing_queued_at');
            }
        } catch (\Throwable) {
            // Schema unavailable — keep active set.
        }

        return $query;
    }

    /**
     * Publishing Queue module ownership.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeInPublishingQueue(Builder $query): Builder
    {
        $query = $query->active();
        try {
            if (\Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'publishing_queued_at')) {
                $query->whereNotNull('publishing_queued_at');
            } else {
                $query->whereRaw('0 = 1');
            }
        } catch (\Throwable) {
            $query->whereRaw('0 = 1');
        }

        return $query;
    }

    /**
     * Archived = đã archive, chưa soft-delete.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at');
    }

    /**
     * Project plan UI — active lifecycle và chưa cancelled.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @return Builder<SeoProjectTask>
     */
    public function scopePlanned(Builder $query): Builder
    {
        return $query
            ->whereNull('archived_at')
            ->where('status', '!=', self::STATUS_CANCELLED);
    }

    /**
     * Tasks of these websites. The website is on the task: a monthly project covers several websites and has no site_id of
     * its own, so never filter the project for this. An old task without a website takes the one of its project.
     *
     * @param  Builder<SeoProjectTask>  $query
     * @param  list<int>  $siteIds
     * @return Builder<SeoProjectTask>
     */
    public function scopeOnSites(Builder $query, array $siteIds): Builder
    {
        return $query->where(static function (Builder $q) use ($siteIds): void {
            $q->whereIn($q->qualifyColumn('site_id'), $siteIds)
                ->orWhere(static function (Builder $old) use ($siteIds): void {
                    $old->where(static fn (Builder $none) => $none->whereNull($none->qualifyColumn('site_id'))->orWhere($none->qualifyColumn('site_id'), 0))
                        ->whereHas('project', static fn (Builder $p) => $p->whereIn('site_id', $siteIds));
                });
        });
    }

    public function site(): BelongsTo
    {
        return $this->belongsToOnDefaultConnection(Site::class, 'site_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(SeoProject::class, 'project_id');
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(SeoArticle::class, 'article_id');
    }

    public function contentManagerReviewer(): BelongsTo
    {
        return $this->belongsToOnDefaultConnection(User::class, 'content_manager_reviewed_by');
    }

    public function itemOrigin(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SeoContentProjectItemOrigin::class, 'project_task_id');
    }

    public function runItems(): HasMany
    {
        return $this->hasMany(SeoProjectRunItem::class, 'task_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SeoProjectTaskEvent::class, 'task_id');
    }

    /**
     * @return array<string, string>
     */
    public static function rewriteModeOptions(): array
    {
        return [
            self::REWRITE_MODE_KEYWORD => __('seo-content-ai::filament.projects.rewrite_mode_keyword'),
            self::REWRITE_MODE_CONTENT => __('seo-content-ai::filament.projects.rewrite_mode_content'),
        ];
    }

    public static function normalizeRewriteMode(mixed $value): string
    {
        $normalized = trim((string) $value);

        return in_array($normalized, [self::REWRITE_MODE_KEYWORD, self::REWRITE_MODE_CONTENT], true)
            ? $normalized
            : self::REWRITE_MODE_KEYWORD;
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return [
            self::TYPE_CREATE => __('seo-content-ai::filament.projects.type_create'),
            self::TYPE_REWRITE => __('seo-content-ai::filament.projects.type_rewrite'),
            self::TYPE_IMPROVE => __('seo-content-ai::filament.projects.type_improve'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function typeKeys(): array
    {
        return [
            self::TYPE_CREATE,
            self::TYPE_REWRITE,
            self::TYPE_IMPROVE,
        ];
    }

    public static function normalizeType(mixed $value): string
    {
        $normalized = trim((string) $value);

        return match ($normalized) {
            self::TYPE_REWRITE, 'Viết lại (Sửa bài lỗi)' => self::TYPE_REWRITE,
            self::TYPE_IMPROVE => self::TYPE_IMPROVE,
            'new_keyword', 'new_title', self::TYPE_CREATE,
            'Viết mới (Từ khóa)', 'Viết mới (Tiêu đề)' => self::TYPE_CREATE,
            default => self::TYPE_CREATE,
        };
    }

    /**
     * @return list<string>
     */
    public static function newArticleTypes(): array
    {
        return [self::TYPE_CREATE];
    }

    public static function isNewArticleType(mixed $type): bool
    {
        return self::normalizeType($type) === self::TYPE_CREATE;
    }

    public static function isManualRunType(string $type): bool
    {
        // Improve chạy Prompt Improve (rewrite workflow), không còn manual-only.
        return false;
    }

    public static function deriveSourceContent(
        string $type,
        ?string $keyword,
        ?string $title,
        ?string $existingArticleTitle = null,
    ): string {
        $normalized = self::normalizeType($type);

        if (in_array($normalized, [self::TYPE_REWRITE, self::TYPE_IMPROVE], true)) {
            return trim((string) $existingArticleTitle);
        }

        $keyword = trim((string) $keyword);
        if ($keyword !== '') {
            return $keyword;
        }

        return trim((string) $title);
    }

    public function effectiveGenerationKeyword(): string
    {
        return \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGenerationKeyword::effective($this);
    }

    /**
     * @return array{keyword: string, title: string, secondary_description: string}
     */
    public static function promptInputFields(
        ?string $keyword,
        ?string $title,
        ?string $secondaryDescription,
    ): array {
        return [
            'keyword' => trim((string) $keyword),
            'title' => trim((string) $title),
            'secondary_description' => trim((string) $secondaryDescription),
        ];
    }

    /**
     * @return list<string>
     */
    public static function articlePickerTypes(): array
    {
        return [self::TYPE_REWRITE, self::TYPE_IMPROVE];
    }

    /**
     * Rewrite / improve require a linked Existing Article before generation.
     *
     * @return list<string>
     */
    public static function typesRequiringExistingArticle(): array
    {
        return self::articlePickerTypes();
    }

    /**
     * @return list<string>
     */
    public static function postTypeKeys(): array
    {
        return [
            self::POST_TYPE_POST,
            self::POST_TYPE_PRODUCT,
            self::POST_TYPE_CATEGORY,
            self::POST_TYPE_PRODUCT_CATEGORY,
        ];
    }

    /**
     * Single normalization path for Content Project item post_type.
     * Legacy `article` → canonical `post`. Unknown → `post`.
     */
    public static function normalizePostType(mixed $value): string
    {
        $normalized = strtolower(trim((string) $value));

        if ($normalized === '' || $normalized === self::POST_TYPE_ARTICLE || $normalized === self::POST_TYPE_POST) {
            return self::POST_TYPE_POST;
        }

        return in_array($normalized, self::postTypeKeys(), true)
            ? $normalized
            : self::POST_TYPE_POST;
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'Chờ làm',
            self::STATUS_WRITING => 'Đang viết',
            self::STATUS_REVIEWING => 'Đang duyệt',
            self::STATUS_COMPLETED => 'Hoàn thành',
            self::STATUS_FAILED => 'Lỗi',
        ];
    }
}
