<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers;

use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\AddContentProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessLock;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectPreviewToken;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemAllocator;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\LocalArticleAssociationGuard;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class AddContentProjectItemsHandler extends AbstractPublishingHandler
{
    public function __construct(
        ContentProjectTenantGuard $tenantGuard,
        ContentProjectBusinessLock $businessLock,
        ContentProjectPreviewToken $previewToken,
        private readonly ContentProjectItemAllocator $allocator,
        private readonly WriterMonthlyCapacityGate $capacityGate,
    ) {
        parent::__construct($tenantGuard, $businessLock, $previewToken);
    }

    public function handle(ContentProjectCommand $command, ActorContext $actor): ContentProjectActionResult
    {
        if (! $command instanceof AddContentProjectItemsCommand) {
            throw new InvalidArgumentException('Expected AddContentProjectItemsCommand.');
        }

        return $this->wrap(null, function () use ($command, $actor): ContentProjectActionResult {
            $project = $this->resolveProject($command->projectRef);
            $projectId = (int) $project->getKey();
            $this->tenantGuard->assertCanAccessProject($project, $actor);

            if ($project->archived_at !== null) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::PROJECT_ARCHIVED_BLOCK,
                    'Cannot add items to archived project.',
                    $projectId,
                );
            }

            if ($command->items === []) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::VALIDATION_FAILED,
                    'Item list is empty.',
                    $projectId,
                );
            }

            foreach ($command->items as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $type = SeoProjectTask::normalizeType($row['type'] ?? SeoProjectTask::TYPE_CREATE);
                if (! in_array($type, [SeoProjectTask::TYPE_CREATE, SeoProjectTask::TYPE_REWRITE], true)) {
                    continue;
                }
                $keyword = ContentProjectItemIdentity::normalize(
                    isset($row['keyword']) ? (string) $row['keyword'] : null,
                );
                $title = ContentProjectItemIdentity::normalize(
                    isset($row['title']) ? (string) $row['title'] : (isset($row['post_title']) ? (string) $row['post_title'] : null),
                );
                if (! ContentProjectItemIdentity::isValid($keyword, $title)) {
                    return ContentProjectActionResult::fail(
                        ContentProjectActionCodes::VALIDATION_FAILED,
                        ContentProjectItemIdentity::failureMessage(),
                        $projectId,
                    );
                }
                $effectiveSiteId = (int) ($project->site_id ?? $actor->siteId ?? 0);
                // Rewrite Eligibility (manual / Agent / MCP): never attach a WP Draft to a Rewrite.
                $rowArticleId = isset($row['article_id']) ? (int) $row['article_id'] : 0;
                if ($type === SeoProjectTask::TYPE_REWRITE && $rowArticleId > 0) {
                    $rowArticle = \Omnichannel\Addons\Content\Models\SeoArticle::query()->find($rowArticleId);
                    if ($rowArticle !== null) {
                        $eligibility = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility::verify($rowArticle);
                        if (! $eligibility['eligible']) {
                            return ContentProjectActionResult::fail(
                                ContentProjectActionCodes::VALIDATION_FAILED,
                                \Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility::message($eligibility),
                                $projectId,
                                metadata: ['reason' => $eligibility['reason'], 'wp_status' => $eligibility['wp_status'], 'article_id' => $rowArticleId],
                            );
                        }
                    }
                }
                if ($effectiveSiteId > 0) {
                    $outdatedSvc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\OutdatedKeywordService::class);
                    $kwId = isset($row['keyword_id']) && is_numeric($row['keyword_id']) ? (int) $row['keyword_id'] : 0;
                    if ($kwId <= 0 && $keyword !== null && $keyword !== '') {
                        $kwId = (int) (DB::connection('omi_seo_ai')->table('keywords')->whereRaw('LOWER(TRIM(phrase)) = ?', [mb_strtolower($keyword, 'UTF-8')])->value('id') ?? 0);
                    }
                    if ($kwId > 0) {
                        $outdatedMeta = $outdatedSvc->metadata($effectiveSiteId, $kwId);
                        if ($outdatedMeta !== null) {
                            return ContentProjectActionResult::fail(
                                ContentProjectActionCodes::VALIDATION_FAILED,
                                'Không thể tạo bài viết mới từ Keyword OUTDATED: '.(string) ($outdatedMeta['reason'] ?? 'Từ khóa đã hết hiệu lực theo thời gian.'),
                                $projectId,
                                metadata: ['outdated_keyword_id' => $kwId],
                            );
                        }
                    }
                }
            }

            $createdIds = [];
            $allocations = [];
            $capacityFailure = null;
            $duplicates = [];
            DB::connection('omi_seo_ai')->transaction(function () use ($project, $command, &$createdIds, &$allocations, &$capacityFailure, &$duplicates): void {
                $incoming = count(array_filter($command->items, static fn (mixed $row): bool => is_array($row)));
                $capacity = $this->capacityGate->assertProjectCanAccept($project, $incoming);
                if (($capacity['ok'] ?? false) !== true) {
                    $capacityFailure = $capacity;

                    return;
                }

                $session = $this->allocator->begin($project);
                $ids = [];
                foreach ($command->items as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $type = SeoProjectTask::normalizeType($row['type'] ?? SeoProjectTask::TYPE_CREATE);
                    $keyword = ContentProjectItemIdentity::normalize(
                        isset($row['keyword']) ? (string) $row['keyword'] : null,
                    );
                    $title = ContentProjectItemIdentity::normalize(
                        isset($row['title']) ? (string) $row['title'] : (isset($row['post_title']) ? (string) $row['post_title'] : null),
                    );

                    $target = $session->projectWithRemainingCapacity();
                    if ($target === null || (int) $target->getKey() <= 0) {
                        continue;
                    }

                    $rowSiteId = (int) ($row['site_id'] ?? 0);
                    $projectSiteId = $rowSiteId > 0
                        ? $rowSiteId
                        : (int) ($target->site_id ?? $project->site_id ?? 0);
                    $dupKeyword = $type === SeoProjectTask::TYPE_CREATE ? ContentProjectKeywordGuard::keywordOf($keyword, (string) ($row['source_content'] ?? '')) : '';
                    if ($dupKeyword !== '' && ($conflict = app(ContentProjectKeywordGuard::class)->claim($projectSiteId, $dupKeyword)) !== null) {
                        $duplicates[] = ['keyword' => $dupKeyword, 'message' => ContentProjectKeywordGuard::message($conflict)] + $conflict;

                        continue;
                    }
                    $rawArticleId = isset($row['article_id']) ? (int) $row['article_id'] : 0;
                    $localArticleId = $rawArticleId > 0
                        ? LocalArticleAssociationGuard::resolveLocalArticleId(
                            $rawArticleId,
                            $projectSiteId > 0 ? $projectSiteId : null,
                        )
                        : null;

                    $occupied = $session->occupiedCount($target);
                    $taskAttrs = [
                        'project_id' => (int) $target->getKey(),
                        'site_id' => $projectSiteId,
                        'type' => $type,
                        'post_type' => (string) ($row['post_type'] ?? SeoProjectTask::POST_TYPE_ARTICLE),
                        'keyword' => $keyword !== '' ? $keyword : null,
                        'title' => $title !== '' ? $title : null,
                        'status' => SeoProjectTask::STATUS_PENDING,
                        'article_id' => $localArticleId,
                        'target_date' => $row['target_date'] ?? $target->monthCarbon()->copy()->addDays($occupied)->format('Y-m-d'),
                    ];
                    if (isset($row['source_content'])) {
                        $taskAttrs['source_content'] = (string) $row['source_content'];
                    } elseif ($keyword !== '') {
                        $taskAttrs['source_content'] = $keyword;
                    }
                    $taskAttrs = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskPlanningMonthStamp::applyToAttrs(
                        $taskAttrs,
                        $target,
                    );
                    $task = SeoProjectTask::query()->create($taskAttrs);
                    if ($dupKeyword !== '') {
                        app(ContentProjectKeywordGuard::class)->bind($projectSiteId, $dupKeyword, (int) $task->getKey());
                    }
                    $session->recordAdded($target);
                    $ids[] = (int) $task->getKey();
                }

                $session->syncTouchedCounters();
                $createdIds = $ids;
                $allocations = $session->allocations();
            });

            if (is_array($capacityFailure)) {
                return ContentProjectActionResult::fail(
                    (string) ($capacityFailure['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                    'Writer monthly capacity exceeded.',
                    $projectId,
                    metadata: [
                        'reason' => (string) ($capacityFailure['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                        'remaining' => (int) ($capacityFailure['remaining'] ?? 0),
                        'incoming' => (int) ($capacityFailure['incoming'] ?? 0),
                        'user_id' => (int) ($capacityFailure['user_id'] ?? 0),
                    ],
                );
            }

            if ($createdIds === [] && $duplicates !== []) {
                return ContentProjectActionResult::fail(
                    ContentProjectActionCodes::VALIDATION_FAILED,
                    implode(' ', array_column(array_slice($duplicates, 0, 5), 'message')),
                    $projectId,
                    metadata: ['duplicate_keywords' => $duplicates],
                );
            }

            return ContentProjectActionResult::ok(
                ContentProjectActionCodes::ITEMS_ADDED,
                count($createdIds).' item(s) added.',
                $projectId,
                $createdIds,
                metadata: [
                    'affected_count' => count($createdIds),
                    'allocations' => $allocations,
                    'duplicate_keywords' => $duplicates,
                ],
            );
        });
    }
}
