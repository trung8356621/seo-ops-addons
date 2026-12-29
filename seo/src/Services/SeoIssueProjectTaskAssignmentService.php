<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemAllocator;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectTaskPostTypeRecheckService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectArticleOwnerSyncService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskUniqueWriter;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Domain assignment: SEO audit / article → Content Project task.
 * Không Filament notification; không WordPress outbound.
 */
final class SeoIssueProjectTaskAssignmentService
{
    public function __construct(
        private readonly SeoAnalyzerService $analyzer,
        private readonly SeoProjectArticleOwnerSyncService $articleOwnerSync,
        private readonly SeoProjectTaskUniqueWriter $uniqueWriter,
        private readonly ContentProjectItemAllocator $allocator,
        private readonly WriterMonthlyCapacityGate $capacityGate,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  Collection<int, mixed>  $records
     * @return array{added:int, duplicate:int, overflow:int, domain_mismatch:int, already_in_project:int, allocations: list<array{project_id:int, month:string, added:int}>}
     */
    public function assignFromFormData(Collection $records, int $projectId, array $data, bool $dryRun = false): array
    {
        return $this->assignArticles(
            $records,
            $projectId,
            $this->normalizeAssignTaskType($data['type'] ?? null),
            is_string($data['rewrite_mode'] ?? null) ? $data['rewrite_mode'] : null,
            is_string($data['rewrite_notes'] ?? null) ? $data['rewrite_notes'] : null,
            is_string($data['focus_keyword'] ?? null)
                ? $data['focus_keyword']
                : (is_string($data['keyword'] ?? null) ? $data['keyword'] : null),
            is_string($data['title'] ?? null) ? $data['title'] : null,
            $dryRun,
            (bool) ($data['ignore_monthly_capacity'] ?? false),
        );
    }

    /**
     * @param  Collection<int, mixed>  $records
     * @return array{added:int, duplicate:int, overflow:int, domain_mismatch:int, already_in_project:int, allocations: list<array{project_id:int, month:string, added:int}>}
     */
    public function assignArticles(
        Collection $records,
        int $projectId,
        string $taskType = SeoProjectTask::TYPE_REWRITE,
        ?string $rewriteMode = null,
        ?string $rewriteNotes = null,
        ?string $keywordOverride = null,
        ?string $titleOverride = null,
        bool $dryRun = false,
        bool $ignoreMonthlyCapacity = false,
    ): array {
        unset($ignoreMonthlyCapacity);

        $empty = static fn (int $overflow): array => [
            'added' => 0,
            'duplicate' => 0,
            'overflow' => $overflow,
            'domain_mismatch' => 0,
            'already_in_project' => 0,
            'allocations' => [],
        ];

        $project = SeoProject::query()->find($projectId);
        if (! $project instanceof SeoProject) {
            return $empty($records->count());
        }

        $records = $records
            ->filter(static fn (mixed $record): bool => $record instanceof SeoArticle)
            ->values();

        $added = 0;
        $duplicate = 0;
        $overflow = 0;
        $domainMismatch = 0;
        $alreadyInProject = 0;
        $allocations = [];
        $capacityCode = null;
        $projectSiteId = (int) ($project->site_id ?? 0);
        $targetProjectId = (int) $project->id;
        $normalizedTaskType = $this->normalizeAssignTaskType($taskType);
        $normalizedRewriteMode = SeoProjectTask::normalizeRewriteMode($rewriteMode);
        $normalizedRewriteNotes = $normalizedRewriteMode === SeoProjectTask::REWRITE_MODE_CONTENT
            ? (trim((string) ($rewriteNotes ?? '')) !== '' ? trim((string) $rewriteNotes) : null)
            : null;
        $normalizedKeywordOverride = trim((string) ($keywordOverride ?? ''));
        $normalizedTitleOverride = trim((string) ($titleOverride ?? ''));

        DB::connection($project->getConnectionName())->transaction(function () use (
            $project,
            $records,
            $projectSiteId,
            $targetProjectId,
            $normalizedTaskType,
            $normalizedRewriteNotes,
            $normalizedKeywordOverride,
            $normalizedTitleOverride,
            $dryRun,
            &$added,
            &$duplicate,
            &$overflow,
            &$domainMismatch,
            &$alreadyInProject,
            &$allocations,
            &$capacityCode,
        ): void {
            // Monthly capacity SSOT before packing; bulk reject (no partial) when over budget.
            $capacity = $this->capacityGate->assertProjectCanAccept($project, $records->count());
            if (($capacity['ok'] ?? false) !== true) {
                $overflow = $records->count();
                $capacityCode = (string) ($capacity['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED);

                return;
            }

            $session = $this->allocator->begin($project, $dryRun);

            $existingKeys = SeoProjectTask::query()
                ->where('project_id', (int) $project->id)
                ->where('status', '!=', SeoProjectTask::STATUS_CANCELLED)
                ->get(['site_id', 'type', 'source_content'])
                ->map(static fn (SeoProjectTask $task): string => (int) $task->site_id.'|'.(string) $task->type.'|'.mb_strtolower(trim((string) $task->source_content)))
                ->all();
            $existingMap = array_fill_keys($existingKeys, true);

            foreach ($records as $record) {
                if ($this->articleIsContentArchived($record)) {
                    $alreadyInProject++;

                    continue;
                }

                $assignedProjectId = $this->articleAssignedContentProjectId($record);
                if ($assignedProjectId !== null) {
                    if ($assignedProjectId === $targetProjectId) {
                        $duplicate++;
                    } else {
                        $alreadyInProject++;
                    }

                    continue;
                }

                $articleSiteId = (int) ($record->site_id ?? 0);
                // Shared Draft (isDraftPlanning): never reject by project.site_id —
                // items own site_id from the article, including cross-site cards.
                if (
                    ! $project->isDraftPlanning()
                    && $projectSiteId > 0
                    && $articleSiteId > 0
                    && $articleSiteId !== $projectSiteId
                ) {
                    $domainMismatch++;

                    continue;
                }

                if ($project->isDraftPlanning() && $articleSiteId <= 0) {
                    // Caller (Draft intake) must resolve site first — skip silently here.
                    continue;
                }

                $sourceContent = $this->resolveAssignSourceContent($record, $normalizedTaskType);
                $siteId = $articleSiteId > 0
                    ? $articleSiteId
                    : ($project->isDraftPlanning() ? 0 : $projectSiteId);
                $key = $siteId.'|'.$normalizedTaskType.'|'.mb_strtolower($sourceContent);
                if (isset($existingMap[$key])) {
                    $duplicate++;

                    continue;
                }

                $target = $session->projectWithRemainingCapacity();
                if (! $target instanceof SeoProject) {
                    $overflow++;

                    continue;
                }

                if (! $dryRun) {
                    $occupied = $session->occupiedCount($target);
                    $planningDescription = trim((string) ($rewriteNotes ?? ''));
                    $payload = [
                        'project_id' => (int) $target->getKey(),
                        'site_id' => $siteId > 0 ? $siteId : null,
                        'type' => $normalizedTaskType,
                        'source_content' => $sourceContent,
                        // Canonical planning brief (Draft UI + generation context).
                        'description' => $planningDescription !== '' ? $planningDescription : null,
                        'target_date' => $target->monthCarbon()->copy()->addDays($occupied)->format('Y-m-d'),
                        'status' => SeoProjectTask::STATUS_PENDING,
                    ];

                    if (SeoProjectTask::isNewArticleType($normalizedTaskType)) {
                        $payload['post_type'] = SeoProjectTask::POST_TYPE_ARTICLE;
                        $payload['article_id'] = null;
                        $payload['keyword'] = $sourceContent;
                        $payload['title'] = null;
                    } else {
                        $payload['article_id'] = (int) $record->id;
                        $payload['post_type'] = app(ContentProjectTaskPostTypeRecheckService::class)->resolveCanonicalForArticle($record);
                        $focusKeyword = trim((string) ($this->analyzer->resolveFocusKeywordForArticle($record) ?? ''));
                        $articleTitle = $this->resolveArticleProjectSourceContent($record);
                        $payload['keyword'] = $normalizedKeywordOverride !== ''
                            ? $normalizedKeywordOverride
                            : ($focusKeyword !== '' ? $focusKeyword : $articleTitle);
                        $payload['title'] = $normalizedTitleOverride !== ''
                            ? $normalizedTitleOverride
                            : ($articleTitle !== '' ? $articleTitle : null);
                        $payload['source_content'] = $articleTitle;
                    }

                    if ($normalizedTaskType === SeoProjectTask::TYPE_REWRITE) {
                        $payload['rewrite_mode'] = SeoProjectTask::REWRITE_MODE_CONTENT;
                        $payload['rewrite_notes'] = $normalizedRewriteNotes;
                    }

                    if ($normalizedTaskType === SeoProjectTask::TYPE_IMPROVE) {
                        $payload['rewrite_notes'] = $normalizedRewriteNotes;
                    }

                    try {
                        $task = $this->uniqueWriter->createOrReturnExisting($payload);
                    } catch (ValidationException) {
                        $duplicate++;
                        $existingMap[$key] = true;

                        continue;
                    }

                    if (! $task->wasRecentlyCreated) {
                        $duplicate++;
                        $existingMap[$key] = true;

                        continue;
                    }
                }

                $existingMap[$key] = true;
                $session->recordAdded($target);
                $added++;
            }

            $allocations = $session->allocations();
            $session->syncTouchedCounters();
        });

        if (! $dryRun && $added > 0) {
            foreach ($allocations as $row) {
                $allocatedId = (int) ($row['project_id'] ?? 0);
                if ($allocatedId <= 0) {
                    continue;
                }
                $allocated = SeoProject::query()->find($allocatedId);
                if ($allocated instanceof SeoProject) {
                    $this->articleOwnerSync->syncProjectArticles($allocated);
                }
            }
        }

        return [
            'added' => $added,
            'duplicate' => $duplicate,
            'overflow' => $overflow,
            'domain_mismatch' => $domainMismatch,
            'already_in_project' => $alreadyInProject,
            'allocations' => $allocations,
            ...($capacityCode !== null ? ['code' => $capacityCode, 'reason' => $capacityCode] : []),
        ];
    }

    /**
     * @param  array{added?:int, duplicate?:int, overflow?:int, domain_mismatch?:int, already_in_project?:int, allocations?: list<array{project_id?:int, month?:string, added?:int}>}  $summary
     */
    public function buildSummaryMessage(array $summary): string
    {
        $allocation = $this->formatAllocations(is_array($summary['allocations'] ?? null) ? $summary['allocations'] : []);
        if ($allocation !== '' && (int) ($summary['added'] ?? 0) > 0) {
            return __('seo-content-ai::filament.article_list.assign_completed_body_allocated', [
                'added' => (int) ($summary['added'] ?? 0),
                'allocation' => $allocation,
                'duplicate' => (int) ($summary['duplicate'] ?? 0),
                'domain_mismatch' => (int) ($summary['domain_mismatch'] ?? 0),
                'already_in_project' => (int) ($summary['already_in_project'] ?? 0),
            ]);
        }

        return __('seo-content-ai::filament.article_list.assign_completed_body', [
            'added' => (int) ($summary['added'] ?? 0),
            'duplicate' => (int) ($summary['duplicate'] ?? 0),
            'overflow' => (int) ($summary['overflow'] ?? 0),
            'domain_mismatch' => (int) ($summary['domain_mismatch'] ?? 0),
            'already_in_project' => (int) ($summary['already_in_project'] ?? 0),
        ]);
    }

    /**
     * @param  list<array{project_id?:int, month?:string, added?:int}>  $allocations
     */
    public function formatAllocations(array $allocations): string
    {
        $parts = [];
        foreach ($allocations as $row) {
            $count = (int) ($row['added'] ?? 0);
            $month = trim((string) ($row['month'] ?? ''));
            if ($count <= 0 || $month === '') {
                continue;
            }
            $parts[] = $count.' → '.$month;
        }

        return implode(', ', $parts);
    }

    public function normalizeAssignTaskType(mixed $value): string
    {
        return SeoProjectTask::normalizeType($value !== null && trim((string) $value) !== ''
            ? $value
            : SeoProjectTask::TYPE_REWRITE);
    }

    public function articleIsContentArchived(SeoArticle $article): bool
    {
        // Called with both list-select rows (raw `content_archived_at` alias) and
        // plain-loaded article instances (no alias) — check raw attribute first.
        if (array_key_exists('content_archived_at', $article->getAttributes())) {
            return $article->getAttributes()['content_archived_at'] !== null;
        }

        return $article->relationLoaded('contentArchiveItem')
            ? $article->contentArchiveItem?->archived_at !== null
            : $article->contentArchiveItem()->exists();
    }

    public function resolveArticleSiteId(SeoArticle $article): ?int
    {
        $siteId = (int) ($article->site_id ?? 0);

        if ($siteId > 0) {
            return $siteId;
        }

        return SeoAccessControl::globalSiteId();
    }

    public function resolveArticleProjectSourceContent(SeoArticle $article): string
    {
        $sourceContent = trim((string) ($article->title ?? ''));
        if ($sourceContent === '') {
            return 'Article #'.(int) $article->id;
        }

        return $sourceContent;
    }

    public function resolveAssignSourceContent(SeoArticle $article, string $taskType): string
    {
        if ($this->normalizeAssignTaskType($taskType) === SeoProjectTask::TYPE_NEW_KEYWORD) {
            $keyword = trim((string) ($this->analyzer->resolveFocusKeywordForArticle($article) ?? ''));
            if ($keyword !== '') {
                return $keyword;
            }
        }

        return $this->resolveArticleProjectSourceContent($article);
    }

    /**
     * Project of the article's ACTIVE task (archived and cancelled tasks no longer hold the article).
     * Shared by Preview ("Rewrite theo Article ID") and persistence (assignArticles).
     */
    public function articleAssignedContentProjectId(SeoArticle $article): ?int
    {
        $directProjectId = SeoProjectTask::query()
            ->active()
            ->where('status', '!=', SeoProjectTask::STATUS_CANCELLED)
            ->where('article_id', (int) $article->id)
            ->value('project_id');
        if ($directProjectId !== null) {
            return (int) $directProjectId;
        }

        $needle = mb_strtolower(trim($this->resolveArticleProjectSourceContent($article)));
        $articleSiteId = $this->resolveArticleSiteId($article) ?? 0;

        $query = SeoProjectTask::query()
            ->active()
            ->where('status', '!=', SeoProjectTask::STATUS_CANCELLED)
            ->whereIn('type', [SeoProjectTask::TYPE_REWRITE, SeoProjectTask::TYPE_IMPROVE])
            ->whereRaw('LOWER(TRIM(source_content)) = ?', [$needle]);

        if ($articleSiteId > 0) {
            $query->where(function (Builder $builder) use ($articleSiteId): void {
                $builder
                    ->where('site_id', $articleSiteId)
                    ->orWhereNull('site_id');
            });
        }

        $projectId = $query->value('project_id');

        return $projectId !== null ? (int) $projectId : null;
    }
}
