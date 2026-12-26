<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\Releases;

use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Enums\ArticleReviewStatus;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Models\SeoArticleReleaseEvent;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Throwable;

/**
 * Does the approval of an article still stand for what the article is now, and is there evidence of how it came to be?
 * Worked out by comparing, so a way of writing the article that nobody thought of is noticed as well.
 * It only answers: nothing is blocked here.
 */
final class ArticleReleaseState
{
    /** Not approved. */
    public const NONE = 'none';

    public const VALID = 'valid';

    /** Content or images changed after the approval. */
    public const EXPIRED = 'expired';

    /** Approved without a release: before releases existed, or because recording failed. */
    public const UNVERSIONED = 'unversioned';

    /** Reasons that mean something is in no release at all. */
    private const HOLES = ['no_release', 'content_not_recorded', 'ai_original_missing', 'capture_failed', 'state_unavailable'];

    public const LABELS = [
        self::NONE => 'Chưa duyệt',
        self::VALID => 'Đã duyệt đúng bản hiện tại',
        self::EXPIRED => 'Cần duyệt lại: nội dung hoặc ảnh đã đổi sau khi duyệt',
        self::UNVERSIONED => 'Cần duyệt lại khi sync lần tới: lần duyệt này chưa gắn với phiên bản',
    ];

    public function __construct(private readonly ArticleReleaseRecorder $recorder) {}

    /**
     * @return array{approval: string, label: string, archived: bool, evidence: array{complete: bool, reasons: list<string>}, latest_release_id: ?int, approved_release_id: ?int}|null
     *                                                                                                                                                                         null when releases are not in use here
     */
    public function of(SeoArticle $article): ?array
    {
        try {
            if (! ArticleReleaseRecorder::enabled()) {
                return null;
            }
            $article = $article->fresh() ?? $article;
            $latest = ArticleReleaseRecorder::latest((int) $article->id);
            $current = $latest !== null && $this->recorder->unchanged($article, $latest);
            $approval = $this->approval($article, $latest, $current);
            $reasons = $this->missing($article, $latest, $current);

            return [
                'approval' => $approval['state'], 'label' => self::LABELS[$approval['state']],
                'archived' => $article->review_status === ArticleReviewStatus::Archived->value,
                'evidence' => ['complete' => $reasons === [], 'reasons' => $reasons],
                'latest_release_id' => $latest?->id, 'approved_release_id' => $approval['release_id'],
            ];
        } catch (Throwable $e) {
            report($e);

            // Not knowing is not the same as valid.
            return [
                'approval' => self::UNVERSIONED, 'label' => self::LABELS[self::UNVERSIONED], 'archived' => $article->review_status === ArticleReviewStatus::Archived->value,
                'evidence' => ['complete' => false, 'reasons' => ['state_unavailable']], 'latest_release_id' => null, 'approved_release_id' => null,
            ];
        }
    }

    /**
     * May revisions and AI history of this article go? Only when its releases hold the AI original and what the article
     * is now, and no milestone was lost. Not recording, or not knowing, means no.
     */
    public function historyIsRedundant(int $articleId): bool
    {
        $article = SeoArticle::withTrashed()->find($articleId);
        $state = $article !== null ? $this->of($article) : null;

        return $state !== null && array_intersect(self::HOLES, $state['evidence']['reasons']) === [];
    }

    /** @return array{state: string, release_id: ?int} */
    private function approval(SeoArticle $article, ?SeoArticleRelease $latest, bool $current): array
    {
        $review = SeoArticleReview::withClosedCycles()->where('article_id', (int) $article->id)
            ->where('action_type', ArticleReviewActionType::Approve->value)->orderByDesc('id')->first();
        $releaseId = $review?->release_id !== null ? (int) $review->release_id : null;
        if (! in_array($article->review_status, [ArticleReviewStatus::Approved->value, ArticleReviewStatus::Archived->value], true)) {
            return ['state' => self::NONE, 'release_id' => $releaseId];
        }
        $approved = $releaseId !== null ? SeoArticleRelease::query()->find($releaseId) : null;
        if ($approved === null || $latest === null) {
            return ['state' => self::UNVERSIONED, 'release_id' => null];
        }
        // Going back to an approved text does not bring the approval back.
        $changed = SeoArticleRelease::query()->where('article_id', (int) $article->id)->where('number', '>', $approved->number)
            ->where(static fn ($q) => $q->where('body_hash', '!=', $approved->body_hash)->orWhere('rest_hash', '!=', $approved->rest_hash))
            ->orderBy('number')->lazy(20)->contains(static fn (SeoArticleRelease $r): bool => ! ArticleReleaseRecorder::sameContent($approved, $r));

        return ['state' => $current && ! $changed ? self::VALID : self::EXPIRED, 'release_id' => $releaseId];
    }

    /** @return list<string> why this article may not be approved without a person */
    private function missing(SeoArticle $article, ?SeoArticleRelease $latest, bool $current): array
    {
        if ($latest === null) {
            return ['no_release'];
        }
        $reasons = $current ? [] : ['content_not_recorded'];
        $written = SeoArticleRelease::query()->where('article_id', (int) $article->id)->where('kind', SeoArticleRelease::AI_WRITE)->orderByDesc('number')->first(['id', 'number', 'created_at']);
        if ($written === null) {
            $reasons[] = 'ai_original_missing';
        }
        $since = SeoArticleRelease::query()->where('article_id', (int) $article->id)->where('number', '>=', (int) ($written?->number ?? 0));
        if ((clone $since)->where('kind', SeoArticleRelease::UNTRACKED)->exists()) {
            $reasons[] = 'untracked_change';
        }
        if ((clone $since)->whereNotNull('gaps')->exists()) {
            $reasons[] = 'origin_incomplete';
        }
        if (SeoArticleReleaseEvent::query()->where('article_id', (int) $article->id)->where('type', SeoArticleReleaseEvent::CAPTURE_FAILED)
            ->when($written !== null, static fn ($q) => $q->where('created_at', '>=', $written->created_at))->exists()) {
            $reasons[] = 'capture_failed';
        }

        return $reasons;
    }
}
