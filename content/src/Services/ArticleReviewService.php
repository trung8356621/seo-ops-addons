<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services;


use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskLifecycleService;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Enums\ArticleReviewStatus;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\Content\Exceptions\ArticleReviewException;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Models\User;
use App\Support\RuntimeLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single source of truth cho workflow review bài viết:
 * submit_review (CM) → approve hoặc request_changes (mọi user sửa được bài) → archive/Hoàn tất duyệt (manager).
 *
 * Duyệt bài là sự kiện độc lập: được duyệt lại nhiều lần khi đã `approved` (không cần
 * Bỏ duyệt trước). Mỗi lần duyệt = 1 dòng append-only trong `seo_article_reviews`
 * (người duyệt, thời gian, hành động, góp ý) — không ghi đè góp ý cũ. Ghi dưới
 * `lockForUpdate` trên dòng article nên 2 request đồng thời được tuần tự hóa, không mất dòng.
 *
 * Archive (Hoàn tất duyệt) xóa toàn bộ lịch sử duyệt + reviewed_at trong cùng transaction
 * (chỉ giữ dòng sự kiện archive); Reopen (khôi phục từ Archive) xóa nốt và đưa bài về
 * `draft` — chu kỳ duyệt bắt đầu lại từ đầu. Không đụng revisions / nội dung bài.
 *
 * Canonical column: `articles.review_status` (+ `reviewed_at` approval timestamp).
 *
 * Action `archive` chỉ cập nhật trạng thái nghiệp vụ (review_status = archived).
 * Không detach task, không set content_archived_at, không tạo archive lẻ.
 * Đơn vị lưu trữ kho = Content Project ({@see ArchiveContentProjectService}).
 */
final class ArticleReviewService
{
    /**
     * @var array<string, array{from: list<ArticleReviewStatus>, to: ArticleReviewStatus}>
     */
    private const TRANSITIONS = [
        'submit_review' => ['from' => [ArticleReviewStatus::Draft], 'to' => ArticleReviewStatus::PendingReview],
        // Duyệt được từ draft / pending_review, và duyệt lại khi đã approved (sự kiện độc lập).
        'approve' => [
            'from' => [ArticleReviewStatus::Draft, ArticleReviewStatus::PendingReview, ArticleReviewStatus::Approved],
            'to' => ArticleReviewStatus::Approved,
        ],
        'archive' => ['from' => [ArticleReviewStatus::Approved], 'to' => ArticleReviewStatus::Archived],
        // Khôi phục từ Archive: chu kỳ duyệt bắt đầu lại từ đầu.
        'reopen' => ['from' => [ArticleReviewStatus::Archived], 'to' => ArticleReviewStatus::Draft],
        'unapprove' => ['from' => [ArticleReviewStatus::Approved], 'to' => ArticleReviewStatus::PendingReview],
        // Trả bài về sửa, luôn kèm nội dung cần sửa. Bài đã duyệt mất hiệu lực duyệt.
        'request_changes' => [
            'from' => [ArticleReviewStatus::Draft, ArticleReviewStatus::PendingReview, ArticleReviewStatus::Approved],
            'to' => ArticleReviewStatus::Draft,
        ],
    ];

    private const SYSTEM_ROLE = 'system';

    private const REWRITTEN_NOTE = 'AI đã viết lại bài, lần duyệt trước là của bản cũ. Cần duyệt bản hiện tại.';

    /**
     * Metadata phụ của lần `performAction()` gần nhất (vd. project_id liên kết).
     * Reset mỗi lần gọi `performAction()`, đọc lại qua
     * {@see self::lastSideEffectMeta()} hoặc {@see self::toApiPayload()}.
     *
     * @var array<string, mixed>
     */
    private array $lastSideEffectMeta = [];

    public function __construct(
        private readonly SeoProjectTaskLifecycleService $taskLifecycle,
    ) {}

    /**
     * Canonical "approved for lifecycle/publish" — ONLY review_status=approved.
     * Archived is NOT approved.
     */
    public function isCanonicallyApproved(SeoArticle $article): bool
    {
        return $this->resolveStatus($article) === ArticleReviewStatus::Approved;
    }

