<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers;

use App\Support\RuntimeLogger;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectTypeCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

final class ChangeContentProjectTypeHandler extends AbstractPublishingHandler
{
    public function handle(ContentProjectCommand $command, ActorContext $actor): ContentProjectActionResult
    {
        if (! $command instanceof ChangeContentProjectTypeCommand) {
            throw new InvalidArgumentException('Expected ChangeContentProjectTypeCommand.');
        }

        return $this->wrap(null, function () use ($command, $actor): ContentProjectActionResult {
            $project = $this->resolveProject($command->projectRef);
            $projectId = (int) $project->getKey();
            $this->tenantGuard->assertCanAccessProject($project, $actor);
            $fail = static fn (string $code, string $key): ContentProjectActionResult => ContentProjectActionResult::fail(
                $code,
                (string) __('seo-content-ai::filament.projects.'.$key),
                $projectId,
            );
            if (! SeoAccessControl::canChangeContentProjectType($project)) {
                return $fail(ContentProjectActionCodes::FORBIDDEN, 'change_plan_type_forbidden');
            }
            if (! in_array($command->projectType, SeoProject::PROJECT_TYPES, true)) {
                return $fail(ContentProjectActionCodes::VALIDATION_FAILED, 'change_plan_type_invalid');
            }

            return $this->businessLock->withLock(
                $this->businessLock->projectSchedule($projectId),
                function () use ($projectId, $command, $actor, $fail): ContentProjectActionResult {
                    $project = SeoProject::query()->findOrFail($projectId);
                    if ($project->isProjectArchived() || $project->isArchive() || $project->isDraftPlanning()) {
                        return $fail(ContentProjectActionCodes::PROJECT_ARCHIVED_BLOCK, 'change_plan_type_blocked');
                    }
                    $from = $project->projectType();
                    if ($from !== $command->projectType) {
                        $project->forceFill(['project_type' => $command->projectType])->save();
                        RuntimeLogger::info('content_project_type_changed', [
                            'project_id' => $projectId,
                            'from' => $from,
                            'to' => $command->projectType,
                            'actor_id' => $actor->actorId,
                        ]);
                    }

                    return ContentProjectActionResult::ok(
                        ContentProjectActionCodes::PROJECT_TYPE_CHANGED,
                        (string) __('seo-content-ai::filament.projects.change_plan_type_completed'),
                        $projectId,
                        metadata: ['from' => $from, 'to' => $command->projectType, 'actor_id' => $actor->actorId],
                    );
                },
            );
        });
    }
}
