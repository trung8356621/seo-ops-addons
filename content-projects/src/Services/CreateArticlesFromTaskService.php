<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;


use Omnichannel\Addons\ContentProjects\Support\SpecializedWorkflow\FaqOutlineRequestInstruction;
use Omnichannel\Addons\Content\Services\ArticleImproveExecutionService;
use Omnichannel\Addons\Content\Services\ArticleOutlineResolver;
use Omnichannel\Addons\Content\Services\ArticleWritingExecutionService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\Seo\Services\SeoMainDomainService;
use Omnichannel\Addons\ContentProjects\Services\ArticleCreateOriginResolver;
use Omnichannel\Addons\Content\Enums\ArticleWritingExecutionMode;
use Omnichannel\Addons\AiPrompt\Enums\ArticleWritingPromptOwnerType;
use Omnichannel\Addons\AiPrompt\Services\TaskTestInputResolver;
use Omnichannel\Addons\AiPrompt\Services\TaskWorkflowTestRunner;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\ContentProjects\Enums\WorkflowExecutionRole;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\AiPrompt\Models\SeoTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\LocalArticleAssociationGuard;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectCreateGenerationGuard;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionRoleResolver;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionSnapshotBuilder;
use Omnichannel\Addons\Content\Support\ArticleWritingExecutionContext;
use Omnichannel\Addons\Content\Support\ArticleWritingInput;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint;
use Omnichannel\Addons\SearchFoundation\Services\DomainLinkListKeywordSyncService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\ArticleVocabularyFinalizeService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordFocusAttach;
use Omnichannel\Addons\ContentProjects\Support\ProjectTaskOriginVariables;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use App\Models\Site;
use App\System\Workflow\Contracts\SystemWorkflowClient;
use App\System\Workflow\Dto\WorkflowExecutionMode;
use App\System\Workflow\Dto\WorkflowGraphScope;
use App\System\Workflow\Dto\WorkflowRunRequest;
use App\System\Workflow\Dto\WorkflowRunResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class CreateArticlesFromTaskService
{
    private const FAQ_OUTLINE_INPUT_INSTRUCTION = FaqOutlineRequestInstruction::TEXT;

    public function __construct(
        private readonly SeoCreateArticleSettingsService $settings,
        private readonly TaskTestInputResolver $inputResolver,
        private readonly TaskWorkflowTestRunner $workflowRunner,
        private readonly SystemWorkflowClient $workflows,
        private readonly SeoMainDomainService $mainDomain,
        private readonly DomainLinkListKeywordSyncService $linkListSync,
        private readonly ArticleCreateOriginResolver $originResolver,
        private readonly ArticleWritingExecutionService $articleWriting,
        private readonly ArticleImproveExecutionService $articleImprove,
        private readonly WorkflowExecutionRoleResolver $roleResolver,
        private readonly ArticleGenerationInputResolver $outlineResolver,
        private readonly ArticleOutlineResolver $articleOutlinePersist,
        private readonly WorkflowExecutionSnapshotBuilder $workflowSnapshotBuilder,
    ) {}

    /**
     * @return array{created: int, failed: int, messages: list<string>}
     */
    public function runFromKeywords(string $keywordsRaw): array
    {
        $siteId = $this->mainDomain->resolveMainSiteId();
        if ($siteId === null) {
            throw new \InvalidArgumentException(
                'Chưa có miền chính. Vào SEO → Danh sách tên miền → «Đặt làm chính» cho một domain.',
            );
        }

        return $this->runFromKeywordsForSite($keywordsRaw, $siteId);
    }

    /**
     * @return array{created: int, failed: int, messages: list<string>}
     */
    public function runFromKeywordsForSite(string $keywordsRaw, int $siteId): array
    {
        $taskId = $this->settings->getPublishArticleTaskId();
        if ($taskId === null) {
            throw new \InvalidArgumentException(
                'Chưa cấu hình quy trình Đăng bài viết. Vào SEO → Tùy chỉnh để chọn task.',
            );
        }

        $task = SeoTask::query()->find($taskId);
        if ($task === null) {
            throw new \InvalidArgumentException($this->missingPublishWorkflowMessage($taskId));
        }

        if (! $task->is_active) {
            throw new \InvalidArgumentException('Quy trình «'.$task->name.'» đang tắt. Hãy kích hoạt hoặc chọn task khác.');
        }

        $this->assertSiteAccessible($siteId);
        $this->syncDomainLinkListKeywords($siteId);

        $keywords = $this->parseKeywords($keywordsRaw);
        if ($keywords === []) {
            throw new \InvalidArgumentException('Nhập ít nhất một từ khóa.');
        }

        $scope = function (Builder $builder): void {
            if (! SeoAccessControl::shouldScopeToAccountOwner()) {
                return;
            }

            $builder->whereIn(
                'site_id',
                SeoAccessControl::accessibleSitesQuery()->select('id'),
            );
        };

        $created = 0;
        $failed = 0;
        $messages = [];
        $articleIds = [];

        foreach ($keywords as $keyword) {
            try {
                $context = $this->inputResolver->resolve(null, $keyword, $keyword, $scope)
                    ->withProjectTaskType(SeoProjectTask::TYPE_CREATE);
                $context = $this->applyPreOutlineTitleSuggestion($context, $task);
                $result = $this->runArticleWritingForContext(
                    $context,
                    $task,
                    $siteId,
                    $keyword,
                    ArticleWritingExecutionMode::PublishGraph,
                    ArticleWritingSourceType::Outline,
                );

                if (! ($result['success'] ?? false)) {
                    $failed++;
                    $messages[] = '«'.$keyword.'»: '.(string) ($result['message'] ?? 'quy trình lỗi.');

                    continue;
                }

                $created++;
                $articleIds[] = (int) ($result['article_id'] ?? 0);
                $messages[] = '«'.$keyword.'»: đã tạo bài nháp và chạy quy trình.';
            } catch (\Throwable $exception) {
                $failed++;
                $messages[] = '«'.$keyword.'»: '.$exception->getMessage();
            }
        }

        return [
            'created' => $created,
            'failed' => $failed,
            'messages' => $messages,
            'article_ids' => $articleIds,
        ];
    }

    /**
     * Chạy quy trình Đăng bài viết (SEO → Tùy chỉnh) cho một từ khóa trên domain cụ thể.
     *
     * @return array{created: int, failed: int, messages: list<string>, article_ids: list<int>}
     */
    public function runFromSingleKeyword(string $keyword, int $siteId): array
    {
        return $this->runFromKeywordsForSite(trim($keyword), $siteId);
    }

    /**
     * @return array{success: bool, article_id: ?int, message: string, steps: list<array<string, mixed>>}
     */
    /**
     * Step-scoped rerun for CommandBus / RunEngine worker.
     * Outline-only = single outline node; outline+downstream = outline then article;
     * article = content node with existing outline (no outline regen).
     *
     * @return array{success: bool, article_id: ?int, message: string, steps: list<array<string, mixed>>}
     */
    public function runRerunFromStepForContext(
        TaskTestContext $context,
        int $siteId,
        \Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep $fromStep,
        bool $includeDownstream = false,
    ): array {
        $projectType = SeoProjectTask::normalizeType((string) ($context->projectTaskType ?? ''));
        if ($projectType === SeoProjectTask::TYPE_IMPROVE) {
            return $this->runPublishWorkflowForContext($context, $siteId);
        }

        if ($fromStep === \Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep::Article) {
            $taskId = $this->settings->getPublishArticleTaskId();
            if ($taskId === null) {
                throw new \InvalidArgumentException(
                    'Chưa cấu hình quy trình Đăng bài viết. Vào SEO → Cài đặt → Quy trình để chọn task.',
                );
            }
            $task = SeoTask::query()->find($taskId);
            if (! $task instanceof SeoTask) {
                throw new \InvalidArgumentException($this->missingPublishWorkflowMessage($taskId));
            }
            if (! $task->is_active) {
                throw new \InvalidArgumentException('Quy trình «'.$task->name.'» đang tắt.');
            }
            $resolvedSiteId = (int) ($context->siteId ?? $siteId);
            $this->assertSiteAccessible($resolvedSiteId);
            $keyword = ContentProjectItemIdentity::topic(
                isset($context->variables['post_title']) ? (string) $context->variables['post_title'] : null,
                isset($context->variables['focus_keyword']) ? (string) $context->variables['focus_keyword'] : null,
            );
            if ($keyword === '') {
                $keyword = 'rewrite';
            }

            // Explicit step rerun must call AI — never short-circuit on existing body.
            $context = $this->withForcedAiRegenerate($context, $fromStep->value);

            $projectTask = ContentProjectOutlineReviewCheckpoint::resolveProjectTask($context);
            if ($projectTask instanceof SeoProjectTask) {
                ContentProjectOutlineReviewCheckpoint::clearPause($projectTask);
            }

            // Resume / Writing-only: drop any stale outline seed so Content reads the
            // latest persisted Outline (including manual edits saved before Resume).
            $resumeVars = $context->variables;
            unset(
                $resumeVars['article_writing_raw_input'],
                $resumeVars['article_writing_formatted'],
                $resumeVars['direct_publish_outline_markdown'],
                $resumeVars['outline_artifact_hash'],
                $resumeVars['input'],
            );
            $context = $context->withVariables($resumeVars);

            return $this->runArticleWritingForContext(
                $context,
                $task,
                $resolvedSiteId,
                $keyword,
                ArticleWritingExecutionMode::ContentNode,
                ArticleWritingSourceType::Outline,
            );
        }

        if ($includeDownstream) {
            return $this->runOutlineThenArticleForContext(
                $this->withForcedAiRegenerate($context, $fromStep->value),
                $siteId,
            );
        }

        // Outline-only: vẫn chạy Extract keywords + Save vocabulary research (canonical path).
        // Không gọi single-node runner — tránh bypass action lưu vocabulary.
        $taskId = $this->settings->getPublishArticleTaskId();
        if ($taskId === null) {
            throw new \InvalidArgumentException(
                'Chưa cấu hình quy trình Đăng bài viết. Vào SEO → Cài đặt → Quy trình để chọn task.',
            );
        }
        $task = SeoTask::query()->find($taskId);
        if (! $task instanceof SeoTask) {
            throw new \InvalidArgumentException($this->missingPublishWorkflowMessage($taskId));
        }
        if (! $task->is_active) {
            throw new \InvalidArgumentException('Quy trình «'.$task->name.'» đang tắt.');
        }

        $resolvedSiteId = (int) ($context->siteId ?? $siteId);
        $this->assertSiteAccessible($resolvedSiteId);
        $outlineNodeId = $this->roleResolver->requireNodeId(
            $task,
            WorkflowExecutionRole::ArticleOutlineGenerate,
        );
        $context = $this->withForcedAiRegenerate($context, $fromStep->value);
        try {
            ContentProjectCreateGenerationGuard::assertBeforeAi($context, $resolvedSiteId);
        } catch (\InvalidArgumentException $exception) {
            return [
                'success' => false,
                'article_id' => $context->article?->id,
                'steps' => [],
                'message' => $exception->getMessage(),
            ];
        }

        $steps = $this->runOutlineVocabularyViaSystemWorkflow($task, $context, $outlineNodeId);

        $result = $this->finalizeWorkflowGraphRun(
            $context,
            $task,
            $resolvedSiteId,
            ContentProjectItemIdentity::topic(
                isset($context->variables['post_title']) ? (string) $context->variables['post_title'] : null,
                isset($context->variables['focus_keyword']) ? (string) $context->variables['focus_keyword'] : null,
            ) ?: 'rewrite',
            $steps,
            requireContent: false,
        );

        // Outline-only + Review checkpoint: stay waiting for review (do not auto-start Content).
        // Outline-only when Writing is still required (Rewrite: body is still the source article;
        // Create: no body yet) also stops at the outline checkpoint — never "Generated".
        if (
            ($result['success'] ?? false) === true
            && (
                ContentProjectOutlineReviewCheckpoint::isEnabledForContext($context)
                || $this->outlineOnlyRerunRequiresWriting($projectType, (int) ($result['article_id'] ?? 0))
            )
        ) {
            $projectTask = ContentProjectOutlineReviewCheckpoint::resolveProjectTask($context);
            if ($projectTask instanceof SeoProjectTask) {
                ContentProjectOutlineReviewCheckpoint::markWaitingReview($projectTask);
            }

            return ContentProjectOutlineReviewCheckpoint::pausedResult(
                (int) ($result['article_id'] ?? $context->article?->id ?? 0),
                is_array($result['steps'] ?? null) ? $result['steps'] : $steps,
            );
        }

        return $result;
    }

    /**
     * Outline-only rerun leaves Writing pending: Rewrite always (the body is still the source
     * article until Writing applies the rewrite), Create when the article has no body yet.
     */
    private function outlineOnlyRerunRequiresWriting(string $projectType, int $articleId): bool
    {
        if ($projectType === SeoProjectTask::TYPE_REWRITE) {
            return true;
        }

        if ($projectType !== SeoProjectTask::TYPE_CREATE || $articleId <= 0) {
            return false;
        }

        $article = SeoArticle::query()->find($articleId);

        return $article instanceof SeoArticle && trim((string) ($article->body ?? '')) === '';
    }

    public function runPublishWorkflowForContext(TaskTestContext $context, int $siteId): array
    {
        $projectType = SeoProjectTask::normalizeType((string) ($context->projectTaskType ?? ''));

        // Improve tách hoàn toàn — không Publish / article.content.generate.
        if ($projectType === SeoProjectTask::TYPE_IMPROVE) {
            return $this->articleImprove->executeFromTaskContext($context);
        }

        $isContentRewrite = $context->rewriteMode === SeoProjectTask::REWRITE_MODE_CONTENT
            || $projectType === SeoProjectTask::TYPE_REWRITE;
        if ($isContentRewrite) {
            $context = $this->protectExistingArticleMetadata($context);
        }
        // Phase 0.6: CREATE/REWRITE dùng ArticleWritingExecutionService. Không đọc rewrite_article_task_id.
        $taskId = $this->settings->getPublishArticleTaskId();

        if ($taskId === null) {
            throw new \InvalidArgumentException(
                'Chưa cấu hình quy trình Đăng bài viết. Vào SEO → Cài đặt → Quy trình để chọn task.',
            );
        }

        $task = SeoTask::query()->find($taskId);
        if ($task === null) {
            throw new \InvalidArgumentException($this->missingPublishWorkflowMessage($taskId));
        }

        if (! $task->is_active) {
            throw new \InvalidArgumentException('Quy trình «'.$task->name.'» đang tắt.');
        }

        $resolvedSiteId = (int) ($context->siteId ?? $siteId);
        $this->assertSiteAccessible($resolvedSiteId);
        $this->syncDomainLinkListKeywords($resolvedSiteId);

        $focusKeyword = ContentProjectItemIdentity::normalize(
            isset($context->variables['focus_keyword']) ? (string) $context->variables['focus_keyword'] : null,
        );
        $postTitle = ContentProjectItemIdentity::normalize(
            isset($context->variables['post_title']) ? (string) $context->variables['post_title'] : null,
        );

        if (! ContentProjectItemIdentity::isValid($focusKeyword, $postTitle)
            && ! ($isContentRewrite && $context->article !== null)
        ) {
            return [
                'success' => false,
                'article_id' => null,
                'steps' => [],
                'message' => $isContentRewrite
                    ? 'Thiếu từ khóa / tiêu đề (hoặc bài viết nguồn).'
                    : ContentProjectItemIdentity::failureMessage(),
            ];
        }

        // Working topic label for draft/logging — not persisted as fake user keyword/title.
        $keyword = ContentProjectItemIdentity::topic($postTitle, $focusKeyword);
        if ($keyword === '' && $isContentRewrite && $context->article !== null) {
            $keyword = ContentProjectItemIdentity::normalize(
                $context->article->title !== null ? (string) $context->article->title : null,
            );
        }
        if ($keyword === '') {
            $keyword = 'rewrite';
        }

        $steps = [];

        // CREATE / recreate: tạo + gắn draft sớm để item có link click được (prompt history),
        // kể cả khi bước Prompt sau đó fail.
        if (
            $projectType !== SeoProjectTask::TYPE_REWRITE
            && $projectType !== SeoProjectTask::TYPE_IMPROVE
            && ! ($context->article instanceof SeoArticle)
        ) {
            $context = $this->ensureProjectTaskDraftArticle($context, $resolvedSiteId, $keyword);
        }

        try {
            ContentProjectCreateGenerationGuard::assertBeforeAi($context, $resolvedSiteId);
        } catch (\InvalidArgumentException $exception) {
            return [
                'success' => false,
                'article_id' => $context->article?->id,
                'steps' => [],
                'message' => $exception->getMessage(),
            ];
        }

        try {
            // CREATE / REWRITE Full Generate (and checkpoint / full rerun) always use two-phase
            // Outline→Vocabulary→Content so the Content-dispatch seam can re-read
            // review_checkpoint_enabled after Outline persist — including when the flag is toggled
            // ON mid-Outline. Do not use PublishGraph here: it has no post-Outline pause seam.
            // REWRITE must not jump straight to Content: the source article's stored outline is the
            // pre-rewrite one. Writing-only from the latest outline is the explicit «Article» step rerun.
            if (
                $projectType === SeoProjectTask::TYPE_CREATE
                || $projectType === SeoProjectTask::TYPE_REWRITE
                || ContentProjectOutlineReviewCheckpoint::isEnabledForContext($context)
                || (string) ($context->variables['rerun_scope'] ?? '') === 'full'
            ) {
                return $this->runOutlineThenArticleForContext(
                    $this->withForcedAiRegenerate($context, 'outline'),
                    $resolvedSiteId,
                );
            }

            // Fallback non-CREATE/REWRITE: keep Publish graph for legacy callers.
            return $this->runArticleWritingForContext(
                $context,
                $task,
                $resolvedSiteId,
                $keyword,
                ArticleWritingExecutionMode::PublishGraph,
                ArticleWritingSourceType::Outline,
            );
        } catch (\Throwable $exception) {
            return [
                'success' => false,
                'article_id' => $context->article?->id,
                'steps' => $steps,
                'message' => $exception->getMessage(),
            ];
        }
    }

    /**
     * FULL RERUN: explicit two-phase orchestration.
     *
     * Phase 1 — Outline/Vocabulary (skip content body writes)
     *         → durable Outline checkpoint on the article
     * Phase 2 — Explicit Writing via ArticleWritingExecutionService (not graph-downstream hope)
     *
     * @return array{
     *   success: bool,
     *   article_id: ?int,
     *   message: string,
     *   steps: list<array<string, mixed>>,
     *   persist_status?: string,
     *   error_code?: string,
     *   failed_step?: ?array{title: string, prompt_name: string, message: string, hook_key?: string}
     * }
     */
    public function runOutlineThenArticleForContext(TaskTestContext $context, int $siteId): array
    {
        $context = $this->protectExistingArticleMetadata($context);
        $task = $this->resolvePublishWorkflowTask();

        $context = $this->applyPreOutlineTitleSuggestion($context, $task);

        $resolvedSiteId = (int) ($context->siteId ?? $siteId);
        $this->assertSiteAccessible($resolvedSiteId);
        $keyword = ContentProjectItemIdentity::topic(
            isset($context->variables['post_title']) ? (string) $context->variables['post_title'] : null,
            isset($context->variables['focus_keyword']) ? (string) $context->variables['focus_keyword'] : null,
        );
        if ($keyword === '') {
            $keyword = 'rewrite';
        }

        $projectType = SeoProjectTask::normalizeType((string) ($context->projectTaskType ?? ''));
        if (
            $projectType === SeoProjectTask::TYPE_CREATE
            && ! ($context->article instanceof SeoArticle)
        ) {
            $context = $this->ensureProjectTaskDraftArticle($context, $resolvedSiteId, $keyword);
        }
        try {
            ContentProjectCreateGenerationGuard::assertBeforeAi($context, $resolvedSiteId);
        } catch (\InvalidArgumentException $exception) {
            return [
                'success' => false,
                'article_id' => $context->article?->id,
                'steps' => [],
                'message' => $exception->getMessage(),
            ];
        }

        $outlineNodeId = $this->roleResolver->requireNodeId(
            $task,
            WorkflowExecutionRole::ArticleOutlineGenerate,
        );

        // ── PHASE 1: Outline + Vocabulary ONLY (WorkflowGraphScope::OutlineVocabulary) ──
        $context = $this->withForcedAiRegenerate($context, 'outline');
        $phase1Steps = $this->runPhase1OutlineVocabularySteps($task, $context, $outlineNodeId);
        $phase1Steps = $this->stampPhaseOnSteps($phase1Steps, 'outline');

        $phase1Block = $this->summarizeBlockingPhase1Failure($phase1Steps);
        if ($phase1Block !== null) {
            return [
                'success' => false,
                'article_id' => $this->resolveArticleIdFromSteps($context, $phase1Steps),
                'steps' => $phase1Steps,
                'message' => $phase1Block['message'],
                'failed_step' => $phase1Block['failed_step'],
                'error_code' => 'full_rerun_outline_phase_failed',
            ];
        }

        $canonicalArtifact = $this->extractCanonicalOutlineFromSteps($phase1Steps);
        if ($canonicalArtifact === null || trim($canonicalArtifact) === '') {
            return [
                'success' => false,
                'article_id' => $this->resolveArticleIdFromSteps($context, $phase1Steps),
                'steps' => $phase1Steps,
                'message' => 'FULL RERUN: Outline phase did not produce a durable outline artifact.',
                'error_code' => 'full_rerun_outline_artifact_missing',
                'failed_step' => [
                    'title' => 'Outline checkpoint',
                    'prompt_name' => '',
                    'message' => 'Missing canonical outline artifact after Phase 1.',
                ],
            ];
        }

        $article = $this->resolveArticleFromWorkflow(
            $context,
            $phase1Steps,
            $resolvedSiteId,
            $keyword,
            $context->variables,
        );
        $persist = $this->articleOutlinePersist->persist($article, $canonicalArtifact);
        if (! ($persist['ok'] ?? false)) {
            return [
                'success' => false,
                'article_id' => (int) $article->id,
                'steps' => $phase1Steps,
                'message' => (string) ($persist['message'] ?? 'Không lưu được outline checkpoint.'),
                'error_code' => 'full_rerun_outline_checkpoint_failed',
                'failed_step' => [
                    'title' => 'Outline checkpoint',
                    'prompt_name' => '',
                    'message' => (string) ($persist['message'] ?? 'persist failed'),
                ],
            ];
        }

        $fresh = $article->fresh() ?? $article;
        $resolvedMarkdown = $this->articleOutlinePersist->resolveMarkdown($fresh);
        $artifactHash = hash('sha256', trim($canonicalArtifact));
        $resolvedHash = hash('sha256', trim($resolvedMarkdown));
        if ($resolvedMarkdown === '' || $resolvedHash !== $artifactHash) {
            return [
                'success' => false,
                'article_id' => (int) $fresh->id,
                'steps' => $phase1Steps,
                'message' => 'FULL RERUN: Outline checkpoint verification failed after persist.',
                'error_code' => 'full_rerun_outline_checkpoint_mismatch',
                'failed_step' => [
                    'title' => 'Outline checkpoint verify',
                    'prompt_name' => '',
                    'message' => 'resolveMarkdown hash !== Phase-1 artifact hash',
                ],
            ];
        }

        // Seed Writing exclusively from the new checkpoint (never stale article PromptResult).
        $context = $context->withArticle($fresh)->withVariables(array_merge($context->variables, [
            'article_writing_raw_input' => $canonicalArtifact,
            'direct_publish_outline_markdown' => $canonicalArtifact,
            'outline_artifact_hash' => $artifactHash,
            'force_ai_regenerate' => '1',
        ]));

        // Optional Review checkpoint: persist outline, then intentional pause before Content.
        // Re-read preference here so enabling mid-Outline still blocks Content dispatch.
        if (ContentProjectOutlineReviewCheckpoint::isEnabledForContext($context)) {
            $projectTask = ContentProjectOutlineReviewCheckpoint::resolveProjectTask($context);
            if ($projectTask instanceof SeoProjectTask) {
                ContentProjectOutlineReviewCheckpoint::markWaitingReview($projectTask);
            }

            return ContentProjectOutlineReviewCheckpoint::pausedResult(
                (int) $fresh->id,
                $phase1Steps,
                $artifactHash,
            );
        }

        // ── PHASE 2: Explicit Writing (graph-independent) ──
        $writing = $this->runArticleWritingForContext(
            $context,
            $task,
            $resolvedSiteId,
            $keyword,
            ArticleWritingExecutionMode::ContentNode,
            ArticleWritingSourceType::Outline,
        );
        $writingSteps = $this->stampPhaseOnSteps(
            is_array($writing['steps'] ?? null) ? $writing['steps'] : [],
            'writing',
        );
        $mergedSteps = array_merge($phase1Steps, $writingSteps);

        if (! $this->writingPhaseExecuted($writing, $writingSteps)) {
            // Writing was dispatched; if it reported a concrete failure without step evidence,
            // surface that error — do not mask as "not executed".
            $writingMessage = trim((string) ($writing['message'] ?? ''));
            $writingFailed = ! (bool) ($writing['success'] ?? false);
            if ($writingFailed && $writingMessage !== '') {
                return [
                    'success' => false,
                    'article_id' => (int) ($writing['article_id'] ?? $fresh->id),
                    'steps' => $mergedSteps,
                    'message' => $writingMessage,
                    'error_code' => $writing['error_code'] ?? 'full_rerun_writing_failed',
                    'persist_status' => $writing['persist_status'] ?? null,
                    'failed_step' => $writing['failed_step'] ?? [
                        'title' => 'Writing',
                        'prompt_name' => '',
                        'message' => $writingMessage,
                        'hook_key' => ArticleWritingExecutionService::HOOK_KEY,
                    ],
                    'outline_checkpoint_hash' => $artifactHash,
                ];
            }

            return [
                'success' => false,
                'article_id' => (int) ($writing['article_id'] ?? $fresh->id),
                'steps' => $mergedSteps,
                'message' => 'FULL RERUN: Outline checkpoint saved but Writing was not executed.',
                'error_code' => 'full_rerun_writing_not_executed',
                'persist_status' => $writing['persist_status'] ?? null,
                'failed_step' => [
                    'title' => 'Writing',
                    'prompt_name' => '',
                    'message' => 'article.content.generate was not executed after Outline checkpoint.',
                    'hook_key' => ArticleWritingExecutionService::HOOK_KEY,
                ],
                'outline_checkpoint_hash' => $artifactHash,
            ];
        }

        return [
            'success' => (bool) ($writing['success'] ?? false),
            'article_id' => isset($writing['article_id']) ? (int) $writing['article_id'] : (int) $fresh->id,
            'steps' => $mergedSteps,
            'message' => (string) ($writing['message'] ?? 'Đã chạy FULL RERUN (Outline checkpoint + Writing).'),
            'persist_status' => $writing['persist_status'] ?? null,
            'error_code' => $writing['error_code'] ?? null,
            'failed_step' => $writing['failed_step'] ?? null,
            'source_type' => $writing['source_type'] ?? null,
            'prompt_owner_type' => $writing['prompt_owner_type'] ?? null,
            'outline_checkpoint_hash' => $artifactHash,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private function stampPhaseOnSteps(array $steps, string $phase): array
    {
        $out = [];
        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $step['full_rerun_phase'] = $phase;
            $out[] = $step;
        }

        return $out;
    }

    /**
     * Phase-1 expected skips (content/save_article/not_reachable outside outline branch) are not failures.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return null|array{message: string, failed_step: ?array{title: string, prompt_name: string, message: string, hook_key?: string}}
     */
    private function summarizeBlockingPhase1Failure(array $steps): ?array
    {
        $nonBlocking = [
            'not_reachable',
            'skipped_scope',
            \Omnichannel\Addons\AiPrompt\Support\WorkflowPublishContentEvidence::SKIP_REASON_OUTLINE_ONLY_SCOPE,
            'outline_vocabulary_scope',
        ];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $status = strtolower(trim((string) ($step['status'] ?? '')));
            $skip = strtolower(trim((string) ($step['skip_reason'] ?? '')));
            if (in_array($status, ['skipped', 'not_reachable'], true) && in_array($skip, $nonBlocking, true)) {
                continue;
            }
            if (! in_array($status, ['failed', 'blocked', 'error'], true)) {
                continue;
            }

            $failure = $this->summarizeWorkflowFailure([$step]);

            return [
                'message' => $failure['message'],
                'failed_step' => $failure['failed_step'],
            ];
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function extractCanonicalOutlineFromSteps(array $steps): ?string
    {
        foreach (array_reverse($steps) as $step) {
            if (! is_array($step)) {
                continue;
            }
            $fromField = trim((string) ($step['outline_markdown'] ?? ''));
            if ($fromField !== '' && $this->outlineResolver->isValidArtifact($fromField)) {
                $vocab = trim((string) ($step['vocabulary_markdown'] ?? ''));
                if ($vocab !== '') {
                    $merged = $fromField."\n".$vocab;
                    if ($this->outlineResolver->isValidArtifact($merged)) {
                        return $merged;
                    }
                }

                return $fromField;
            }

            $extracted = $this->extractOutlineArtifactFromStep($step);
            if ($extracted !== null && trim($extracted) !== '') {
                return $extracted;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $writingResult
     * @param  list<array<string, mixed>>  $writingSteps
     */
    private function writingPhaseExecuted(array $writingResult, array $writingSteps): bool
    {
        return $this->hasWritingInvocationEvidence($writingResult, $writingSteps);
    }

    /**
     * Writing counts as executed only with invocation evidence — not persist_status alone.
     *
     * @param  array<string, mixed>  $writingResult
     * @param  list<array<string, mixed>>  $writingSteps
     */
    private function hasWritingInvocationEvidence(array $writingResult, array $writingSteps): bool
    {
        foreach ($writingSteps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $status = strtolower(trim((string) ($step['status'] ?? '')));
            if (! in_array($status, ['completed', 'success', 'failed', 'blocked'], true)) {
                continue;
            }

            // Phase-2 stamp: any terminal Writing-phase step means Content was invoked
            // (covers failed steps that omit hook_key/execution_role, e.g. runner catch).
            if (($step['full_rerun_phase'] ?? '') === 'writing') {
                return true;
            }

            $hook = strtolower(trim((string) ($step['hook_key'] ?? '')));
            if ($hook === ArticleWritingExecutionService::HOOK_KEY) {
                return true;
            }

            $role = WorkflowExecutionRole::tryFromMixed($step['execution_role'] ?? null);
            if ($role === WorkflowExecutionRole::ArticleContentGenerate) {
                return true;
            }

            if (($step['artifact_type'] ?? '') === 'article_content') {
                return true;
            }

            $resultId = (int) ($step['result_id'] ?? 0);
            $promptResultId = (int) ($step['prompt_result_id'] ?? 0);
            $promptResultIds = is_array($step['prompt_result_ids'] ?? null)
                ? $step['prompt_result_ids']
                : [];
            if ($resultId > 0 || $promptResultId > 0 || $promptResultIds !== []) {
                return true;
            }
        }

        if ((int) ($writingResult['result_id'] ?? 0) > 0) {
            return true;
        }
        if ((int) ($writingResult['prompt_result_id'] ?? 0) > 0) {
            return true;
        }
        if (strtolower(trim((string) ($writingResult['hook_key'] ?? ''))) === ArticleWritingExecutionService::HOOK_KEY
            && in_array((string) ($writingResult['persist_status'] ?? ''), ['applied', 'failed', 'ignored_stale'], true)
        ) {
            return true;
        }

        // persist_status alone without hook/result/step evidence is insufficient.
        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{success: bool, article_id: ?int, message: string, steps: list<array<string, mixed>>}
     */
    private function finalizeWorkflowGraphRun(
        TaskTestContext $context,
        SeoTask $task,
        int $resolvedSiteId,
        string $keyword,
        array $steps,
        bool $requireContent = true,
    ): array {
        $failed = collect($steps)->contains(
            static fn (array $step): bool => in_array((string) ($step['status'] ?? ''), ['failed', 'blocked'], true),
        );

        if ($failed) {
            $failure = $this->summarizeWorkflowFailure($steps);

            return [
                'success' => false,
                'article_id' => $this->resolveArticleIdFromSteps($context, $steps),
                'steps' => $steps,
                'message' => $failure['message'],
                'failed_step' => $failure['failed_step'],
            ];
        }

        $article = $this->resolveArticleFromWorkflow(
            $context,
            $steps,
            $resolvedSiteId,
            $keyword,
            $context->variables,
        );
        $this->workflowRunner->applyParsedMetaFromSteps($article, $steps);
        $this->syncFocusKeywordFromContext($article, $resolvedSiteId, $context);

        $evidence = \Omnichannel\Addons\AiPrompt\Support\WorkflowPublishContentEvidence::evaluate(
            $steps,
            $article->fresh() ?? $article,
            requireContent: $requireContent,
        );
        if (! $evidence['ok']) {
            $steps[] = [
                'node_id' => 'content-evidence-guard',
                'type' => 'guard',
                'title' => 'Content evidence',
                'status' => 'failed',
                'message' => $evidence['message'],
                'skip_reason' => $evidence['code'],
                'error_code' => $evidence['code'],
            ];

            return [
                'success' => false,
                'article_id' => (int) $article->id,
                'steps' => $steps,
                'message' => $evidence['message'],
                'failed_step' => [
                    'title' => 'Content evidence',
                    'prompt_name' => '',
                    'message' => $evidence['message'],
                ],
                'error_code' => $evidence['code'],
            ];
        }

        // Article body success only — keep intermediate vocab meta after outline-only runs.
        if ($requireContent) {
            $this->finalizeArticleVocabularyPersistence($article);
        }

        return [
            'success' => true,
            'article_id' => (int) $article->id,
            'steps' => $steps,
            'message' => 'Đã chạy quy trình và tạo/cập nhật bài.',
        ];
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function extractOutlineArtifactFromStep(array $step): ?string
    {
        $outputs = is_array($step['outputs'] ?? null) ? $step['outputs'] : [];
        // Prefer marked total / out_main — section ports may be marker-stripped.
        $candidates = [
            $step['outline_markdown'] ?? null,
            $outputs['total'] ?? null,
            $outputs['out_main'] ?? null,
            $step['output'] ?? null,
            $step['result'] ?? null,
            $outputs['task_1_outline'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            $raw = trim((string) $candidate);
            if ($raw !== '' && $this->outlineResolver->isValidArtifact($raw)) {
                return $raw;
            }
            // Có thể outline + vocabulary đã ghép sẵn.
            if ($raw !== '' && isset($outputs['task_2_vocabulary'])) {
                $merged = $raw."\n".trim((string) $outputs['task_2_vocabulary']);
                if ($this->outlineResolver->isValidArtifact($merged)) {
                    return $merged;
                }
            }
        }

        $fromParsed = $this->outlineResolver->tryResolveFromRawArtifact(
            trim((string) ($step['ai_output'] ?? $step['message'] ?? '')),
        );

        return $fromParsed?->rawArtifact;
    }

    /**
     * @return array{success: bool, article_id: ?int, message: string, steps: list<array<string, mixed>>}
     */
    private function runArticleWritingForContext(
        TaskTestContext $context,
        SeoTask $task,
        int $resolvedSiteId,
        string $keyword,
        ArticleWritingExecutionMode $mode,
        ArticleWritingSourceType $sourceType,
        ?string $contentNodeId = null,
    ): array {
        if ($mode === ArticleWritingExecutionMode::PublishGraph) {
            $context = $this->withFaqOutlineRequestInstruction($context, $task);
        }

        if ($contentNodeId === null && $mode === ArticleWritingExecutionMode::ContentNode) {
            $contentNodeId = $this->roleResolver->requireNodeId(
                $task,
                WorkflowExecutionRole::ArticleContentGenerate,
            );
        }

        $variables = $context->variables;
        try {
            ContentProjectCreateGenerationGuard::assertBeforeAi($context, $resolvedSiteId);
        } catch (\InvalidArgumentException $exception) {
            return [
                'success' => false,
                'article_id' => $context->article?->id,
                'steps' => [],
                'message' => $exception->getMessage(),
            ];
        }

        $rawInput = trim((string) (
            $variables['article_writing_raw_input']
            ?? (! empty($variables['article_writing_formatted']) ? '' : ($variables['input'] ?? ''))
        ));

        $writing = new ArticleWritingInput(
            sourceType: $sourceType,
            input: $rawInput,
            title: trim((string) ($variables['post_title'] ?? '')),
            keyword: trim((string) ($variables['focus_keyword'] ?? $keyword)),
            description: trim((string) ($variables['secondary_description'] ?? '')),
            articleId: $context->article !== null ? (int) $context->article->getKey() : null,
            runId: isset($variables['source_run_id']) ? (int) $variables['source_run_id'] : null,
            runItemId: isset($variables['source_run_item_id']) ? (int) $variables['source_run_item_id'] : null,
            sourcePromptResultId: isset($variables['source_prompt_result_id'])
                ? (int) $variables['source_prompt_result_id']
                : null,
            metadata: [
                'article_length' => $variables['article_length'] ?? null,
                'outline_artifact_hash' => $variables['outline_artifact_hash'] ?? null,
                'article_source_artifact_hash' => $variables['article_source_artifact_hash'] ?? null,
                'execution_role' => $mode === ArticleWritingExecutionMode::ContentNode
                    ? WorkflowExecutionRole::ArticleContentGenerate->value
                    : null,
                'workflow_execution_snapshot' => $this->workflowSnapshotBuilder->fromTask($task)->toArray(),
                'content_node_id' => $contentNodeId,
            ],
            embedLinks: \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder::embedLinks($variables['embed_links'] ?? null),
        );

        $contentFound = $contentNodeId !== null
            ? $this->roleResolver->findNode($task, WorkflowExecutionRole::ArticleContentGenerate)
            : null;

        $workflowSnapshot = $this->workflowSnapshotBuilder->fromTask($task);
        $wfSnap = $workflowSnapshot->toArray();
        $variables['workflow_execution_snapshot'] = $wfSnap;
        $variables['flow_data_hash'] = $wfSnap['flow_data_hash'] ?? null;
        if ((bool) config('specialized-workflow.requests_enabled', false)) {
            $variables['specialized_features'] = $workflowSnapshot->specializedFeatureRequests();
        }
        if ($contentNodeId !== null) {
            $variables['content_node_id'] = $contentNodeId;
        }

        $result = $this->articleWriting->execute(
            $writing,
            new ArticleWritingExecutionContext(
                mode: $mode,
                promptOwnerType: ArticleWritingPromptOwnerType::WorkflowNode,
                siteId: $resolvedSiteId,
                promptId: $contentFound['prompt_id'] ?? null,
                promptOwnerId: $contentNodeId,
                workflowTask: $task,
                contentNodeId: $contentNodeId,
                taskContext: $context->withVariables($variables),
                expectedUpdatedAt: $context->article?->updated_at?->toIso8601String(),
                baseVariables: $variables,
            ),
        );

        $payload = $result->toLegacyWorkflowArray();
        $steps = $payload['steps'];

        if (! $result->success) {
            $failure = $this->summarizeWorkflowFailure($steps);

            return [
                'success' => false,
                'article_id' => $payload['article_id'] ?? $this->resolveArticleIdFromSteps($context, $steps),
                'message' => $failure['message'] !== 'Quy trình có bước lỗi.'
                    ? $failure['message']
                    : $result->message,
                'failed_step' => $failure['failed_step'],
                'steps' => $steps,
                'persist_status' => $result->persistStatus,
                'hook_key' => $payload['hook_key'] ?? ArticleWritingExecutionService::HOOK_KEY,
                'prompt_result_id' => isset($payload['prompt_result_id']) ? (int) $payload['prompt_result_id'] : null,
            ];
        }

        if ($result->persistStatus === \Omnichannel\Addons\Content\Support\ArticleWritingExecutionResult::PERSIST_IGNORED_STALE) {
            return [
                'success' => true,
                'article_id' => $payload['article_id'],
                'steps' => $steps,
                'message' => $result->message,
                'persist_status' => $result->persistStatus,
                'hook_key' => $payload['hook_key'] ?? ArticleWritingExecutionService::HOOK_KEY,
            ];
        }

        $article = $this->resolveArticleFromWorkflow(
            $context,
            $steps,
            $resolvedSiteId,
            $keyword,
            $context->variables,
        );
        $this->workflowRunner->applyParsedMetaFromSteps($article, $steps);
        $this->syncFocusKeywordFromContext($article, $resolvedSiteId, $context);
        $this->finalizeArticleVocabularyPersistence($article);

        return [
            'success' => true,
            'article_id' => (int) $article->id,
            'steps' => $steps,
            'message' => $result->message !== '' ? $result->message : 'Đã chạy quy trình và tạo/cập nhật bài.',
            'persist_status' => $result->persistStatus,
            'source_type' => $result->sourceType->value,
            'prompt_owner_type' => $result->promptOwnerType->value,
            'warning_code' => $payload['warning_code'] ?? $result->historyMetadata['warning_code'] ?? null,
            'warning_message' => $payload['warning_message'] ?? $result->historyMetadata['warning_message'] ?? null,
            'length_validation' => $payload['length_validation'] ?? null,
        ];
    }

    private function finalizeArticleVocabularyPersistence(SeoArticle $article): void
    {
        if (! app()->bound(ArticleVocabularyFinalizeService::class)) {
            return;
        }

        try {
            app(ArticleVocabularyFinalizeService::class)->persistInventoryAndCleanupMeta($article);
        } catch (\Throwable) {
            // Keep seo_article_keywords for retry; do not fail article success.
        }
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function resolveArticleIdFromSteps(TaskTestContext $context, array $steps): ?int
    {
        foreach (array_reverse($steps) as $step) {
            $articleId = (int) ($step['article_id'] ?? 0);
            if ($articleId > 0) {
                return $articleId;
            }
        }

        return $context->article instanceof SeoArticle
            ? (int) $context->article->id
            : null;
    }

    /**
     * Ensure Content Project item has a live draft article before workflow runs.
     * Attaches task.article_id immediately so Ops UI link is clickable.
     */
    private function ensureProjectTaskDraftArticle(
        TaskTestContext $context,
        int $siteId,
        string $keyword,
    ): TaskTestContext {
        $originId = ProjectTaskOriginVariables::read($context->variables);
        if ($originId === null) {
            return $context;
        }

        $task = SeoProjectTask::query()->find($originId);
        if ($task instanceof SeoProjectTask) {
            $existingId = (int) ($task->article_id ?? 0);
            if ($existingId > 0) {
                $localId = LocalArticleAssociationGuard::resolveLocalArticleId(
                    $existingId,
                    $siteId > 0 ? $siteId : null,
                );
                if ($localId !== null) {
                    $existing = SeoArticle::query()->find($localId);
                    if ($existing instanceof SeoArticle) {
                        return $context->withArticle($existing);
                    }
                }
            }
        }

        $variables = $context->variables;
        if ($context->postType !== null && $context->postType !== '') {
            $variables['_project_post_type'] = $context->postType;
        }

        $article = $this->createDraftArticle($siteId, $keyword, $variables, []);
        $task?->refresh();

        return $context->withArticle($article);
    }

    /**
     * @param  array<string, string>  $variables
     * @param  list<array<string, mixed>>  $steps
     */
    private function resolveArticleFromWorkflow(
        TaskTestContext $context,
        array $steps,
        int $siteId,
        string $keyword,
        array $variables,
    ): SeoArticle {
        foreach ($steps as $step) {
            if (($step['type'] ?? '') === 'action' && is_numeric($step['article_id'] ?? null)) {
                $stepArticleId = (int) $step['article_id'];
                $localId = LocalArticleAssociationGuard::resolveLocalArticleId(
                    $stepArticleId,
                    $siteId > 0 ? $siteId : null,
                );
                if ($localId === null) {
                    continue;
                }
                $article = SeoArticle::query()->find($localId);
                if ($article instanceof SeoArticle) {
                    $this->ensureArticlePostType($article, $context);

                    return $article;
                }
            }
        }

        if ($context->article instanceof SeoArticle) {
            $this->ensureArticlePostType($context->article, $context);

            return $context->article;
        }

        if ($context->postType !== null && $context->postType !== '') {
            $variables['_project_post_type'] = $context->postType;
        }

        return $this->createDraftArticle($siteId, $keyword, $variables, $steps);
    }

    /**
     * @param  array<string, string>  $variables
     * @param  list<array<string, mixed>>  $steps
     */
    private function createDraftArticle(int $siteId, string $keyword, array $variables, array $steps): SeoArticle
    {
        $title = ContentProjectItemIdentity::normalize(
            isset($variables['post_title']) ? (string) $variables['post_title'] : null,
        );
        if ($title === '') {
            // Provisional article title from topic (keyword) until AI final title lands.
            $title = ContentProjectItemIdentity::normalize(
                isset($variables['topic']) ? (string) $variables['topic'] : $keyword,
            );
        }

        $postType = SeoProjectTask::normalizePostType(
            (string) ($variables['_project_post_type'] ?? 'article'),
        );

        $originId = ProjectTaskOriginVariables::read($variables);
        $originType = $originId !== null
            ? ArticleCreateOriginResolver::ORIGIN_SEO_PROJECT_TASK
            : null;

        // Do not invent focus_keyword from title — title-only items keep keyword empty.
        $focusKeyword = ContentProjectItemIdentity::normalize(
            isset($variables['focus_keyword']) ? (string) $variables['focus_keyword'] : null,
        );
        $existingByOrigin = null;
        $skipOriginReuse = false;
        if ($originType === ArticleCreateOriginResolver::ORIGIN_SEO_PROJECT_TASK && $originId !== null) {
            $originTask = SeoProjectTask::query()->find($originId);
            if ($originTask instanceof SeoProjectTask && (int) ($originTask->article_id ?? 0) <= 0) {
                $skipOriginReuse = true;
            }
        }
        if (! $skipOriginReuse) {
            $existingByOrigin = $this->originResolver->findExisting(
                $originType,
                $originId,
                $siteId,
                $postType,
            );
        }

        $normalized = is_array($existingByOrigin)
            ? $existingByOrigin
            : $this->legacyCreateDraftArticle(
                $siteId,
                $keyword,
                $title,
                $postType,
                $focusKeyword,
                $steps,
                $originType,
                $originId,
            );

        $articleId = (int) ($normalized['article_id'] ?? 0);
        $article = SeoArticle::query()->find($articleId);
        if (! $article instanceof SeoArticle) {
            throw new \RuntimeException('Article create returned invalid article_id.');
        }

        return $article;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{
     *   article_id: int,
     *   site_id: int,
     *   post_type: string,
     *   status: string,
     *   title: string,
     *   deduplicated: bool
     * }
     */
    private function legacyCreateDraftArticle(
        int $siteId,
        string $keyword,
        string $title,
        string $postType,
        string $focusKeyword,
        array $steps,
        ?string $originType,
        ?int $originId,
    ): array {
        $slug = Str::slug($keyword);
        if ($slug === '') {
            $slug = Str::slug($title);
        }

        $classification = ArticleContentClassification::fromTaskPostType($postType);

        $article = SeoArticle::query()->create([
            'site_id' => $siteId,
            'user_id' => auth()->id(),
            'title' => $title,
            'slug' => $slug !== '' ? $slug : null,
            'status' => 'draft',
            'body' => '',
            'language' => 'vi',
            'parent_id' => $classification['parent_id'],
        ]);

        ArticleContentClassification::persist($article, $classification);

        $this->attachKeyword($article, $keyword);

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'seo_focus_keyword'],
            ['meta_value' => $focusKeyword !== '' ? $focusKeyword : $keyword],
        );

        $this->stampCreateArticleTaskRunMeta($article, $keyword, $steps);

        if ($originType !== null && $originType !== '' && $originId !== null && $originId > 0) {
            $this->originResolver->persistOriginMeta($article, $originType, $originId);
            if ($originType === ArticleCreateOriginResolver::ORIGIN_SEO_PROJECT_TASK) {
                $this->originResolver->attachToProjectTaskIfNeeded($originId, (int) $article->id);
            }
        }

        return [
            'article_id' => (int) $article->id,
            'site_id' => $siteId,
            'post_type' => $postType,
            'status' => 'draft',
            'title' => $title,
            'deduplicated' => false,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function stampCreateArticleTaskRunMeta(SeoArticle $article, string $keyword, array $steps): void
    {
        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'create_article_task_run'],
            ['meta_value' => json_encode([
                'keyword' => $keyword,
                'steps_count' => count($steps),
                'ran_at' => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE)],
        );
    }

    private function ensureArticlePostType(SeoArticle $article, TaskTestContext $context): void
    {
        // Rewrite / Improve: giữ nguyên type bài có sẵn — không ghi đè product/page/article.
        if (! SeoProjectTask::isNewArticleType((string) $context->projectTaskType)) {
            return;
        }

        if ($context->postType === null || trim((string) $context->postType) === '') {
            return;
        }

        $postType = SeoProjectTask::normalizePostType($context->postType);
        $desired = ArticleContentClassification::fromTaskPostType($postType);
        $current = ArticleContentClassification::for($article);

        if (
            $current->contentType() === $desired['content_type']
            && $current->isTerm() === $desired['wp_is_term']
        ) {
            return;
        }

        ArticleContentClassification::persist($article, $desired);
    }

    private function attachKeyword(SeoArticle $article, string $phrase): void
    {
        $normalized = mb_strtolower(trim($phrase));
        if ($normalized === '') {
            return;
        }

        KeywordFocusAttach::attachMainKeyword(
            $article,
            (int) $article->site_id,
            trim($phrase),
        );
    }

    private function syncFocusKeywordFromContext(SeoArticle $article, int $siteId, TaskTestContext $context): void
    {
        $focusKeyword = ContentProjectItemIdentity::normalize(
            isset($context->variables['focus_keyword']) ? (string) $context->variables['focus_keyword'] : null,
        );
        if ($focusKeyword === '') {
            return;
        }

        KeywordFocusAttach::syncMainKeyword(
            $article,
            $siteId,
            auth()->id() !== null ? (int) auth()->id() : 0,
            $focusKeyword,
        );
    }

    /**
     * Explicit step rerun must never short-circuit on existing body/outline.
     */
    /**
     * Phase-1 graph run — OutlineVocabulary scope only. Hook for behavioral tests.
     *
     * @return list<array<string, mixed>>
     */
    protected function runPhase1OutlineVocabularySteps(
        SeoTask $task,
        TaskTestContext $context,
        string $outlineNodeId,
    ): array {
        return $this->runOutlineVocabularyViaSystemWorkflow($task, $context, $outlineNodeId);
    }

    /**
     * FROM_NODE OutlineVocabulary via System Workflow.
     * Domain finalize / CP lifecycle remain outside System.
     *
     * @return list<array<string, mixed>>
     */
    private function runOutlineVocabularyViaSystemWorkflow(
        SeoTask $task,
        TaskTestContext $context,
        string $outlineNodeId,
    ): array {
        $context = $this->withFaqOutlineRequestInstruction($context, $task);

        $result = $this->workflows->run(new WorkflowRunRequest(
            definitionId: (int) $task->getKey(),
            definition: null,
            input: is_array($context->variables) ? $context->variables : [],
            context: [
                'source' => 'content_project_outline_vocabulary',
                'task_test_context' => $context->toArray(),
                'seed_from_artifact' => false,
            ],
            correlation: [
                'capability' => 'workflow.content_project_outline_vocabulary',
                'task_id' => (int) $task->getKey(),
                'article_id' => $context->article?->id,
                'start_node_id' => $outlineNodeId,
                'execution_scope' => WorkflowGraphScope::OutlineVocabulary->value,
            ],
            executionMode: WorkflowExecutionMode::FromNode->value,
            startNodeId: $outlineNodeId,
            targetNodeId: null,
            executionScope: WorkflowGraphScope::OutlineVocabulary->value,
        ));

        $steps = $this->orderedStepsFromWorkflowResult($result);
        if ($steps !== []) {
            return $steps;
        }

        // Preserve old Throwable bubble when adapter returns failed-without-steps.
        $message = trim((string) ($result->errorMessage ?? ''));
        if ($message === '') {
            $message = $result->status === 'failed'
                ? 'System Workflow from_node (outline_vocabulary) failed.'
                : 'System Workflow from_node (outline_vocabulary) không trả về steps.';
        }

        throw new \RuntimeException($message);
    }

    private function withFaqOutlineRequestInstruction(
        TaskTestContext $context,
        SeoTask $task,
    ): TaskTestContext {
        if (! FaqOutlineRequestInstruction::enabled()) {
            return $context;
        }

        $features = $this->workflowSnapshotBuilder->fromTask($task)->specializedFeatureRequests();
        if (! (bool) ($features['faq']['requested'] ?? false)) {
            return $context;
        }

        $variables = $context->variables;
        if (str_contains(trim((string) ($variables['input'] ?? '')), self::FAQ_OUTLINE_INPUT_INSTRUCTION)) {
            return $context;
        }

        return $context->withVariables(FaqOutlineRequestInstruction::apply($variables));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderedStepsFromWorkflowResult(WorkflowRunResult $result): array
    {
        $ordered = $result->meta['ordered_steps'] ?? null;
        if (is_array($ordered) && $ordered !== []) {
            /** @var list<array<string, mixed>> $steps */
            $steps = array_values(array_filter($ordered, static fn (mixed $s): bool => is_array($s)));

            return $steps;
        }

        /** @var list<array<string, mixed>> $steps */
        $steps = array_values(array_filter($result->steps, static fn (mixed $s): bool => is_array($s)));

        return $steps;
    }

    /**
     * Active publish workflow SeoTask (hook for tests).
     */
    protected function resolvePublishWorkflowTask(): SeoTask
    {
        $taskId = $this->settings->getPublishArticleTaskId();
        if ($taskId === null) {
            throw new \InvalidArgumentException(
                'Chưa cấu hình quy trình Đăng bài viết. Vào SEO → Cài đặt → Quy trình để chọn task.',
            );
        }
        $task = SeoTask::query()->find($taskId);
        if (! $task instanceof SeoTask) {
            throw new \InvalidArgumentException($this->missingPublishWorkflowMessage($taskId));
        }
        if (! $task->is_active) {
            throw new \InvalidArgumentException('Quy trình «'.$task->name.'» đang tắt.');
        }

        return $task;
    }

    private function withForcedAiRegenerate(TaskTestContext $context, string $fromStep): TaskTestContext
    {
        $variables = $context->variables;
        unset(
            $variables['_sectioned_free_state'],
            $variables['sectioned_free_state'],
            $variables['_sectioned_free_rerun_section_id'],
            $variables['writing_multiple_pass_plan'],
        );

        return $context->withVariables(array_merge($variables, [
            'force_ai_regenerate' => '1',
            'rerun_from_step' => $fromStep,
        ]));
    }

    private function protectExistingArticleMetadata(TaskTestContext $context): TaskTestContext
    {
        $article = $context->article;
        if (! $article instanceof SeoArticle || ! $article->exists) {
            return $context;
        }

        $protected = [
            PromptTestPublishService::VAR_PROTECT_METADATA => '1',
        ];

        // SEO Audit AI Rewrite: the title approved in Draft is used for execution + publish.
        // Article id / slug / URL stay (publish keeps an existing slug; same article row is updated).
        $approvedTitle = (string) ($context->variables[ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_BRIEF_APPROVED] ?? '') === '1'
            ? trim((string) ($context->variables[ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_APPROVED_TITLE] ?? ''))
            : '';
        if ($approvedTitle !== '') {
            return $context->withVariables(array_merge($context->variables, $protected, [
                'post_title' => $approvedTitle,
                'title' => $approvedTitle,
                '_protect_article_title' => '1',
                '_item_title_protection' => 'reviewed',
            ]));
        }

        $title = trim((string) ($article->title ?? ''));
        if ($title !== '') {
            $protected = array_merge($protected, [
                'post_title' => $title,
                'title' => $title,
                '_protect_article_title' => '1',
                '_item_title_protection' => 'existing_article',
            ]);
        }

        return $context->withVariables(array_merge($context->variables, $protected));
    }

    private function applyPreOutlineTitleSuggestion(TaskTestContext $context, SeoTask $task): TaskTestContext
    {
        if (! (bool) config('specialized-workflow.requests_enabled', false)
            || ! (bool) config('specialized-workflow.metadata_enabled', false)
            || ($context->article instanceof SeoArticle && $context->article->exists)
            || (string) ($context->variables['_phase2_title_suggested_before_outline'] ?? '') === '1'
        ) {
            return $context;
        }

        $snapshot = $this->workflowSnapshotBuilder->fromTask($task);
        $suggestedTitle = app(\Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleMetadataWorkflowIntegration::class)
            ->suggestTitle($context->variables, $snapshot->specializedFeatureRequests());
        if (! is_string($suggestedTitle) || trim($suggestedTitle) === '') {
            return $context;
        }

        return $context->withVariables(array_merge($context->variables, [
            'post_title' => trim($suggestedTitle),
            'title' => trim($suggestedTitle),
            '_phase2_title_suggested_before_outline' => '1',
        ]));
    }

    protected function assertSiteAccessible(int $siteId): void
    {
        if (! SeoAccessControl::canAccessSite($siteId)) {
            throw new \InvalidArgumentException('Website không hợp lệ hoặc bạn không có quyền.');
        }
    }

    private function syncDomainLinkListKeywords(int $siteId): void
    {
        $site = Site::query()->find($siteId);
        if ($site instanceof Site) {
            $this->linkListSync->syncFromStoredContext($site);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{message: string, failed_step: ?array{title: string, prompt_name: string, message: string}}
     */
    private function summarizeWorkflowFailure(array $steps): array
    {
        $failed = collect($steps)
            ->first(fn (array $step): bool => (string) ($step['status'] ?? '') === 'failed');

        if (! is_array($failed)) {
            return [
                'message' => 'Quy trình có bước lỗi.',
                'failed_step' => null,
            ];
        }

        $stepMessage = trim((string) ($failed['message'] ?? ''));
        $stepTitle = trim((string) ($failed['title'] ?? ''));
        $promptName = trim((string) ($failed['prompt_name'] ?? ''));
        $hookKey = trim((string) ($failed['hook_key'] ?? ''));

        // Stage label must follow execution hook metadata — never leave a writing
        // failure prefixed as Outline when hook is article.content.*.
        if ($hookKey !== '' && str_contains($hookKey, 'content.')
            && str_starts_with(mb_strtolower($stepMessage), 'outline generation failed')
        ) {
            $stepMessage = 'Writing generation failed: '.trim(substr($stepMessage, strlen('Outline generation failed:')));
        }

        $labelParts = array_values(array_filter([$stepTitle, $promptName]));
        if ($hookKey !== '') {
            $labelParts[] = $hookKey;
        }
        $prefix = $labelParts !== [] ? implode(' — ', $labelParts).': ' : '';

        return [
            'message' => $prefix.($stepMessage !== '' ? $stepMessage : 'Quy trình có bước lỗi.'),
            'failed_step' => [
                'title' => $stepTitle,
                'prompt_name' => $promptName,
                'message' => $stepMessage,
                'hook_key' => $hookKey,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function parseKeywords(string $raw): array
    {
        $parts = preg_split('/[\r\n,;]+/u', $raw) ?: [];
        $keywords = [];

        foreach ($parts as $part) {
            $phrase = trim($part);
            if ($phrase === '') {
                continue;
            }
            $keywords[] = $phrase;
        }

        return array_values(array_unique($keywords));
    }

    /**
     * @return array<int|string, string>
     */
    public function taskOptionsForSettings(?int $includeTaskId = null): array
    {
        $query = SeoTask::query()->where('is_active', true)->orderBy('name');

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        $options = $query
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (mixed $name, mixed $id): array => [
                (int) $id => trim((string) $name) !== '' ? trim((string) $name) : ('#'.(int) $id),
            ])
            ->all();

        $id = (int) ($includeTaskId ?? 0);
        if ($id > 0 && ! array_key_exists($id, $options)) {
            $taskQuery = SeoTask::query()->whereKey($id);
            if (SeoAccessControl::shouldScopeToAccountOwner()) {
                $taskQuery->where('user_id', SeoAccessControl::accountSiteOwnerId());
            }
            $task = $taskQuery->first();
            if ($task !== null) {
                $name = trim((string) ($task->name ?? ''));
                $label = $name !== '' ? $name : '#'.$id;
                if (! (bool) ($task->is_active ?? false)) {
                    $label .= ' ('.(string) __('seo-content-ai::filament.settings_workflows.task_inactive').')';
                }
                $options[$id] = $label;
            } else {
                $options[$id] = '#'.$id;
            }
        }

        return $options;
    }

    public function taskLabel(mixed $taskId): ?string
    {
        $id = (int) $taskId;
        if ($id <= 0) {
            return null;
        }

        $task = SeoTask::query()->find($id);
        if ($task === null) {
            return '#'.$id;
        }

        $name = trim((string) ($task->name ?? ''));

        return $name !== '' ? $name : '#'.$id;
    }

    private function missingPublishWorkflowMessage(int $taskId): string
    {
        return 'Quy trình tạo bài viết (#'.$taskId.') không tồn tại trên DB core (connection canonical của SeoTask).'
            .' Kiểm tra SEO → Cài đặt → Quy trình, hoặc chạy'
            .' `php artisan prompt-task:migrate-to-core --only=seo_tasks --execute`'
            .' nếu workflow còn nằm ở SEO DB sau cutover.';
    }
}