    /**
     * Content Project / bulk path: force review_status=approved from draft|pending_review.
     * Idempotent when already approved. Archived (hoàn tất duyệt) is NOT approved — conflict.
     * Does NOT emit BusinessHook / ContentProjectItemsApproved.
     *
     * @return array{
     *     already_approved: bool,
     *     review: ?SeoArticleReview,
     *     status: ArticleReviewStatus
     * }
     */
    public function ensureApproved(
        SeoArticle $article,
        User $user,
        ?string $note = null,
        string $source = 'content_project',
    ): array {
        $this->authorize(ArticleReviewActionType::Approve, $user);
        $normalizedNote = $this->normalizeNote($note);
        $this->lastSideEffectMeta = [];

        return DB::connection($article->getConnectionName())->transaction(
            function () use ($article, $user, $normalizedNote, $source): array {
                /** @var SeoArticle|null $locked */
                $locked = SeoArticle::query()
                    ->whereKey($article->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof SeoArticle) {
                    throw ArticleReviewException::invalidTransition(
                        __('seo-content-ai::filament.article_review.errors.invalid_transition'),
                    );
                }

                $current = $this->resolveStatus($locked);
                if ($current === ArticleReviewStatus::Archived) {
                    throw ArticleReviewException::conflict(
                        'Article is archived (hoàn tất duyệt); reopen before approve.',
                    );
                }

                if ($current === ArticleReviewStatus::Approved) {
                    $this->applyApprovalSideEffects($locked, true);

                    // Re-approval is an independent, append-only event (same as Article Editor
                    // "Duyệt lại"). It is the approval evidence Content Project uses to mark the
                    // current job "Đã biên tập" (e.g. a Rewrite of an already-approved article).
                    $review = SeoArticleReview::query()->create([
                        'article_id' => (int) $locked->getKey(),
                        'action_type' => ArticleReviewActionType::Approve->value,
                        'from_status' => $current->value,
                        'to_status' => $current->value,
                        'reviewer_id' => (int) $user->id,
                        'reviewer_role' => SeoAccessControl::effectiveRole(),
                        'note' => $normalizedNote !== null
                            ? $normalizedNote
                            : 'ensureApproved:'.$source,
                    ] + $this->decidedRelease($locked, 'approve'));

                    $article->setRawAttributes($locked->getAttributes());
                    $article->syncOriginal();

                    return [
                        'already_approved' => true,
                        'review' => $review,
                        'status' => $current,
                    ];
                }

                $from = $current;
                $to = ArticleReviewStatus::Approved;

                $this->applyApprovalSideEffects($locked, true);
                $locked->forceFill([
                    'review_status' => $to->value,
                    'reviewed_at' => $locked->reviewed_at ?? now(),
                ])->save();

                $review = SeoArticleReview::query()->create([
                    'article_id' => (int) $locked->getKey(),
                    'action_type' => ArticleReviewActionType::Approve->value,
                    'from_status' => $from->value,
                    'to_status' => $to->value,
                    'reviewer_id' => (int) $user->id,
                    'reviewer_role' => SeoAccessControl::effectiveRole(),
                    'note' => $normalizedNote !== null
                        ? $normalizedNote
                        : 'ensureApproved:'.$source,
                ] + $this->decidedRelease($locked, 'approve'));

                $article->setRawAttributes($locked->getAttributes());
                $article->syncOriginal();

                RuntimeLogger::info('seo.article_review.ensure_approved', [
                    'article_id' => (int) $locked->getKey(),
                    'from' => $from->value,
                    'to' => $to->value,
                    'source' => $source,
                    'already_approved' => false,
                ]);

                return [
                    'already_approved' => false,
                    'review' => $review,
                    'status' => $to,
                ];
            },
        );
    }

