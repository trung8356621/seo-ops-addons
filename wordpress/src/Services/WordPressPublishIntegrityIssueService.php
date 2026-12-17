<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services;

use Omnichannel\Addons\Content\Models\SeoArticle;

/**
 * Publish Integrity / Status Drift issue on an article: what WordPress really shows and why
 * SEO-OPS needs attention. Stored as article meta (JSON) + link reconcile_status=needs_attention.
 * Never changes WordPress and never deletes local content.
 */
final class WordPressPublishIntegrityIssueService
{
    public const META_KEY = 'wp_publish_integrity_issue';

    public function __construct(
        private readonly WordPressObservedStateService $observedState,
    ) {}

    /**
     * @param  array{reason: string, wp_status?: string|null, source?: string|null, skip_reason?: string|null, task_ids?: list<int>, previous_status?: string|null}  $issue
     */
    public function record(SeoArticle $article, array $issue): void
    {
        $payload = [
            'reason' => (string) $issue['reason'],
            'wp_status' => $issue['wp_status'] ?? null,
            'previous_status' => $issue['previous_status'] ?? null,
            'source' => $issue['source'] ?? null,
            'skip_reason' => $issue['skip_reason'] ?? null,
            'task_ids' => array_values(array_map('intval', $issue['task_ids'] ?? [])),
            'detected_at' => now()->toIso8601String(),
        ];

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => self::META_KEY],
            ['meta_value' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
        );

        $this->observedState->persist($article, [
            'reconcile_status' => WordPressObservedStateService::RECONCILE_NEEDS_ATTENTION,
        ]);
    }

    public function clear(SeoArticle $article): void
    {
        $article->articleMetas()->where('meta_key', self::META_KEY)->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(SeoArticle $article): ?array
    {
        $raw = $article->articleMetas()->where('meta_key', self::META_KEY)->value('meta_value');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
