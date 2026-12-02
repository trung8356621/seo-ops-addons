<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers;

use App\Support\RuntimeLogger;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectWriterCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessLock;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectPreviewToken;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ChangeContentProjectWriterService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

final class ChangeContentProjectWriterHandler extends AbstractPublishingHandler
{
    public function __construct(
        ContentProjectTenantGuard $tenantGuard,
        ContentProjectBusinessLock $businessLock,
        ContentProjectPreviewToken $previewToken,
        private readonly ChangeContentProjectWriterService $changeWriter,
    ) {
        parent::__construct($tenantGuard, $businessLock, $previewToken);
    }

    public function handle(ContentProjectCommand $command, ActorContext $actor): ContentProjectActionResult
    {
        if (! $command instanceof ChangeContentProjectWriterCommand) {
            throw new InvalidArgumentException('Expected ChangeContentProjectWriterCommand.');
        }

        return $this->wrap(null, function () use ($command, $actor): ContentProjectActionResult {
            if (! SeoAccessControl::canMutateContentProjects()) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::FORBIDDEN,
                    (string) __('seo-content-ai::filament.projects.change_writer_forbidden'),
                );
            }

            $project = $this->resolveProject($command->projectRef);
            $projectId = (int) $project->getKey();
            $this->tenantGuard->assertCanAccessProject($project, $actor);

            $siteId = (int) ($project->site_id ?? 0);
            if ($siteId > 0 && ! SeoAccessControl::canAccessSite($siteId)) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::FORBIDDEN,
                    (string) __('seo-content-ai::filament.projects.change_writer_forbidden'),
                    $projectId,
                );
            }

            if ($command->isSwap()) {
                return $this->handleSwap($command, $actor, $project);
            }

            return $this->businessLock->withLock(
                $this->businessLock->projectSchedule($projectId),
                function () use ($project, $projectId, $command, $actor): ContentProjectActionResult {
                    $result = $this->changeWriter->changeWriter($project, $command->newWriterId);

                    if (($result['ok'] ?? false) !== true) {
                        return ContentProjectActionResult::fail(
                            (string) ($result['code'] ?? ContentProjectActionCodes::FAILED),
                            (string) ($result['reason'] ?? ContentProjectActionCodes::FAILED),
                            $projectId,
                            metadata: is_array($result['metadata'] ?? null) ? $result['metadata'] : [],
                        );
                    }

                    RuntimeLogger::info('content_project_writer_changed', [
                        'project_id' => $projectId,
                        'from_user_id' => (int) ($result['from_user_id'] ?? 0),
                        'to_user_id' => (int) ($result['to_user_id'] ?? 0),
                        'actor_id' => $actor->actorId,
                        'articles_synced' => (int) ($result['articles_synced'] ?? 0),
                    ]);

                    return ContentProjectActionResult::ok(
                        ContentProjectActionCodes::PROJECT_WRITER_CHANGED,
                        (string) __('seo-content-ai::filament.projects.change_writer_completed'),
                        $projectId,
                        metadata: [
                            'from_user_id' => (int) ($result['from_user_id'] ?? 0),
                            'to_user_id' => (int) ($result['to_user_id'] ?? 0),
                            'articles_synced' => (int) ($result['articles_synced'] ?? 0),
                            'actor_id' => $actor->actorId,
                        ],
                    );
                },
            );
        });
    }

    /**
     * Swap mode: same authorization as single change, applied to BOTH projects; both business
     * locks held (id order) while the service swaps inside one DB transaction.
     */
    private function handleSwap(
        ChangeContentProjectWriterCommand $command,
        ActorContext $actor,
        \Omnichannel\Addons\ContentProjects\Models\SeoProject $project,
    ): ContentProjectActionResult {
        $projectId = (int) $project->getKey();
        $invalidTarget = fn (): ContentProjectActionResult => ContentProjectActionResult::fail(
            ContentProjectActionCodes::VALIDATION_FAILED,
            (string) __('seo-content-ai::filament.projects.change_writer_swap_invalid_target'),
            $projectId,
        );

        try {
            $swapProject = $this->resolveProject((string) $command->swapWithProjectRef);
        } catch (\RuntimeException|InvalidArgumentException) {
            return $invalidTarget();
        }
        $swapProjectId = (int) $swapProject->getKey();
        if ($swapProjectId === $projectId) {
            return $invalidTarget();
        }

        $this->tenantGuard->assertCanAccessProject($swapProject, $actor);
        $swapSiteId = (int) ($swapProject->site_id ?? 0);
        if ($swapSiteId > 0 && ! SeoAccessControl::canAccessSite($swapSiteId)) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::FORBIDDEN,
                (string) __('seo-content-ai::filament.projects.change_writer_forbidden'),
                $projectId,
            );
        }

        $expectedCurrent = $command->expectedCurrentWriterId ?? (int) ($project->user_id ?? 0);
        [$firstId, $secondId] = $projectId < $swapProjectId ? [$projectId, $swapProjectId] : [$swapProjectId, $projectId];

        return $this->businessLock->withLock(
            $this->businessLock->projectSchedule($firstId),
            fn (): ContentProjectActionResult => $this->businessLock->withLock(
                $this->businessLock->projectSchedule($secondId),
                function () use ($project, $projectId, $swapProjectId, $command, $actor, $expectedCurrent): ContentProjectActionResult {
                    $result = $this->changeWriter->swapWriters(
                        $project,
                        $swapProjectId,
                        $expectedCurrent,
                        $command->newWriterId,
                    );

                    if (($result['ok'] ?? false) !== true) {
                        return ContentProjectActionResult::fail(
                            (string) ($result['code'] ?? ContentProjectActionCodes::FAILED),
                            (string) ($result['reason'] ?? ContentProjectActionCodes::FAILED),
                            $projectId,
                            metadata: is_array($result['metadata'] ?? null) ? $result['metadata'] : [],
                        );
                    }

                    $metadata = [
                        'swap_project_id' => $swapProjectId,
                        'from_user_id' => (int) $result['project_from_user_id'],
                        'to_user_id' => (int) $result['project_to_user_id'],
                        'articles_synced' => (int) $result['articles_synced'],
                        'swap_articles_synced' => (int) $result['swap_articles_synced'],
                        'actor_id' => $actor->actorId,
                    ];
                    RuntimeLogger::info('content_project_writers_swapped', ['project_id' => $projectId] + $metadata);

                    return ContentProjectActionResult::ok(
                        ContentProjectActionCodes::PROJECT_WRITERS_SWAPPED,
                        (string) __('seo-content-ai::filament.projects.change_writer_swap_completed'),
                        $projectId,
                        metadata: $metadata,
                    );
                },
            ),
        );
    }
}