    public function performAction(
        SeoArticle $article,
        User $user,
        ArticleReviewActionType $action,
        ?string $note = null,
    ): SeoArticleReview {
        $this->authorize($action, $user, $article);

        $normalizedNote = $this->normalizeNote($note);
        if ($action === ArticleReviewActionType::RequestChanges && $normalizedNote === null) {
            throw ArticleReviewException::invalidTransition(__('seo-content-ai::filament.article_review.errors.note_required'));
        }
        $this->lastSideEffectMeta = [];

        try {
            return DB::connection($article->getConnectionName())->transaction(
                function () use ($article, $user, $action, $normalizedNote): SeoArticleReview {
                    /** @var SeoArticle|null $locked */
                    $locked = SeoArticle::query()
                        ->whereKey($article->getKey())
                        ->lockForUpdate()
                        ->first();

                    if (! $locked instanceof SeoArticle) {
                        throw ArticleReviewException::invalidTransition(
                            __('seo-content-ai::filament.article_review.errors.invalid_transition'),
                        );
                    }

                    $currentStatus = $this->resolveStatus($locked);
                    $transition = $this->validateTransition($action, $currentStatus);

                    if (
                        $action === ArticleReviewActionType::SubmitReview
                        && ! ArticleResource::articleIsInContentProject($locked)
                    ) {
                        throw ArticleReviewException::invalidTransition(
                            __('seo-content-ai::filament.article_review.errors.invalid_transition'),
                        );
                    }

                    $isReapproval = $action === ArticleReviewActionType::Approve
                        && $currentStatus === ArticleReviewStatus::Approved;

                    // Duyệt lại: chỉ ghi thêm sự kiện — không chạy lại side effect approve.
                    // (Approve không còn xóa media / WP queue ở bất kỳ nhánh nào.)
                    if (! $isReapproval) {
                        $this->applySideEffects($locked, $user, $action);
                    }

                    $locked->forceFill(['review_status' => $transition['to']->value])->save();

                    if ($action === ArticleReviewActionType::Archive || $action === ArticleReviewActionType::Reopen) {
                        $this->resetReviewCycle($locked);
                    }

                    if ($action === ArticleReviewActionType::Reopen) {
                        app(Releases\ArticleReleaseRecorder::class)->reopened($locked, (int) $user->id, $currentStatus->value, $normalizedNote);
                        RuntimeLogger::info('seo.article_review.reopened_cycle_reset', [
                            'article_id' => (int) $locked->getKey(),
                            'user_id' => (int) $user->id,
                        ]);

                        $article->setRawAttributes($locked->getAttributes());
                        $article->syncOriginal();

                        // Không lưu dòng lịch sử: chu kỳ duyệt mới bắt đầu trống.
                        return new SeoArticleReview([
                            'article_id' => (int) $locked->getKey(),
                            'action_type' => $action->value,
                            'from_status' => $currentStatus->value,
                            'to_status' => $transition['to']->value,
                            'reviewer_id' => (int) $user->id,
                            'reviewer_role' => SeoAccessControl::effectiveRole(),
                            'note' => null,
                        ]);
                    }

                    $review = SeoArticleReview::query()->create([
                        'article_id' => (int) $locked->getKey(),
                        'action_type' => $action->value,
                        'from_status' => $currentStatus->value,
                        'to_status' => $transition['to']->value,
                        'reviewer_id' => (int) $user->id,
                        'reviewer_role' => SeoAccessControl::effectiveRole(),
                        'note' => $normalizedNote,
                    ] + $this->decidedRelease($locked, $action->value));

                    $article->setRawAttributes($locked->getAttributes());
                    $article->syncOriginal();
                    if ($transition['to'] !== ArticleReviewStatus::Approved) {
                        app(\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate::class)->cancelConfirmations([(int) $locked->getKey()], $action->value);
                    }

                    return $review;
                },
            );
        } catch (ArticleReviewException $exception) {
            RuntimeLogger::warning('seo.article_review.action_rejected', [
                'article_id' => (int) $article->getKey(),
                'action' => $action->value,
                'code' => $exception->errorCode(),
            ]);

            throw $exception;
        } catch (Throwable $exception) {
            RuntimeLogger::report($exception, [
                'article_id' => (int) $article->getKey(),
                'action' => $action->value,
            ]);

            throw $exception;
        }
    }

