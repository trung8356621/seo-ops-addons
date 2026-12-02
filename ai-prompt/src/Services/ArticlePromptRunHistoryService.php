<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Enums\WorkflowArtifactType;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\AiPrompt\Models\PromptResultRoutingAttempt;
use Omnichannel\Addons\AiPrompt\Models\PromptVersion;
use Omnichannel\Addons\AiPrompt\Models\SeoPromptResultLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ArticlePromptRunHistoryService
{
    public function __construct(
        private readonly ?ArticlePromptResultOwnershipResolver $ownership = null,
    ) {}

    private function ownership(): ArticlePromptResultOwnershipResolver
    {
        return $this->ownership ?? app(ArticlePromptResultOwnershipResolver::class);
    }
    /** @var list<string> */
    private const HIDDEN_SOURCES = [
        'workflow_run_backfill',
        'snapshot_backfill',
        'legacy_pivot_backfill',
    ];

    /**
     * Node workflow hệ thống — không phải prompt AI nội dung.
     *
     * @var list<string>
     */
    private const HIDDEN_STEP_TYPES = [
        'article',
        'article_filter',
        'filter',
        'action',
    ];

    /**
     * @param  list<int>  $accessibleProjectIds
     * @return list<array<string, mixed>>
     */
    public function build(SeoArticle $article, array $accessibleProjectIds): array
    {
        $articleId = (int) $article->getKey();
        try {
            app(\Omnichannel\Addons\Content\Services\CtaAutomation\CtaExecutionHistoryWriter::class)
                ->repairArticle($article);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('cta.history_persist_failed', [
                'error_type' => $exception::class,
                'article_id' => $articleId,
            ]);
        }

        $accessibleRunIds = SeoProjectRun::query()
            ->whereIn('project_id', $accessibleProjectIds)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $runsWithDbItems = $accessibleRunIds === []
            ? []
            : SeoProjectRunItem::query()
                ->whereIn('run_id', $accessibleRunIds)
                ->distinct()
                ->pluck('run_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        $runsWithDbSet = array_fill_keys($runsWithDbItems, true);

        $dbMatchedByRun = $accessibleRunIds === []
            ? collect()
            : SeoProjectRunItem::query()
                ->whereIn('run_id', $accessibleRunIds)
                ->where('article_id', $articleId)
                ->orderBy('id')
                ->get()
                ->groupBy(static fn (SeoProjectRunItem $item): int => (int) $item->run_id);

        $candidateRunIds = array_values(array_unique(array_merge(
            $dbMatchedByRun->keys()->map(static fn (mixed $id): int => (int) $id)->all(),
            // Legacy JSON chỉ cho run chưa có bất kỳ DB run item nào.
            array_values(array_filter(
                $accessibleRunIds,
                static fn (int $runId): bool => ! isset($runsWithDbSet[$runId]),
            )),
        )));

        $runModels = $candidateRunIds === []
            ? collect()
            : SeoProjectRun::query()
                ->with('project:id,name')
                ->whereIn('id', $candidateRunIds)
                ->latest('id')
                ->get()
                ->keyBy(static fn (SeoProjectRun $run): int => (int) $run->id);

        $runs = collect($candidateRunIds)
            ->map(function (int $runId) use ($articleId, $dbMatchedByRun, $runModels, $runsWithDbSet): ?array {
                $run = $runModels->get($runId);
                if (! $run instanceof SeoProjectRun) {
                    return null;
                }

                if (isset($runsWithDbSet[$runId])) {
                    $dbItems = $dbMatchedByRun->get($runId, collect());
                    if ($dbItems->isEmpty()) {
                        return null;
                    }

                    $matchingItems = $dbItems
                        ->map(static function (SeoProjectRunItem $item): array {
                            $output = is_array($item->output_snapshot) ? $item->output_snapshot : [];
                            $input = is_array($item->input_snapshot) ? $item->input_snapshot : [];

                            return [
                                'run_item_id' => (int) $item->id,
                                'task_id' => $item->task_id !== null ? (int) $item->task_id : 0,
                                'article_id' => $item->article_id !== null ? (int) $item->article_id : null,
                                'status' => (string) $item->status,
                                'action' => (string) ($item->action ?? ''),
                                'execution_type' => (string) ($input['execution_type'] ?? (
                                    str_starts_with((string) ($item->action ?? ''), 'step:rr:')
                                        ? 'rerun'
                                        : ((int) ($item->attempt ?? 1) > 1 ? 'retry' : 'first')
                                )),
                                'attempt' => (int) ($item->attempt ?? 1),
                                'target_node_id' => (string) ($input['target_node_id'] ?? $input['node_id'] ?? ''),
                                'target_execution_role' => $input['target_execution_role'] ?? null,
                                'step_label' => (string) ($input['step_label'] ?? ''),
                                'source_run_id' => $input['source_run_id'] ?? null,
                                'source_run_item_id' => $input['source_run_item_id'] ?? null,
                                'persist_status' => (string) ($output['persist_status'] ?? $input['persist_status'] ?? ''),
                                'created_at' => $item->created_at,
                                'steps' => is_array($output['steps'] ?? null) ? $output['steps'] : [],
                            ];
                        })
                        ->values();

                    return [
                        'run' => $run,
                        'items' => $matchingItems,
                        'source' => 'database',
                    ];
                }

                // Legacy fallback — chỉ khi run không có DB items.
                $matchingItems = collect(is_array($run->items) ? $run->items : [])
                    ->filter(
                        fn (mixed $item): bool => is_array($item)
                            && (int) ($item['article_id'] ?? 0) === $articleId,
                    )
                    ->values();

                if ($matchingItems->isEmpty()) {
                    return null;
                }

                return [
                    'run' => $run,
                    'items' => $matchingItems,
                    'source' => 'legacy_json',
                ];
            })
            ->filter()
            ->values();

        $linkedRows = SeoPromptResultLink::query()
            ->where('article_id', $articleId)
            ->where(function ($query) use ($accessibleRunIds): void {
                $query->whereNull('project_run_id');
                if ($accessibleRunIds !== []) {
                    $query->orWhereIn('project_run_id', $accessibleRunIds);
                }
            })
            ->orderBy('id')
            ->get();

        $resultIds = $runs
            ->flatMap(fn (array $entry): Collection => $entry['items'])
            ->flatMap(
                fn (array $item): array => array_values(array_filter(
                    is_array($item['steps'] ?? null) ? $item['steps'] : [],
                    'is_array',
                )),
            )
            ->flatMap(function (array $step): array {
                $ids = [(int) ($step['result_id'] ?? 0)];
                foreach (['outline_result_id', 'vocabulary_result_id'] as $key) {
                    $ids[] = (int) ($step[$key] ?? 0);
                }
                foreach (is_array($step['prompt_result_ids'] ?? null) ? $step['prompt_result_ids'] : [] as $rid) {
                    $ids[] = (int) $rid;
                }
                foreach (is_array($step['child_prompt_result_ids'] ?? null) ? $step['child_prompt_result_ids'] : [] as $rid) {
                    $ids[] = (int) $rid;
                }

                return $ids;
            })
            ->filter()
            ->unique()
            ->values();

        // Nhiều luồng editor chỉ lưu article_id trong input_snapshot, cần suy luận thêm từ JSON snapshot.
        $snapshotResults = $this->ownership()->constrainToSnapshotArticle(
            $this->promptResultHotQuery(),
            $articleId,
        )
            ->orderBy('created_at')
            ->get();

        $resultIds = $resultIds
            ->merge($snapshotResults->pluck('id')->map(static fn (mixed $id): int => (int) $id))
            ->merge($linkedRows->pluck('prompt_result_id')->map(static fn (mixed $id): int => (int) $id))
            ->filter()
            ->unique()
            ->values();

        $results = $this->promptResultHotQuery()
            ->whereIn('id', $resultIds)
            ->get()
            ->keyBy(fn (PromptResult $result): int => (int) $result->getKey());

        // Two-pass: expand sectioned_free children declared on parent snapshots.
        $extraChildIds = [];
        foreach ($results as $result) {
            $snap = is_array($result->input_snapshot) ? $result->input_snapshot : [];
            foreach (is_array($snap['child_prompt_result_ids'] ?? null) ? $snap['child_prompt_result_ids'] : [] as $childId) {
                $cid = (int) $childId;
                if ($cid > 0 && ! $results->has($cid)) {
                    $extraChildIds[] = $cid;
                }
            }
        }
        if ($extraChildIds !== []) {
            $extra = $this->promptResultHotQuery()
                ->whereIn('id', array_values(array_unique($extraChildIds)))
                ->get()
                ->keyBy(fn (PromptResult $result): int => (int) $result->getKey());
            $results = $results->union($extra);
        }

        $seenResultIds = [];
        $seenRunItemIds = [];
        $seenLinkIds = [];
        $groups = $runs
            ->map(function (array $entry) use ($results, $linkedRows, &$seenResultIds, &$seenRunItemIds, &$seenLinkIds): ?array {
                /** @var SeoProjectRun $run */
                $run = $entry['run'];
                /** @var Collection<int, array<string, mixed>> $items */
                $items = $entry['items'];

                $prompts = $items
                    ->flatMap(function (array $item) use ($run, $results, &$seenResultIds, &$seenRunItemIds): array {
                        $runItemId = (int) ($item['run_item_id'] ?? 0);
                        if ($runItemId > 0) {
                            if (isset($seenRunItemIds[$runItemId])) {
                                return [];
                            }
                            $seenRunItemIds[$runItemId] = true;
                        }

                        $steps = array_values(array_filter(
                            is_array($item['steps'] ?? null) ? $item['steps'] : [],
                            'is_array',
                        ));

                        if ($steps === [] && (
                            trim((string) ($item['execution_type'] ?? '')) !== ''
                            || trim((string) ($item['step_label'] ?? '')) !== ''
                        )) {
                            $steps = [[
                                'type' => 'prompt',
                                'title' => (string) ($item['step_label'] ?? 'Workflow step'),
                                'status' => (string) ($item['status'] ?? ''),
                                'execution_role' => $item['target_execution_role'] ?? null,
                                'execution_type' => $item['execution_type'] ?? null,
                                'persist_status' => $item['persist_status'] ?? null,
                                'node_id' => $item['target_node_id'] ?? null,
                            ]];
                        }

                        return collect($steps)
                            ->filter(fn (array $step): bool => ! $this->isHiddenWorkflowStep($step))
                            ->flatMap(function (array $step, int $index) use ($item, $run, $results, &$seenResultIds): array {
                                $step['execution_type'] = $step['execution_type']
                                    ?? $item['execution_type']
                                    ?? null;
                                $step['persist_status'] = $step['persist_status']
                                    ?? $item['persist_status']
                                    ?? null;
                                $step['source_run_id'] = $item['source_run_id'] ?? null;
                                $step['source_run_item_id'] = $item['source_run_item_id'] ?? null;
                                $step['run_item_created_at'] = $item['created_at'] ?? null;
                                $step['run_item_id'] = $step['run_item_id'] ?? ($item['run_item_id'] ?? null);
                                $step['attempt'] = $step['attempt'] ?? ($item['attempt'] ?? null);

                                $step = $this->enrichStepFromParentPromptResult($step, $results);
                                $children = $this->expandSplitChildSteps($step, $results);
                                $normalizedChildren = [];
                                foreach ($children as $childIndex => $childStep) {
                                    $resultId = (int) ($childStep['result_id'] ?? 0);
                                    $result = $resultId > 0 ? $results->get($resultId) : null;
                                    if ($resultId > 0) {
                                        $seenResultIds[$resultId] = true;
                                    }

                                    $normalized = $this->normalizePromptItem(
                                        $childStep,
                                        $result instanceof PromptResult ? $result : null,
                                        (int) $run->id,
                                        (int) ($item['task_id'] ?? 0),
                                        ($index * 10) + $childIndex,
                                    );

                                    $nestedSteps = is_array($childStep['child_steps'] ?? null)
                                        ? $childStep['child_steps']
                                        : [];
                                    if ($nestedSteps !== []) {
                                        $nestedNormalized = [];
                                        foreach ($nestedSteps as $nestedIndex => $nestedStep) {
                                            if (! is_array($nestedStep)) {
                                                continue;
                                            }
                                            $nestedResultId = (int) ($nestedStep['result_id'] ?? 0);
                                            $nestedResult = $nestedResultId > 0 ? $results->get($nestedResultId) : null;
                                            if ($nestedResultId > 0) {
                                                $seenResultIds[$nestedResultId] = true;
                                            }
                                            $nestedItem = $this->normalizePromptItem(
                                                $nestedStep,
                                                $nestedResult instanceof PromptResult ? $nestedResult : null,
                                                (int) $run->id,
                                                (int) ($item['task_id'] ?? 0),
                                                ($index * 10) + $childIndex + $nestedIndex + 1,
                                            );
                                            if (($nestedStep['history_role'] ?? '') === 'provider_call'
                                                && $nestedResult instanceof PromptResult
                                            ) {
                                                $attemptBundle = $this->sectionAttemptChildren(
                                                    $nestedResult,
                                                    (int) ($childStep['result_id'] ?? 0),
                                                    $results,
                                                    (int) $run->id,
                                                    (int) ($item['task_id'] ?? 0),
                                                    $seenResultIds,
                                                );
                                                if ($attemptBundle !== []) {
                                                    $nestedItem['attempts'] = $attemptBundle;
                                                    $nestedItem['status'] = strtolower((string) ($nestedResult->status ?? $nestedItem['status']));
                                                }
                                            }
                                            $nestedNormalized[] = $nestedItem;
                                        }
                                        $normalized['children'] = $nestedNormalized;
                                        $normalized['child_count'] = count($nestedNormalized);
                                    }

                                    if (($normalized['history_role'] ?? '') === 'orchestrator') {
                                        $normalized = $this->applyOrchestratorSplitPresentation(
                                            $normalized,
                                            $result instanceof PromptResult ? $result : null,
                                        );
                                    }

                                    $normalizedChildren[] = $normalized;
                                }

                                return $normalizedChildren;
                            })
                            ->all();
                    })
                    ->values()
                    ->all();

                $runLinkedPrompts = $linkedRows
                    ->filter(fn (SeoPromptResultLink $link): bool => (int) ($link->project_run_id ?? 0) === (int) $run->id)
                    ->map(function (SeoPromptResultLink $link) use ($run, $results, &$seenResultIds, &$seenLinkIds): ?array {
                        $linkId = (int) $link->getKey();
                        if ($linkId > 0) {
                            if (isset($seenLinkIds[$linkId])) {
                                return null;
                            }
                            $seenLinkIds[$linkId] = true;
                        }

                        $source = trim((string) $link->source);
                        if (in_array($source, self::HIDDEN_SOURCES, true)) {
                            return null;
                        }

                        $resultId = (int) $link->prompt_result_id;
                        if ($resultId <= 0) {
                            return null;
                        }

                        if (isset($seenResultIds[$resultId])) {
                            return null;
                        }

                        $result = $results->get($resultId);
                        if (! $result instanceof PromptResult) {
                            return null;
                        }

                        $seenResultIds[$resultId] = true;

                        return $this->normalizePromptItem(
                            [
                                '_source' => $source,
                                'prompt_name' => (string) ($result->prompt?->name ?? ''),
                                'status' => (string) $result->status,
                                'output' => (string) ($result->output_text ?? ''),
                                'message' => (string) ($result->error_message ?? ''),
                            ],
                            $result,
                            (int) $run->id,
                            (int) ($link->project_task_id ?? 0),
                            0,
                        );
                    })
                    ->filter()
                    ->values()
                    ->all();

                $prompts = $this->finalizePromptList(
                    collect($prompts)->merge($runLinkedPrompts)->all(),
                );

                if ($prompts === []) {
                    return null;
                }

                $runAt = $run->started_at ?? $run->created_at;
                $latestPromptAt = $this->latestPromptTimestamp($prompts);

                return [
                    'id' => 'run-'.$run->id,
                    'run_id' => (int) $run->id,
                    'project_name' => trim((string) ($run->project?->name ?? '')),
                    'mode' => (string) $run->mode,
                    'status' => (string) $run->status,
                    'ran_at' => $latestPromptAt ?? $runAt,
                    'prompts' => $prompts,
                ];
            })
            ->filter()
            ->values();

        $linkedResults = $linkedRows
            ->map(fn (SeoPromptResultLink $link): ?PromptResult => $results->get((int) $link->prompt_result_id))
            ->filter(fn (mixed $result): bool => $result instanceof PromptResult)
            ->values();

        $articleLinkedResults = $snapshotResults
            ->merge($linkedResults)
            ->unique(fn (PromptResult $result): int => (int) $result->id)
            ->values();

        $orphanPrompts = $this->finalizePromptList(
            $articleLinkedResults
                ->filter(fn (PromptResult $result): bool => ! isset($seenResultIds[(int) $result->id]))
                ->map(function (PromptResult $result): array {
                    $snapshot = is_array($result->input_snapshot) ? $result->input_snapshot : [];
                    $promptName = (string) ($result->prompt?->name ?? '');
                    if (($snapshot['generation_source'] ?? '') === 'product_review_template') {
                        $promptName = 'Review';
                    }
                    if (($snapshot['source'] ?? '') === 'external_agent') {
                        $promptName = trim((string) ($snapshot['display_name'] ?? '')) ?: 'External Agent — '.$promptName;
                    }

                    return $this->normalizePromptItem(
                        [
                            'prompt_name' => $promptName,
                            'status' => (string) $result->status,
                            'output' => (string) ($result->output_text ?? ''),
                            'message' => (string) ($result->error_message ?? ''),
                            'hook_key' => $snapshot['hook_key']
                                ?? ($snapshot['variables']['hook_key'] ?? null),
                        ],
                        $result,
                        0,
                        0,
                        0,
                    );
                })
                ->all(),
        );

        if ($orphanPrompts !== []) {
            $groups->push([
                'id' => 'article-prompts',
                'run_id' => null,
                'project_name' => '',
                'mode' => 'article',
                'status' => '',
                'ran_at' => $this->latestPromptTimestamp($orphanPrompts)
                    ?? $articleLinkedResults->max('created_at'),
                'prompts' => $orphanPrompts,
            ]);
        }

        $sorted = $groups
            ->filter(fn (array $group): bool => ($group['prompts'] ?? []) !== [])
            ->sortByDesc(fn (array $group): int => $group['ran_at']?->getTimestamp() ?? 0)
            ->values()
            ->all();

        return $this->canonicalizeSectionedWritingLayout($sorted);
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function normalizePromptItem(
        array $step,
        ?PromptResult $result,
        int $runId,
        int $taskId,
        int $index,
    ): array {
        $snapshot = is_array($result?->input_snapshot) ? $result->input_snapshot : [];
        $type = trim((string) ($step['type'] ?? ''));
        $source = trim((string) ($step['_source'] ?? ''));
        $name = trim((string) ($step['prompt_name'] ?? $step['title'] ?? $result?->prompt?->name ?? ''));
        $snapshotDisplayName = trim((string) ($snapshot['display_name'] ?? ''));
        if ($snapshotDisplayName !== '' && (
            ! empty($snapshot['sectioned_free_section'])
            || ! empty($snapshot['sectioned_free_orchestrator'])
            || in_array(strtolower(trim((string) ($snapshot['generation_strategy'] ?? ''))), ['sectioned_free', 'sectioned'], true)
            || in_array(strtolower(trim((string) ($snapshot['generation_shape'] ?? ''))), ['sectioned_free', 'sectioned'], true)
            || str_contains(strtolower((string) ($snapshot['hook_key'] ?? '')), 'section.generate')
        )) {
            $name = $snapshotDisplayName;
        }
        $displayType = $this->resolveDisplayType($type, $source, $name);

        $renderModel = trim((string) (
            $snapshot['render_model']
            ?? $step['render_model']
            ?? ''
        ));
        $plannerModel = trim((string) (
            $snapshot['planner_model']
            ?? $step['planner_model']
            ?? ''
        ));
        $validationModel = trim((string) ($snapshot['validation_model'] ?? $step['validation_model'] ?? ''));
        $workflowMode = trim((string) ($snapshot['workflow_execution_mode'] ?? $step['workflow_execution_mode'] ?? ''));

        $snapshotVariables = is_array($snapshot['variables'] ?? null)
            ? $snapshot['variables']
            : [];

        $tokenUsage = is_array($result?->token_usage) ? $result->token_usage : [];
        $attribution = \Omnichannel\Addons\AiPrompt\Support\AiExecutionModelAttribution::fromPersistence(
            $snapshot,
            $tokenUsage,
        );

        // Media AI: ưu tiên snapshot render; không lấy step.ai_model (thường là planner category).
        if ($renderModel === '' && $this->isMediaAiHistory($displayType, $source, $snapshot)) {
            $renderModel = trim((string) ($snapshot['raw_model_used'] ?? ''));
            if ($renderModel === '') {
                $renderModel = $attribution->displayModel() !== 'Unknown model'
                    ? $attribution->displayModel()
                    : '';
            }
        }

        $isSectionedFreeParent = ! empty($snapshot['sectioned_free_orchestrator'])
            || ! empty($snapshot['suppress_single_model_display'])
            || ($step['history_role'] ?? '') === 'orchestrator';

        $historyRole = trim((string) ($step['history_role'] ?? ''));
        if ($historyRole === '' && $isSectionedFreeParent) {
            $historyRole = 'orchestrator';
        }
        if ($historyRole === '' && ! empty($snapshot['sectioned_free_section'])) {
            $historyRole = 'provider_call';
        }
        if ($historyRole === '' && ($step['type'] ?? '') === 'assemble') {
            $historyRole = 'assemble';
        }

        $aiCall = array_key_exists('ai_call', $step)
            ? (bool) $step['ai_call']
            : ! in_array($historyRole, ['orchestrator', 'assemble'], true);

        $exactPromptAvailable = array_key_exists('exact_prompt_available', $step)
            ? (bool) $step['exact_prompt_available']
            : (
                trim((string) ($snapshot['compiled_prompt'] ?? '')) !== ''
                || (! empty($snapshot['manual_compiled']) && ! empty($snapshot['sectioned_free_section']))
            );

        $primaryModel = '';
        $isFreeCandidate = $attribution->isFreeCandidate;
        $modelSource = $attribution->displayModelSource();
        $routingAttempts = $this->routingAttemptsForResult($result, $tokenUsage);

        if ($historyRole === 'assemble') {
            $primaryModel = '';
            $isFreeCandidate = null;
            $modelSource = 'deterministic_assemble';
            $displayType = 'Assemble';
            if ($name === '' || str_ends_with($name, ' — Section')) {
                $name = trim((string) ($step['prompt_name'] ?? $step['title'] ?? 'Assemble'));
            }
        } elseif ($isSectionedFreeParent || $historyRole === 'orchestrator') {
            $displayType = 'Orchestrator';
            $childIds = array_values(array_filter(array_map(
                'intval',
                is_array($snapshot['child_prompt_result_ids'] ?? null) ? $snapshot['child_prompt_result_ids'] : (
                    is_array($step['child_prompt_result_ids'] ?? null) ? $step['child_prompt_result_ids'] : []
                ),
            )));
            $uniqueModels = [];
            foreach ($routingAttempts as $attemptRow) {
                if (! is_array($attemptRow)) {
                    continue;
                }
                $attemptStatus = strtoupper((string) ($attemptRow['status'] ?? ''));
                $attemptResult = strtolower((string) ($attemptRow['result'] ?? ''));
                $isSuccess = $attemptStatus === 'SUCCESS' || $attemptResult === 'success';
                if (! $isSuccess) {
                    continue;
                }
                $m = trim((string) ($attemptRow['actual_provider_model'] ?? $attemptRow['candidate_model'] ?? $attemptRow['model'] ?? ''));
                if ($m !== '') {
                    $uniqueModels[$m] = true;
                }
            }
            $modelCount = count($uniqueModels);
            if ($modelCount === 0 && $childIds !== []) {
                $primaryModel = count($childIds).' models used';
            } elseif ($modelCount > 1) {
                $primaryModel = $modelCount.' models used';
            } elseif ($modelCount === 1) {
                $primaryModel = '1 model used';
            } else {
                $primaryModel = '';
            }
            $isFreeCandidate = null;
            $modelSource = 'parent_orchestrator';
        } elseif ($this->isMediaAiHistory($displayType, $source, $snapshot)) {
            $primaryModel = $renderModel !== '' ? $renderModel : (
                $attribution->displayModel() !== 'Unknown model' ? $attribution->displayModel() : ''
            );
        } else {
            // Text path: prefer routing_attempts timeline; avoid opaque "Unknown model".
            $primaryModel = \Omnichannel\Addons\AiPrompt\Support\AiHistoryRouteDisplay::resolveModelDisplay(
                [
                    'model' => $attribution->displayModel(),
                    'render_model' => $renderModel,
                    'status' => $result?->status,
                ],
                $routingAttempts,
            );
            if ($plannerModel === ''
                && $primaryModel !== ''
                && ! str_starts_with($primaryModel, 'No model attempted')
                && ! str_starts_with($primaryModel, 'Legacy execution')) {
                $plannerModel = $primaryModel;
            }
        }

        $strategyResolved = trim((string) (
            $snapshot['pass_mode']
            ?? $step['pass_mode']
            ?? $snapshotVariables['pass_mode']
            ?? $snapshot['generation_shape']
            ?? $step['generation_shape']
            ?? $snapshotVariables['generation_shape']
            ?? $snapshot['strategy_resolved']
            ?? $step['strategy_resolved']
            ?? $snapshot['generation_strategy']
            ?? $step['generation_strategy']
            ?? $snapshotVariables['strategy_resolved']
            ?? $snapshotVariables['generation_strategy']
            ?? ''
        ));
        if ($strategyResolved === 'sectioned_free' || $strategyResolved === 'sectioned') {
            $strategyResolved = 'multiple_pass';
        }
        $hookForStrategy = strtolower(trim((string) (
            $snapshotVariables['hook_key']
            ?? $step['hook_key']
            ?? $snapshot['hook_key']
            ?? ''
        )));
        $isNonWritingPassModeHook = str_contains($hookForStrategy, 'outline')
            || str_contains($hookForStrategy, 'vocabulary');
        // Do not invent Writing pass-mode for Outline/Vocabulary. Legacy rows that already
        // stamped single_pass/sectioned are tolerated for backward-compatible render.
        if ($strategyResolved === '' && ! $isNonWritingPassModeHook) {
            $strategyResolved = 'single_pass';
        }
        $strategySource = trim((string) (
            $snapshot['generation_shape_source']
            ?? $step['generation_shape_source']
            ?? $snapshotVariables['generation_shape_source']
            ?? $snapshot['strategy_source']
            ?? $step['strategy_source']
            ?? $snapshotVariables['strategy_source']
            ?? ''
        ));
        if ($strategySource === '' && $strategyResolved !== '') {
            $strategySource = \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationShape::SOURCE_ROUTE_COST_AUTO;
        }
        $shapeDecisionLogical = trim((string) (
            $snapshot['shape_decision_logical_model']
            ?? $step['shape_decision_logical_model']
            ?? $snapshotVariables['shape_decision_logical_model']
            ?? ''
        ));
        $shapeDecisionPhysical = trim((string) (
            $snapshot['shape_decision_physical_route']
            ?? $step['shape_decision_physical_route']
            ?? $snapshotVariables['shape_decision_physical_route']
            ?? ''
        ));
        $shapeDecisionProvider = trim((string) (
            $snapshot['shape_decision_provider']
            ?? $step['shape_decision_provider']
            ?? $snapshotVariables['shape_decision_provider']
            ?? ''
        ));
        $shapeDecisionConnection = trim((string) (
            $snapshot['shape_decision_connection_name']
            ?? $step['shape_decision_connection_name']
            ?? $snapshotVariables['shape_decision_connection_name']
            ?? ''
        ));
        $shapeDecisionCostClass = strtolower(trim((string) (
            $snapshot['shape_decision_cost_class']
            ?? $step['shape_decision_cost_class']
            ?? $snapshotVariables['shape_decision_cost_class']
            ?? ''
        )));
        $requestedGenerationMode = trim((string) (
            $snapshot['requested_generation_mode']
            ?? $step['requested_generation_mode']
            ?? $snapshotVariables['requested_generation_mode']
            ?? $snapshotVariables['_item_generation_mode']
            ?? $snapshotVariables['ai_cost_policy']
            ?? ''
        ));
        $effectiveCostPolicy = trim((string) (
            $snapshot['effective_cost_policy']
            ?? $step['effective_cost_policy']
            ?? $snapshotVariables['effective_cost_policy']
            ?? ''
        ));
        $sectionedState = is_array($tokenUsage['sectioned_free_state'] ?? null)
            ? $tokenUsage['sectioned_free_state']
            : [];
        $legacyFreeOnlyParent = ($isSectionedFreeParent || $historyRole === 'orchestrator')
            && strtolower(trim((string) ($sectionedState['model_tier'] ?? ''))) === 'free';
        if ($legacyFreeOnlyParent) {
            $requestedGenerationMode = $requestedGenerationMode !== '' ? $requestedGenerationMode : 'free_only';
            $effectiveCostPolicy = $effectiveCostPolicy !== '' ? $effectiveCostPolicy : 'free_only';
            if ($strategySource === \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationShape::SOURCE_ROUTE_COST_AUTO) {
                $strategySource = 'effective_cost_policy';
            }
        }
        $generationShapeSource = trim((string) (
            $snapshot['generation_shape_source']
            ?? $step['generation_shape_source']
            ?? $snapshotVariables['generation_shape_source']
            ?? $strategySource
        ));
        if ($legacyFreeOnlyParent
            && $generationShapeSource === \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationShape::SOURCE_ROUTE_COST_AUTO
        ) {
            $generationShapeSource = 'effective_cost_policy';
        }
        $strategyOverride = null;
        if (array_key_exists('strategy_override', $snapshot)) {
            $strategyOverride = $snapshot['strategy_override'];
        } elseif (array_key_exists('generation_strategy_override', $snapshot)) {
            $strategyOverride = $snapshot['generation_strategy_override'];
        } elseif (array_key_exists('strategy_override', $step)) {
            $strategyOverride = $step['strategy_override'];
        } elseif (array_key_exists('strategy_override', $snapshotVariables)) {
            $strategyOverride = $snapshotVariables['strategy_override'];
        }
        $strategyOverrideLabel = ($strategyOverride === null || trim((string) $strategyOverride) === '')
            ? 'none'
            : trim((string) $strategyOverride);

        $debug = array_filter([
            'article_generation_source' => $snapshotVariables['article_generation_source'] ?? null,
            'article_writing_source_type' => $snapshotVariables['article_writing_source_type']
                ?? $snapshotVariables['source_type']
                ?? null,
            'source_type' => $snapshotVariables['source_type']
                ?? $snapshotVariables['article_writing_source_type']
                ?? null,
            'source_hash' => $snapshotVariables['source_hash'] ?? null,
            'source_run_id' => $snapshotVariables['source_run_id'] ?? null,
            'source_run_item_id' => $snapshotVariables['source_run_item_id'] ?? null,
            'source_prompt_result_id' => $snapshotVariables['source_prompt_result_id'] ?? null,
            'article_length' => $snapshotVariables['article_length'] ?? null,
            'actual_word_count' => $snapshotVariables['actual_word_count']
                ?? $snapshot['actual_word_count']
                ?? null,
            'minimum_acceptable_words' => $snapshotVariables['minimum_acceptable_words']
                ?? $snapshot['minimum_acceptable_words']
                ?? null,
            'target_article_length' => $snapshotVariables['target_article_length']
                ?? $snapshot['target_article_length']
                ?? null,
            'length_validation_result' => $snapshotVariables['length_validation_result']
                ?? $snapshot['length_validation_result']
                ?? null,
            'description_present' => $snapshotVariables['description_present'] ?? null,
            'outline_marker_found' => $snapshotVariables['outline_marker_found'] ?? null,
            'writing_instructions_marker_found' => $snapshotVariables['writing_instructions_marker_found'] ?? null,
            'artifact_version' => $snapshotVariables['artifact_version'] ?? null,
            'prompt_owner_type' => $snapshotVariables['prompt_owner_type'] ?? null,
            'prompt_owner_id' => $snapshotVariables['prompt_owner_id'] ?? null,
            'hook_key' => $snapshotVariables['hook_key'] ?? $step['hook_key'] ?? null,
            'workflow_node_title' => $snapshotVariables['workflow_node_title']
                ?? $step['title']
                ?? $step['prompt_name']
                ?? null,
            'execution_role' => $snapshotVariables['execution_role']
                ?? $step['execution_role']
                ?? null,
            'strategy_override' => $strategyOverride,
            'strategy_resolved' => $strategyResolved,
            'strategy_source' => $strategySource,
            'requested_model' => $attribution->requestedModel,
            'candidate_model' => $attribution->candidateModel,
            'actual_provider_model' => $attribution->actualProviderModel,
            'model_source' => $modelSource,
            'is_free_candidate' => $isFreeCandidate,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $sourceTypeRaw = trim((string) (
            $debug['article_writing_source_type']
            ?? $debug['source_type']
            ?? ''
        ));
        $sourceBadge = match ($sourceTypeRaw) {
            'outline' => 'Source: Outline',
            'existing_article' => 'Source: Existing article',
            'brief' => 'Source: Brief',
            default => null,
        };

        $ownerTypeRaw = trim((string) ($debug['prompt_owner_type'] ?? ''));
        $ownerBadge = match ($ownerTypeRaw) {
            'settings_binding' => 'Owner: Settings',
            'workflow_node' => 'Owner: Workflow',
            default => null,
        };

        $executionType = strtolower(trim((string) ($step['execution_type'] ?? '')));
        if ($executionType === '') {
            $executionType = 'first';
        }
        $executionTypeLabel = match ($executionType) {
            'rerun' => 'Chạy lại',
            'retry' => 'Thử lại',
            default => 'Lần chạy đầu',
        };

        $persistStatus = strtolower(trim((string) ($step['persist_status'] ?? '')));
        $rawStatus = strtolower(trim((string) ($step['status'] ?? $result?->status ?? '')));
        $uiStatus = match (true) {
            $persistStatus === 'ignored_stale' => 'Bỏ qua vì bài đã thay đổi',
            $rawStatus === 'blocked' || $persistStatus === 'blocked' => 'Bị chặn do bước trước lỗi',
            $historyRole === 'assemble' && in_array($rawStatus, ['pending', 'not_run', ''], true) => 'Chưa chạy',
            in_array($rawStatus, ['pending', 'processing', 'running'], true) => 'Đang chạy',
            in_array($rawStatus, ['failed', 'error'], true) => 'Lỗi',
            in_array($rawStatus, ['success', 'completed'], true) => 'Thành công',
            default => trim((string) ($step['status'] ?? $result?->status ?? '')),
        };

        $presentationState = null;
        $splitProgress = null;
        $resumeHint = null;
        $ctaLabel = null;
        $technicalMessage = null;
        if (($isSectionedFreeParent || $historyRole === 'orchestrator') && $result instanceof PromptResult) {
            $progress = (new SplitExecutionProgressResolver())->fromPromptResult($result);
            $splitProgress = $progress->toArray();
            $presentationState = $splitProgress['presentation_state'];
            $uiStatus = (string) ($splitProgress['presentation_label'] ?? $uiStatus);
            $technicalMessage = trim((string) ($step['message'] ?? $result->error_message ?? ''));
            $summary = trim((string) ($splitProgress['summary'] ?? ''));
            if ($summary !== '') {
                // Prefer progress summary; keep technical failure text separately.
                $step['message'] = $summary;
            }
            $resumeHint = (string) ($splitProgress['resume_hint'] ?? '');
            $ctaLabel = $splitProgress['cta_label'] ?? null;
        }

        $versionLabel = $result?->promptVersion instanceof PromptVersion
            ? (string) $result->promptVersion->version_label
            : null;
        $apiAttemptCount = 0;
        foreach ($routingAttempts as $attemptRow) {
            if (is_array($attemptRow) && ! empty($attemptRow['attempted'])) {
                $apiAttemptCount++;
            } elseif (is_array($attemptRow)) {
                $ar = strtolower((string) ($attemptRow['result'] ?? ''));
                if (in_array($ar, ['success', 'failed'], true)) {
                    $apiAttemptCount++;
                }
            }
        }

        return [
            'key' => $result !== null
                ? 'result-'.$result->id
                : sprintf('run-%d-task-%d-step-%d', $runId, $taskId, $index),
            'result_id' => $result?->id,
            'prompt_id' => (int) ($step['prompt_id'] ?? $result?->prompt_id ?? 0),
            'prompt_version_id' => $result?->prompt_version_id ? (int) $result->prompt_version_id : null,
            'prompt_version_label' => $versionLabel,
            'type' => $displayType,
            'prompt_name' => $name,
            'prompt' => '',
            'result' => '',
            'has_prompt_version' => $versionLabel !== null && $versionLabel !== '',
            'compiled_prompt_hash' => $result?->compiled_prompt_hash,
            'api_attempt_count' => $apiAttemptCount,
            'status' => $rawStatus,
            'status_label' => $uiStatus,
            'presentation_state' => $presentationState,
            'split_progress' => $splitProgress,
            'resume_hint' => ($resumeHint !== null && $resumeHint !== '') ? $resumeHint : null,
            'cta_label' => is_string($ctaLabel) && $ctaLabel !== '' ? $ctaLabel : null,
            'technical_message' => ($technicalMessage !== null && $technicalMessage !== ''
                && $technicalMessage !== trim((string) ($step['message'] ?? '')))
                ? $technicalMessage
                : null,
            'execution_type' => $executionType,
            'execution_type_label' => $executionTypeLabel,
            'message' => trim((string) ($step['message'] ?? $result?->error_message ?? '')),
            'model' => $primaryModel,
            'render_model' => $renderModel,
            'planner_model' => $plannerModel,
            'requested_model' => $attribution->requestedModel,
            'candidate_model' => $attribution->candidateModel,
            'actual_provider_model' => $attribution->actualProviderModel,
            'model_source' => $modelSource,
            'is_free_candidate' => $isFreeCandidate,
            'provider' => $attribution->provider,
            'connection_id' => $attribution->connectionId,
            'routing_attempts' => $routingAttempts !== [] ? $routingAttempts : null,
            'routing_plan' => is_array($tokenUsage['routing']['routing_plan'] ?? null)
                ? $tokenUsage['routing']['routing_plan']
                : null,
            'routing_mode' => is_string($tokenUsage['routing']['routing_mode'] ?? null)
                ? $tokenUsage['routing']['routing_mode']
                : null,
            'correlation_id' => is_string($tokenUsage['routing']['correlation_id'] ?? null)
                ? $tokenUsage['routing']['correlation_id']
                : ($debug['correlation_id'] ?? null),
            'failure_category' => $result?->failure_category
                ?? (is_array($tokenUsage['normalized_failure'] ?? null)
                    ? ($tokenUsage['normalized_failure']['category'] ?? null)
                    : null),
            'failure_code' => $result?->failure_code
                ?? (is_array($tokenUsage['normalized_failure'] ?? null)
                    ? ($tokenUsage['normalized_failure']['code'] ?? $tokenUsage['normalized_failure']['failure_code'] ?? null)
                    : null),
            'normalized_failure' => is_array($tokenUsage['normalized_failure'] ?? null)
                ? $tokenUsage['normalized_failure']
                : null,
            'validation_contract' => is_string($tokenUsage['validation_contract'] ?? null)
                ? $tokenUsage['validation_contract']
                : ($debug['validation_contract'] ?? null),
            'validators_applied' => is_array($tokenUsage['validators_applied'] ?? null)
                ? $tokenUsage['validators_applied']
                : ($debug['validators_applied'] ?? null),
            'canonical_prompt_key' => $result?->canonical_prompt_key
                ?? $debug['hook_key']
                ?? $debug['canonical_prompt_key']
                ?? null,
            'stage' => $result?->stage
                ?? $debug['stage']
                ?? $debug['execution_role']
                ?? $debug['hook_key']
                ?? null,
            'token_usage' => $tokenUsage !== [] ? $tokenUsage : null,
            'strategy_override' => $strategyOverride,
            'strategy_resolved' => $strategyResolved,
            'strategy_source' => $strategySource,
            'strategy_override_label' => $strategyOverrideLabel,
            'generation_strategy' => $strategyResolved,
            'generation_shape' => $strategyResolved === 'multiple_pass' ? 'sectioned' : (
                in_array($strategyResolved, ['single_pass', 'sectioned'], true) ? $strategyResolved : null
            ),
            'generation_shape_source' => $generationShapeSource !== '' ? $generationShapeSource : $strategySource,
            'shape_decision_logical_model' => $shapeDecisionLogical !== '' ? $shapeDecisionLogical : null,
            'shape_decision_physical_route' => $shapeDecisionPhysical !== '' ? $shapeDecisionPhysical : null,
            'shape_decision_provider' => $shapeDecisionProvider !== '' ? $shapeDecisionProvider : null,
            'shape_decision_connection_name' => $shapeDecisionConnection !== '' ? $shapeDecisionConnection : null,
            'shape_decision_cost_class' => $shapeDecisionCostClass !== '' ? $shapeDecisionCostClass : null,
            'requested_generation_mode' => $requestedGenerationMode !== '' ? $requestedGenerationMode : null,
            'effective_cost_policy' => $effectiveCostPolicy !== '' ? $effectiveCostPolicy : null,
            'validation_model' => $validationModel,
            'workflow_execution_mode' => $workflowMode,
            'candidate_count' => $snapshot['candidate_count'] ?? null,
            'winner_score' => $snapshot['winner_score'] ?? null,
            'validation_passed' => $snapshot['validation_passed'] ?? null,
            'ran_at' => $result?->started_at ?? $result?->created_at ?? ($step['run_item_created_at'] ?? null),
            'variables' => $debug !== [] ? $debug : null,
            'source_badge' => $sourceBadge,
            'owner_badge' => $ownerBadge,
            'prompt_owner_type' => $ownerTypeRaw !== '' ? $ownerTypeRaw : null,
            'prompt_owner_id' => $debug['prompt_owner_id'] ?? null,
            'hook_key' => $debug['hook_key'] ?? null,
            'workflow_node_title' => $debug['workflow_node_title'] ?? null,
            'execution_role' => $debug['execution_role'] ?? null,
            'outline_subtask' => $this->trimmedOrNull($step['outline_subtask'] ?? $snapshot['outline_subtask'] ?? null),
            'execution_sequence' => isset($step['execution_sequence']) && is_numeric($step['execution_sequence'])
                ? (int) $step['execution_sequence']
                : null,
            'history_role' => $historyRole !== '' ? $historyRole : null,
            'ai_call' => $aiCall,
            'exact_prompt_available' => $exactPromptAvailable,
            'final_output_authority' => (bool) ($step['final_output_authority'] ?? $isSectionedFreeParent),
            'mode' => $this->trimmedOrNull($step['mode'] ?? null),
            'parent_prompt_result_id' => isset($step['parent_prompt_result_id'])
                ? (int) $step['parent_prompt_result_id']
                : (isset($snapshot['parent_prompt_result_id']) ? (int) $snapshot['parent_prompt_result_id'] : null),
            'section_id' => $this->trimmedOrNull($snapshot['section_id'] ?? $step['section_id'] ?? null),
            'section_order' => isset($snapshot['section_order']) ? (int) $snapshot['section_order'] : null,
            'section_count' => isset($snapshot['section_count']) ? (int) $snapshot['section_count'] : (
                isset($step['child_count']) ? (int) $step['child_count'] : null
            ),
            'child_count' => isset($step['child_count']) ? (int) $step['child_count'] : null,
            'children' => [],
            'article_length' => $debug['article_length'] ?? null,
            'actual_word_count' => $debug['actual_word_count'] ?? null,
            'minimum_acceptable_words' => $debug['minimum_acceptable_words'] ?? null,
            'target_article_length' => $debug['target_article_length'] ?? null,
            'length_validation_result' => $debug['length_validation_result'] ?? null,
            'article_writing_source_type' => $sourceTypeRaw !== '' ? $sourceTypeRaw : null,
            'article_generation_source' => $debug['article_generation_source'] ?? null,
            'source_run_id' => $debug['source_run_id'] ?? null,
            'source_run_item_id' => $debug['source_run_item_id'] ?? null,
            'outline_marker_found' => $debug['outline_marker_found'] ?? null,
            'writing_instructions_marker_found' => $debug['writing_instructions_marker_found'] ?? null,
            'artifact_version' => $debug['artifact_version'] ?? null,
            // Article AI History application layer — Article AI History reads these
            // to build stable artifact refs and fail-closed classification.
            'artifact_type' => $this->trimmedOrNull($step['artifact_type'] ?? null),
            'outline_markdown' => $this->trimmedOrNull($step['outline_markdown'] ?? null),
            'persists_as_outline' => (bool) ($step['persists_as_outline'] ?? false),
            'run_item_id' => isset($step['run_item_id']) && $step['run_item_id'] !== null ? (int) $step['run_item_id'] : null,
            'step_index' => $index,
            'attempt' => isset($step['attempt']) && $step['attempt'] !== null ? (int) $step['attempt'] : null,
        ];
    }

    private function promptResultHotQuery(): Builder
    {
        $query = PromptResult::query();
        $schema = Schema::connection((new PromptResult())->getConnectionName());
        $available = array_values(array_filter(
            PromptResult::HOT_COLUMNS,
            static fn (string $column): bool => $column === 'id' || $schema->hasColumn('prompt_results', $column),
        ));
        $query->select($available);

        $with = ['prompt:id,name,hook_key'];
        if ($schema->hasTable('prompt_versions')) {
            $with[] = 'promptVersion:id,prompt_id,version_label,created_at';
        }
        if ($schema->hasTable('prompt_result_routing_attempts')) {
            $with[] = 'routingAttempts';
        }

        return $query->with($with);
    }

    /**
     * @param  array<string, mixed>  $tokenUsage
     * @return list<array<string, mixed>>
     */
    private function routingAttemptsForResult(?PromptResult $result, array $tokenUsage): array
    {
        if ($result instanceof PromptResult
            && $result->relationLoaded('routingAttempts')
            && $result->routingAttempts->isNotEmpty()
        ) {
            return $result->routingAttempts
                ->map(static function (PromptResultRoutingAttempt $row): array {
                    $raw = is_array($row->raw) ? $row->raw : [];

                    return $raw !== [] ? $raw : [
                        'attempt' => $row->sequence,
                        'sequence' => $row->sequence,
                        'logical_model' => $row->logical_model,
                        'physical_route' => $row->physical_route,
                        'provider' => $row->provider,
                        'connection_id' => $row->connection_id,
                        'connection_name' => $row->connection_name,
                        'model' => $row->provider_model,
                        'actual_provider_model' => $row->provider_model,
                        'cost_class' => $row->cost_class,
                        'result' => strtolower((string) ($row->state ?? '')),
                        'status' => $row->state,
                        'attempted' => $row->attempted,
                        'skip_reason' => $row->skip_reason,
                        'http_status' => $row->http_status,
                        'failure_class' => $row->failure_code,
                        'failure_category' => $row->failure_category,
                        'failure_scope' => $row->failure_scope,
                        'health_mutation' => $row->health_mutation,
                        'duration_ms' => $row->duration_ms,
                    ];
                })
                ->all();
        }

        if (is_array($tokenUsage['routing']['routing_attempts'] ?? null)) {
            return $tokenUsage['routing']['routing_attempts'];
        }
        if (is_array($tokenUsage['routing_attempts'] ?? null)) {
            return $tokenUsage['routing_attempts'];
        }

        return [];
    }

    private function trimmedOrNull(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function isHiddenWorkflowStep(array $step): bool
    {
        $type = strtolower(trim((string) ($step['type'] ?? '')));
        if (in_array($type, self::HIDDEN_STEP_TYPES, true)) {
            return true;
        }

        $name = strtolower(trim((string) ($step['prompt_name'] ?? $step['title'] ?? '')));

        return in_array($name, self::HIDDEN_STEP_TYPES, true);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isHiddenPromptItem(array $item): bool
    {
        $type = strtolower(trim((string) ($item['type'] ?? '')));
        if (in_array($type, self::HIDDEN_STEP_TYPES, true)) {
            return true;
        }

        $name = strtolower(trim((string) ($item['prompt_name'] ?? '')));

        return in_array($name, self::HIDDEN_STEP_TYPES, true);
    }

    /**
     * Rebuild orchestrator presentation from shared SplitExecutionProgress SSOT
     * (same read-model Resume planner uses).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function applyOrchestratorSplitPresentation(array $item, ?PromptResult $parent): array
    {
        $children = is_array($item['children'] ?? null) ? $item['children'] : [];
        $childRows = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                continue;
            }
            if (($child['history_role'] ?? '') === 'assemble') {
                continue;
            }
            $childRows[] = [
                'status' => (string) ($child['status'] ?? ''),
                'section_id' => (string) ($child['section_id'] ?? ''),
                'section_order' => (int) ($child['section_order'] ?? 0),
                'prompt_name' => (string) ($child['prompt_name'] ?? ''),
            ];
        }

        $snapshot = $parent instanceof PromptResult && is_array($parent->input_snapshot)
            ? $parent->input_snapshot
            : [];
        $usage = $parent instanceof PromptResult && is_array($parent->token_usage)
            ? $parent->token_usage
            : [];

        $progress = (new SplitExecutionProgressResolver())->fromOrchestratorPayload(
            $snapshot,
            $usage,
            $childRows,
            (string) ($item['status'] ?? ($parent?->status ?? '')),
        );
        $arr = $progress->toArray();

        $technical = trim((string) ($item['technical_message'] ?? $item['message'] ?? ''));
        $item['split_progress'] = $arr;
        $item['presentation_state'] = $arr['presentation_state'];
        $item['status_label'] = (string) ($arr['presentation_label'] ?? $item['status_label']);
        $item['message'] = (string) ($arr['summary'] ?? $item['message']);
        $item['resume_hint'] = ($arr['resume_hint'] ?? '') !== '' ? $arr['resume_hint'] : null;
        $item['cta_label'] = $arr['cta_label'] ?? null;
        if ($technical !== '' && $technical !== (string) $item['message']) {
            $item['technical_message'] = $technical;
        }

        $assembleStatus = (string) ($arr['assemble_status'] ?? 'not_run');
        foreach ($children as $index => $child) {
            if (! is_array($child) || ($child['history_role'] ?? '') !== 'assemble') {
                continue;
            }
            $children[$index]['status'] = match ($assembleStatus) {
                'success' => 'completed',
                'failed' => 'failed',
                'running' => 'running',
                default => 'pending',
            };
            $children[$index]['status_label'] = match ($assembleStatus) {
                'success' => 'Thành công',
                'failed' => 'Lỗi',
                'running' => 'Đang chạy',
                default => 'Chưa chạy',
            };
            $children[$index]['presentation_state'] = $assembleStatus === 'not_run' ? 'pending' : $assembleStatus;
            $children[$index]['message'] = in_array($assembleStatus, ['not_run', 'pending'], true)
                ? 'Assemble chưa chạy'
                : ($child['message'] ?? null);
        }
        $item['children'] = $children;
        $sectionOnly = array_values(array_filter(
            $children,
            static fn (array $c): bool => ($c['history_role'] ?? '') !== 'assemble',
        ));
        $item['child_count'] = count($sectionOnly);

        return $item;
    }

    /**
     * Pull sectioned_free child ids / strategy from parent PromptResult when steps omit them.
     *
     * @param  array<string, mixed>  $step
     * @param  Collection<int, PromptResult>  $results
     * @return array<string, mixed>
     */
    private function enrichStepFromParentPromptResult(array $step, Collection $results): array
    {
        $resultId = (int) ($step['result_id'] ?? 0);
        if ($resultId <= 0) {
            return $step;
        }

        $parent = $results->get($resultId);
        if (! $parent instanceof PromptResult) {
            return $step;
        }

        $snap = is_array($parent->input_snapshot) ? $parent->input_snapshot : [];
        $childIds = array_values(array_filter(
            array_map('intval', is_array($snap['child_prompt_result_ids'] ?? null) ? $snap['child_prompt_result_ids'] : []),
            static fn (int $id): bool => $id > 0,
        ));

        // Reader-only: also discover section children that point at this parent.
        foreach ($this->discoverSectionChildIdsForParent($resultId, $results) as $discoveredId) {
            if (! in_array($discoveredId, $childIds, true)) {
                $childIds[] = $discoveredId;
            }
        }

        if ($childIds !== []) {
            $existing = array_values(array_filter(
                array_map('intval', is_array($step['child_prompt_result_ids'] ?? null) ? $step['child_prompt_result_ids'] : []),
                static fn (int $id): bool => $id > 0,
            ));
            if ($existing === []) {
                $step['child_prompt_result_ids'] = $childIds;
            } else {
                $step['child_prompt_result_ids'] = array_values(array_unique(array_merge($existing, $childIds)));
            }

            $promptIds = array_values(array_filter(
                array_map('intval', is_array($step['prompt_result_ids'] ?? null) ? $step['prompt_result_ids'] : []),
                static fn (int $id): bool => $id > 0,
            ));
            if ($promptIds === [] || (count($promptIds) === 1 && $promptIds[0] === $resultId)) {
                $step['prompt_result_ids'] = array_values(array_unique(array_merge([$resultId], $childIds)));
            }
        }

        if (! empty($snap['sectioned_free_orchestrator'])
            || in_array(strtolower(trim((string) ($snap['generation_strategy'] ?? ''))), ['sectioned_free', 'sectioned'], true)
            || in_array(strtolower(trim((string) ($snap['strategy_resolved'] ?? ''))), ['sectioned_free', 'sectioned'], true)
            || in_array(strtolower(trim((string) ($snap['generation_shape'] ?? ''))), ['sectioned_free', 'sectioned'], true)
        ) {
            if (trim((string) ($step['generation_strategy'] ?? '')) === '') {
                $step['generation_strategy'] = 'sectioned';
            }
            if (trim((string) ($step['generation_shape'] ?? '')) === '') {
                $step['generation_shape'] = 'sectioned';
            }
            if (trim((string) ($step['execution_source'] ?? '')) === '') {
                $step['execution_source'] = 'sectioned_orchestrator';
            }
        }

        foreach (['strategy_override', 'strategy_resolved', 'strategy_source', 'generation_strategy'] as $key) {
            if (array_key_exists($key, $snap) && trim((string) ($step[$key] ?? '')) === '' && $snap[$key] !== null && $snap[$key] !== '') {
                $step[$key] = $snap[$key];
            }
        }
        if (array_key_exists('strategy_override', $snap) && ! array_key_exists('strategy_override', $step)) {
            $step['strategy_override'] = $snap['strategy_override'];
        }

        return $step;
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function isSectionedFreeHistoryStep(array $step): bool
    {
        $source = (string) ($step['execution_source'] ?? '');
        if (in_array($source, ['sectioned_free_orchestrator', 'sectioned_orchestrator'], true)) {
            return true;
        }

        $strategy = strtolower(trim((string) ($step['generation_strategy'] ?? $step['generation_shape'] ?? '')));
        if (in_array($strategy, ['sectioned_free', 'sectioned'], true)) {
            return true;
        }

        $childIds = is_array($step['child_prompt_result_ids'] ?? null)
            ? $step['child_prompt_result_ids']
            : [];
        if ($childIds !== []) {
            return true;
        }

        // Content generate with many prompt_result_ids and no outline/vocab split markers.
        $outlineId = (int) ($step['outline_result_id'] ?? 0);
        $vocabId = (int) ($step['vocabulary_result_id'] ?? 0);
        if ($outlineId > 0 || $vocabId > 0) {
            return false;
        }
        if (in_array($source, ['split_outline_vocabulary'], true)) {
            return false;
        }
        if (str_contains(strtolower((string) ($step['hook_key'] ?? '')), 'outline')) {
            return false;
        }

        $ids = array_values(array_filter(
            is_array($step['prompt_result_ids'] ?? null) ? $step['prompt_result_ids'] : [],
            static fn (mixed $id): bool => (int) $id > 0,
        ));
        $hook = strtolower(trim((string) ($step['hook_key'] ?? '')));

        return count($ids) > 1 && str_contains($hook, 'article.content.');
    }

    /**
     * Group failed/retry PromptResults under the selected successful section card.
     *
     * @param  Collection<int, PromptResult>  $results
     * @param  array<int, true>  $seenResultIds
     * @return list<array<string, mixed>>
     */
    private function sectionAttemptChildren(
        PromptResult $selected,
        int $parentPromptResultId,
        Collection $results,
        int $runId,
        int $taskId,
        array &$seenResultIds,
    ): array {
        $selectedSnap = is_array($selected->input_snapshot) ? $selected->input_snapshot : [];
        $sectionId = trim((string) ($selectedSnap['section_id'] ?? ''));
        if ($sectionId === '') {
            return [];
        }

        $parentId = $parentPromptResultId > 0
            ? $parentPromptResultId
            : (int) ($selectedSnap['parent_prompt_result_id'] ?? 0);

        $attempts = [];
        foreach ($results as $candidate) {
            if (! $candidate instanceof PromptResult) {
                continue;
            }
            $snap = is_array($candidate->input_snapshot) ? $candidate->input_snapshot : [];
            if (empty($snap['sectioned_free_section'])) {
                continue;
            }
            if (trim((string) ($snap['section_id'] ?? '')) !== $sectionId) {
                continue;
            }
            $candParent = (int) ($snap['parent_prompt_result_id'] ?? 0);
            if ($parentId > 0 && $candParent > 0 && $candParent !== $parentId) {
                continue;
            }
            $attempts[] = $candidate;
            $seenResultIds[(int) $candidate->id] = true;
        }

        usort($attempts, static function (PromptResult $a, PromptResult $b): int {
            $sa = is_array($a->input_snapshot) ? $a->input_snapshot : [];
            $sb = is_array($b->input_snapshot) ? $b->input_snapshot : [];
            $aa = (int) ($sa['attempt'] ?? $sa['attempt_number'] ?? $a->retry_attempt ?? 0);
            $bb = (int) ($sb['attempt'] ?? $sb['attempt_number'] ?? $b->retry_attempt ?? 0);
            if ($aa !== $bb) {
                return $aa <=> $bb;
            }

            return (int) $a->id <=> (int) $b->id;
        });

        if (count($attempts) <= 1) {
            return [];
        }

        $rows = [];
        foreach ($attempts as $index => $attempt) {
            $snap = is_array($attempt->input_snapshot) ? $attempt->input_snapshot : [];
            $attemptNo = (int) ($snap['attempt'] ?? $snap['attempt_number'] ?? $index + 1);
            $rows[] = $this->normalizePromptItem(
                [
                    'type' => 'provider_call',
                    'history_role' => 'provider_attempt',
                    'ai_call' => true,
                    'title' => sprintf('Attempt %d', max(1, $attemptNo)),
                    'prompt_name' => sprintf('Attempt %d', max(1, $attemptNo)),
                    'status' => (string) $attempt->status,
                    'result_id' => (int) $attempt->id,
                    'hook_key' => 'article.content.section.generate',
                    'outline_subtask' => 'section_attempt',
                    'execution_source' => 'sectioned_free_section_attempt',
                    'attempt' => $attemptNo,
                    'parent_prompt_result_id' => $parentId > 0 ? $parentId : null,
                ],
                $attempt,
                $runId,
                $taskId,
                $index,
            );
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $step
     * @return list<array<string, mixed>>
     */
    private function expandSectionedFreeChildSteps(array $step, ?Collection $results = null): array
    {
        $parentId = (int) ($step['result_id'] ?? 0);
        $childIds = [];
        foreach (is_array($step['child_prompt_result_ids'] ?? null) ? $step['child_prompt_result_ids'] : [] as $rid) {
            $id = (int) $rid;
            if ($id > 0 && $id !== $parentId) {
                $childIds[] = $id;
            }
        }
        if ($childIds === []) {
            foreach (is_array($step['prompt_result_ids'] ?? null) ? $step['prompt_result_ids'] : [] as $rid) {
                $id = (int) $rid;
                if ($id > 0 && $id !== $parentId) {
                    $childIds[] = $id;
                }
            }
        }
        if ($results instanceof Collection && $parentId > 0) {
            foreach ($this->discoverSectionChildIdsForParent($parentId, $results) as $discoveredId) {
                if ($discoveredId !== $parentId && ! in_array($discoveredId, $childIds, true)) {
                    $childIds[] = $discoveredId;
                }
            }
        }
        $childIds = array_values(array_unique($childIds));

        $baseTitle = trim((string) ($step['title'] ?? $step['prompt_name'] ?? 'Viết bài'));
        $baseTitle = preg_replace('/\s*[—-]\s*(Outline|Vocabulary|Sectioned free.*|MULTIPLE_PASS.*)\s*$/iu', '', $baseTitle) ?? $baseTitle;

        // History display only: preserve old sectioned_free labels; new parents use sectioned.
        $parentStrategy = strtolower(trim((string) ($step['generation_strategy'] ?? $step['generation_shape'] ?? '')));
        $displayStrategy = in_array($parentStrategy, ['sectioned_free', 'sectioned'], true)
            ? $parentStrategy
            : 'sectioned';

        $sectionChildren = [];
        $seq = 10;
        foreach ($childIds as $resultId) {
            $sectionChildren[] = [
                'type' => 'provider_call',
                'history_role' => 'provider_call',
                'ai_call' => true,
                'exact_prompt_available' => true,
                'title' => $baseTitle.' — Section',
                'prompt_name' => $baseTitle.' — Section',
                'status' => (string) ($step['status'] ?? ''),
                'message' => null,
                'result_id' => $resultId,
                'prompt_id' => $step['prompt_id'] ?? null,
                'hook_key' => 'article.content.section.generate',
                'outline_subtask' => 'section',
                'execution_sequence' => $seq++,
                'execution_source' => 'sectioned_free_section',
                'generation_strategy' => $displayStrategy,
                'artifact_type' => null,
                'outline_markdown' => null,
                'persists_as_outline' => false,
                'prompt_result_ids' => [$resultId],
                'child_prompt_result_ids' => [],
                'parent_prompt_result_id' => $parentId > 0 ? $parentId : null,
                'node_id' => $step['node_id'] ?? null,
                'execution_type' => $step['execution_type'] ?? null,
                'persist_status' => $step['persist_status'] ?? null,
                'attempt' => $step['attempt'] ?? null,
                'run_item_id' => $step['run_item_id'] ?? null,
                'output' => null,
            ];
        }

        $assembleSeq = $seq;
        $parentStatus = strtolower(trim((string) ($step['status'] ?? '')));
        $parentFailed = in_array($parentStatus, ['failed', 'error'], true);
        $sectionChildren[] = [
            'type' => 'assemble',
            'history_role' => 'assemble',
            'ai_call' => false,
            'mode' => 'deterministic_concat',
            'title' => $baseTitle.' — Assemble',
            'prompt_name' => $baseTitle.' — Assemble',
            // Parent FAILED must not paint Assemble as SUCCESS/FAILED — it simply did not run.
            'status' => $parentFailed ? 'pending' : (string) ($step['status'] ?? 'completed'),
            'message' => $parentFailed ? 'Assemble chưa chạy' : null,
            'result_id' => null,
            'prompt_id' => $step['prompt_id'] ?? null,
            'hook_key' => (string) ($step['hook_key'] ?? 'article.content.generate'),
            'outline_subtask' => 'assemble',
            'execution_sequence' => $assembleSeq,
            'execution_source' => 'sectioned_free_assemble',
            'generation_strategy' => $displayStrategy,
            'artifact_type' => null,
            'outline_markdown' => null,
            'persists_as_outline' => false,
            'prompt_result_ids' => [],
            'child_prompt_result_ids' => [],
            'parent_prompt_result_id' => $parentId > 0 ? $parentId : null,
            'node_id' => $step['node_id'] ?? null,
            'execution_type' => $step['execution_type'] ?? null,
            'persist_status' => $step['persist_status'] ?? null,
            'attempt' => $step['attempt'] ?? null,
            'run_item_id' => $step['run_item_id'] ?? null,
            'output' => $step['output'] ?? null,
            'child_count' => count($childIds),
        ];

        if ($parentId <= 0 && $childIds === []) {
            if (! isset($step['execution_sequence'])) {
                $step['execution_sequence'] = 10;
            }

            return [$step];
        }

        return [[
            ...$step,
            'type' => 'orchestrator',
            'history_role' => 'orchestrator',
            'ai_call' => false,
            'final_output_authority' => true,
            'title' => $baseTitle.' — MULTIPLE_PASS',
            'prompt_name' => $baseTitle.' — MULTIPLE_PASS',
            'result_id' => $parentId > 0 ? $parentId : ($step['result_id'] ?? null),
            'outline_subtask' => 'sectioned_free_parent',
            'execution_sequence' => 1,
            'hook_key' => (string) ($step['hook_key'] ?? 'article.content.generate'),
            'artifact_type' => null,
            'outline_markdown' => null,
            'persists_as_outline' => false,
            'generation_strategy' => $displayStrategy,
            'prompt_result_ids' => $parentId > 0 ? [$parentId] : [],
            'child_prompt_result_ids' => $childIds,
            'child_steps' => $sectionChildren,
            'child_count' => count($childIds),
            'output' => $step['output'] ?? null,
        ]];
    }

    /**
     * Expand aggregate outline+vocabulary split steps into child cards so
     * Outline never displays Vocabulary errors (and vice versa).
     * Also expands sectioned_free parent + section PromptResults.
     *
     * @param  array<string, mixed>  $step
     * @param  Collection<int, PromptResult>|null  $results
     * @return list<array<string, mixed>>
     */
    private function expandSplitChildSteps(array $step, ?Collection $results = null): array
    {
        if ($this->isSectionedFreeHistoryStep($step)) {
            return $this->expandSectionedFreeChildSteps($step, $results);
        }

        $outlineId = (int) ($step['outline_result_id'] ?? 0);
        $vocabId = (int) ($step['vocabulary_result_id'] ?? 0);
        $ids = array_values(array_filter(
            is_array($step['prompt_result_ids'] ?? null) ? $step['prompt_result_ids'] : [],
            static fn (mixed $id): bool => (int) $id > 0,
        ));

        $isSplit = $outlineId > 0
            || $vocabId > 0
            || in_array((string) ($step['execution_source'] ?? ''), ['split_outline_vocabulary'], true)
            || str_contains(strtolower((string) ($step['hook_key'] ?? '')), 'outline.structure');

        if (! $isSplit) {
            // Standalone section writing rows are never expanded as their own top-level group here;
            // canonicalizeSectionedWritingLayout nests or hides them under a valid parent.
            if (! isset($step['execution_sequence'])) {
                $step['execution_sequence'] = 10;
            }

            return [$step];
        }

        if ($outlineId <= 0 && $vocabId <= 0 && count($ids) >= 2) {
            $outlineId = (int) $ids[0];
            $vocabId = (int) $ids[1];
        }

        $primaryId = (int) ($step['result_id'] ?? 0);
        $outlineSubtask = strtolower(trim((string) ($step['outline_subtask'] ?? '')));
        $aggregateMessage = trim((string) ($step['message'] ?? ''));
        $vocabFailed = $outlineSubtask === 'vocabulary_failed'
            || str_contains(strtolower($aggregateMessage), 'vocabulary');

        // Legacy bug: vocab fail stored outline_result_id=result_id and left vocabulary_result_id null.
        if ($vocabId <= 0 && $vocabFailed && $primaryId > 0 && $primaryId !== $outlineId) {
            $vocabId = $primaryId;
        }
        if ($outlineId <= 0 && $vocabFailed && $primaryId > 0 && count($ids) === 1) {
            // Only one id and vocab failed → that id is usually outline success in older payloads.
            $outlineId = $primaryId;
        }

        $baseTitle = trim((string) ($step['title'] ?? $step['prompt_name'] ?? 'Workflow step'));
        $baseTitle = preg_replace('/\s*[—-]\s*Outline\s*$/u', '', $baseTitle) ?? $baseTitle;
        $children = [];

        if ($outlineId > 0 || ($vocabFailed && trim((string) ($step['outline_status'] ?? '')) === 'completed')) {
            if ($outlineId <= 0) {
                $outlineId = $primaryId;
            }
            $outlineStatus = trim((string) ($step['outline_status'] ?? ''));
            if ($outlineStatus === '') {
                $outlineStatus = $vocabFailed ? 'completed' : (string) ($step['status'] ?? '');
            }
            $outlineMessage = trim((string) ($step['outline_message'] ?? ''));
            if (in_array(strtolower($outlineStatus), ['completed', 'success'], true)) {
                $outlineMessage = '';
            } elseif ($outlineMessage === '' && strtolower($outlineStatus) === 'failed') {
                $msg = $aggregateMessage;
                if (! str_contains(strtolower($msg), 'vocabulary')) {
                    $outlineMessage = $msg;
                }
            } elseif (str_contains(strtolower($outlineMessage), 'vocabulary')) {
                $outlineMessage = '';
            }

            $children[] = array_merge($step, [
                'result_id' => $outlineId > 0 ? $outlineId : null,
                'title' => $baseTitle.' — Outline',
                'prompt_name' => $baseTitle.' — Outline',
                'status' => $outlineStatus !== '' ? $outlineStatus : (string) ($step['status'] ?? ''),
                'message' => $outlineMessage,
                'outline_subtask' => 'outline',
                'execution_sequence' => 1,
                'hook_key' => $step['hook_key'] ?? 'article.outline.structure.generate',
                'artifact_type' => WorkflowArtifactType::ArticleOutline->value,
                'outline_markdown' => $this->trimmedOrNull(
                    is_array($step['sections'] ?? null)
                        ? ($step['sections']['outline'] ?? $step['outline_markdown'] ?? null)
                        : ($step['outline_markdown'] ?? null),
                ),
                'persists_as_outline' => true,
                // Do not inherit combined split output onto outline child display path.
                'output' => null,
            ]);
        }

        if ($vocabId > 0 || $vocabFailed) {
            $vocabStatus = trim((string) ($step['vocabulary_status'] ?? ''));
            if ($vocabStatus === '') {
                $vocabStatus = $vocabFailed ? 'failed' : (string) ($step['status'] ?? '');
            }
            $vocabMessage = trim((string) ($step['vocabulary_message'] ?? ''));
            if ($vocabMessage === '' && strtolower($vocabStatus) === 'failed') {
                $vocabMessage = $aggregateMessage;
            }

            $children[] = array_merge($step, [
                'result_id' => $vocabId > 0 ? $vocabId : null,
                'title' => $baseTitle.' — Vocabulary',
                'prompt_name' => $baseTitle.' — Vocabulary',
                'status' => $vocabStatus !== '' ? $vocabStatus : (string) ($step['status'] ?? ''),
                'message' => $vocabMessage,
                'outline_subtask' => 'vocabulary',
                'execution_sequence' => 2,
                'hook_key' => 'article.vocabulary.generate',
                // CRITICAL: vocabulary must not inherit article_outline typed artifact.
                'artifact_type' => WorkflowArtifactType::ArticleVocabulary->value,
                'outline_markdown' => null,
                'persists_as_outline' => false,
                'output' => null,
            ]);
        }

        if ($children === []) {
            if (! isset($step['execution_sequence'])) {
                $step['execution_sequence'] = 10;
            }

            return [$step];
        }

        return $children;
    }

    /**
     * @param  Collection<int, PromptResult>  $results
     * @return list<int>
     */
    private function discoverSectionChildIdsForParent(int $parentId, Collection $results): array
    {
        if ($parentId <= 0) {
            return [];
        }

        $ids = [];
        foreach ($results as $candidate) {
            if (! $candidate instanceof PromptResult) {
                continue;
            }
            $snap = is_array($candidate->input_snapshot) ? $candidate->input_snapshot : [];
            if ((int) ($snap['parent_prompt_result_id'] ?? 0) !== $parentId) {
                continue;
            }
            if (! $this->snapshotLooksLikeSectionWriting($snap)) {
                continue;
            }
            $cid = (int) $candidate->id;
            if ($cid > 0) {
                $ids[] = $cid;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function snapshotLooksLikeSectionWriting(array $snapshot): bool
    {
        if (! empty($snapshot['sectioned_free_section'])) {
            return true;
        }
        if (trim((string) ($snapshot['section_id'] ?? '')) !== '') {
            return true;
        }
        $hook = strtolower(trim((string) ($snapshot['display_hook_key'] ?? $snapshot['hook_key'] ?? '')));

        return str_contains($hook, 'section.generate');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isSectionWritingHistoryItem(array $item): bool
    {
        if (($item['history_role'] ?? '') === 'assemble') {
            return false;
        }
        if (($item['history_role'] ?? '') === 'orchestrator') {
            return false;
        }

        $hook = strtolower(trim((string) ($item['hook_key'] ?? $item['canonical_prompt_key'] ?? '')));
        if (str_contains($hook, 'article.content.generate') && ! str_contains($hook, 'section')) {
            return false;
        }
        if (str_contains($hook, 'section.generate')) {
            return true;
        }
        if (trim((string) ($item['section_id'] ?? '')) !== '') {
            return true;
        }
        if (($item['outline_subtask'] ?? '') === 'section'
            || ($item['outline_subtask'] ?? '') === 'section_attempt'
            || str_starts_with((string) ($item['outline_subtask'] ?? ''), 'section_')
        ) {
            return true;
        }

        return (int) ($item['parent_prompt_result_id'] ?? 0) > 0
            && str_contains($hook, 'article.content.');
    }

    /**
     * Reader-only: keep ONE canonical sectioned writing layout.
     * Attach section rows under article.content.generate parents; hide unattached legacy sections.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    private function canonicalizeSectionedWritingLayout(array $groups): array
    {
        /** @var array<int, array{group: int, prompt: int}> $topLevelIndex */
        $parentsById = [];
        $nestedChildIds = [];

        foreach ($groups as $gIdx => $group) {
            $prompts = is_array($group['prompts'] ?? null) ? $group['prompts'] : [];
            foreach ($prompts as $pIdx => $prompt) {
                if (! is_array($prompt)) {
                    continue;
                }
                $resultId = (int) ($prompt['result_id'] ?? 0);
                if ($resultId > 0) {
                    $parentsById[$resultId] = ['group' => $gIdx, 'prompt' => $pIdx];
                }
                foreach (is_array($prompt['children'] ?? null) ? $prompt['children'] : [] as $child) {
                    if (! is_array($child)) {
                        continue;
                    }
                    $cid = (int) ($child['result_id'] ?? 0);
                    if ($cid > 0) {
                        $nestedChildIds[$cid] = true;
                    }
                }
                foreach (is_array($prompt['child_prompt_result_ids'] ?? null) ? $prompt['child_prompt_result_ids'] : [] as $cid) {
                    $cid = (int) $cid;
                    if ($cid > 0) {
                        $nestedChildIds[$cid] = true;
                    }
                }
            }
        }

        $hideTopLevel = [];
        $attachToParent = [];

        foreach ($groups as $gIdx => $group) {
            $prompts = is_array($group['prompts'] ?? null) ? $group['prompts'] : [];
            foreach ($prompts as $pIdx => $prompt) {
                if (! is_array($prompt) || ! $this->isSectionWritingHistoryItem($prompt)) {
                    continue;
                }
                $sectionId = (int) ($prompt['result_id'] ?? 0);
                if ($sectionId <= 0) {
                    $hideTopLevel[$gIdx.':'.$pIdx] = true;
                    continue;
                }

                // Already nested under a parent from expand — drop duplicate top-level card.
                if (isset($nestedChildIds[$sectionId])) {
                    $hideTopLevel[$gIdx.':'.$pIdx] = true;
                    continue;
                }

                $parentId = (int) ($prompt['parent_prompt_result_id'] ?? 0);
                if ($parentId <= 0) {
                    // Relation (b): claimed by a parent's child_prompt_result_ids.
                    foreach ($parentsById as $candidateParentId => $loc) {
                        $parentPrompt = $groups[$loc['group']]['prompts'][$loc['prompt']] ?? null;
                        if (! is_array($parentPrompt)) {
                            continue;
                        }
                        $claimed = array_map(
                            'intval',
                            is_array($parentPrompt['child_prompt_result_ids'] ?? null)
                                ? $parentPrompt['child_prompt_result_ids']
                                : [],
                        );
                        if (in_array($sectionId, $claimed, true)) {
                            $parentId = (int) $candidateParentId;
                            break;
                        }
                    }
                }

                if ($parentId > 0 && isset($parentsById[$parentId])) {
                    $attachToParent[$sectionId] = [
                        'parent_id' => $parentId,
                        'section' => $prompt,
                        'from' => ['group' => $gIdx, 'prompt' => $pIdx],
                    ];
                    $hideTopLevel[$gIdx.':'.$pIdx] = true;
                    continue;
                }

                // No valid parent in this history read-model → hide (do not invent parent).
                $hideTopLevel[$gIdx.':'.$pIdx] = true;
            }
        }

        foreach ($attachToParent as $payload) {
            $parentId = (int) $payload['parent_id'];
            $loc = $parentsById[$parentId] ?? null;
            if ($loc === null) {
                continue;
            }
            $parent = &$groups[$loc['group']]['prompts'][$loc['prompt']];
            if (! is_array($parent)) {
                unset($parent);
                continue;
            }

            $children = is_array($parent['children'] ?? null) ? $parent['children'] : [];
            $existingIds = [];
            foreach ($children as $child) {
                if (is_array($child)) {
                    $existingIds[(int) ($child['result_id'] ?? 0)] = true;
                }
            }
            $section = $payload['section'];
            $sid = (int) ($section['result_id'] ?? 0);
            if ($sid > 0 && ! isset($existingIds[$sid])) {
                $assemble = null;
                $withoutAssemble = [];
                foreach ($children as $child) {
                    if (is_array($child) && ($child['history_role'] ?? '') === 'assemble') {
                        $assemble = $child;
                        continue;
                    }
                    $withoutAssemble[] = $child;
                }
                $withoutAssemble[] = $section;
                if ($assemble !== null) {
                    $withoutAssemble[] = $assemble;
                }
                $parent['children'] = $withoutAssemble;
                $parent['child_count'] = count(array_filter(
                    $withoutAssemble,
                    static fn (mixed $c): bool => is_array($c) && ($c['history_role'] ?? '') !== 'assemble',
                ));
                $childIds = array_values(array_filter(array_map(
                    'intval',
                    is_array($parent['child_prompt_result_ids'] ?? null) ? $parent['child_prompt_result_ids'] : [],
                )));
                if (! in_array($sid, $childIds, true)) {
                    $childIds[] = $sid;
                    $parent['child_prompt_result_ids'] = $childIds;
                }
            }
            if (($parent['history_role'] ?? '') !== 'orchestrator'
                && str_contains(strtolower((string) ($parent['hook_key'] ?? '')), 'article.content.generate')
            ) {
                $parent['history_role'] = 'orchestrator';
                $parent['type'] = $parent['type'] ?? 'orchestrator';
                $parent['ai_call'] = false;
                $parent['final_output_authority'] = true;
            }
            unset($parent);
        }

        foreach ($groups as $gIdx => $group) {
            $prompts = is_array($group['prompts'] ?? null) ? $group['prompts'] : [];
            $kept = [];
            foreach ($prompts as $pIdx => $prompt) {
                if (isset($hideTopLevel[$gIdx.':'.$pIdx])) {
                    continue;
                }
                if (is_array($prompt)) {
                    $kept[] = $prompt;
                }
            }
            $groups[$gIdx]['prompts'] = $this->finalizePromptList($kept);
        }

        return array_values(array_filter(
            $groups,
            static fn (array $group): bool => ($group['prompts'] ?? []) !== [],
        ));
    }

    /**
     * Ẩn node hệ thống. Trong cùng run/attempt: ASC theo execution_sequence
     * (Outline → Vocabulary → Writer). Không sort chỉ bằng created_at DESC.
     *
     * @param  list<array<string, mixed>>  $prompts
     * @return list<array<string, mixed>>
     */
    private function finalizePromptList(array $prompts): array
    {
        return collect($prompts)
            ->filter(fn (array $item): bool => ! $this->isHiddenPromptItem($item))
            ->sort(function (array $a, array $b): int {
                $attemptA = (int) ($a['attempt'] ?? 0);
                $attemptB = (int) ($b['attempt'] ?? 0);
                if ($attemptA !== $attemptB) {
                    // Newer attempts first within a run group.
                    return $attemptB <=> $attemptA;
                }

                $seqA = $a['execution_sequence'] ?? null;
                $seqB = $b['execution_sequence'] ?? null;
                $hasSeqA = is_numeric($seqA);
                $hasSeqB = is_numeric($seqB);
                if ($hasSeqA && $hasSeqB && (int) $seqA !== (int) $seqB) {
                    return (int) $seqA <=> (int) $seqB;
                }
                if ($hasSeqA !== $hasSeqB) {
                    return $hasSeqA ? -1 : 1;
                }

                $subOrder = ['outline' => 0, 'vocabulary' => 1];
                $subA = $subOrder[strtolower((string) ($a['outline_subtask'] ?? ''))] ?? 50;
                $subB = $subOrder[strtolower((string) ($b['outline_subtask'] ?? ''))] ?? 50;
                if ($subA !== $subB) {
                    return $subA <=> $subB;
                }

                $stepA = (int) ($a['step_index'] ?? 0);
                $stepB = (int) ($b['step_index'] ?? 0);
                if ($stepA !== $stepB) {
                    return $stepA <=> $stepB;
                }

                // Fallback: oldest first when no explicit sequence.
                $tsA = $a['ran_at']?->getTimestamp() ?? 0;
                $tsB = $b['ran_at']?->getTimestamp() ?? 0;

                return $tsA <=> $tsB;
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $prompts
     */
    private function latestPromptTimestamp(array $prompts): mixed
    {
        $latest = null;
        $latestTs = 0;
        foreach ($prompts as $item) {
            $ranAt = $item['ran_at'] ?? null;
            $ts = is_object($ranAt) && method_exists($ranAt, 'getTimestamp')
                ? (int) $ranAt->getTimestamp()
                : 0;
            if ($ts > $latestTs) {
                $latestTs = $ts;
                $latest = $ranAt;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function isMediaAiHistory(string $displayType, string $source, array $snapshot): bool
    {
        if ($source === 'editor_media_generation' || $displayType === 'Media AI') {
            return true;
        }

        $tools = strtolower(trim((string) ($snapshot['tools'] ?? '')));

        return in_array($tools, ['image', 'image_typography'], true)
            || ! empty($snapshot['direct_image_preview'])
            || filled($snapshot['render_model'] ?? null);
    }

    private function resolveDisplayType(string $type, string $source, string $name): string
    {
        if ($type !== '' && $type !== 'prompt') {
            return $type;
        }

        return match ($source) {
            'editor_media_generation' => 'Media AI',
            'quick_review_workflow' => 'Review AI',
            'workflow_run',
            'workflow_run_failed' => $name !== '' ? $name : 'Prompt AI',
            default => $name !== '' ? $name : 'Prompt AI',
        };
    }
}
