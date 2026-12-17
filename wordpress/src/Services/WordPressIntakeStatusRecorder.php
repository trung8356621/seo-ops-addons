<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services;

use App\Support\RuntimeLogger;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\WordPress\Support\ObservedWordPressPostStatus;

/**
 * Records the real WordPress status seen by a pull (full / delta / push / v3) on a mapped Article.
 * Publish → Draft/Pending/Future/Private/Unknown made outside SEO-OPS raises a `wp_status_drift`
 * issue; back to Publish clears it. Never changes article content, never changes WordPress.
 */
final class WordPressIntakeStatusRecorder
{
    public const REASON_STATUS_DRIFT = 'wp_status_drift';

    public function __construct(
        private readonly WordPressObservedStateService $observedState,
        private readonly WordPressPublishIntegrityIssueService $issues,
    ) {}

    public function record(SeoArticle $article, string $wpStatus, string $source): void
    {
        $previous = $this->previousStatus($article);

        $this->observedState->persist($article, [
            'observed_post_status' => $wpStatus,
        ]);

        if (ObservedWordPressPostStatus::isPublished($wpStatus)) {
            $issue = $this->issues->read($article);
            if (($issue['reason'] ?? null) === self::REASON_STATUS_DRIFT) {
                $this->issues->clear($article);
                $this->observedState->persist($article, [
                    'reconcile_status' => WordPressObservedStateService::RECONCILE_ALIGNED,
                ]);
                RuntimeLogger::info('wordpress.intake.status_restored', [
                    'article_id' => (int) $article->getKey(),
                    'wp_status' => $wpStatus,
                    'source' => $source,
                ]);
            }

            return;
        }

        // Drift = a managed post we last knew as published is no longer published on WP.
        if (! ObservedWordPressPostStatus::isPublished($previous)) {
            return;
        }

        $this->issues->record($article, [
            'reason' => self::REASON_STATUS_DRIFT,
            'wp_status' => $wpStatus,
            'previous_status' => $previous,
            'source' => $source,
        ]);
        RuntimeLogger::warning('wordpress.intake.status_drift', [
            'article_id' => (int) $article->getKey(),
            'site_id' => (int) ($article->site_id ?? 0),
            'previous_status' => $previous,
            'wp_status' => $wpStatus,
            'source' => $source,
        ]);
    }

    private function previousStatus(SeoArticle $article): ?string
    {
        $observed = $this->observedState->read($article)['observed_post_status'] ?? null;
        $observed = is_string($observed) ? strtolower(trim($observed)) : '';
        if ($observed !== '' && $observed !== ObservedWordPressPostStatus::UNKNOWN) {
            return $observed;
        }

        // Never observed: fall back to the last pulled WP mirror on the article (publish only).
        $mirror = strtolower(trim((string) ($article->getAttributes()['status'] ?? '')));

        return in_array($mirror, SeoArticle::PUBLISHED_STATUSES, true) ? ObservedWordPressPostStatus::PUBLISH : null;
    }
}