    /**
     * An AI wrote a new text over this article: a decision about the old text does not hold for the new one. An approved
     * (or completed) article waits for review again; a draft or a waiting article stays as it is. Call it in the
     * transaction that writes the text, and only when the text really changed. Nobody took the approval back, so the
     * history names no person (reviewer 0, role system).
     */
    public function endApprovalAfterRewrite(SeoArticle $article): bool
    {
        $from = $this->resolveStatus(SeoArticle::query()->whereKey($article->getKey())->lockForUpdate()->firstOrFail(['id', 'review_status']));
        if (! in_array($from, [ArticleReviewStatus::Approved, ArticleReviewStatus::Archived], true)) {
            return false;
        }
        $id = (int) $article->getKey();
        $article->forceFill(['review_status' => ArticleReviewStatus::PendingReview->value, 'reviewed_at' => null])->save();
        SeoArticleReview::query()->create([
            'article_id' => $id, 'action_type' => ArticleReviewActionType::Unapprove->value,
            'from_status' => $from->value, 'to_status' => ArticleReviewStatus::PendingReview->value,
            'reviewer_id' => 0, 'reviewer_role' => self::SYSTEM_ROLE, 'note' => self::REWRITTEN_NOTE,
        ] + (SeoArticleReview::hasCycles() ? ['release_id' => Releases\ArticleReleaseRecorder::latest($id)?->id] : []));
        app(\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate::class)->cancelConfirmations([$id], 'rewritten');
        RuntimeLogger::info('seo.article_review.ended_by_rewrite', ['article_id' => $id, 'from' => $from->value]);

        return true;
    }

    /**
     * @return list<array{type: string, label: string, quick_label: string, note_label: string, note_modal_title: string}>
     */
    public function availableActions(SeoArticle $article, User $user): array
    {
        $status = $this->resolveStatus($article);
        $actions = [];

        if (
            $status === ArticleReviewStatus::Draft
            && $this->actorMay($user, ArticleReviewActionType::SubmitReview)
            && ArticleResource::articleIsInContentProject($article)
        ) {
            $actions[] = $this->describeAction(ArticleReviewActionType::SubmitReview);
        }

        if ($status === ArticleReviewStatus::PendingReview && $this->actorMay($user, ArticleReviewActionType::Approve)) {
            $actions[] = $this->describeAction(ArticleReviewActionType::Approve);
        }

        if ($status === ArticleReviewStatus::Approved) {
            if ($this->actorMay($user, ArticleReviewActionType::Archive)) {
                $actions[] = $this->describeAction(ArticleReviewActionType::Archive);
            } elseif ($this->actorMay($user, ArticleReviewActionType::Unapprove)) {
                $actions[] = $this->describeAction(ArticleReviewActionType::Unapprove);
            }
        }

        // Duyệt (draft) / duyệt lại (approved) — đứng sau action chính để quick toggle
        // (list table, automation `article.approve`) giữ nguyên hành vi cũ.
        if (
            in_array($status, [ArticleReviewStatus::Draft, ArticleReviewStatus::Approved], true)
            && $this->actorMay($user, ArticleReviewActionType::Approve)
        ) {
            $actions[] = $this->describeAction(ArticleReviewActionType::Approve);
        }

        // Luôn đứng cuối: nút duyệt nhanh và automation `article.approve` lấy hành động đầu tiên.
        if ($status !== ArticleReviewStatus::Archived && $actions !== [] && $this->actorMay($user, ArticleReviewActionType::RequestChanges)) {
            $actions[] = $this->describeAction(ArticleReviewActionType::RequestChanges);
        }

        if ($status === ArticleReviewStatus::Archived && $this->actorMay($user, ArticleReviewActionType::Reopen)) {
            $actions[] = $this->describeAction(ArticleReviewActionType::Reopen);
        }

        return $actions;
    }

    public function resolveStatus(SeoArticle $article): ArticleReviewStatus
    {
        $stored = ArticleReviewStatus::tryFromString($article->review_status ?? null);
        if ($stored instanceof ArticleReviewStatus) {
            return $stored;
        }

        // content_archived_at = Content Project archive flag — NOT review_status archived.
        return ArticleReviewStatus::Draft;
    }

