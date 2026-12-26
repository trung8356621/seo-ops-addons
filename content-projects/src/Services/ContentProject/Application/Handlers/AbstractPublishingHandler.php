<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers;

use App\Models\User;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectPublicRef;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommandHandler;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessLock;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectPreviewToken;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException;
use InvalidArgumentException;
use RuntimeException;

abstract class AbstractPublishingHandler implements ContentProjectCommandHandler
{
    public function __construct(
        protected readonly ContentProjectTenantGuard $tenantGuard,
        protected readonly ContentProjectBusinessLock $businessLock,
        protected readonly ContentProjectPreviewToken $previewToken,
    ) {}

    protected function resolveProject(string|int $projectRef): SeoProject
    {
        $projectId = ContentProjectPublicRef::resolveProjectId($projectRef);
        $project = SeoProject::query()->find($projectId);

        if (! $project instanceof SeoProject) {
            throw new RuntimeException('Project không tồn tại.');
        }

        return $project;
    }

    /**
     * @param  list<int|string>  $itemRefs
     * @return list<int>
     */
    protected function resolveItemIds(array $itemRefs): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (int|string $ref): int => ContentProjectPublicRef::resolveItemId($ref),
            $itemRefs,
        ), static fn (int $id): bool => $id > 0)));
    }

    /**
     * @template T of ContentProjectActionResult
     *
     * @param  callable(): ContentProjectActionResult  $callback
     */
    protected function wrap(?int $projectId, callable $callback): ContentProjectActionResult
    {
        try {
            return $callback();
        } catch (InvalidArgumentException $e) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::VALIDATION_FAILED,
                $e->getMessage(),
                $projectId,
            );
        } catch (RuntimeException $e) {
            return $this->mapRuntimeException($e, $projectId);
        }
    }

    /**
     * @param  list<int>  $itemIds
     * @param  list<string>  $warnings
     * @param  array<string, mixed>  $plannedChanges
     * @param  array<string, mixed>  $fingerprint
     */
    protected function previewReady(
        int $projectId,
        array $itemIds,
        array $fingerprint,
        array $plannedChanges,
        array $warnings = [],
        bool $requiresConfirmation = true,
    ): ContentProjectActionResult {
        $token = $this->previewToken->issue($fingerprint);

        return ContentProjectActionResult::ok(
            ContentProjectActionCodes::PREVIEW_READY,
            'Preview ready.',
            $projectId,
            $itemIds,
            $warnings,
            metadata: [
                'affected_count' => count($itemIds),
                'affected_item_ids' => $itemIds,
                'warnings' => $warnings,
                'requires_confirmation' => $requiresConfirmation,
                'confirmation_token' => $token,
                'planned_changes' => $plannedChanges,
            ],
        );
    }

    /**
     * API/Agent: dangerous ops cần preview token.
     * Filament user: không bắt buộc token (đã có auth UI).
     */
    protected function requiresConfirmation(ActorContext $actor, ?string $token = null): bool
    {
        if (in_array($actor->actorType, ['api', 'agent'], true)) {
            return true;
        }

        return $token !== null && trim($token) !== '';
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     */
    protected function assertConfirmationToken(
        ?string $token,
        array $fingerprint,
        bool $required,
        int $projectId,
    ): ?ContentProjectActionResult {
        if (! $required) {
            return null;
        }

        if ($token === null || trim($token) === '') {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::CONFIRMATION_REQUIRED,
                'Confirmation required.',
                $projectId,
            );
        }

        $status = $this->previewToken->validate($token, $fingerprint);

        return match ($status) {
            'ok' => null,
            'expired' => ContentProjectActionResult::fail(
                ContentProjectActionCodes::CONFIRMATION_EXPIRED,
                'Confirmation token expired.',
                $projectId,
            ),
            'stale' => ContentProjectActionResult::fail(
                ContentProjectActionCodes::CONFIRMATION_STALE,
                'Confirmation token stale — preview outdated.',
                $projectId,
            ),
            default => ContentProjectActionResult::fail(
                ContentProjectActionCodes::CONFIRMATION_INVALID,
                'Invalid confirmation token.',
                $projectId,
            ),
        };
    }

    protected function consumeConfirmationToken(?string $token): void
    {
        if ($token !== null && trim($token) !== '') {
            $this->previewToken->consume($token);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildFingerprint(string $action, int $projectId, array $extra = []): array
    {
        return array_merge([
            'action' => $action,
            'project_id' => $projectId,
        ], $extra);
    }

    /**
     * Which items may go to WordPress, and why the others may not. Everything passes unless the website blocks.
     *
     * @param  list<int>  $itemIds
     * @return array{0: list<int>, 1: array<int, string>} [ready ids, item id => reason]
     */
    protected function sendable(ActorContext $actor, array $itemIds): array
    {
        $gate = app(PublishingGate::class);
        $refused = [];
        foreach ($this->articlesOf($itemIds) as $itemId => $article) {
            if (in_array($actor->actorType, ['system', 'queue'], true) || ! PublishingGate::blocks((int) $article->site_id)) {
                continue;
            }
            $reason = $actor->actorType === 'user' ? $gate->look($article)['message'] : PublishingGateBlockedException::MESSAGES[PublishingGateBlockedException::ACTOR];
            if ($reason !== null) {
                $refused[$itemId] = $reason;
            }
        }

        return [array_values(array_diff($itemIds, array_keys($refused))), $refused];
    }

    /**
     * A person asked to send these items: writes down which version they mean, and for when if it is planned.
     * Agents, the API and the queue never confirm.
     *
     * @param  list<int>  $itemIds
     */
    protected function confirmSending(ActorContext $actor, array $itemIds, string $via, bool $planned = false): void
    {
        $user = $actor->actorType === 'user' ? User::query()->find((int) $actor->actorId) : null;
        if ($user === null || $itemIds === []) {
            return;
        }
        $times = $planned ? SeoProjectTask::query()->whereIn('id', $itemIds)->whereNotNull('scheduled_publish_at')->pluck('scheduled_publish_at', 'id') : null;
        foreach ($this->articlesOf($itemIds) as $itemId => $article) {
            if ($times === null || $times->has($itemId)) {
                app(PublishingGate::class)->click($article, $user, $via, scheduledAt: $times?->get($itemId));
            }
        }
    }

    /** @param  list<int>  $itemIds */
    protected function cancelSending(array $itemIds, string $reason): void
    {
        app(PublishingGate::class)->cancelConfirmations(array_map(static fn (SeoArticle $a): int => (int) $a->id, array_values($this->articlesOf($itemIds))), $reason);
    }

    /** @param  array<int, string>  $refused */
    protected function refusedMessage(array $refused): string
    {
        return $refused === [] ? '' : sprintf(' %d bài chưa gửi được: %s', count($refused), implode(' ', array_unique($refused)));
    }

    /** @param  array<int, string>  $refused */
    protected function allRefused(int $projectId, array $refused): ContentProjectActionResult
    {
        return ContentProjectActionResult::fail(ContentProjectActionCodes::VALIDATION_FAILED, trim($this->refusedMessage($refused)), $projectId, metadata: ['refused' => $refused], affectedItemIds: array_keys($refused));
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<int, SeoArticle> item id => article
     */
    private function articlesOf(array $itemIds): array
    {
        if ($itemIds === [] || (PublishingGate::mode() === PublishingGate::OFF && trim((string) config('seo-content-ai.publishing_gate.block_sites', '')) === '')) {
            return [];
        }

        return SeoProjectTask::query()->with('article')->whereIn('id', $itemIds)->get()
            ->filter(static fn (SeoProjectTask $t): bool => $t->article instanceof SeoArticle)
            ->mapWithKeys(static fn (SeoProjectTask $t): array => [(int) $t->id => $t->article])->all();
    }

    protected function isDryRun(bool $commandDryRun, bool $actorDryRun): bool
    {
        return $commandDryRun || $actorDryRun;
    }

    protected function mapRuntimeException(RuntimeException $e, ?int $projectId): ContentProjectActionResult
    {
        $message = $e->getMessage();

        if (str_contains($message, 'Business lock busy') || str_contains($message, 'operation.locked')) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::OPERATION_LOCKED,
                $message,
                $projectId,
            );
        }

        if (
            str_contains($message, 'Không có quyền')
            || str_contains($message, 'không thuộc site')
            || str_contains($message, 'Forbidden')
        ) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::FORBIDDEN,
                $message,
                $projectId,
            );
        }

        if (str_contains($message, 'Project không tồn tại')) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::PROJECT_NOT_FOUND,
                $message,
                $projectId,
            );
        }

        if (str_contains($message, 'Project đã Archived') || str_contains($message, 'archive_blocked_generate')) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::PROJECT_ARCHIVED_BLOCK,
                $message,
                $projectId,
            );
        }

        if (str_contains($message, 'không thuộc project') || str_contains($message, 'item không')) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::ITEMS_NOT_FOUND,
                $message,
                $projectId,
            );
        }

        if (
            str_contains($message, 'archive_waiting_publish_confirm')
            || str_contains($message, 'waiting_publish_confirm')
        ) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::CONFIRMATION_REQUIRED,
                $message,
                $projectId,
            );
        }

        if (str_contains($message, 'archive_blocked')) {
            return ContentProjectActionResult::fail(
                ContentProjectActionCodes::LIFECYCLE_INVALID,
                $message,
                $projectId,
            );
        }

        return ContentProjectActionResult::fail(
            ContentProjectActionCodes::FAILED,
            $message,
            $projectId,
        );
    }
}
