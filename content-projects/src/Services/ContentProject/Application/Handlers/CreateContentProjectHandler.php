<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers;

use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\CreateContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Events\ContentProjectCreated;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Events\ContentProjectDomainEvents;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Quotas\ContentProjectQuotaGuard;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessLock;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectPreviewToken;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftResolver;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskSyncService;
use App\Services\Users\SeoOpsSystemUser;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CreateContentProjectHandler extends AbstractPublishingHandler
{
    public function __construct(
        ContentProjectTenantGuard $tenantGuard,
        ContentProjectBusinessLock $businessLock,
        ContentProjectPreviewToken $previewToken,
        private readonly ContentProjectQuotaGuard $quota,
        private readonly ContentProjectDomainEvents $domainEvents,
        private readonly SeoProjectTaskSyncService $taskSync,
        private readonly PlanningDraftResolver $planningDrafts,
    ) {
        parent::__construct($tenantGuard, $businessLock, $previewToken);
    }

    public function handle(ContentProjectCommand $command, ActorContext $actor): ContentProjectActionResult
    {
        if (! $command instanceof CreateContentProjectCommand) {
            throw new InvalidArgumentException('Expected CreateContentProjectCommand.');
        }

        return $this->wrap(null, function () use ($command, $actor): ContentProjectActionResult {
            $attrs = $command->attributes;
            $siteId = (int) ($attrs['site_id'] ?? $actor->siteId ?? 0);
            if ($siteId <= 0) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::VALIDATION_FAILED,
                    'site_id is required.',
                );
            }

            if ($actor->siteId !== null && $actor->siteId > 0 && $actor->siteId !== $siteId) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::FORBIDDEN,
                    'Cannot create project for another site.',
                );
            }

            if (! $this->quota->canCreateProject($actor, $siteId)) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::QUOTA_DENIED,
                    'Quota denied for create project.',
                );
            }

            $name = trim((string) ($attrs['name'] ?? ''));
            if ($name === '') {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::VALIDATION_FAILED,
                    'name is required.',
                );
            }

            $userId = isset($attrs['user_id']) ? (int) $attrs['user_id'] : $actor->actorId;
            $totalTasks = isset($attrs['total_tasks']) ? (int) $attrs['total_tasks'] : 0;

            $status = (string) ($attrs['status'] ?? SeoProject::STATUS_PENDING);
            $kind = (string) ($attrs['kind'] ?? SeoProject::KIND_MONTHLY);
            $month = $attrs['month'] ?? null;
            if ($status === SeoProject::STATUS_DRAFT) {
                $requestedSiteId = (int) ($attrs['site_id'] ?? $siteId);
                if ($requestedSiteId > 0) {
                    \Illuminate\Support\Facades\Log::warning('content_project.legacy_site_draft_creation_rejected', [
                        'site_id' => $requestedSiteId,
                        'actor_id' => $actor->actorId,
                        'requested_name' => $name,
                        'context' => 'CreateContentProjectHandler',
                    ]);
                }

                if ($month === null || $month === '') {
                    $month = SeoProject::draftCompatibilityMonth();
                }
                $kind = SeoProject::KIND_MONTHLY;

                // Shared Planning Draft only (site_id IS NULL). Never reuse legacy per-site drafts.
                $existing = $this->planningDrafts->findCanonicalSharedDraft();
                if ($existing instanceof SeoProject) {
                    return ContentProjectActionResult::ok(
                        ContentProjectActionCodes::PROJECT_CREATED,
                        'Planning Draft already exists.',
                        (int) $existing->getKey(),
                        metadata: [
                            'site_id' => null,
                            'reused_existing_draft' => true,
                            'tasks_synced' => false,
                        ],
                    );
                }
            }

            // Execution projects require a real writer and respect monthly capacity.
            if ($status !== SeoProject::STATUS_DRAFT) {
                if ($userId <= 0 || SeoOpsSystemUser::isSystemUserId($userId)) {
                    return ContentProjectActionResult::fail(
                        ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                        'Execution Content Project requires a real writer (system user rejected).',
                        metadata: [
                            'reason' => ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                            'user_id' => $userId,
                        ],
                    );
                }

                $incoming = max(count($command->tasksData), $totalTasks);
                if ($incoming > 0) {
                    $gate = app(WriterMonthlyCapacityGate::class);
                    $capacity = $gate->assertCanAccept($userId, $month, $incoming);
                    if (($capacity['ok'] ?? false) !== true) {
                        return ContentProjectActionResult::fail(
                            (string) ($capacity['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                            'Writer monthly capacity exceeded.',
                            metadata: [
                                'reason' => (string) ($capacity['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                                'user_id' => $userId,
                                'incoming' => $incoming,
                                'remaining' => (int) ($capacity['remaining'] ?? 0),
                                'month' => $month,
                            ],
                        );
                    }
                }
            }

            $project = DB::connection('omi_seo_ai')->transaction(function () use ($attrs, $siteId, $name, $userId, $totalTasks, $status, $kind, $month): SeoProject {
                return SeoProject::query()->create([
                    'name' => $name !== '' ? $name : SeoProject::defaultDraftName(),
                    'site_id' => $status === SeoProject::STATUS_DRAFT ? null : ($siteId > 0 ? $siteId : null),
                    'month' => $status === SeoProject::STATUS_DRAFT
                        ? SeoProject::draftCompatibilityMonth()
                        : $month,
                    'status' => $status,
                    'kind' => $kind,
                    'user_id' => $userId,
                    'total_tasks' => $totalTasks,
                    'description' => $attrs['description'] ?? null,
                ] + (isset($attrs['project_type']) ? SeoProject::projectTypeAttributes($attrs['project_type']) : []));
            });

            $projectId = (int) $project->getKey();

            if ($command->tasksData !== []) {
                $this->businessLock->withLock(
                    $this->businessLock->projectSchedule($projectId),
                    function () use ($project, $command, $siteId): void {
                        $sanitized = $this->taskSync->sanitizeTasksData(
                            $command->tasksData,
                            $siteId > 0 ? $siteId : null,
                        );
                        DB::connection('omi_seo_ai')->transaction(function () use ($project, $sanitized): void {
                            $this->taskSync->sync($project->fresh() ?? $project, $sanitized);
                        });
                    },
                );
                $project->refresh();
            }

            $this->domainEvents->dispatchAfterCommit(new ContentProjectCreated(
                $projectId,
                $siteId,
                $actor->actorId,
            ));

            return ContentProjectActionResult::ok(
                ContentProjectActionCodes::PROJECT_CREATED,
                'Project created.',
                $projectId,
                metadata: [
                    'site_id' => $siteId,
                    'tasks_synced' => $command->tasksData !== [],
                ],
            );
        });
    }
}