    /**
     * @return Collection<int, SeoArticleReview>
     */
    public function history(SeoArticle $article): Collection
    {
        return SeoArticleReview::query()
            ->where('article_id', (int) $article->getKey())
            ->with('reviewer:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array{success: bool, message: string, data: array{article_id: int, review_status: string, available_actions: array<int, array<string, string>>, latest_review: array<string, mixed>|null, content_project?: array<string, mixed>}}
     */
    public function toApiPayload(SeoArticle $article, User $user, ?SeoArticleReview $latest = null): array
    {
        $status = $this->resolveStatus($article);
        $history = $this->history($article);
        $latestStored = $history->first();
        $latest ??= $latestStored;

        $message = $latest instanceof SeoArticleReview
            ? (string) __('seo-content-ai::filament.article_review.success.'.$latest->action_type)
            : '';

        $data = [
            'article_id' => (int) $article->getKey(),
            'review_status' => $status->value,
            'available_actions' => $this->availableActions($article, $user),
            'latest_review' => $latestStored instanceof SeoArticleReview ? $this->reviewToArray($latestStored) : null,
            // Lịch sử chu kỳ duyệt hiện tại (mới nhất trước) — modal "Duyệt bài có góp ý".
            'reviews' => $history
                ->map(fn (SeoArticleReview $review): array => $this->reviewToArray($review))
                ->values()
                ->all(),
        ];

        $release = app(Releases\ArticleReleaseState::class)->of($article);
        if ($release !== null) {
            $data['release'] = $release;
        }

        if (isset($this->lastSideEffectMeta['content_project'])) {
            $data['content_project'] = $this->lastSideEffectMeta['content_project'];
        }

        return [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];
    }

    private function authorize(ArticleReviewActionType $action, User $user, ?SeoArticle $article = null): void
    {
        if (! $this->actorMay($user, $action, $article)) {
            throw ArticleReviewException::forbidden(
                __('seo-content-ai::filament.article_review.errors.forbidden'),
            );
        }
    }

    /**
     * Session auth + role simulation khi actor = user hiện tại; automation dùng Spatie SEO rank của actor.
     */
    private function actorMay(User $user, ArticleReviewActionType $action, ?SeoArticle $article = null): bool
    {
        if ((int) auth()->id() === (int) $user->id) {
            return match ($action) {
                ArticleReviewActionType::SubmitReview => SeoAccessControl::canSubmitArticleReview(),
                // Duyệt / bỏ duyệt: mọi user sửa được bài (scope bài/site khi có $article).
                ArticleReviewActionType::Approve,
                ArticleReviewActionType::RequestChanges,
                ArticleReviewActionType::Unapprove => SeoAccessControl::canApproveEditableArticle($article),
                ArticleReviewActionType::Archive => SeoAccessControl::canFinalizeArticleReview(),
                ArticleReviewActionType::Reopen => SeoAccessControl::canFinalizeArticleReview()
                    || SeoAccessControl::canApproveArticleReview(),
                default => false,
            };
        }

        $role = SeoAccessControl::roleForUser($user);

        return match ($action) {
            ArticleReviewActionType::SubmitReview => $role === SeoAccessControl::ROLE_CONTENT_MANAGER,
            ArticleReviewActionType::Approve,
            ArticleReviewActionType::RequestChanges,
            ArticleReviewActionType::Unapprove => in_array($role, [
                SeoAccessControl::ROLE_CONTENT_MANAGER,
                SeoAccessControl::ROLE_PLANNER,
                SeoAccessControl::ROLE_MANAGER,
            ], true),
            ArticleReviewActionType::Reopen => in_array($role, [
                SeoAccessControl::ROLE_PLANNER,
                SeoAccessControl::ROLE_MANAGER,
            ], true),
            ArticleReviewActionType::Archive => $role === SeoAccessControl::ROLE_MANAGER,
            default => false,
        };
    }

    /**
     * @return array{from: ArticleReviewStatus, to: ArticleReviewStatus}
     */
    private function validateTransition(ArticleReviewActionType $action, ArticleReviewStatus $currentStatus): array
    {
        $transition = self::TRANSITIONS[$action->value] ?? null;
        if ($transition === null) {
            throw ArticleReviewException::invalidTransition(
                __('seo-content-ai::filament.article_review.errors.invalid_transition'),
            );
        }

        if (! in_array($currentStatus, $transition['from'], true)) {
            throw ArticleReviewException::conflict(
                __('seo-content-ai::filament.article_review.errors.stale_status'),
            );
        }

        return $transition;
    }

    private function applySideEffects(SeoArticle $article, User $user, ArticleReviewActionType $action): void
    {
        match ($action) {
            ArticleReviewActionType::Approve => $this->applyApprovalSideEffects($article, true),
            ArticleReviewActionType::Archive => $this->completeReviewWithoutDetaching($article),
            ArticleReviewActionType::Reopen => $this->reopenReviewKeepingProjectLinks($article, $user),
            ArticleReviewActionType::Unapprove,
            ArticleReviewActionType::RequestChanges => $this->applyApprovalSideEffects($article, false),
            default => null,
        };
    }

    /**
     * Approve-side effects: reviewed_at + dọn product review đã có xác nhận WP.
     * Unapprove chỉ xóa reviewed_at.
     *
     * Approve KHÔNG sở hữu media cleanup và KHÔNG sở hữu WordPress sync queue:
     * - Không xóa file / seo_media / processing history (incident 2026-12-02: approve lần đầu
     *   xóa ảnh local mà body/editor document vẫn tham chiếu → 404). Media cleanup thuộc
     *   Archive Content Project ({@see \Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\LocalMediaWorkspaceCleaner}).
     * - Không cancel/purge WP sync job: approve ≠ hoàn tất sync; queue thuộc WordPress
     *   sync lifecycle ({@see \Omnichannel\Addons\WordPress\Services\ArticleWpSyncLeaseService}).
     */
    private function applyApprovalSideEffects(SeoArticle $article, bool $approved): void
    {
        if (! $approved) {
            $article->forceFill(['reviewed_at' => null])->save();

            return;
        }

        // Nghiệp vụ độc lập giữ nguyên: chỉ xóa product review đã có wp_comment_id
        // (WP là source of truth), không bao giờ đụng pending/failed.
        app(\Omnichannel\Addons\Commerce\Services\ProductReview\ProductReviewPendingRepository::class)
            ->deleteReviewedForArticle($article);

        if ($article->reviewed_at === null) {
            $article->forceFill(['reviewed_at' => now()])->save();
        }
    }

    /** The exact release this decision is about. @return array{release_id?: ?int} */
    private function decidedRelease(SeoArticle $article, string $action): array
    {
        return SeoArticleReview::hasCycles()
            ? ['release_id' => app(Releases\ArticleReleaseRecorder::class)->ensureCurrent($article, $action)?->id]
            : [];
    }

    /**
     * Archive / Restore: đóng chu kỳ duyệt (lịch sử, góp ý, người duyệt vẫn giữ làm bằng chứng nhưng
     * không còn hiện trong chu kỳ mới) và xóa reviewed_at. Chạy trong transaction + lock của performAction. Không đụng
     * seo_article_revisions hay nội dung bài.
     */
    private function resetReviewCycle(SeoArticle $article): void
    {
        $cycle = SeoArticleReview::query()->where('article_id', (int) $article->getKey());
        $closed = SeoArticleReview::hasCycles() ? $cycle->update(['cycle_closed_at' => now()]) : $cycle->delete();

        $article->forceFill(['reviewed_at' => null])->save();

        RuntimeLogger::info('seo.article_review.cycle_reset', [
            'article_id' => (int) $article->getKey(),
            'closed_reviews' => (int) $closed,
        ]);
    }

    /**
     * Hoàn tất duyệt — không tạo archive lẻ, không set content_archived_at, không detach task.
     * Bài vẫn thuộc Content Project; kho lưu trữ chỉ qua ArchiveContentProjectService.
     */
    private function completeReviewWithoutDetaching(SeoArticle $article): void
    {
        $projectId = $this->resolveLinkedProjectId((int) $article->getKey());

        $this->lastSideEffectMeta['content_project'] = [
            'assignment' => $projectId !== null ? 'active' : 'unassigned',
            'project_id' => $projectId,
            'detached_task_ids' => [],
        ];
    }

    /**
     * Reopen: clear legacy content_archived_* nếu còn; restore task đã detach bởi flow archive lẻ cũ.
     * Flow mới (sau khi bỏ detach) không có task archived → restore no-op.
     */
    private function reopenReviewKeepingProjectLinks(SeoArticle $article, User $user): void
    {
        // Legacy content_archived_* columns dropped from articles; seo_content_archive_items
        // is sole owner now. Nothing to clear here — archive item lifecycle is managed by
        // SeoProjectArchiveService, not the review flow.

        $tasks = SeoProjectTask::query()
            ->where('article_id', (int) $article->getKey())
            ->archived()
            ->whereHas('project')
            ->lockForUpdate()
            ->orderBy('id')
            ->get();

        $restoredTaskIds = [];
        $projectId = null;

        foreach ($tasks as $task) {
            $this->taskLifecycle->restore($task, (int) $user->id, ['from_article_review' => true]);
            $restoredTaskIds[] = (int) $task->id;
            $projectId ??= $task->project_id !== null ? (int) $task->project_id : null;
        }

        $projectId ??= $this->resolveLinkedProjectId((int) $article->getKey());

        $this->lastSideEffectMeta['content_project'] = [
            'assignment' => ($restoredTaskIds !== [] || $projectId !== null) ? 'active' : 'unassigned',
            'project_id' => $projectId,
            'restored_task_ids' => $restoredTaskIds,
        ];
    }

    private function resolveLinkedProjectId(int $articleId): ?int
    {
        if ($articleId <= 0) {
            return null;
        }

        $projectId = SeoProjectTask::query()
            ->where('article_id', $articleId)
            ->whereNull('archived_at')
            ->orderByDesc('id')
            ->value('project_id');

        return $projectId !== null ? (int) $projectId : null;
    }

    /**
     * Metadata phụ (Content Project detach/restore) của lần `performAction()` gần nhất trên
     * cùng instance service. Rỗng nếu action không phải archive/reopen hoặc chưa gọi.
     *
     * @return array<string, mixed>
     */
    public function lastSideEffectMeta(): array
    {
        return $this->lastSideEffectMeta;
    }

    private function normalizeNote(?string $note): ?string
    {
        $trimmed = trim((string) $note);
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) < 3) {
            throw ArticleReviewException::invalidTransition(
                __('seo-content-ai::filament.article_review.errors.note_too_short'),
            );
        }

        return mb_substr($trimmed, 0, 5000);
    }

