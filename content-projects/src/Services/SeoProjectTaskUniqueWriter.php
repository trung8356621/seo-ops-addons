<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Omnichannel\Addons\ContentProjects\Enums\ContentProjectErrorCode;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectTaskEventType;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ProjectTaskSourceKeyGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Race-safe task create under UNIQUE(project_id, source_key) and the global UNIQUE(article_id).
 *
 * UNIQUE(article_id) also covers archived, cancelled and deleted tasks. Such a task never blocks a new assignment:
 * its article_id is released (set NULL) in the same transaction as the INSERT, and the release is
 * recorded as a task event (the TaskArchived / TaskCancelled event already keeps the original article_id).
 * An active task holding the article still blocks (ArticleAlreadyLinked).
 *
 * A new article is refused while another live task or an open plan has its keyword (ContentProjectKeywordGuard).
 */
final class SeoProjectTaskUniqueWriter
{
    public const CONSTRAINT_SOURCE_KEY = 'source_key';

    public const CONSTRAINT_ARTICLE_ID = 'article_id';

    public const RELEASE_REASON = 'article_released_for_reassignment';

    public function __construct(
        private readonly ProjectTaskSourceKeyGenerator $sourceKeys,
        private readonly ?SeoProjectTaskEventRecorder $events = null,
        private readonly ?ContentProjectKeywordGuard $keywords = null,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  int|null  $planItemId  the plan item handed over: it holds the keyword itself
     */
    public function createOrReturnExisting(array $attributes, ?int $planItemId = null): SeoProjectTask
    {
        return $this->write($attributes, onConflict: 'return', planItemId: $planItemId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createStrict(array $attributes): SeoProjectTask
    {
        return $this->write($attributes, onConflict: 'fail');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  'return'|'fail'  $onConflict
     */
    private function write(array $attributes, string $onConflict, ?int $planItemId = null): SeoProjectTask
    {
        $projectId = (int) ($attributes['project_id'] ?? 0);
        $type = (string) ($attributes['type'] ?? '');
        $sourceContent = trim((string) ($attributes['source_content'] ?? ''));
        $postType = isset($attributes['post_type']) ? (string) $attributes['post_type'] : null;

        if ($projectId <= 0 || $type === '' || $sourceContent === '') {
            throw ValidationException::withMessages([
                'source_content' => ContentProjectErrorCode::SyncDuplicateInput->value,
            ]);
        }

        if (! isset($attributes['source_key']) || trim((string) $attributes['source_key']) === '') {
            $attributes['source_key'] = $this->sourceKeys->generate(
                $projectId,
                $type,
                $postType,
                $sourceContent,
            );
        }

        $sourceKey = (string) $attributes['source_key'];

        // DB column rewrite_mode NOT NULL — never insert null (create/improve/…).
        $typeNormalized = SeoProjectTask::normalizeType($attributes['type'] ?? $type);
        if ($typeNormalized === SeoProjectTask::TYPE_REWRITE) {
            $attributes['rewrite_mode'] = SeoProjectTask::REWRITE_MODE_CONTENT;
        } else {
            $attributes['rewrite_mode'] = SeoProjectTask::REWRITE_MODE_KEYWORD;
        }
        $attributes['type'] = $typeNormalized;

        $existing = SeoProjectTask::withTrashed()
            ->where('project_id', $projectId)
            ->where('source_key', $sourceKey)
            ->first();

        // The same item was cancelled or removed in this project: it stays as history, its key goes to the new task.
        $ended = $existing instanceof SeoProjectTask && $existing->archived_at === null
            && ($existing->trashed() || (string) $existing->status === SeoProjectTask::STATUS_CANCELLED);

        if ($existing instanceof SeoProjectTask && ! $ended) {
            if ($existing->trashed() || $onConflict === 'fail') {
                throw ValidationException::withMessages([
                    'source_key' => ContentProjectErrorCode::TaskSourceKeyConflict->value,
                ]);
            }

            return $existing;
        }

        $articleId = (int) ($attributes['article_id'] ?? 0);
        $siteId = (int) ($attributes['site_id'] ?? 0);
        $keyword = $typeNormalized === SeoProjectTask::TYPE_CREATE
            ? ContentProjectKeywordGuard::keywordOf($attributes['keyword'] ?? null, $sourceContent) : '';

        try {
            // Savepoint when nested: a failed INSERT also rolls back the release of the previous holder.
            return DB::connection((new SeoProjectTask)->getConnectionName())->transaction(
                function () use ($attributes, $articleId, $siteId, $keyword, $planItemId, $ended, $existing, $projectId, $sourceKey): SeoProjectTask {
                    if ($keyword !== '' && $this->keywords()->claim($siteId, $keyword, $planItemId) !== null) {
                        throw ValidationException::withMessages([
                            'keyword' => ContentProjectErrorCode::KeywordAlreadyPlanned->value,
                        ]);
                    }
                    $released = $articleId > 0 ? $this->releaseEndedArticleHolders($articleId) : [];
                    if ($ended) {
                        // Only while it still has the key: a parallel request may have taken it already.
                        SeoProjectTask::withTrashed()->whereKey($existing->id)->where('project_id', $projectId)->where('source_key', $sourceKey)
                            ->update(['source_key' => hash('sha256', $sourceKey.'|ended|'.$existing->id)]);
                    }
                    $task = SeoProjectTask::query()->create($attributes);
                    if ($keyword !== '') {
                        $this->keywords()->bind($siteId, $keyword, (int) $task->id);
                    }
                    foreach ($released as $releasedTask) {
                        $this->events()->record(
                            $releasedTask,
                            SeoProjectTaskEventType::TaskUpdated,
                            (string) $releasedTask->status,
                            (string) $releasedTask->status,
                            [
                                'reason' => self::RELEASE_REASON,
                                'task_id' => (int) $releasedTask->id,
                                'article_id' => $articleId,
                                'archived_at' => (string) $releasedTask->archived_at,
                                'deleted_at' => (string) $releasedTask->deleted_at,
                                'replaced_by_task_id' => (int) $task->id,
                                'replaced_by_project_id' => (int) $task->project_id,
                            ],
                        );
                    }

                    return $task;
                }
            );
        } catch (QueryException $exception) {
            $constraint = self::violatedUniqueConstraint($exception);
            if ($constraint === self::CONSTRAINT_ARTICLE_ID && $articleId > 0
                && SeoProjectTask::query()->active()->where('status', '!=', SeoProjectTask::STATUS_CANCELLED)->where('article_id', $articleId)->exists()
            ) {
                // Legitimate duplicate: an active task already owns this article.
                throw ValidationException::withMessages([
                    'article_id' => ContentProjectErrorCode::ArticleAlreadyLinked->value,
                ]);
            }
            if ($constraint !== self::CONSTRAINT_SOURCE_KEY) {
                // Unexpected persistence failure: never disguise it as a duplicate.
                throw $exception;
            }

            $raced = SeoProjectTask::withTrashed()
                ->where('project_id', $projectId)
                ->where('source_key', $sourceKey)
                ->first();

            if ($onConflict === 'return' && $raced instanceof SeoProjectTask && ! $raced->trashed()) {
                return $raced;
            }

            throw ValidationException::withMessages([
                'source_key' => ContentProjectErrorCode::TaskSourceKeyConflict->value,
            ]);
        }
    }

    /**
     * Archived, cancelled or deleted tasks holding $articleId (locked). Their article_id is set NULL; history stays
     * in events.
     *
     * @return list<SeoProjectTask>
     */
    public function releaseEndedArticleHolders(int $articleId): array
    {
        $holders = SeoProjectTask::withTrashed()
            ->where('article_id', $articleId)
            ->where(static function ($q): void {
                $q->whereNotNull('archived_at')->orWhereNotNull('deleted_at')->orWhere('status', SeoProjectTask::STATUS_CANCELLED);
            })
            ->lockForUpdate()
            ->get()
            ->all();
        if ($holders === []) {
            return [];
        }
        SeoProjectTask::withTrashed()
            ->whereKey(array_map(static fn (SeoProjectTask $t): int => (int) $t->id, $holders))
            ->update(['article_id' => null]);

        return $holders;
    }

    /**
     * Which UNIQUE constraint of seo_project_tasks was violated, read from the driver error only
     * (errorInfo), never from the SQL text (an INSERT always mentions every column).
     */
    public static function violatedUniqueConstraint(QueryException $exception): ?string
    {
        $info = is_array($exception->errorInfo ?? null) ? $exception->errorInfo : [];
        $state = (string) ($info[0] ?? $exception->getCode());
        if ($state !== '23000' && $state !== '23505') {
            return null;
        }
        $driverMessage = (string) ($info[2] ?? '');

        if (preg_match('/UNIQUE constraint failed: (.+)$/', $driverMessage, $m) === 1) {
            // SQLite reports columns, not the index name.
            $columns = array_map(static fn (string $c): string => (string) preg_replace('/^.*\./', '', trim($c)), explode(',', $m[1]));
            sort($columns);

            return match ($columns) {
                ['project_id', 'source_key'] => self::CONSTRAINT_SOURCE_KEY,
                ['article_id'] => self::CONSTRAINT_ARTICLE_ID,
                default => null,
            };
        }

        $name = null;
        if (preg_match("/for key '([^']+)'/", $driverMessage, $m) === 1) {
            $name = $m[1]; // MySQL (8.x prefixes "table.")
        } elseif (preg_match('/unique constraint "([^"]+)"/i', $driverMessage, $m) === 1) {
            $name = $m[1]; // PostgreSQL
        }
        if ($name === null) {
            return null;
        }

        return match ((string) preg_replace('/^.*\./', '', $name)) {
            'seo_project_tasks_project_id_source_key_unique' => self::CONSTRAINT_SOURCE_KEY,
            'seo_project_tasks_article_id_unique' => self::CONSTRAINT_ARTICLE_ID,
            default => null,
        };
    }

    private function keywords(): ContentProjectKeywordGuard
    {
        return $this->keywords ?? app(ContentProjectKeywordGuard::class);
    }

    private function events(): SeoProjectTaskEventRecorder
    {
        return $this->events ?? app(SeoProjectTaskEventRecorder::class);
    }
}
