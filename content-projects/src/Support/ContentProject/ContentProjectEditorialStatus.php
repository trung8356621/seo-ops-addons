<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Single source of truth for a Content Project Item's editorial status.
 *
 * Exactly one of:
 * - NORMAL         — the project job has not generated successfully (never run,
 *                    queued, running, waiting outline review, or latest attempt failed).
 * - NEEDS_EDITING  — "Cần biên tập": the job generated successfully, no valid approval yet.
 * - EDITED         — "Đã biên tập": an approval in Article Editor was saved for THIS job.
 *
 * Generation success is job evidence, never "an Article exists": the task must be
 * completed/reviewing AND its latest real execution must not be a failure/in-flight.
 *
 * Approval is valid for the job only when the article is approved (or finalized
 * as archived after approval) AND the newest approval evidence is not older than
 * the job anchor (successful generation finish, else the time the item joined the
 * project). Old approval history of a Rewrite/Improve article therefore never counts
 * for the new job. Repeated approvals do not change the result (one item, one status).
 *
 * Workflow status (Chờ / Đang chạy / Lỗi / Scheduled / Published) is a separate layer
 * ({@see ContentProjectOpsStateClassifier}); it never decides the editorial status.
 *
 * Input row keys (all optional; missing ⇒ conservative):
 * task_status, type, article_id, execution_status, generation_completed_at,
 * task_created_at, review_status, approval_at.
 */
final class ContentProjectEditorialStatus
{
    public const NORMAL = 'normal';

    public const NEEDS_EDITING = 'needs_editing';

    public const EDITED = 'edited';

    /** Query-string / card keys accepted for each status (legacy aliases kept). */
    public const FILTER_KEYS = [
        self::NORMAL => ['normal', 'draft', 'editorial_normal'],
        self::NEEDS_EDITING => ['needs_editing', 'needs_review', 'recently_completed'],
        self::EDITED => ['edited', 'review', 'in_review', 'in_review_reporting', 'waiting_review'],
    ];

    private const FAILED_EXECUTION = ['failed', 'error', 'cancelled', 'stopped', 'timeout'];

    private const SUCCESS_EXECUTION = ['success', 'completed'];

    private const IN_FLIGHT_EXECUTION =['pending', 'processing', 'running', 'queued', 'writing'];

    private const APPROVED_REVIEW = ['approved', 'archived'];

    /**
     * @param  array<string, mixed>  $row
     */
    public static function resolve(array $row): string
    {
        $precomputed = (string) ($row['editorial_status'] ?? '');
        if (in_array($precomputed, [self::NORMAL, self::NEEDS_EDITING, self::EDITED], true)) {
            return $precomputed;
        }

        if (! self::generationSucceeded($row)) {
            return self::NORMAL;
        }

        return self::hasJobApproval($row) ? self::EDITED : self::NEEDS_EDITING;
    }

    /**
     * Maps a card / filter key to an editorial status, or null when the key is not editorial.
     */
    public static function statusForFilterKey(string $key): ?string
    {
        $key = strtolower(trim($key));
        foreach (self::FILTER_KEYS as $status => $aliases) {
            if (in_array($key, $aliases, true)) {
                return $status;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function generationSucceeded(array $row): bool
    {
        if ((int) ($row['article_id'] ?? 0) <= 0) {
            return false;
        }

        $exec = strtolower(trim((string) ($row['execution_status'] ?? '')));
        if (in_array($exec, self::FAILED_EXECUTION, true) || in_array($exec, self::IN_FLIGHT_EXECUTION, true)) {
            // Latest real attempt failed, or a newer attempt is still in flight.
            return false;
        }
        if ($exec !== '' && ! in_array($exec, self::SUCCESS_EXECUTION, true)
            && self::parse($row['generation_completed_at'] ?? null) === null
        ) {
            // skipped / manual attempt with no successful generation for this job.
            return false;
        }

        $type = SeoProjectTask::normalizeType($row['type'] ?? '');
        if ($type === SeoProjectTask::TYPE_IMPROVE && $exec === '') {
            // Improve is manual-only: the job is ready for editing once the article is attached.
            return true;
        }

        $status = strtolower(trim((string) ($row['task_status'] ?? '')));

        return in_array($status, [SeoProjectTask::STATUS_COMPLETED, SeoProjectTask::STATUS_REVIEWING], true);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function hasJobApproval(array $row): bool
    {
        $review = strtolower(trim((string) ($row['review_status'] ?? '')));
        if (! in_array($review, self::APPROVED_REVIEW, true)) {
            return false;
        }

        $approvalAt = self::parse($row['approval_at'] ?? null);
        if ($approvalAt === null) {
            return false;
        }

        $anchor = self::jobAnchor($row);

        return $anchor === null || $approvalAt->greaterThanOrEqualTo($anchor);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function jobAnchor(array $row): ?CarbonInterface
    {
        return self::parse($row['generation_completed_at'] ?? null)
            ?? self::parse($row['task_created_at'] ?? null);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{normal: int, needs_editing: int, edited: int}
     */
    public static function count(array $rows): array
    {
        $counts = [self::NORMAL => 0, self::NEEDS_EDITING => 0, self::EDITED => 0];
        foreach ($rows as $row) {
            $counts[self::resolve($row)]++;
        }

        return $counts;
    }

    public static function parse(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