    /**
     * @return array<string, string>
     */
    private function describeAction(ArticleReviewActionType $action): array
    {
        $key = $action->value;

        return [
            'type' => $key,
            'label' => (string) __('seo-content-ai::filament.article_review.actions.'.$key.'.label'),
            'quick_label' => (string) __('seo-content-ai::filament.article_review.actions.'.$key.'.quick_label'),
            'note_label' => (string) __('seo-content-ai::filament.article_review.actions.'.$key.'.note_label'),
            'note_modal_title' => (string) __('seo-content-ai::filament.article_review.actions.'.$key.'.note_modal_title'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewToArray(SeoArticleReview $review): array
    {
        /** @var User|null $reviewer */
        $reviewer = $review->relationLoaded('reviewer') ? $review->reviewer : null;

        $actionType = (string) $review->action_type;
        $labelKey = 'seo-content-ai::filament.article_review.actions.'.$actionType.'.label';
        $label = (string) __($labelKey);

        return [
            'id' => (int) $review->id,
            'action_type' => $actionType,
            'action_label' => $label !== $labelKey ? $label : $actionType,
            'from_status' => $review->from_status,
            'to_status' => (string) $review->to_status,
            'reviewer_id' => (int) $review->reviewer_id,
            'reviewer_role' => $review->reviewer_role,
            'reviewer_name' => $reviewer?->name ?? ($review->reviewer_role === self::SYSTEM_ROLE ? 'Hệ thống' : null),
            'note' => $review->note,
            'created_at' => $review->created_at?->toIso8601String(),
        ];
    }
}
